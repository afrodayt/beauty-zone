<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SiteInquiry;
use App\Models\SitePrice;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PDOException;
use Tests\Concerns\UsesPublicInquiryCapacity;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * The price list before and after the site_prices migration. Isolated SQLite in-memory database
 * (phpunit.xml), ordinary migrations through RefreshDatabase; the old schema is simulated by
 * dropping the table inside the test transaction. Synthetic data only.
 *
 * - Old schema (no table): the public site and the order form use the config price list as a whole;
 *   the admin editor answers 503 and saves nothing.
 * - New schema (table exists): the table is the only source, also when it is empty or an item is hidden;
 *   other database errors are not hidden.
 */
class SitePriceSchemaCompatibilityTest extends TestCase
{
    use RefreshDatabase;
    use UsesPublicInquiryCapacity;
    use UsesSitePrices;

    private const CONFIG_ITEM = [
        'id' => 'config-hifu-face', 'service_id' => 'hifu', 'label' => 'Konfiguračná položka', 'price_cents' => 4500,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePublicInquiryCapacity();
        config(['site_catalog.default_prices' => [self::CONFIG_ITEM]]);
    }

    // --- Old schema -------------------------------------------------------------------------------

    public function test_old_schema_public_pages_show_the_config_price_list(): void
    {
        $this->dropPriceTable();

        $this->get('/')->assertOk();
        foreach (['/cennik', '/objednavka'] as $url) {
            $this->assertSame(
                [['id' => 'config-hifu-face', 'label' => 'Konfiguračná položka', 'priceCents' => 4500, 'priceFormatted' => "45\u{00A0}€"]],
                $this->publicItems($url),
                $url
            );
        }
        $services = array_column($this->pageData($this->get('/sluzby'))['catalog']['services'], 'hasPrices', 'id');
        $this->assertTrue($services['hifu']);
    }

    public function test_old_schema_without_config_prices_shows_the_empty_price_list(): void
    {
        $this->dropPriceTable();
        config(['site_catalog.default_prices' => []]);

        $this->assertSame([], $this->publicItems('/cennik'));
        $this->get('/objednavka')->assertOk();
    }

    public function test_old_schema_order_form_accepts_and_checks_the_config_price(): void
    {
        $this->dropPriceTable();

        $this->postJson('/objednavka', $this->inquiry(4000))->assertStatus(409)->assertJsonPath('price.priceCents', 4500);
        $this->postJson('/objednavka', $this->inquiry(4500))->assertCreated();

        $saved = SiteInquiry::query()->sole();
        $this->assertSame(['config-hifu-face', 'Konfiguračná položka', 4500], [$saved->price_id, $saved->price_label, $saved->price_cents]);
    }

    public function test_old_schema_editor_is_unavailable_and_saves_nothing(): void
    {
        $this->dropPriceTable();
        $admin = $this->user(UserRole::ADMIN);

        foreach ([
            $this->actingAs($admin)->getJson('/api/admin/site-prices'),
            $this->actingAs($admin)->postJson('/api/admin/site-prices', [
                'service_id' => 'hifu', 'label' => 'Nová', 'price' => '10', 'is_hidden' => false,
            ]),
            $this->actingAs($admin)->patchJson('/api/admin/site-prices/config-hifu-face', [
                'label' => 'Iná', 'price' => '1', 'is_hidden' => false, 'lock_version' => 1,
            ]),
            $this->actingAs($admin)->postJson('/api/admin/site-prices/reorder', [
                'service_id' => 'hifu', 'ids' => ['config-hifu-face'], 'expected_ids' => ['config-hifu-face'],
            ]),
        ] as $response) {
            $response->assertStatus(503)->assertJsonPath('code', 'site_prices_unavailable');
            $this->assertStringContainsString('недоступен', $response->json('message'));
            $this->assertStringContainsString('не сохранены', $response->json('message'));
        }

        $this->assertFalse(Schema::hasTable('site_prices'));
        // The site still shows the unchanged config price.
        $this->assertSame(4500, $this->publicItems('/cennik')[0]['priceCents']);
    }

