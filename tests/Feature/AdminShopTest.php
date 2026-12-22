<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ShopProduct;
use App\Models\ShopReservation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesShop;
use Tests\TestCase;

/**
 * "Товары" and "Резервы". Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 * Everything here runs on one connection: real concurrency is not tested.
 */
class AdminShopTest extends TestCase
{
    use RefreshDatabase;
    use UsesShop;

    private const PRODUCTS = '/api/admin/shop-products';

    private const RESERVATIONS = '/api/admin/shop-reservations';

    // 1 × 1 px PNG.
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /* ----- Access ----- */

    public function test_guests_and_masters_have_no_access(): void
    {
        $product = $this->product();
        $reservation = $this->pendingReservation($product);
        $requests = [
            ['GET', self::PRODUCTS],
            ['POST', self::PRODUCTS],
            ['PATCH', self::PRODUCTS."/{$product->id}"],
            ['POST', self::PRODUCTS."/{$product->id}/stock"],
            ['POST', self::PRODUCTS."/{$product->id}/photo"],
            ['DELETE', self::PRODUCTS."/{$product->id}/photo"],
            ['GET', self::RESERVATIONS],
            ['POST', self::RESERVATIONS."/{$reservation->id}/confirm"],
            ['POST', self::RESERVATIONS."/{$reservation->id}/cancel"],
            ['POST', self::RESERVATIONS."/{$reservation->id}/hand-over"],
            ['PATCH', self::RESERVATIONS."/{$reservation->id}/pickup"],
        ];

        foreach ($requests as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }
        $this->actingAs($this->user(UserRole::MASTER));
        foreach ($requests as [$method, $url]) {
            $this->json($method, $url)->assertForbidden();
        }
    }

    /* ----- Products ----- */

