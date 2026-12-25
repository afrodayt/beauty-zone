<?php

namespace Tests\Feature;

use App\Enums\InquiryStatus;
use App\Enums\PaymentMethod;
use App\Enums\ShopReservationStatus;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\PackageTemplate;
use App\Models\Payment;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesShop;
use Tests\TestCase;

/**
 * "Сегодня". Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 */
class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;
    use UsesShop;

    private const URL = '/api/admin/dashboard';

    private User $admin;

    private User $master;

    private Client $client;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 09:00:00'); // 10:00 in Bratislava
        $this->admin = $this->user();
        $this->master = $this->user(UserRole::MASTER);
        $this->client = Client::query()->create(['full_name' => 'Synthetic Client', 'phone' => '+421900000100']);
        $this->service = Service::query()->create(['name' => 'Laser', 'code' => 'laser', 'duration_minutes' => 60, 'base_price' => 50]);
    }

    public function test_a_guest_has_no_access(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_an_empty_day_has_every_section_with_zeros(): void
    {
        $this->dashboard()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('date', '2027-01-15')
            ->assertJsonPath('timezone', 'Europe/Bratislava')
            ->assertJsonPath('visits', [
                'scope' => 'all',
                'total' => 0,
                'status_counts' => ['SCHEDULED' => 0, 'ARRIVED' => 0, 'CANCELED' => 0, 'NO_SHOW' => 0],
                'scheduled' => [],
            ])
            ->assertJsonPath('inquiries', ['total' => 0, 'items' => []])
            ->assertJsonPath('reservations', ['total' => 0, 'items' => []])
            ->assertJsonPath('packages.expires_soon', ['total' => 0, 'items' => []])
            ->assertJsonPath('packages.used_unpaid', ['total' => 0, 'items' => []]);
    }

    public function test_a_master_gets_only_their_own_visits_and_no_admin_section(): void
    {
        $own = $this->visit('2027-01-15 12:00');
        $this->visit('2027-01-15 13:00', ['master_id' => $this->user(UserRole::MASTER)->id]);
        $this->visit('2027-01-15 14:00', ['master_id' => null]);
        $this->inquiry();
        $this->pendingReservation($this->product());
        $this->package(['remaining_procedures' => 1, 'expires_at' => now()->addDay()]);

        $response = $this->dashboard($this->master)
            ->assertJsonPath('visits.scope', 'own')
            ->assertJsonPath('visits.total', 1)
            ->assertJsonPath('visits.status_counts.SCHEDULED', 1)
            ->assertJsonPath('visits.scheduled.0.id', $own->id);

        $this->assertSame(['date', 'timezone', 'generated_at', 'visits'], array_keys($response->json()));
        // The same fields as in the calendar the master already has: no phone, price, comment or package.
        $calendar = $this->getJson('/api/admin/calendar?date=2027-01-15')->assertOk()->json('events.0');
        $this->assertSame([...array_keys($calendar), 'is_over'], array_keys($response->json('visits.scheduled.0')));
        $this->assertStringNotContainsString('+4219', $response->getContent());
    }

    public function test_the_administrator_answer_has_no_money(): void
    {
        $this->visit('2027-01-15 12:00');
        $this->package(['remaining_procedures' => 1]);
        $this->pendingReservation($this->product());

        $this->assertDoesNotMatchRegularExpression('/price|amount|revenue|profit|cents/', $this->dashboard()->getContent());
    }

    public function test_visits_are_counted_by_status_without_deleted_ones_and_agree_with_the_calendar(): void
    {
        $over = $this->visit('2027-01-15 08:30');
        $running = $this->visit('2027-01-15 09:30');
        $next = $this->visit('2027-01-15 12:00', ['master_id' => null]);
        $this->visit('2027-01-15 07:00', ['visit_status' => VisitStatus::ARRIVED]);
        $this->visit('2027-01-15 13:00', ['visit_status' => VisitStatus::CANCELED]);
        $this->visit('2027-01-15 14:00', ['visit_status' => VisitStatus::NO_SHOW]);
        $this->visit('2027-01-15 15:00')->delete();
        $this->visit('2027-01-16 12:00');

        $response = $this->dashboard()
            ->assertJsonPath('visits.total', 6)
            ->assertJsonPath('visits.status_counts', ['SCHEDULED' => 3, 'ARRIVED' => 1, 'CANCELED' => 1, 'NO_SHOW' => 1]);

        $this->assertSame(
            [[$over->id, true], [$running->id, false], [$next->id, false]],
            array_map(static fn (array $visit): array => [$visit['id'], $visit['is_over']], $response->json('visits.scheduled'))
        );
        $this->getJson('/api/admin/calendar?view=day')->assertJsonCount(6, 'events');
    }

    /**
     * @return array<string, array{string, string, list<string>, list<string>}>
     */
    public static function salonDays(): array
    {
        return [
            // now (UTC), salon date, starts inside the day (UTC), starts outside it (UTC)
            'winter, already the next day in the salon' => [
                '2027-01-14 23:30:00', '2027-01-15',
                ['2027-01-14 23:00:00', '2027-01-15 22:59:00'], ['2027-01-14 21:59:00', '2027-01-15 23:00:00'],
            ],
            'summer, still the same day in UTC' => [
                '2027-07-14 22:30:00', '2027-07-15',
                ['2027-07-14 22:00:00', '2027-07-15 21:59:00'], ['2027-07-14 20:59:00', '2027-07-15 22:00:00'],
            ],
            'spring change, 23 hours' => [
                '2027-03-28 10:00:00', '2027-03-28',
                ['2027-03-27 23:00:00', '2027-03-28 21:59:00'], ['2027-03-27 21:59:00', '2027-03-28 22:00:00'],
            ],
            'autumn change, 25 hours' => [
                '2027-10-31 10:00:00', '2027-10-31',
                ['2027-10-30 22:00:00', '2027-10-31 22:59:00'], ['2027-10-30 20:59:00', '2027-10-31 23:00:00'],
            ],
        ];
    }

    #[DataProvider('salonDays')]
    public function test_today_is_the_salon_day(string $now, string $date, array $inside, array $outside): void
    {
        $this->travelTo($now);
        $expected = array_map(fn (string $utc): int => $this->visitAtUtc($utc)->id, $inside);
        array_map(fn (string $utc): Visit => $this->visitAtUtc($utc), $outside);

        $response = $this->dashboard()->assertJsonPath('date', $date);

        $this->assertSame($expected, array_column($response->json('visits.scheduled'), 'id'));
    }

    public function test_only_new_inquiries_wait_for_an_answer_the_oldest_first(): void
    {
        $ids = [];
        foreach (range(1, 6) as $hours) {
            $ids[$hours] = $this->inquiry(InquiryStatus::NEW, $hours)->id;
        }
        $this->inquiry(InquiryStatus::CONTACTED, 90);
        $this->inquiry(InquiryStatus::BOOKED, 91);
        $this->inquiry(InquiryStatus::CLOSED, 92);

        $response = $this->dashboard()->assertJsonPath('inquiries.total', 6)
            ->assertJsonPath('inquiries.items.0.preferred_date', '2027-01-20');

        $this->assertSame([$ids[6], $ids[5], $ids[4], $ids[3], $ids[2]], array_column($response->json('inquiries.items'), 'id'));
        $this->getJson('/api/admin/site-inquiries?status=NEW')->assertJsonPath('meta.total', 6);
    }

    public function test_only_pending_reservations_are_counted(): void
    {
        $product = $this->product();
        $pending = $this->pendingReservation($product, 2);
        foreach ([ShopReservationStatus::CONFIRMED, ShopReservationStatus::HANDED_OVER, ShopReservationStatus::CANCELLED] as $status) {
            $this->pendingReservation($product)->forceFill(['status' => $status])->save();
        }

        $this->dashboard()->assertJsonPath('reservations.total', 1)
            ->assertJsonPath('reservations.items.0.id', $pending->id)
            ->assertJsonPath('reservations.items.0.quantity', 2);
        $this->getJson('/api/admin/shop-reservations?status=PENDING')->assertJsonPath('meta.total', 1);
    }

    public function test_the_page_works_before_the_shop_migrations(): void
    {
        Schema::drop('shop_stock_adjustments');

        $this->dashboard()->assertJsonPath('reservations', null)->assertJsonPath('inquiries.total', 0);
    }

    public function test_expiring_packages_agree_with_the_packages_page(): void
    {
        $later = $this->package(['expires_at' => now()->addDays(14)]);
        $sooner = $this->package(['expires_at' => now()->addDay()]);
        $this->package(['expires_at' => now()->addDays(14)->addSecond()]);
        $this->package(['expires_at' => now()->subSecond()]);
        $this->package(['expires_at' => null]);
        $this->package(['expires_at' => now()->addDay(), 'status' => 'CANCELED']);
        $this->package(['expires_at' => now()->addDay(), 'remaining_procedures' => 0]);
        $this->package(['expires_at' => now()->addDay()])->delete();

        $response = $this->dashboard()->assertJsonPath('packages.expires_soon.total', 2);

        $this->assertSame([$sooner->id, $later->id], array_column($response->json('packages.expires_soon.items'), 'id'));
        $this->getJson('/api/admin/client-packages?state=EXPIRES_SOON')->assertJsonPath('meta.total', 2);
    }

    public function test_used_unpaid_packages_agree_with_the_packages_page(): void
    {
        $unpaid = $this->package(['remaining_procedures' => 4]);
        $exhausted = $this->package(['remaining_procedures' => 0]);
        $refunded = $this->package(['remaining_procedures' => 3]);
        $this->payment($refunded)->delete();
        $this->payment($this->package(['remaining_procedures' => 4]));
        $this->package(); // Not used yet.
        $this->package(['remaining_procedures' => 4, 'purchased_amount' => 0]);
        $this->package(['remaining_procedures' => 4, 'purchased_on' => null]); // Old: nothing is known about its payment.
        $this->package(['remaining_procedures' => 4, 'status' => 'CANCELED']);
        $this->package(['remaining_procedures' => 4])->delete();

        $response = $this->dashboard()->assertJsonPath('packages.used_unpaid.total', 3);
        $this->assertSame([$unpaid->id, $exhausted->id, $refunded->id], array_column($response->json('packages.used_unpaid.items'), 'id'));

        $rows = $this->getJson('/api/admin/client-packages?state=USED_UNPAID')->assertJsonPath('meta.total', 3)->json('data');
        $this->assertSame(['UNPAID'], array_values(array_unique(array_column($rows, 'payment_state'))));
    }

    public function test_a_master_cannot_learn_from_the_unpaid_filter_whether_a_package_is_paid(): void
    {
        $package = $this->package(['remaining_procedures' => 3]);
        $url = "/api/admin/client-packages?client_id={$this->client->id}&service_id={$this->service->id}";
        $this->actingAs($this->master);

        $unpaid = $this->getJson("{$url}&state=USED_UNPAID")->assertUnprocessable()->assertJsonValidationErrors('state');
        $unpaidList = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->payment($package);
        $paid = $this->getJson("{$url}&state=USED_UNPAID")->assertUnprocessable();

        $this->assertSame($unpaid->getContent(), $paid->getContent());
        $this->assertSame($unpaidList->getContent(), $this->getJson($url)->assertOk()->getContent());
        // The same answer as for a state that does not exist, and the master's own filters go on working.
        $this->assertSame($unpaid->getContent(), $this->getJson("{$url}&state=BOGUS")->assertUnprocessable()->getContent());
        $this->getJson("{$url}&state=ACTIVE")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("{$url}&state=EXPIRES_SOON")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_opening_the_page_only_reads(): void
    {
        $this->visit('2027-01-15 08:30');
        $this->inquiry();
        $this->package(['remaining_procedures' => 1]);
        $this->actingAs($this->admin);
        DB::enableQueryLog();

        $this->getJson(self::URL)->assertOk();

        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertNotEmpty($queries);
        $this->assertSame([], array_values(preg_grep('/^\s*(select|pragma)\b/i', $queries, PREG_GREP_INVERT)));
    }

    private function dashboard(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson(self::URL)->assertOk();
    }

    private function visit(string $salonTime, array $overrides = []): Visit
    {
        return $this->visitAtUtc(CarbonImmutable::parse($salonTime, 'Europe/Bratislava')->utc()->toDateTimeString(), $overrides);
    }

    private function visitAtUtc(string $startsAt, array $overrides = []): Visit
    {
        return Visit::query()->create([
            'client_id' => $this->client->id,
            'service_id' => $this->service->id,
            'duration_minutes' => 60,
            'master_id' => $this->master->id,
            'zone' => 'Test',
            'starts_at' => $startsAt,
            'price' => 50,
            'payment_method' => PaymentMethod::CASH,
            'visit_status' => VisitStatus::SCHEDULED,
            ...$overrides,
        ]);
    }

    private function inquiry(InquiryStatus $status = InquiryStatus::NEW, int $hoursAgo = 1): SiteInquiry
    {
        $inquiry = new SiteInquiry;
        $inquiry->forceFill([
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'service_id' => 'laser',
            'service_name' => 'Laser',
            'name' => 'Synthetic Person',
            'phone' => '+421900000200',
            'preferred_date' => '2027-01-20',
            'status' => $status,
            'created_at' => now()->subHours($hoursAgo),
        ])->save();

        return $inquiry;
    }

    private function package(array $overrides = []): ClientPackage
    {
        $template = PackageTemplate::query()->firstOrCreate(
            ['name' => 'Laser 5'],
            ['service_id' => $this->service->id, 'procedure_count' => 5, 'price' => 200, 'duration_days' => 90]
        );

        return ClientPackage::query()->create([
            'client_id' => $this->client->id,
            'package_template_id' => $template->id,
            'service_id' => $this->service->id,
            'name' => 'Laser 5',
            'total_procedures' => 5,
            'remaining_procedures' => 5,
            'purchased_amount' => 200,
            'purchased_on' => '2027-01-02',
            'expires_at' => now()->addDays(60),
            'status' => 'ACTIVE',
            ...$overrides,
        ]);
    }

    private function payment(ClientPackage $package): Payment
    {
        $payment = new Payment;
        $payment->forceFill([
            'client_id' => $package->client_id,
            'client_package_id' => $package->id,
            'amount' => 200,
            'payment_method' => PaymentMethod::CASH,
            'paid_at' => now(),
        ])->save();

        return $payment;
    }
}
