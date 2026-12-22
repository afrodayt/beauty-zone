<?php

namespace Tests\Feature;

use App\Enums\ShopReservationStatus;
use App\Models\ShopProduct;
use App\Models\ShopReservation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesShop;
use Tests\TestCase;

/**
 * Public showcase and pickup requests. Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 */
class ShopTest extends TestCase
{
    use RefreshDatabase;
    use UsesShop;

    private const URL = '/kozmetika/rezervacia';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_the_migration_creates_no_products(): void
    {
        $this->assertDatabaseCount('shop_products', 0);
        $this->assertSame([], $this->shopData()['products']);
    }

    public function test_only_published_products_are_shown_without_stock_numbers(): void
    {
        $shown = $this->product(['title' => 'A krém', 'description' => 'Popis']);
        $this->product(['title' => 'B sérum', 'stock_quantity' => 2, 'held_quantity' => 2]);
        $this->product(['title' => 'C skrytý', 'is_published' => false]);

        $products = $this->shopData()['products'];

        $this->assertSame(['A krém', 'B sérum'], array_column($products, 'title'));
        $this->assertSame([true, false], array_column($products, 'available'));
        $this->assertSame([
            'id' => $shown->id,
            'title' => 'A krém',
            'priceCents' => 2550,
            'priceFormatted' => "25,50\u{00A0}€",
            'description' => 'Popis',
            'photoUrl' => null,
            'available' => true,
        ], $products[0]);
    }

    public function test_a_request_is_saved_as_pending_and_holds_nothing(): void
    {
        $product = $this->product();

        $this->postJson(self::URL, $this->payload($product, ['quantity' => 2, 'phone' => '00421 (0) 900 000-001']))
            ->assertCreated()
            ->assertExactJson(['code' => 'received', 'reservation' => [
                'productTitle' => 'Testovací krém',
                'quantity' => 2,
                'priceFormatted' => "25,50\u{00A0}€",
                'totalFormatted' => "51\u{00A0}€",
            ]]);

        $reservation = ShopReservation::query()->sole();
        $this->assertSame(ShopReservationStatus::PENDING, $reservation->status);
        $this->assertSame([$product->id, 2550, 2, '+421900000001'], [
            $reservation->product_id, $reservation->price_cents, $reservation->quantity, $reservation->phone,
        ]);
        $this->assertStock([5, 0], $product);
    }

    public function test_hidden_unknown_and_sold_out_products_are_refused(): void
    {
        $hidden = $this->product(['is_published' => false]);
        $soldOut = $this->product(['stock_quantity' => 1, 'held_quantity' => 1]);

        foreach ([$this->payload($hidden), $this->payload($soldOut), $this->payload($hidden, ['product_id' => 999])] as $payload) {
            $this->postJson(self::URL, $payload)->assertUnprocessable()->assertJsonValidationErrors(['product_id']);
        }

        $this->assertDatabaseCount('shop_reservations', 0);
    }

