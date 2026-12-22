<?php

namespace Tests\Feature;

use App\DTO\Admin\VisitData;
use App\Enums\InquiryStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Device;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\User;
use App\Models\Visit;
use App\Services\Admin\InquiryService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * From a site inquiry to a visit: statuses, draft, booking. Synthetic data, SQLite in memory (phpunit.xml).
 */
class AdminInquiryBookingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/site-inquiries';

    private const PHONE = '+421900000001';

    private User $admin;

    private User $master;

    private Service $laser;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->master = User::factory()->create(['role' => UserRole::MASTER]);
        $device = Device::query()->create(['name' => 'Laser', 'cost' => 0]);
        $this->laser = $this->service('laser-epilation', ['required_device_id' => $device->id]);
        $this->client = $this->client('Existing Client', '+421 900 000 001');
        $this->actingAs($this->admin);
    }

    // --- Access -----------------------------------------------------------------------------------

    public function test_guests_and_masters_can_neither_read_nor_change_an_inquiry(): void
    {
        $inquiry = $this->inquiry();
        $requests = [
            ['GET', self::URL, []],
            ['GET', $this->url($inquiry), []],
            ['PATCH', $this->url($inquiry, '/status'), ['status' => 'CLOSED']],
            ['POST', $this->url($inquiry, '/visit'), $this->payload()],
        ];

        $this->actingAs($this->master);
        foreach ($requests as [$method, $url, $data]) {
            $this->assertNoPersonalData($this->json($method, $url, $data)->assertForbidden());
        }

        $this->app['auth']->forgetGuards();
        foreach ($requests as [$method, $url, $data]) {
            $this->assertNoPersonalData($this->json($method, $url, $data)->assertUnauthorized());
        }

        $this->assertUnbooked($inquiry);
    }

    public function test_the_draft_holds_no_internal_fields_and_is_not_cached(): void
    {
        $response = $this->getJson($this->url($this->inquiry()))->assertOk();

        $this->assertSame(['data', 'draft'], array_keys($response->json()));
        $this->assertSame(['service_id', 'price', 'client_id', 'clients'], array_keys($response->json('draft')));
        $this->assertSame(['id', 'full_name', 'phone'], array_keys($response->json('draft.clients.0')));
        $this->assertStringNotContainsString('idempotency', $response->getContent());
        $this->assertStringNotContainsString('request_hash', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_visit_does_not_tell_masters_about_its_inquiry(): void
    {
        $inquiry = $this->inquiry(['comment' => 'Private wish']);
        $visitId = $this->book($inquiry)->assertOk()->json('data.id');

        $response = $this->actingAs($this->master)->getJson("/api/admin/visits/{$visitId}")->assertOk();

        $this->assertStringNotContainsString('inquiry', $response->getContent());
        $this->assertStringNotContainsString('Private wish', $response->getContent());
    }

    // --- Statuses ---------------------------------------------------------------------------------

    public function test_a_row_saved_without_a_status_is_new(): void
    {
        $this->assertSame(InquiryStatus::NEW, $this->inquiry()->status);
    }

    public function test_the_list_is_filtered_by_status_and_counts_all_of_them(): void
    {
        $this->inquiry();
        $older = $this->inquiry(['status' => 'CONTACTED', 'created_at' => now()->subHour()]);
        $newer = $this->inquiry(['status' => 'CONTACTED']);

        $response = $this->getJson(self::URL.'?status=CONTACTED')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.status_counts.NEW', 1)
            ->assertJsonPath('meta.status_counts.CONTACTED', 2);
        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));

        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson(self::URL.'?status=UNKNOWN')->assertUnprocessable();
    }

    public function test_an_admin_marks_an_inquiry_contacted_closes_it_and_takes_it_back(): void
    {
        $inquiry = $this->inquiry();

        foreach (['CONTACTED', 'CLOSED', 'CONTACTED'] as $status) {
            $this->setStatus($inquiry, $status)->assertOk()->assertJsonPath('data.status', $status);
            $this->assertSame($status, $inquiry->fresh()->status->value);
        }

        $this->assertDatabaseCount('visits', 0);
    }

    public function test_an_outdated_status_change_does_not_revive_a_closed_inquiry(): void
    {
        foreach (['NEW', 'CONTACTED'] as $seen) {
            $inquiry = $this->inquiry(['status' => $seen]);
            $this->setStatus($inquiry, 'CLOSED')->assertOk();

            // Another admin still sees the earlier status.
            $this->setStatus($inquiry, 'CONTACTED', expected: $seen)->assertConflict();
            $this->assertUnbooked($inquiry, InquiryStatus::CLOSED);
        }
    }

    public function test_the_expected_status_is_compared_with_the_stored_one_and_not_with_a_stale_model(): void
    {
        $stale = $this->inquiry();
        $this->setStatus($stale, 'CLOSED')->assertOk();
        $this->assertSame(InquiryStatus::NEW, $stale->status);

        try {
            app(InquiryService::class)->changeStatus($stale, InquiryStatus::NEW, InquiryStatus::CONTACTED);
            $this->fail('The outdated change must be refused.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertUnbooked($stale, InquiryStatus::CLOSED);
    }

    public function test_the_expected_status_is_required(): void
    {
        $inquiry = $this->inquiry(['status' => 'CLOSED']);

        foreach ([[], ['expected_status' => null], ['expected_status' => 'OTHER']] as $data) {
            $this->patchJson($this->url($inquiry, '/status'), ['status' => 'CONTACTED', ...$data])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('expected_status');
        }

        $this->assertUnbooked($inquiry, InquiryStatus::CLOSED);
    }

    public function test_booked_cannot_be_set_or_changed_by_hand(): void
    {
        $inquiry = $this->inquiry();
        foreach (['BOOKED', 'NEW', 'OTHER', null] as $status) {
            $this->setStatus($inquiry, $status)->assertUnprocessable();
        }
        $this->assertUnbooked($inquiry);

        $this->book($inquiry)->assertOk();
        foreach (['CONTACTED', 'CLOSED'] as $status) {
            $this->setStatus($inquiry, $status)->assertConflict();
        }
        $this->assertSame(InquiryStatus::BOOKED, $inquiry->fresh()->status);
    }

    // --- Draft ------------------------------------------------------------------------------------

    public function test_opening_a_draft_prefills_known_fields_and_writes_nothing(): void
    {
        $inquiry = $this->inquiry();
        DB::enableQueryLog();

        $this->getJson($this->url($inquiry))->assertOk()
            ->assertJsonPath('data.name', 'Inquiry Name')
            ->assertJsonPath('data.status', 'NEW')
            ->assertJsonPath('data.visit', null)
            ->assertJsonPath('draft.service_id', $this->laser->id)
            ->assertJsonPath('draft.price', 120.5)
            ->assertJsonPath('draft.client_id', $this->client->id);

        foreach (DB::getQueryLog() as $query) {
            $this->assertStringStartsWith('select', strtolower($query['query']));
        }
        // A draft that was opened and left is still an ordinary new inquiry.
        $this->assertUnbooked($inquiry);
    }

    public function test_the_service_is_chosen_by_hand_without_an_exact_active_match(): void
    {
        $inactive = $this->service('hifu', ['is_active' => false]);
        $deleted = $this->service('peeling');
        $deleted->delete();

        foreach ([$inactive->code, $deleted->code, 'laser'] as $publicId) {
            $this->getJson($this->url($this->inquiry(['service_id' => $publicId])))
                ->assertOk()
                ->assertJsonPath('draft.service_id', null);
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function samePhones(): array
    {
        return [
            'spaces' => ['+421 900 000 001', true],
            'international prefix' => ['00421/900-000-001', true],
            'trunk zero' => ['+421 (0) 900 000 001', true],
            'brackets' => ['(+421) 900 000 001', true],
            // The country is only a guess: suggested, not selected.
            'national' => ['0900 000 001', false],
            'without plus' => ['421900000001', false],
        ];
    }

    #[DataProvider('samePhones')]
    public function test_a_client_is_found_by_the_normalized_phone(string $phone, bool $selected): void
    {
        $this->client->update(['phone' => $phone]);

        $this->getJson($this->url($this->inquiry()))->assertOk()
            ->assertJsonCount(1, 'draft.clients')
            ->assertJsonPath('draft.clients.0.id', $this->client->id)
            ->assertJsonPath('draft.client_id', $selected ? $this->client->id : null);
    }

    public function test_several_clients_with_one_phone_are_offered_but_none_is_selected(): void
    {
        $this->client('Relative', '0900000001');

        $this->getJson($this->url($this->inquiry()))->assertOk()
            ->assertJsonCount(2, 'draft.clients')
            ->assertJsonPath('draft.client_id', null);
    }

    public function test_deleted_and_different_clients_are_not_offered(): void
    {
        $this->client->delete();
        $this->client('Other Number', '+421 900 000 0012');
        $this->client('Other Country', '+420 900 000 001');

        $this->getJson($this->url($this->inquiry()))->assertOk()
            ->assertJsonCount(0, 'draft.clients')
            ->assertJsonPath('draft.client_id', null);
    }

    // --- Booking ----------------------------------------------------------------------------------

    public function test_saving_creates_one_visit_and_books_the_inquiry_without_touching_the_client(): void
    {
        $inquiry = $this->inquiry(['status' => 'CONTACTED']);
        $visitId = $this->book($inquiry)
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laser->required_device_id)
            ->assertJsonPath('data.starts_at', '2027-01-15T09:00:00+00:00')
            ->json('data.id');

        $inquiry->refresh();
        $this->assertSame([InquiryStatus::BOOKED, $visitId], [$inquiry->status, $inquiry->visit_id]);
        $this->assertDatabaseCount('visits', 1);
        $this->assertDatabaseCount('clients', 1);
        $this->assertSame(
            ['Existing Client', '+421 900 000 001'],
            [$this->client->fresh()->full_name, $this->client->fresh()->phone]
        );
        $this->getJson(self::URL)
            ->assertJsonPath('data.0.visit.id', $visitId)
            ->assertJsonPath('data.0.visit.visit_status', 'SCHEDULED');
    }

    public function test_saving_twice_is_a_conflict_and_not_a_second_visit(): void
    {
        $inquiry = $this->inquiry();
        $this->book($inquiry)->assertOk();

        $this->book($inquiry)->assertConflict();
        $this->book($inquiry, ['starts_at' => '2027-01-16T10:00:00+01:00'])->assertConflict();

        $this->assertDatabaseCount('visits', 1);
    }

    public function test_a_save_that_read_the_inquiry_before_it_was_booked_is_refused(): void
    {
        $stale = $this->inquiry();
        $this->book($stale)->assertOk();
        $this->assertSame(InquiryStatus::NEW, $stale->status);

        try {
            app(InquiryService::class)->book(
                $stale,
                VisitData::fromArray($this->payload(['starts_at' => '2027-01-16T10:00:00+01:00']))
            );
            $this->fail('The second visit must be refused.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('visits', 1);
    }

    public function test_the_database_links_a_visit_to_one_inquiry_only(): void
    {
        $first = $this->inquiry();
        $this->book($first)->assertOk();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->inquiry()->forceFill(['visit_id' => $first->fresh()->visit_id])->save();
    }

    public function test_the_visit_is_rolled_back_when_the_inquiry_cannot_be_saved(): void
    {
        $inquiry = $this->inquiry();
        SiteInquiry::updating(static fn () => throw new RuntimeException('Simulated failure.'));

        try {
            app(InquiryService::class)->book($inquiry, VisitData::fromArray($this->payload()));
            $this->fail('The simulated failure must surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure.', $exception->getMessage());
        } finally {
            SiteInquiry::flushEventListeners();
        }

        $this->assertUnbooked($inquiry);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function vetoingEvents(): array
    {
        return ['saving' => ['saving'], 'updating' => ['updating']];
    }

    #[DataProvider('vetoingEvents')]
    public function test_the_visit_is_rolled_back_when_a_listener_refuses_the_inquiry(string $event): void
    {
        $inquiry = $this->inquiry();
        $visitsBeforeVeto = null;
        // save() then returns false and throws nothing.
        SiteInquiry::{$event}(static function () use (&$visitsBeforeVeto): bool {
            $visitsBeforeVeto = Visit::query()->count();

            return false;
        });

        try {
            $this->book($inquiry)->assertServerError();
        } finally {
            SiteInquiry::flushEventListeners();
        }

        // The visit had really been inserted, so its absence now is the rollback.
        $this->assertSame(1, $visitsBeforeVeto);
        $this->assertUnbooked($inquiry);

        // Nothing is left of the failed attempt: the same time can be booked.
        $this->book($inquiry)->assertOk();
    }

    public function test_a_closed_inquiry_is_booked_only_after_it_is_taken_back(): void
    {
        $inquiry = $this->inquiry(['status' => 'CLOSED']);

        $this->book($inquiry)->assertConflict();
        $this->assertUnbooked($inquiry, InquiryStatus::CLOSED);

        $this->setStatus($inquiry, 'CONTACTED')->assertOk();
        $this->book($inquiry)->assertOk();
    }

    public function test_a_busy_device_or_master_leaves_the_inquiry_open(): void
    {
        $other = User::factory()->create(['role' => UserRole::MASTER]);
        $brows = $this->service('brows');
        $this->postJson('/api/admin/visits', $this->payload())->assertOk();
        $inquiry = $this->inquiry();

        // The same laser with another master, then the same master with another service.
        $this->book($inquiry, ['master_id' => $other->id, 'starts_at' => '2027-01-15T10:30:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->book($inquiry, ['service_id' => $brows->id, 'starts_at' => '2027-01-15T10:30:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->assertUnbooked($inquiry, visits: 1);

        // The corrected draft is saved.
        $this->book($inquiry, ['starts_at' => '2027-01-15T11:00:00+01:00'])->assertOk();
    }

    public function test_an_incomplete_draft_saves_nothing(): void
    {
        $inquiry = $this->inquiry();
        $deleted = $this->client('Deleted', '+421900000099');
        $deleted->delete();

        foreach ([
            'client_id' => [null, $deleted->id],
            'service_id' => [null],
            'master_id' => [null],
            'zone' => [''],
            'starts_at' => [null],
            'visit_status' => ['CANCELED', 'NO_SHOW'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->book($inquiry, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }

        $this->assertUnbooked($inquiry);
    }

    public function test_a_canceled_or_deleted_visit_is_shown_and_does_not_reopen_the_inquiry(): void
    {
        $inquiry = $this->inquiry();
        $visitId = $this->book($inquiry)->assertOk()->json('data.id');

        $this->putJson("/api/admin/visits/{$visitId}", $this->payload(['visit_status' => 'CANCELED']))->assertOk();
        $this->getJson($this->url($inquiry))
            ->assertJsonPath('data.status', 'BOOKED')
            ->assertJsonPath('data.visit.visit_status', 'CANCELED')
            ->assertJsonPath('data.visit.deleted', false);
        $this->book($inquiry)->assertConflict();

        $this->deleteJson("/api/admin/visits/{$visitId}")->assertOk();
        $this->getJson(self::URL)
            ->assertJsonPath('data.0.status', 'BOOKED')
            ->assertJsonPath('data.0.visit.deleted', true);
        $this->book($inquiry)->assertConflict();

        $this->assertSame(1, Visit::withTrashed()->count());
    }

    // --- Helpers ----------------------------------------------------------------------------------

    private function assertUnbooked(
        SiteInquiry $inquiry,
        InquiryStatus $status = InquiryStatus::NEW,
        int $visits = 0
    ): void {
        $inquiry = $inquiry->fresh();
        $this->assertSame([$status, null], [$inquiry->status, $inquiry->visit_id]);
        $this->assertDatabaseCount('visits', $visits);
    }

    private function assertNoPersonalData(TestResponse $response): void
    {
        $this->assertStringNotContainsString('Inquiry Name', $response->getContent());
        $this->assertStringNotContainsString(self::PHONE, $response->getContent());
    }

    private function url(SiteInquiry $inquiry, string $suffix = ''): string
    {
        return self::URL."/{$inquiry->id}{$suffix}";
    }

    /**
     * $expected: the status the admin saw, by default the current one.
     */
    private function setStatus(SiteInquiry $inquiry, ?string $status, ?string $expected = null): TestResponse
    {
        return $this->patchJson($this->url($inquiry, '/status'), [
            'status' => $status,
            'expected_status' => $expected ?? $inquiry->fresh()->status->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function book(SiteInquiry $inquiry, array $overrides = []): TestResponse
    {
        return $this->postJson($this->url($inquiry, '/visit'), $this->payload($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'client_id' => $this->client->id,
            'service_id' => $this->laser->id,
            'master_id' => $this->master->id,
            'zone' => 'Test',
            'starts_at' => '2027-01-15T10:00:00+01:00',
            'price' => 120.5,
            'payment_method' => 'CASH',
            'visit_status' => 'SCHEDULED',
            ...$overrides,
        ];
    }

    private function client(string $name, string $phone): Client
    {
        return Client::query()->create(['full_name' => $name, 'phone' => $phone]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function service(string $code, array $overrides = []): Service
    {
        return Service::query()->create([
            'name' => $code, 'code' => $code, 'duration_minutes' => 60, 'base_price' => 0, 'is_active' => true, ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function inquiry(array $overrides = []): SiteInquiry
    {
        $inquiry = new SiteInquiry;
        $inquiry->forceFill([
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'service_id' => 'laser-epilation',
            'service_name' => 'Laserová epilácia',
            'price_id' => 'test-price',
            'price_label' => 'Test item',
            'price_cents' => 12050,
            'name' => 'Inquiry Name',
            'phone' => self::PHONE,
            ...$overrides,
        ])->save();

        return $inquiry->fresh();
    }
}
