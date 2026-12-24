<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Requests\Admin\SitePriceStoreRequest;
use App\Models\SiteInquiry;
use App\Models\SitePrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesPublicInquiryCapacity;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * Public price list edited in the admin ("Услуги и цены"). Synthetic data only,
 * isolated SQLite in-memory database (phpunit.xml).
 */
class AdminSitePriceTest extends TestCase
{
    use RefreshDatabase;
    use UsesPublicInquiryCapacity;
    use UsesSitePrices;

    private const URL = '/api/admin/site-prices';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePublicInquiryCapacity();
        $this->usePrices([
            ['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 12050],
            ['id' => 'test-hifu-hidden', 'service_id' => 'hifu', 'label' => 'Skrytá položka', 'price_cents' => 5000, 'hidden' => true],
        ]);
    }

    public function test_the_admin_gets_the_catalog_services_and_every_item_including_hidden(): void
    {
        $response = $this->asAdmin()->getJson(self::URL)->assertOk();

        $this->assertCount(9, $response->json('services'));
        $this->assertSame(
            ['id' => 'hifu', 'name' => 'HIFU lifting', 'pricing_url' => '/cennik#hifu-lifting'],
            collect($response->json('services'))->firstWhere('id', 'hifu')
        );
        $this->assertSame(['test-hifu-face', 'test-hifu-hidden'], array_column($response->json('items'), 'id'));
        $response->assertJsonPath('items.0.price_cents', 12050)
            ->assertJsonPath('items.0.price', '120.50')
            ->assertJsonPath('items.0.price_formatted', "120,50\u{00A0}€")
            ->assertJsonPath('items.0.is_hidden', false)
            ->assertJsonPath('items.0.lock_version', 1)
            ->assertJsonPath('items.1.is_hidden', true);
    }

    public function test_a_changed_price_is_shown_on_the_site_and_in_the_form_from_one_source(): void
    {
        $this->assertSame(12050, $this->publicItem('/cennik', 'test-hifu-face')['priceCents']);

        $this->update('test-hifu-face', ['price' => '135,90'])
            ->assertOk()
            ->assertJsonPath('data.price_cents', 13590)
            ->assertJsonPath('data.lock_version', 2);

        foreach (['/cennik', '/objednavka'] as $url) {
            $this->assertSame(
                ['id' => 'test-hifu-face', 'label' => 'Testovacia položka', 'priceCents' => 13590, 'priceFormatted' => "135,90\u{00A0}€"],
                $this->publicItem($url, 'test-hifu-face'),
                $url
            );
        }
    }

    public function test_an_open_form_with_the_old_price_must_confirm_the_new_one_and_old_inquiries_keep_their_amount(): void
    {
        $this->postJson('/objednavka', $this->inquiryPayload(12050))->assertCreated();

        $this->update('test-hifu-face', ['price' => '130'])->assertOk();

        // The form was opened before the change: nothing is saved, the new amount comes back.
        $stale = $this->inquiryPayload(12050);
        $this->postJson('/objednavka', $stale)
            ->assertStatus(409)
            ->assertJsonPath('code', 'price_changed')
            ->assertJsonPath('price.priceCents', 13000)
            ->assertJsonPath('price.priceFormatted', "130\u{00A0}€");
        $this->assertSame(1, SiteInquiry::query()->count());

        // Confirmed in the form: a new attempt with the new amount.
        $this->postJson('/objednavka', $this->inquiryPayload(13000))->assertCreated();

        $this->asAdmin()->getJson('/api/admin/site-inquiries')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.price_formatted', "130\u{00A0}€")
            ->assertJsonPath('data.1.price_formatted', "120,50\u{00A0}€");
        $this->assertSame([13000, 12050], SiteInquiry::query()->orderByDesc('id')->pluck('price_cents')->all());
    }

