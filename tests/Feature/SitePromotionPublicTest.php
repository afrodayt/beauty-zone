<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\SitePrice;
use App\Models\SitePromotion;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesPublicInquiryCapacity;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * Promotions on the public site: one effective price on the Cenník, the service page, the order form and in the
 * inquiry check. Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 */
class SitePromotionPublicTest extends TestCase
{
    use RefreshDatabase;
    use UsesPublicInquiryCapacity;
    use UsesSitePrices;

    private const TZ = 'Europe/Bratislava';

    private const REGULAR = ['id' => 'test-hifu-face', 'label' => 'Testovacia položka', 'priceCents' => 12050, 'priceFormatted' => "120,50\u{00A0}€"];

    private const PROMOTED = [
        'id' => 'test-hifu-face', 'label' => 'Testovacia položka', 'priceCents' => 9900, 'priceFormatted' => "99\u{00A0}€",
        'promotion' => ['regularPriceFormatted' => "120,50\u{00A0}€", 'endsOn' => '2027-03-28'],
    ];

    // Runs once inside the next request, right after it got the week lock.
    private ?Closure $pending = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePublicInquiryCapacity();
        $this->usePrices([
            ['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 12050],
            ['id' => 'test-peel-zone', 'service_id' => 'peeling', 'label' => 'Testovacia zóna', 'price_cents' => 3000],
        ]);
        $this->at('2027-03-10 12:00');
    }

    public function test_every_public_page_shows_the_same_price_exactly_within_the_period(): void
    {
        // The spring clock change (28.03.2027, 02:00 → 03:00) is the last day of the promotion.
        $this->promotion(['starts_on' => '2027-03-27', 'ends_on' => '2027-03-28']);

        foreach ([
            '2027-03-26 23:59:59' => self::REGULAR,
            '2027-03-27 00:00:00' => self::PROMOTED,
            '2027-03-28 03:00:00' => self::PROMOTED,
            '2027-03-28 23:59:59' => self::PROMOTED,
            '2027-03-29 00:00:00' => self::REGULAR,
        ] as $local => $item) {
            $this->at($local);
            foreach (['/', '/cennik', '/objednavka'] as $url) {
                $this->assertSame($item, $this->item($url), $url.' '.$local);
            }
            $this->assertSame(
                $item === self::PROMOTED ? [self::PROMOTED] : [],
                $this->pageData('/sluzby/hifu-lifting')['promotedPrices'],
                $local
            );
        }
    }

    public function test_the_autumn_clock_change_day_lasts_25_hours(): void
    {
        $this->promotion(['starts_on' => '2027-10-31', 'ends_on' => '2027-10-31']);

        foreach (['2027-10-30T21:59:59Z' => 12050, '2027-10-30T22:00:00Z' => 9900, '2027-10-31T22:59:59Z' => 9900, '2027-10-31T23:00:00Z' => 12050] as $utc => $cents) {
            $this->travelTo(CarbonImmutable::parse($utc));
            $this->assertSame($cents, $this->item('/cennik')['priceCents'], $utc);
        }
    }

    public function test_only_an_applicable_promotion_of_a_visible_item_is_shown(): void
    {
        $promotion = $this->promotion();
        $this->assertSame([], $this->pageData('/sluzby/peelingy')['promotedPrices']);

        $promotion->forceFill(['is_enabled' => false])->save();
        $this->assertSame(self::REGULAR, $this->item('/cennik'));
        $promotion->forceFill(['is_enabled' => true])->save();
        $this->assertSame(self::PROMOTED, $this->item('/cennik'));

        // The regular price fell to the promotion price or below it: visitors pay the regular one.
        foreach ([9900, 9000] as $cents) {
            SitePrice::query()->whereKey('test-hifu-face')->update(['price_cents' => $cents]);
            $this->assertSame($cents, $this->item('/cennik')['priceCents']);
            $this->assertArrayNotHasKey('promotion', $this->item('/cennik'));
        }

        SitePrice::query()->whereKey('test-hifu-face')->update(['price_cents' => 12050, 'is_hidden' => true]);
        $this->assertNull($this->item('/cennik'));
        $this->submit(9900)->assertUnprocessable()->assertJsonValidationErrors('price_id');
    }