    public function test_old_schema_editor_still_refuses_guests_and_masters_first(): void
    {
        $this->dropPriceTable();

        $this->getJson('/api/admin/site-prices')->assertUnauthorized();
        $this->actingAs($this->user(UserRole::MASTER))->getJson('/api/admin/site-prices')->assertForbidden();
    }

    public function test_old_schema_admin_inquiries_list_keeps_working(): void
    {
        $this->dropPriceTable();
        $this->postJson('/objednavka', $this->inquiry(4500))->assertCreated();

        $this->actingAs($this->user(UserRole::ADMIN))->getJson('/api/admin/site-inquiries')
            ->assertOk()
            ->assertJsonPath('data.0.price_formatted', "45\u{00A0}€");
    }

    // --- New schema -------------------------------------------------------------------------------

    public function test_new_schema_empty_table_does_not_fall_back_to_the_config(): void
    {
        $this->usePrices([]);

        $this->assertSame([], $this->publicItems('/cennik'));
        $this->assertSame([], $this->publicItems('/objednavka'));
        $this->postJson('/objednavka', $this->inquiry(4500))->assertUnprocessable()->assertJsonValidationErrors(['price_id']);
        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_new_schema_a_hidden_item_with_the_config_id_stays_hidden(): void
    {
        $this->usePrices([[...self::CONFIG_ITEM, 'hidden' => true]]);

        $this->assertSame([], $this->publicItems('/cennik'));
        $this->assertSame([], $this->publicItems('/objednavka'));
        $this->postJson('/objednavka', $this->inquiry(4500))->assertUnprocessable()->assertJsonValidationErrors(['price_id']);
    }

    public function test_new_schema_a_row_removed_from_the_table_does_not_come_back_from_the_config(): void
    {
        $this->usePrices([self::CONFIG_ITEM]);
        SitePrice::query()->whereKey('config-hifu-face')->delete();

        $this->assertSame([], $this->publicItems('/cennik'));
        $this->postJson('/objednavka', $this->inquiry(4500))->assertUnprocessable();
    }

    public function test_new_schema_uses_the_table_price_and_old_inquiries_keep_their_snapshot(): void
    {
        $this->usePrices([self::CONFIG_ITEM]);
        $this->postJson('/objednavka', $this->inquiry(4500))->assertCreated();

        SitePrice::query()->whereKey('config-hifu-face')->update(['price_cents' => 5200]);

        $this->assertSame(5200, $this->publicItems('/cennik')[0]['priceCents']);
        $this->assertSame(4500, SiteInquiry::query()->sole()->price_cents);
        $this->actingAs($this->user(UserRole::ADMIN))->getJson('/api/admin/site-inquiries')
            ->assertJsonPath('data.0.price_formatted', "45\u{00A0}€");
    }

    public function test_new_schema_a_database_error_while_reading_prices_is_not_hidden(): void
    {
        // The table exists, but reading it fails: the error must surface, not turn into the config price list.
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'select') && str_contains($query, 'from "site_prices"')) {
                throw new QueryException('sqlite', $query, [], new PDOException('Simulated read failure.'));
            }
        });

        $this->withoutExceptionHandling();
        $this->expectException(QueryException::class);

        $this->get('/cennik');
    }

    public function test_new_schema_an_invalid_stored_item_is_not_hidden(): void
    {
        $this->usePrices([self::CONFIG_ITEM]);
        SitePrice::query()->whereKey('config-hifu-face')->update(['label' => '']);

        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);

        $this->get('/cennik');
    }

    private function dropPriceTable(): void
    {
        Schema::drop('site_prices');
        $this->assertFalse(SitePrice::tableExists());
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    private function inquiry(int $expectedCents): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'service_id' => 'hifu',
            'price_id' => 'config-hifu-face',
            'expected_price_cents' => $expectedCents,
            'expected_price_label' => 'Konfiguračná položka',
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            'preferred_date' => \Carbon\CarbonImmutable::today('Europe/Bratislava')->addDay()->toDateString(),
            'comment' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function publicItems(string $url): array
    {
        return array_merge(...array_column($this->pageData($this->get($url))['prices'], 'items'));
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertSame(1, preg_match(
            '#<script type="application/json" id="bz-page-data">(.*?)</script>#s',
            $response->getContent(),
            $match
        ), 'Page data script is missing.');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