    public function test_a_renamed_item_must_be_confirmed_in_an_open_form(): void
    {
        $this->update('test-hifu-face', ['label' => 'Iná procedúra'])->assertOk();

        // Same amount, but the visitor chose the item under its old name.
        $this->postJson('/objednavka', $this->inquiryPayload(12050, 'Testovacia položka'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'price_changed')
            ->assertJsonPath('labelChanged', true)
            ->assertJsonPath('price.label', 'Iná procedúra')
            ->assertJsonPath('price.priceCents', 12050);
        $this->assertSame(0, SiteInquiry::query()->count());

        $this->postJson('/objednavka', $this->inquiryPayload(12050, 'Iná procedúra'))->assertCreated();
        $this->assertSame('Iná procedúra', SiteInquiry::query()->sole()->price_label);
    }

    public function test_a_form_opened_before_the_label_check_existed_is_still_accepted_at_the_same_amount(): void
    {
        $this->postJson('/objednavka', $this->inquiryPayload(12050, null))->assertCreated();
    }

    public function test_an_attempt_saved_before_the_label_check_is_still_recognised_when_repeated(): void
    {
        $payload = [...$this->inquiryPayload(12050, null), 'preferred_date' => null];
        // The fingerprint as it was computed before expected_price_label existed.
        $oldHash = hash('sha256', json_encode(
            ['hifu', 'test-hifu-face', 12050, 'Testovacie Meno', '+421900000001', null, null],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        ));
        SiteInquiry::query()->forceCreate([
            'idempotency_key' => $payload['idempotency_key'], 'request_hash' => $oldHash,
            'service_id' => 'hifu', 'service_name' => 'HIFU lifting', 'price_id' => 'test-hifu-face',
            'price_label' => 'Testovacia položka', 'price_cents' => 12050,
            'name' => 'Testovacie Meno', 'phone' => '+421900000001',
        ]);

        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('code', 'received');
        $this->assertSame(1, SiteInquiry::query()->count());
    }

    public function test_a_renamed_and_repriced_item_is_reported_as_renamed(): void
    {
        $this->update('test-hifu-face', ['label' => 'Iná procedúra', 'price' => '99'])->assertOk();

        $this->postJson('/objednavka', $this->inquiryPayload(12050))
            ->assertStatus(409)
            ->assertJsonPath('labelChanged', true)
            ->assertJsonPath('price.priceCents', 9900);
    }

    public function test_a_stored_label_with_outer_spaces_does_not_block_the_form(): void
    {
        // Laravel trims the request (TrimStrings); an older stored label might not be trimmed.
        SitePrice::query()->whereKey('test-hifu-face')->update(['label' => 'Testovacia položka ']);

        $this->postJson('/objednavka', $this->inquiryPayload(12050, 'Testovacia položka '))->assertCreated();
    }

    public function test_items_of_a_service_removed_from_the_config_do_not_break_the_site(): void
    {
        SitePrice::query()->create(['id' => 'orphan-item', 'service_id' => 'removed-service', 'label' => 'Sirota', 'price_cents' => 100]);

        $this->assertNull($this->publicItem('/cennik', 'orphan-item'));
        $this->assertSame(12050, $this->publicItem('/objednavka', 'test-hifu-face')['priceCents']);
        $this->get('/')->assertOk();
        $this->asAdmin()->getJson(self::URL)->assertOk();
    }

    public function test_validation_messages_are_in_russian(): void
    {
        $this->asAdmin()->postJson(self::URL, ['service_id' => 'hifu', 'label' => '', 'price' => '', 'is_hidden' => false])
            ->assertUnprocessable()
            ->assertJsonPath('errors.label.0', 'Укажите название позиции.')
            ->assertJsonPath('errors.price.0', 'Укажите цену.');
    }

    public function test_a_save_from_an_outdated_screen_is_refused_and_returns_the_current_item(): void
    {
        $this->update('test-hifu-face', ['price' => '130'])->assertOk();

        $this->update('test-hifu-face', ['price' => '99', 'lock_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.price_cents', 13000)
            ->assertJsonPath('item.lock_version', 2);

        $this->assertSame(13000, SitePrice::query()->find('test-hifu-face')->price_cents);
    }

    public function test_a_hidden_item_leaves_the_site_and_the_form_refuses_it(): void
    {
        $this->update('test-hifu-face', ['is_hidden' => true])->assertOk()->assertJsonPath('data.is_hidden', true);

        foreach (['/cennik', '/objednavka'] as $url) {
            $this->assertNull($this->publicItem($url, 'test-hifu-face'), $url);
        }
        $services = array_column($this->pageData($this->get('/sluzby'))['catalog']['services'], 'hasPrices', 'id');
        $this->assertFalse($services['hifu']);

        $this->postJson('/objednavka', $this->inquiryPayload(12050))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price_id']);

        $this->update('test-hifu-face', ['is_hidden' => false])->assertOk();
        $this->assertSame(12050, $this->publicItem('/cennik', 'test-hifu-face')['priceCents']);
    }

    public function test_the_admin_adds_an_item_with_a_stable_id_from_the_label(): void
    {
        $response = $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'laser-epilation',
            'label' => '  Horná pera  ',
            'price' => '1 234,5',
            'is_hidden' => false,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.id', 'laser-epilation-horna-pera')
            ->assertJsonPath('data.label', 'Horná pera')
            ->assertJsonPath('data.price_cents', 123450)
            ->assertJsonPath('data.sort_order', 10)
            ->assertJsonPath('data.lock_version', 1);

        $this->assertSame("1\u{00A0}234,50\u{00A0}€", $this->publicItem('/cennik', 'laser-epilation-horna-pera')['priceFormatted']);

        // The same label again gets its own id; a later rename keeps the id.
        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'laser-epilation', 'label' => 'Horná pera', 'price' => '20', 'is_hidden' => true,
        ])->assertCreated()->assertJsonPath('data.id', 'laser-epilation-horna-pera-2')->assertJsonPath('data.sort_order', 20);

        $this->update('laser-epilation-horna-pera', ['label' => 'Celá tvár', 'price' => '1234.50'])
            ->assertOk()
            ->assertJsonPath('data.id', 'laser-epilation-horna-pera')
            ->assertJsonPath('data.label', 'Celá tvár');
    }

