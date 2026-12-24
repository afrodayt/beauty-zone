<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SiteInquiry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\UsesPublicInquiryCapacity;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * Admin list of site inquiries. Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 */
class AdminSiteInquiryTest extends TestCase
{
    use RefreshDatabase;
    use UsesPublicInquiryCapacity;
    use UsesSitePrices;

    private const URL = '/api/admin/site-inquiries';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePublicInquiryCapacity();
        $this->usePrices([
            ['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 12050],
        ]);
    }

    public function test_a_submitted_inquiry_appears_once_in_the_admin_list(): void
    {
        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'service_id' => 'hifu',
            'price_id' => 'test-hifu-face',
            'expected_price_cents' => 12050,
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            'preferred_date' => CarbonImmutable::today()->addDays(3)->toDateString(),
            'comment' => "Prvý riadok\nDruhý riadok",
        ];

        $this->postJson('/objednavka', $payload)->assertCreated();
        // A retried submit of the same attempt must not produce a second row.
        $this->postJson('/objednavka', $payload)->assertOk();

        $response = $this->actingAs($this->user(UserRole::ADMIN))->getJson(self::URL);

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Testovacie Meno')
            ->assertJsonPath('data.0.phone', '+421900000001')
            ->assertJsonPath('data.0.service_name', 'HIFU lifting')
            ->assertJsonPath('data.0.price_label', 'Testovacia položka')
            ->assertJsonPath('data.0.price_formatted', "120,50\u{00A0}€")
            ->assertJsonPath('data.0.preferred_date', $payload['preferred_date'])
            ->assertJsonPath('data.0.comment', "Prvý riadok\nDruhý riadok");
        $this->assertNotNull($response->json('data.0.created_at'));
    }

    public function test_only_display_fields_are_returned_and_nothing_is_cached(): void
    {
        $this->inquiry();

        $response = $this->actingAs($this->user(UserRole::ADMIN))->getJson(self::URL)->assertOk();

        $this->assertSame(
            ['id', 'name', 'phone', 'service_name', 'price_label', 'price_formatted', 'regular_price_formatted', 'preferred_date', 'comment', 'status', 'visit', 'created_at'],
            array_keys($response->json('data.0'))
        );
        $this->assertStringNotContainsString('idempotency', $response->getContent());
        $this->assertStringNotContainsString('request_hash', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_promotion_is_shown_only_from_the_saved_regular_price(): void
    {
        $promoted = $this->inquiry(['price_cents' => 9640, 'regular_price_cents' => 12050]);
        // The same amount without the snapshot: older inquiry, nothing is guessed from the price list (120,50 €).
        $older = $this->inquiry(['price_cents' => 9640]);
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('data.0.regular_price_formatted', null)
            ->assertJsonPath('data.1.price_formatted', "96,40\u{00A0}€")
            ->assertJsonPath('data.1.regular_price_formatted', "120,50\u{00A0}€");
        $this->getJson(self::URL.'/'.$promoted->id)->assertOk()
            ->assertJsonPath('data.regular_price_formatted', "120,50\u{00A0}€")
            ->assertJsonPath('draft.price', 96.4);

        $this->actingAs($this->user(UserRole::MASTER))->getJson(self::URL)->assertForbidden();
        $this->getJson(self::URL.'/'.$promoted->id)->assertForbidden();
    }

    public function test_the_price_is_empty_when_none_was_saved(): void
    {
        $this->inquiry(['price_id' => null, 'price_label' => null, 'price_cents' => null]);

        $this->actingAs($this->user(UserRole::ADMIN))->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.0.price_label', null)
            ->assertJsonPath('data.0.price_formatted', null)
            ->assertJsonPath('data.0.preferred_date', null)
            ->assertJsonPath('data.0.comment', null);
    }

    public function test_newest_inquiries_come_first_and_the_list_is_paginated(): void
    {
        $start = CarbonImmutable::parse('2026-12-01 10:00:00');
        for ($i = 1; $i <= 21; $i++) {
            $this->inquiry(['name' => "Klient {$i}", 'created_at' => $start->addMinutes($i)]);
        }
        // Same second as the newest one: the later row still comes first.
        $this->inquiry(['name' => 'Klient 22', 'created_at' => $start->addMinutes(21)]);

        $admin = $this->user(UserRole::ADMIN);

        $first = $this->actingAs($admin)->getJson(self::URL)->assertOk();
        $first->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.total', 22)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.name', 'Klient 22')
            ->assertJsonPath('data.1.name', 'Klient 21');

        $second = $this->actingAs($admin)->getJson(self::URL.'?page=2')->assertOk();
        $second->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Klient 2')
            ->assertJsonPath('data.1.name', 'Klient 1');
    }

    public function test_an_empty_list_is_returned_when_there_are_no_inquiries(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_a_guest_is_refused(): void
    {
        $this->inquiry();

        $response = $this->getJson(self::URL);

        $response->assertUnauthorized();
        $this->assertStringNotContainsString('Testovacie', $response->getContent());
    }

    public function test_a_master_is_refused(): void
    {
        $this->inquiry();

        $response = $this->actingAs($this->user(UserRole::MASTER))->getJson(self::URL);

        $response->assertForbidden();
        $this->assertStringNotContainsString('Testovacie', $response->getContent());
    }

    public function test_the_admin_page_tells_the_menu_the_user_role(): void
    {
        $this->actingAs($this->user(UserRole::MASTER))->get('/admin')
            ->assertOk()
            ->assertSee('MASTER', false);
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    private function inquiry(array $overrides = []): SiteInquiry
    {
        $inquiry = new SiteInquiry([
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'service_id' => 'hifu',
            'service_name' => 'HIFU lifting',
            'price_id' => 'test-hifu-face',
            'price_label' => 'Testovacia položka',
            'price_cents' => 12050,
            'name' => 'Testovacie Meno',
            'phone' => '+421900000001',
            'preferred_date' => null,
            'comment' => null,
        ]);
        $inquiry->forceFill($overrides)->save();

        return $inquiry;
    }
}