    public function test_without_the_promotions_table_the_site_shows_and_accepts_regular_prices(): void
    {
        Schema::drop('site_promotions');

        foreach (['/', '/cennik', '/objednavka'] as $url) {
            $this->assertSame(self::REGULAR, $this->item($url));
        }
        $this->assertSame([], $this->pageData('/sluzby/hifu-lifting')['promotedPrices']);
        $this->submit(12050)->assertCreated();
    }

    public function test_a_promotion_that_started_or_ended_has_to_be_confirmed(): void
    {
        $this->promotion(['starts_on' => '2027-03-11', 'ends_on' => '2027-03-28']);

        // The page was opened before the start.
        $this->at('2027-03-11 00:00:00');
        $this->submit(12050)->assertStatus(409)
            ->assertJsonPath('code', 'price_changed')
            ->assertJsonPath('labelChanged', false)
            ->assertJsonPath('price', self::PROMOTED);
        $this->submit(9900)->assertCreated()->assertJsonPath('inquiry.priceFormatted', "99\u{00A0}€");

        // The page was opened on the last evening and sent after midnight.
        $this->at('2027-03-29 00:00:00');
        $this->submit(9900)->assertStatus(409)
            ->assertJsonPath('code', 'price_changed')
            ->assertJsonPath('price', self::REGULAR);
        $this->submit(12050)->assertCreated();

        // The regular price is kept only next to a promotion price.
        $this->assertSame([[9900, 12050], [12050, null]], $this->snapshots());
    }

    public function test_a_repeated_request_and_its_snapshot_survive_the_end_of_the_promotion(): void
    {
        $promotion = $this->promotion();
        $payload = $this->payload(9900);
        $this->postJson('/objednavka', $payload)->assertCreated();

        $promotion->forceFill(['is_enabled' => false])->save();
        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('inquiry.priceFormatted', "99\u{00A0}€");
        $this->postJson('/objednavka', [...$payload, 'expected_price_cents' => 12050])
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');

        // Neither a new regular price nor a deleted promotion changes what was saved.
        SitePrice::query()->whereKey('test-hifu-face')->update(['price_cents' => 15000]);
        $promotion->delete();
        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('inquiry.priceFormatted', "99\u{00A0}€");
        $this->assertSame([[9900, 12050]], $this->snapshots());
    }

    public function test_the_regular_price_is_taken_from_the_server_and_not_returned_to_the_visitor(): void
    {
        $forged = ['regular_price_cents' => 99999, 'expected_regular_price_cents' => 99999];
        $this->postJson('/objednavka', [...$this->payload(12050), ...$forged])->assertCreated();

        $this->promotion();
        $response = $this->postJson('/objednavka', [...$this->payload(9900), ...$forged])->assertCreated();
        $this->assertSame(['serviceName', 'priceLabel', 'priceFormatted', 'preferredDate'], array_keys($response->json('inquiry')));
        $this->assertStringNotContainsString('120,50', json_encode($response->json(), JSON_UNESCAPED_UNICODE));

        // A promotion that is not below the regular price does not apply, so there is nothing to keep.
        SitePrice::query()->whereKey('test-hifu-face')->update(['price_cents' => 9900]);
        $this->submit(9900)->assertCreated();
        $this->postJson('/objednavka', [...$this->payload(0), 'price_id' => null, 'expected_price_cents' => null, 'expected_price_label' => null])->assertCreated();

        $this->assertSame([[12050, null], [9900, 12050], [9900, null], [null, null]], $this->snapshots());
    }