    public function test_a_label_without_latin_letters_still_gets_a_valid_id(): void
    {
        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'peeling', 'label' => '— · —', 'price' => '10', 'is_hidden' => false,
        ])->assertCreated()->assertJsonPath('data.id', 'peeling');

        $this->assertSame('peeling', $this->publicItem('/cennik', 'peeling')['id']);
    }

    public function test_the_service_of_an_item_cannot_be_changed(): void
    {
        $this->update('test-hifu-face', ['service_id' => 'peeling'])->assertOk()->assertJsonPath('data.service_id', 'hifu');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidItems(): iterable
    {
        yield 'unknown service' => [['service_id' => 'massage'], 'service_id'];
        yield 'empty label' => [['label' => '   '], 'label'];
        yield 'label too long' => [['label' => str_repeat('a', 256)], 'label'];
        yield 'price with three decimals' => [['price' => '45,505'], 'price'];
        yield 'negative price' => [['price' => '-1'], 'price'];
        yield 'price above the limit' => [['price' => '1000000'], 'price'];
        yield 'price with a currency sign' => [['price' => '45 €'], 'price'];
        yield 'space instead of a decimal comma' => [['price' => '45 50'], 'price'];
        yield 'space in the wrong place' => [['price' => '1 2345'], 'price'];
        yield 'missing price' => [['price' => null], 'price'];
        yield 'price as an array' => [['price' => ['45']], 'price'];
        yield 'visibility not a boolean' => [['is_hidden' => 'maybe'], 'is_hidden'];
    }

    #[DataProvider('invalidItems')]
    public function test_an_invalid_new_item_is_refused(array $overrides, string $field): void
    {
        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'hifu', 'label' => 'Nová', 'price' => '10', 'is_hidden' => false, ...$overrides,
        ])->assertUnprocessable()->assertJsonValidationErrors([$field]);

        $this->assertSame(2, SitePrice::query()->count());
    }

    public function test_an_invalid_save_changes_nothing(): void
    {
        $this->update('test-hifu-face', ['price' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['price']);
        $this->update('test-hifu-face', ['lock_version' => null])->assertUnprocessable()->assertJsonValidationErrors(['lock_version']);

        $price = SitePrice::query()->find('test-hifu-face');
        $this->assertSame([12050, 1], [$price->price_cents, $price->lock_version]);
    }

    public function test_an_unknown_item_returns_404(): void
    {
        $this->update('missing-item', [])->assertNotFound();
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, $this->newItem())->assertUnauthorized();
        $this->patchJson(self::URL.'/test-hifu-face', $this->savePayload(['price' => '1']))->assertUnauthorized();

        $this->assertUnchanged();
    }

    public function test_a_master_is_refused(): void
    {
        $master = User::factory()->create(['role' => UserRole::MASTER->value]);

        $this->actingAs($master)->getJson(self::URL)->assertForbidden();
        $this->actingAs($master)->postJson(self::URL, $this->newItem())->assertForbidden();
        $this->actingAs($master)->patchJson(self::URL.'/test-hifu-face', $this->savePayload(['price' => '1']))->assertForbidden();

        $this->assertUnchanged();
    }

    public function test_there_is_no_delete(): void
    {
        $this->asAdmin()->deleteJson(self::URL.'/test-hifu-face')->assertStatus(405);

        $this->assertSame(2, SitePrice::query()->count());
    }

    public function test_euro_input_is_converted_to_cents_without_floating_point(): void
    {
        $this->assertSame(0, SitePriceStoreRequest::toCents('0'));
        $this->assertSame(5, SitePriceStoreRequest::toCents('0,05'));
        $this->assertSame(1990, SitePriceStoreRequest::toCents('19.9'));
        $this->assertSame(1999, SitePriceStoreRequest::toCents('19,99'));
        $this->assertSame(99_999_999, SitePriceStoreRequest::toCents('999999.99'));
    }

    public function test_the_migration_copies_the_default_prices_with_their_ids(): void
    {
        $migration = require database_path('migrations/2026_12_21_190000_create_site_prices_table.php');
        $migration->down();

        config(['site_catalog.default_prices' => [
            ['id' => 'default-b', 'service_id' => 'peeling', 'label' => 'Predvolená B', 'price_cents' => 2000],
            ['id' => 'default-a', 'service_id' => 'hifu', 'label' => 'Predvolená A', 'price_cents' => 1000, 'hidden' => true],
        ]]);
        $migration->up();

        $this->assertSame(
            [
                ['default-b', 'peeling', 2000, false, 10],
                ['default-a', 'hifu', 1000, true, 20],
            ],
            SitePrice::query()->ordered()->get()
                ->map(fn (SitePrice $p): array => [$p->id, $p->service_id, $p->price_cents, $p->is_hidden, $p->sort_order])
                ->all()
        );
    }

    private function asAdmin(): self
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN->value]));
    }

    /**
     * Saves an item as an admin, starting from its current state.
     */
    private function update(string $id, array $overrides): TestResponse
    {
        return $this->asAdmin()->patchJson(self::URL.'/'.$id, $this->savePayload($overrides, $id));
    }

    private function savePayload(array $overrides, string $id = 'test-hifu-face'): array
    {
        $current = SitePrice::query()->find($id);

        return [
            'label' => $current?->label ?? 'X',
            'price' => $current ? sprintf('%d.%02d', intdiv($current->price_cents, 100), $current->price_cents % 100) : '1',
            'is_hidden' => $current?->is_hidden ?? false,
            'lock_version' => $current?->lock_version ?? 1,
            ...$overrides,
        ];
    }

    private function newItem(): array
    {
        return ['service_id' => 'hifu', 'label' => 'Nová', 'price' => '10', 'is_hidden' => false];
    }

    private function assertUnchanged(): void
    {
        $this->assertSame(
            [['test-hifu-face', 12050, 1], ['test-hifu-hidden', 5000, 1]],
            SitePrice::query()->ordered()->get()->map(fn (SitePrice $p): array => [$p->id, $p->price_cents, $p->lock_version])->all()
        );
    }

    private function inquiryPayload(int $expectedCents, ?string $expectedLabel = 'Testovacia položka'): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'service_id' => 'hifu',
            'price_id' => 'test-hifu-face',
            'expected_price_cents' => $expectedCents,
            'expected_price_label' => $expectedLabel,
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            'preferred_date' => \Carbon\CarbonImmutable::today('Europe/Bratislava')->addDay()->toDateString(),
            'comment' => null,
        ];
    }

    /**
     * @return array{id: string, label: string, priceCents: int, priceFormatted: string}|null
     */
    private function publicItem(string $url, string $id): ?array
    {
        $items = array_merge(...array_column($this->pageData($this->get($url))['prices'], 'items'));

        return collect($items)->firstWhere('id', $id);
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