    public function test_more_than_the_free_quantity_is_refused(): void
    {
        $product = $this->product(['stock_quantity' => 5, 'held_quantity' => 3]);

        $this->postJson(self::URL, $this->payload($product, ['quantity' => 3]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);
        $this->postJson(self::URL, $this->payload($product, ['quantity' => 2]))->assertCreated();
    }

    public function test_invalid_input_is_refused(): void
    {
        $product = $this->product();

        $this->postJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors([
            'idempotency_key', 'product_id', 'expected_price_cents', 'expected_title', 'quantity', 'name', 'phone',
        ]);
        foreach ([0, -1, 1.5, 'x', 100, null] as $quantity) {
            $this->postJson(self::URL, $this->payload($product, ['quantity' => $quantity]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['quantity']);
        }
        $this->postJson(self::URL, $this->payload($product, ['name' => ['x'], 'phone' => '0900 000 001']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'phone']);

        $this->assertDatabaseCount('shop_reservations', 0);
    }

    public function test_a_price_or_title_changed_since_display_needs_a_confirmation(): void
    {
        $product = $this->product();
        $seen = $this->payload($product);
        $product->update(['price_cents' => 3000]);

        $this->postJson(self::URL, $seen)
            ->assertStatus(409)
            ->assertJsonPath('code', 'product_changed')
            ->assertJsonPath('product.priceCents', 3000);
        $this->assertDatabaseCount('shop_reservations', 0);

        // The visitor confirms the new price with the same key.
        $this->postJson(self::URL, [...$seen, 'expected_price_cents' => 3000])->assertCreated();
        $this->assertSame(3000, ShopReservation::query()->sole()->price_cents);

        $renamed = $this->payload($product);
        $product->update(['title' => 'Iný produkt']);
        $this->postJson(self::URL, $renamed)->assertStatus(409)->assertJsonPath('product.title', 'Iný produkt');
        $this->assertDatabaseCount('shop_reservations', 1);
    }

    public function test_a_repeated_attempt_returns_the_saved_request_whatever_happened_since(): void
    {
        $product = $this->product();
        $payload = $this->payload($product);
        $this->postJson(self::URL, $payload)->assertCreated();

        $product->update(['price_cents' => 9900, 'is_published' => false]);

        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('reservation.priceFormatted', "25,50\u{00A0}€");
        $this->assertDatabaseCount('shop_reservations', 1);
    }

    public function test_a_key_reused_for_other_data_is_refused(): void
    {
        $payload = $this->payload($this->product());
        $this->postJson(self::URL, $payload)->assertCreated();

        $this->postJson(self::URL, [...$payload, 'quantity' => 2])
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame(1, ShopReservation::query()->sole()->quantity);
    }

    /**
     * Simulates the twin of a double click being saved between this request's lookup and its insert.
     * This checks the code path on one connection, not a real race.
     */
    #[DataProvider('twinCases')]
    public function test_a_twin_saved_meanwhile_is_answered_as_the_saved_attempt(bool $hiddenMeanwhile): void
    {
        $product = $this->product();
        $payload = $this->payload($product);
        $this->postJson(self::URL, $payload)->assertCreated();
        $row = (array) DB::table('shop_reservations')->sole();
        DB::table('shop_reservations')->delete();

        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $row, $product, $hiddenMeanwhile): void {
            if ($done || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'shop_reservations')) {
                return;
            }
            $done = true;
            DB::table('shop_reservations')->insert($row);
            if ($hiddenMeanwhile) {
                DB::table('shop_products')->where('id', $product->id)->update(['is_published' => false]);
            }
        });

        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('code', 'received');

        $this->assertTrue($done);
        $this->assertDatabaseCount('shop_reservations', 1);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function twinCases(): iterable
    {
        yield 'the insert hits the unique key' => [false];
        yield 'the product was hidden right after it' => [true];
    }

    public function test_requests_are_rate_limited(): void
    {
        $payload = $this->payload($this->product());

        for ($i = 0; $i < 10; $i++) {
            $this->postJson(self::URL, $payload)->assertSuccessful();
        }
        $this->postJson(self::URL, $payload)->assertTooManyRequests();
    }

    public function test_without_the_migration_only_the_shop_is_unavailable(): void
    {
        Schema::drop('shop_stock_adjustments');
        Schema::drop('shop_reservations');
        Schema::drop('shop_products');

        $this->get('/kozmetika')->assertStatus(503);
        $this->get('/cennik')->assertOk();
        $this->actingAs($this->user())->getJson('/api/admin/shop-products')
            ->assertStatus(503)
            ->assertJsonPath('code', 'shop_unavailable');
    }

    private function payload(ShopProduct $product, array $overrides = []): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'product_id' => $product->id,
            'expected_price_cents' => $product->price_cents,
            'expected_title' => $product->title,
            'quantity' => 1,
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            ...$overrides,
        ];
    }

    private function shopData(): array
    {
        $content = $this->get('/kozmetika')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<script type="application/json" id="bz-page-data">(.*?)</script>~s', $content, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['shop'];
    }
}