    public function test_an_admin_creates_and_edits_a_product(): void
    {
        $this->actingAs($this->user());

        $created = $this->postJson(self::PRODUCTS, [
            'title' => 'Nočný krém', 'description' => '', 'price' => '45,50', 'stock_quantity' => 3, 'is_published' => false,
        ])->assertCreated()
            ->assertJsonPath('data.price_cents', 4550)
            ->assertJsonPath('data.available_quantity', 3)
            ->json('data');

        $changes = [
            'title' => 'Denný krém', 'description' => 'Popis', 'price' => '50', 'is_published' => true, 'lock_version' => 1,
        ];
        $this->patchJson(self::PRODUCTS."/{$created['id']}", $changes)
            ->assertOk()
            ->assertJsonPath('data.price_cents', 5000)
            ->assertJsonPath('data.stock_quantity', 3)
            ->assertJsonPath('data.lock_version', 2);

        // A save based on the old version is refused.
        $this->patchJson(self::PRODUCTS."/{$created['id']}", [...$changes, 'title' => 'Stará karta'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.title', 'Denný krém');
        $this->assertSame('Denný krém', ShopProduct::query()->sole()->title);
    }

    public function test_invalid_product_data_is_refused(): void
    {
        $this->actingAs($this->user())
            ->postJson(self::PRODUCTS, ['title' => '', 'price' => '1,234', 'stock_quantity' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'price', 'stock_quantity', 'is_published']);
        $this->assertDatabaseCount('shop_products', 0);
    }

    public function test_stock_is_adjusted_for_a_counter_sale_a_restock_and_a_recount(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();

        $this->adjust($product, 'sale', 2)->assertOk()->assertJsonPath('data.stock_quantity', 3);
        $this->adjust($product, 'restock', 4)->assertOk()->assertJsonPath('data.stock_quantity', 7);
        $this->adjust($product, 'count', 0)->assertOk()->assertJsonPath('data.stock_quantity', 0);
        $this->adjust($product, 'sale', 1)->assertStatus(409)->assertJsonPath('code', 'below_held');
        $this->adjust($product, 'sale', 0)->assertUnprocessable();
        $this->adjust($product, 'restock', ShopProduct::STOCK_MAX)->assertOk();
        $this->adjust($product, 'restock', 1)->assertStatus(409)->assertJsonPath('code', 'too_many');
    }

    public function test_a_repeated_stock_adjustment_is_not_applied_twice(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $sale = ['operation' => 'sale', 'quantity' => 1, 'lock_version' => $product->lock_version];

        $this->postJson(self::PRODUCTS."/{$product->id}/stock", $sale)->assertOk();
        $this->postJson(self::PRODUCTS."/{$product->id}/stock", $sale)
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.stock_quantity', 4);
    }

    public function test_stock_cannot_go_below_the_held_units(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $this->confirm($this->pendingReservation($product, 3))->assertOk();

        $this->adjust($product, 'sale', 3)->assertStatus(409)->assertJsonPath('code', 'below_held');
        $this->adjust($product, 'count', 2)->assertStatus(409)->assertJsonPath('code', 'below_held');
        $this->assertStock([5, 3], $product);

        $this->adjust($product, 'sale', 2)->assertOk();
        $this->assertStock([3, 3], $product);
    }

    /* ----- Photo ----- */

    public function test_a_photo_is_stored_shown_replaced_and_removed(): void
    {
        $disk = Storage::fake(ShopProduct::PHOTO_DISK);
        $this->actingAs($this->user());
        $product = $this->product();
        $url = self::PRODUCTS."/{$product->id}/photo";

        $first = $this->postJson($url, ['photo' => $this->upload('foto.png', base64_decode(self::PNG))])
            ->assertOk()->json('data.photo_url');
        $this->get($first)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $second = $this->postJson($url, ['photo' => $this->upload('foto.png', base64_decode(self::PNG))])
            ->assertOk()->json('data.photo_url');
        $this->assertNotSame($first, $second);
        $this->get($first)->assertNotFound();
        $this->assertCount(1, $disk->allFiles());

        $this->deleteJson($url)->assertOk()->assertJsonPath('data.photo_url', null);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_the_photo_of_a_hidden_product_is_visible_only_to_admins(): void
    {
        Storage::fake(ShopProduct::PHOTO_DISK);
        $product = $this->product(['is_published' => false]);
        $admin = $this->user();
        $photo = $this->actingAs($admin)
            ->postJson(self::PRODUCTS."/{$product->id}/photo", ['photo' => $this->upload('foto.png', base64_decode(self::PNG))])
            ->json('data.photo_url');

        $this->get($photo)->assertOk();
        $this->actingAs($this->user(UserRole::MASTER))->get($photo)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->get($photo)->assertNotFound();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unsafeFiles(): iterable
    {
        yield 'svg' => ['foto.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'];
        yield 'html named png' => ['foto.png', '<html><script>alert(1)</script></html>'];
        yield 'png named php' => ['foto.php', base64_decode(self::PNG)];
        yield 'gif' => ['foto.gif', base64_decode('R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==')];
    }

    #[DataProvider('unsafeFiles')]
    public function test_other_files_are_refused(string $name, string $content): void
    {
        $disk = Storage::fake(ShopProduct::PHOTO_DISK);
        $product = $this->product();

        $this->actingAs($this->user())
            ->postJson(self::PRODUCTS."/{$product->id}/photo", ['photo' => $this->upload($name, $content)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['photo']);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_a_photo_url_is_not_fetched(): void
    {
        $product = $this->product();

        $this->actingAs($this->user())
            ->postJson(self::PRODUCTS."/{$product->id}/photo", ['photo' => 'https://example.com/foto.png'])
            ->assertUnprocessable();
    }

    /* ----- Reservations ----- */

    public function test_the_list_shows_reservations_without_internal_fields(): void
    {
        $product = $this->product();
        $this->pendingReservation($product);
        $this->actingAs($this->user());

        $response = $this->getJson(self::RESERVATIONS)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'PENDING')
            ->assertJsonPath('data.0.next_statuses', ['CONFIRMED', 'CANCELLED'])
            ->assertJsonPath('data.0.price_changed', false);
        $this->assertStringNotContainsString('idempotency', $response->getContent());
        $this->assertStringNotContainsString('request_hash', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->getJson(self::RESERVATIONS.'?status=CONFIRMED')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_two_requests_for_the_last_unit_only_one_can_be_confirmed(): void
    {
        $this->actingAs($this->user());
        $product = $this->product(['stock_quantity' => 1]);
        $first = $this->pendingReservation($product);
        $second = $this->pendingReservation($product);

        $this->confirm($first)->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
        $this->confirm($second)
            ->assertStatus(409)
            ->assertJsonPath('code', 'not_enough_stock')
            ->assertJsonPath('item.status', 'PENDING');
        $this->assertStock([1, 1], $product);
        $this->assertNull($second->fresh()->confirmed_at);

        // Once the first one is cancelled, the unit is free for the second one.
        $this->cancel($first, 'CONFIRMED')->assertOk();
        $this->confirm($second)->assertOk();
        $this->assertStock([1, 1], $product);
    }

    public function test_a_hold_taken_after_the_product_was_read_is_not_overbooked(): void
    {
        // Simulates another confirmation landing right after this one read the product. This checks that the
        // write itself is conditional, not a real race.
        $this->actingAs($this->user());
        $product = $this->product(['stock_quantity' => 1]);
        $reservation = $this->pendingReservation($product);
        $done = false;
        ShopProduct::retrieved(function (ShopProduct $read) use (&$done): void {
            if (! $done) {
                $done = true;
                DB::table('shop_products')->where('id', $read->id)->update(['held_quantity' => 1]);
            }
        });

        $this->confirm($reservation)->assertStatus(409)->assertJsonPath('code', 'not_enough_stock');

        $this->assertTrue($done);
        $this->assertSame('PENDING', $reservation->fresh()->status->value);
    }

    public function test_repeated_actions_change_nothing(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $reservation = $this->pendingReservation($product, 2);

        $this->confirm($reservation)->assertOk();
        $this->confirm($reservation)->assertStatus(409)->assertJsonPath('code', 'stale');
        $this->assertStock([5, 2], $product);

        $this->handOver($reservation)->assertOk()->assertJsonPath('data.next_statuses', []);
        $this->handOver($reservation)->assertStatus(409)->assertJsonPath('item.status', 'HANDED_OVER');
        $this->assertStock([3, 0], $product);
    }

    public function test_a_confirmed_reservation_releases_its_units_once_when_cancelled(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $reservation = $this->pendingReservation($product, 2);
        $this->confirm($reservation)->assertOk();

        $this->cancel($reservation, 'CONFIRMED')->assertOk();
        $this->cancel($reservation, 'CONFIRMED')->assertStatus(409);

        $this->assertStock([5, 0], $product);
    }

    public function test_cancelling_a_request_confirmed_meanwhile_needs_a_new_decision(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $reservation = $this->pendingReservation($product);
        $this->confirm($reservation)->assertOk();

        $this->cancel($reservation, 'PENDING')->assertStatus(409)->assertJsonPath('item.status', 'CONFIRMED');

        $this->assertStock([5, 1], $product);
    }

    public function test_only_the_listed_transitions_are_possible(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();

        $pending = $this->pendingReservation($product);
        $this->handOver($pending)->assertStatus(409);
        $this->cancel($pending, 'PENDING')->assertOk();
        $this->confirm($pending)->assertStatus(409);
        $this->handOver($pending)->assertStatus(409);
        $this->cancel($pending, 'CANCELLED')->assertUnprocessable();

        $done = $this->pendingReservation($product);
        $this->confirm($done)->assertOk();
        $this->handOver($done)->assertOk();
        $this->confirm($done)->assertStatus(409);
        $this->cancel($done, 'CONFIRMED')->assertStatus(409);

        $this->assertStock([4, 0], $product);
        $this->postJson(self::RESERVATIONS.'/999/hand-over')->assertNotFound();
    }

    public function test_a_price_changed_since_the_request_is_reported_and_must_be_seen(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $reservation = $this->pendingReservation($product);
        $product->update(['price_cents' => 3000]);

        $this->getJson(self::RESERVATIONS)
            ->assertJsonPath('data.0.price_changed', true)
            ->assertJsonPath('data.0.price_formatted', "25,50\u{00A0}€")
            ->assertJsonPath('data.0.current_price_cents', 3000);

        // The admin's page still showed the old price.
        $this->confirm($reservation, ['seen_price_cents' => 2550])
            ->assertStatus(409)
            ->assertJsonPath('code', 'price_changed')
            ->assertJsonPath('item.status', 'PENDING');
        $this->assertStock([5, 0], $product);

        $this->confirm($reservation, ['seen_price_cents' => 3000])->assertOk();
        $this->assertSame(2550, $reservation->fresh()->price_cents);
    }

    public function test_the_pickup_date_is_manual_and_nothing_expires(): void
    {
        $this->actingAs($this->user());
        $today = CarbonImmutable::today('Europe/Bratislava');
        $product = $this->product();
        $reservation = $this->pendingReservation($product);
        $url = self::RESERVATIONS."/{$reservation->id}/pickup";

        $this->confirm($reservation, ['pickup_until' => $today->subDay()->toDateString()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pickup_until']);
        $this->patchJson($url, ['pickup_until' => $today->toDateString()])->assertStatus(409);
        $this->confirm($reservation, ['pickup_until' => $today->toDateString()])
            ->assertOk()
            ->assertJsonPath('data.pickup_until', $today->toDateString())
            ->assertJsonPath('data.pickup_overdue', false);

        $this->travel(3)->days();
        $this->getJson(self::RESERVATIONS)
            ->assertJsonPath('data.0.status', 'CONFIRMED')
            ->assertJsonPath('data.0.pickup_overdue', true);
        $this->assertStock([5, 1], $product);

        $this->patchJson($url, ['pickup_until' => null])->assertOk()->assertJsonPath('data.pickup_until', null);
    }

    /* ----- Helpers ----- */

    private function confirm(ShopReservation $reservation, array $data = []): TestResponse
    {
        return $this->postJson(self::RESERVATIONS."/{$reservation->id}/confirm", [
            'seen_price_cents' => $reservation->price_cents,
            ...$data,
        ]);
    }

    private function cancel(ShopReservation $reservation, string $seenStatus): TestResponse
    {
        return $this->postJson(self::RESERVATIONS."/{$reservation->id}/cancel", ['seen_status' => $seenStatus]);
    }

    private function handOver(ShopReservation $reservation): TestResponse
    {
        return $this->postJson(self::RESERVATIONS."/{$reservation->id}/hand-over");
    }

    private function adjust(ShopProduct $product, string $operation, int $quantity): TestResponse
    {
        return $this->postJson(self::PRODUCTS."/{$product->id}/stock", [
            'operation' => $operation,
            'quantity' => $quantity,
            'lock_version' => $product->fresh()->lock_version,
        ]);
    }

    /**
     * A real file: UploadedFile::fake() would report the type by the file name, not by the content.
     */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bz-shop');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }
}