    public function test_the_migration_leaves_earlier_inquiries_as_they_are(): void
    {
        $migration = require database_path('migrations/2026_12_24_160000_add_regular_price_to_site_inquiries_table.php');
        $migration->down();
        $admin = User::factory()->create(['role' => UserRole::ADMIN->value]);

        // Code deployed before the migration still takes regular inquiries and shows them.
        $this->submit(12050)->assertCreated();
        $this->submit(12050)->assertCreated();
        $this->actingAs($admin)->getJson('/api/admin/site-inquiries')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.regular_price_formatted', null);
        $before = DB::table('site_inquiries')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        $migration->up();
        $after = DB::table('site_inquiries')->orderBy('id')->get()->map(fn (object $row): array => (array) $row);
        $this->assertSame([null, null], $after->pluck('regular_price_cents')->all());
        $this->assertEquals($before, $after->map(fn (array $row): array => Arr::except($row, 'regular_price_cents'))->all());
    }

    /**
     * The catalog is read when the request arrives; the request may then wait for the week lock.
     */
    public function test_the_price_is_checked_as_it_is_when_the_request_gets_its_turn(): void
    {
        $promotion = $this->promotion();
        $changes = [
            [fn () => $promotion->forceFill(['is_enabled' => false])->save(), 409],
            [fn () => $promotion->forceFill(['is_enabled' => true])->save(), 201],
            [fn () => $this->at('2027-03-29 00:00:00'), 409],
            [fn () => SitePrice::query()->whereKey('test-hifu-face')->update(['is_hidden' => true]), 422],
        ];
        DB::listen(function (QueryExecuted $query): void {
            if ($this->pending !== null && str_contains($query->sql, 'from "site_inquiry_weeks"')) {
                [$change, $this->pending] = [$this->pending, null];
                $change();
            }
        });
        foreach ($changes as $index => [$change, $status]) {
            $this->pending = $change;
            $this->submit(9900)->assertStatus($status);
            $this->assertNull($this->pending, "Change {$index} did not happen inside the request.");
        }
        $this->assertSame(1, SiteInquiry::query()->count());
    }

    public function test_a_promotion_changes_no_visit_and_no_operational_price(): void
    {
        $service = Service::query()->where('code', 'hifu')->sole();
        $before = [$service->getAttributes(), Visit::query()->count(), DB::table('payments')->count()];

        $this->promotion();
        $this->submit(9900)->assertCreated();

        $this->assertSame($before, [$service->fresh()->getAttributes(), Visit::query()->count(), DB::table('payments')->count()]);
        $this->assertSame(12050, SitePrice::query()->findOrFail('test-hifu-face')->price_cents);
    }

    /* ----- Helpers ----- */

    /**
     * @return list<array{?int, ?int}>
     */
    private function snapshots(): array
    {
        return SiteInquiry::query()->orderBy('id')->get()
            ->map(static fn (SiteInquiry $inquiry): array => [$inquiry->price_cents, $inquiry->regular_price_cents])->all();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function promotion(array $overrides = []): SitePromotion
    {
        $id = $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN->value]))
            ->postJson('/api/admin/site-promotions', [
                'idempotency_key' => (string) Str::uuid(),
                'price_id' => 'test-hifu-face',
                'promo_price' => '99',
                'expected_regular_price_cents' => 12050,
                'starts_on' => '2027-03-10',
                'ends_on' => '2027-03-28',
                ...$overrides,
            ])->assertCreated()->json('data.id');
        auth()->logout();

        return SitePromotion::query()->findOrFail($id);
    }

    private function at(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, self::TZ));
    }

    private function submit(int $expectedCents): TestResponse
    {
        return $this->postJson('/objednavka', $this->payload($expectedCents));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $expectedCents): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'service_id' => 'hifu',
            'price_id' => 'test-hifu-face',
            'expected_price_cents' => $expectedCents,
            'expected_price_label' => 'Testovacia položka',
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            'preferred_date' => '2027-04-07',
            'comment' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function item(string $url): ?array
    {
        $items = array_merge(...array_column($this->pageData($url)['prices'], 'items'));

        return array_column($items, null, 'id')['test-hifu-face'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(string $url): array
    {
        return $this->get($url)->assertOk()->viewData('pageData');
    }
}
