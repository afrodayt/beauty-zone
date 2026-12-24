<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ShopProduct;
use App\Models\ShopReservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

    public function test_a_save_answers_with_its_own_version_not_with_a_later_change(): void
    {
        $this->actingAs($this->user());
        $values = ['title' => 'Môj krém', 'description' => 'Môj popis', 'price' => '50', 'is_published' => true];

        $created = $this->afterNextCommit(
            fn (): TestResponse => $this->postJson(self::PRODUCTS, [...$values, 'stock_quantity' => 3])
        )->assertCreated()
            ->assertJsonPath('data.description', 'Môj popis')
            ->assertJsonPath('data.lock_version', 1)
            ->json('data');

        $url = self::PRODUCTS."/{$created['id']}";
        $saved = $this->afterNextCommit(
            fn (): TestResponse => $this->patchJson($url, [...$values, 'price' => '55', 'lock_version' => 2])
        )->assertOk()
            ->assertJsonPath('data.description', 'Môj popis')
            ->assertJsonPath('data.price_cents', 5500)
            ->assertJsonPath('data.lock_version', 3)
            ->json('data');

        // The retry after a failed photo upload is based on the answer: refused, the later change stays.
        $this->patchJson($url, [...$values, 'price' => '55', 'lock_version' => $saved['lock_version']])
            ->assertStatus(409)
            ->assertJsonPath('item.description', 'Ich popis')
            ->assertJsonPath('item.lock_version', 4);
        $this->assertSame('Ich popis', ShopProduct::query()->sole()->description);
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

    public function test_a_sale_repeated_after_a_lost_answer_is_not_applied_twice(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $url = self::PRODUCTS."/{$product->id}/stock";
        $sale = [
            'idempotency_key' => (string) Str::uuid(), 'operation' => 'sale', 'quantity' => 1, 'lock_version' => $product->lock_version,
        ];

        // 5 → 4, the answer is lost.
        $this->postJson($url, $sale)->assertOk()->assertJsonPath('adjustment.replayed', false);
        $this->assertStock([4, 0], $product);

        // The admin refreshes the list and repeats the sale, with the old version and with the current one.
        $current = $this->getJson(self::PRODUCTS)->json('data.0.lock_version');
        $this->assertNotSame($sale['lock_version'], $current);
        foreach ([$sale['lock_version'], $current] as $version) {
            $this->postJson($url, [...$sale, 'lock_version' => $version])
                ->assertOk()
                ->assertJsonPath('data.stock_quantity', 4)
                ->assertJsonPath('adjustment', ['stock_before' => 5, 'stock_after' => 4, 'replayed' => true]);
        }

        // Also after other changes: the answer shows the current stock and changes nothing.
        $this->adjust($product, 'restock', 10)->assertOk();
        $this->postJson($url, $sale)->assertOk()->assertJsonPath('data.stock_quantity', 14);
        $this->assertStock([14, 0], $product);
        $this->assertDatabaseCount('shop_stock_adjustments', 2);

        // Another sale of the same quantity is a new change with its own key.
        $this->adjust($product, 'sale', 1)->assertOk()->assertJsonPath('data.stock_quantity', 13);
    }

    public function test_a_stock_key_cannot_be_reused_for_another_change(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $other = $this->product();
        $key = (string) Str::uuid();
        $this->adjust($product, 'sale', 1, ['idempotency_key' => $key])->assertOk();

        $this->adjust($product, 'sale', 2, ['idempotency_key' => $key])->assertStatus(409)->assertJsonPath('code', 'key_used');
        $this->adjust($product, 'restock', 1, ['idempotency_key' => strtoupper($key)])->assertStatus(409)->assertJsonPath('code', 'key_used');
        $this->adjust($other, 'sale', 1, ['idempotency_key' => $key])->assertStatus(409)->assertJsonPath('code', 'key_used');
        $this->adjust($product, 'sale', 1, ['idempotency_key' => ''])->assertUnprocessable();

        $this->assertStock([4, 0], $product);
        $this->assertStock([5, 0], $other);
    }

    public function test_a_change_based_on_an_outdated_stock_is_refused_and_leaves_no_record(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $this->adjust($product, 'sale', 1)->assertOk();

        $this->adjust($product, 'sale', 1, ['lock_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.stock_quantity', 4);

        $this->assertDatabaseCount('shop_stock_adjustments', 1);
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

        $first = $this->uploadPhoto($product, null)->assertOk()->json('data');
        $this->get($first['photo_url'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $second = $this->uploadPhoto($product, $first['photo_id'])->assertOk()->json('data');
        $this->assertNotSame($first['photo_url'], $second['photo_url']);
        $this->get($first['photo_url'])->assertNotFound();
        $this->assertCount(1, $disk->allFiles());

        // As the admin page sends it: in the query string.
        $delete = $url.'?expected_photo='.$second['photo_id'];
        $this->deleteJson($delete)->assertOk()->assertJsonPath('data.photo_url', null);
        $this->assertSame([], $disk->allFiles());
        // Repeated after a lost answer: still removed.
        $this->deleteJson($delete)->assertOk()->assertJsonPath('data.photo_url', null);
    }

    public function test_a_photo_replaced_by_someone_else_is_neither_removed_nor_replaced(): void
    {
        $disk = Storage::fake(ShopProduct::PHOTO_DISK);
        $this->actingAs($this->user());
        $product = $this->product();
        $url = self::PRODUCTS."/{$product->id}/photo";
        $seen = $this->uploadPhoto($product, null)->json('data.photo_id');
        $newer = $this->uploadPhoto($product, $seen)->json('data.photo_id');

        $this->deleteJson($url, ['expected_photo' => $seen])
            ->assertStatus(409)
            ->assertJsonPath('code', 'photo_changed')
            ->assertJsonPath('item.photo_id', $newer);
        $this->uploadPhoto($product, $seen)->assertStatus(409)->assertJsonPath('item.photo_id', $newer);
        $this->uploadPhoto($product, null)->assertStatus(409);
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors(['expected_photo']);

        // The refused files are not left behind.
        $this->assertSame([ShopProduct::PHOTO_DIRECTORY.'/'.$newer], $disk->allFiles());
    }

    public function test_a_photo_is_not_usable_from_the_browser_cache_without_asking_the_server(): void
    {
        Storage::fake(ShopProduct::PHOTO_DISK);
        $this->actingAs($this->user());
        $product = $this->product();
        $photo = $this->uploadPhoto($product, null)->json('data.photo_url');

        $public = $this->get($photo)->assertOk();
        $this->assertCacheControl('no-cache', $public);
        $cached = ['If-None-Match' => $public->headers->get('ETag')];
        $this->get($photo, $cached)->assertStatus(304);

        // Unpublished: the admin gets a copy the browser must not keep, everyone else nothing, cached or not.
        $product->update(['is_published' => false]);
        $this->assertCacheControl('no-store', $this->get($photo, $cached)->assertOk());
        $this->app['auth']->forgetGuards();
        $this->get($photo, $cached)->assertNotFound();
    }

    public function test_the_photo_of_a_hidden_product_is_visible_only_to_admins(): void
    {
        Storage::fake(ShopProduct::PHOTO_DISK);
        $product = $this->product(['is_published' => false]);
        $admin = $this->user();
        $this->actingAs($admin);
        $photo = $this->uploadPhoto($product, null)->json('data.photo_url');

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
            ->postJson(self::PRODUCTS."/{$product->id}/photo", ['photo' => $this->upload($name, $content), 'expected_photo' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['photo']);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_a_photo_url_is_not_fetched(): void
    {
        $product = $this->product();

        $this->actingAs($this->user())
            ->postJson(self::PRODUCTS."/{$product->id}/photo", ['photo' => 'https://example.com/foto.png', 'expected_photo' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['photo']);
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
        $this->patchJson($url, ['pickup_until' => $today->toDateString(), 'lock_version' => 1])->assertStatus(409);
        $this->confirm($reservation, ['pickup_until' => $today->toDateString()])
            ->assertOk()
            ->assertJsonPath('data.pickup_until', $today->toDateString())
            ->assertJsonPath('data.pickup_overdue', false);

        $this->travel(3)->days();
        $this->getJson(self::RESERVATIONS)
            ->assertJsonPath('data.0.status', 'CONFIRMED')
            ->assertJsonPath('data.0.pickup_overdue', true);
        $this->assertStock([5, 1], $product);

        $this->patchJson($url, ['pickup_until' => null, 'lock_version' => $reservation->fresh()->lock_version])
            ->assertOk()
            ->assertJsonPath('data.pickup_until', null);
    }

    public function test_a_pickup_date_changed_by_someone_else_is_not_overwritten(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $reservation = $this->pendingReservation($product);
        $url = self::RESERVATIONS."/{$reservation->id}/pickup";
        $day = fn (int $days): string => CarbonImmutable::today('Europe/Bratislava')->addDays($days)->toDateString();
        $seen = $this->confirm($reservation, ['pickup_until' => $day(1)])->json('data.lock_version');

        $first = ['pickup_until' => $day(2), 'lock_version' => $seen];
        $this->patchJson($url, $first)->assertOk();
        // The same save repeated after a lost answer changes nothing.
        $saved = $this->patchJson($url, $first)->assertOk()->json('data.lock_version');
        $this->assertSame($seen + 1, $saved);

        $second = ['pickup_until' => $day(5), 'lock_version' => $seen];
        $this->patchJson($url, $second)
            ->assertStatus(409)
            ->assertJsonPath('code', 'pickup_changed')
            ->assertJsonPath('item.pickup_until', $day(2))
            ->assertJsonPath('item.status', 'CONFIRMED');
        $this->patchJson($url, ['pickup_until' => $day(5)])->assertUnprocessable()->assertJsonValidationErrors(['lock_version']);

        // Decided again after seeing the current date.
        $this->patchJson($url, [...$second, 'lock_version' => $saved])->assertOk()->assertJsonPath('data.pickup_until', $day(5));

        // Someone changed it and changed it back: the old save still does not go through.
        $this->patchJson($url, ['pickup_until' => $day(1), 'lock_version' => $saved + 1])->assertOk();
        $this->patchJson($url, $first)->assertStatus(409);

        // Editing the date touches no stock, and a handed over reservation cannot be edited.
        $this->assertStock([5, 1], $product);
        $this->handOver($reservation)->assertOk();
        $this->patchJson($url, ['pickup_until' => $day(3), 'lock_version' => $reservation->fresh()->lock_version])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale');
        $this->assertStock([4, 0], $product);
    }

    /* ----- Helpers ----- */

    /**
     * Runs the request while another admin changes the description right after its transaction is committed and
     * before the answer is built. Simulated on one connection: this is not a real race.
     *
     * @param  callable(): TestResponse  $request
     */
    private function afterNextCommit(callable $request): TestResponse
    {
        $done = false;
        Event::listen(TransactionCommitted::class, function () use (&$done): void {
            if (! $done) {
                $done = true;
                DB::table('shop_products')->increment('lock_version', 1, ['description' => 'Ich popis']);
            }
        });

        $response = $request();
        $this->assertTrue($done, 'The product was not saved in a transaction.');

        return $response;
    }

    private function assertCacheControl(string $directive, TestResponse $response): void
    {
        $value = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString($directive, $value);
        $this->assertStringContainsString('private', $value);
        $this->assertStringNotContainsString('max-age', $value);
    }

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

    private function adjust(ShopProduct $product, string $operation, int $quantity, array $data = []): TestResponse
    {
        return $this->postJson(self::PRODUCTS."/{$product->id}/stock", [
            'idempotency_key' => (string) Str::uuid(),
            'operation' => $operation,
            'quantity' => $quantity,
            'lock_version' => $product->fresh()->lock_version,
            ...$data,
        ]);
    }

    /**
     * Uploads a valid photo in place of the given one (null: the product has none).
     */
    private function uploadPhoto(ShopProduct $product, ?string $expected): TestResponse
    {
        return $this->postJson(self::PRODUCTS."/{$product->id}/photo", [
            'photo' => $this->upload('foto.png', base64_decode(self::PNG)),
            'expected_photo' => $expected,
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
