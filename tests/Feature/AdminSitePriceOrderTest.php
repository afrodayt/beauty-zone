<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Requests\Admin\SitePriceReorderRequest;
use App\Http\Requests\Admin\SitePriceStoreRequest;
use App\Models\SitePrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * Order of the public price items within a service, saved by drag and drop in the admin.
 * Synthetic data only, isolated SQLite in-memory database (phpunit.xml).
 */
class AdminSitePriceOrderTest extends TestCase
{
    use RefreshDatabase;
    use UsesSitePrices;

    private const URL = '/api/admin/site-prices';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePrices([
            ['id' => 'test-hifu-a', 'service_id' => 'hifu', 'label' => 'Testovacia A', 'price_cents' => 1000],
            ['id' => 'test-hifu-b', 'service_id' => 'hifu', 'label' => 'Testovacia B', 'price_cents' => 2000],
            ['id' => 'test-hifu-hidden', 'service_id' => 'hifu', 'label' => 'Testovacia skrytá', 'price_cents' => 3000, 'hidden' => true],
            ['id' => 'test-hifu-c', 'service_id' => 'hifu', 'label' => 'Testovacia C', 'price_cents' => 4000],
            ['id' => 'test-peeling-a', 'service_id' => 'peeling', 'label' => 'Testovací peeling', 'price_cents' => 5000],
        ]);
    }

    public function test_the_new_order_is_saved_at_once_and_shown_on_the_site_and_in_the_form(): void
    {
        $new = ['test-hifu-c', 'test-hifu-hidden', 'test-hifu-a', 'test-hifu-b'];

        $this->reorder('hifu', $new)
            ->assertOk()
            ->assertJsonPath('items.*.id', $new)
            ->assertJsonPath('items.*.sort_order', [10, 20, 30, 40]);

        $this->assertSame($new, SitePrice::query()->where('service_id', 'hifu')->ordered()->pluck('id')->all());

        // Hidden items keep their place but stay off the site; the other service is untouched.
        foreach (['/cennik', '/objednavka'] as $url) {
            $this->assertSame(['test-hifu-c', 'test-hifu-a', 'test-hifu-b'], $this->publicIds($url, 'hifu'), $url);
            $this->assertSame(['test-peeling-a'], $this->publicIds($url, 'peeling'), $url);
        }
    }

    public function test_only_the_order_changes_and_an_unsaved_edit_can_still_be_saved_after_it(): void
    {
        $before = SitePrice::query()->find('test-hifu-a');

        $this->reorder('hifu', ['test-hifu-b', 'test-hifu-a', 'test-hifu-hidden', 'test-hifu-c'])->assertOk();

        $after = SitePrice::query()->find('test-hifu-a');
        $this->assertSame(
            [$before->label, $before->price_cents, $before->is_hidden, $before->lock_version],
            [$after->label, $after->price_cents, $after->is_hidden, $after->lock_version]
        );

        // The admin had started editing the item before moving it: the save is based on the same version.
        $this->asAdmin()->patchJson(self::URL.'/test-hifu-a', [
            'label' => 'Testovacia A2', 'price' => '11', 'is_hidden' => false, 'lock_version' => 1, 'sort_order' => 999,
        ])->assertOk()->assertJsonPath('data.label', 'Testovacia A2')->assertJsonPath('data.sort_order', 20);

        $this->assertSame(
            ['test-hifu-b', 'test-hifu-a', 'test-hifu-hidden', 'test-hifu-c'],
            SitePrice::query()->where('service_id', 'hifu')->ordered()->pluck('id')->all()
        );
    }

    public function test_a_new_item_goes_to_the_end_and_a_sent_position_is_ignored(): void
    {
        $this->reorder('hifu', ['test-hifu-c', 'test-hifu-b', 'test-hifu-a', 'test-hifu-hidden'])->assertOk();

        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'hifu', 'label' => 'Nová', 'price' => '10', 'is_hidden' => false, 'sort_order' => 0,
        ])->assertCreated()->assertJsonPath('data.sort_order', 50);

        $this->assertSame('hifu-nova', SitePrice::query()->where('service_id', 'hifu')->ordered()->get()->last()->id);
    }

    public function test_a_reorder_does_not_touch_updated_at(): void
    {
        SitePrice::query()->toBase()->update(['updated_at' => '2026-01-01 10:00:00']);

        $this->reorder('hifu', ['test-hifu-c', 'test-hifu-b', 'test-hifu-a', 'test-hifu-hidden'])->assertOk();

        $this->assertSame(['2026-01-01 10:00:00'], SitePrice::query()->distinct()->pluck('updated_at')->map(fn ($d): string => (string) $d)->all());
    }

    public function test_a_new_item_at_the_position_limit_still_goes_to_the_end(): void
    {
        SitePrice::query()->whereKey('test-hifu-c')->toBase()->update(['sort_order' => SitePriceStoreRequest::SORT_ORDER_MAX]);

        // "hifu-a…" sorts before "test-hifu-c": without renumbering it would land above it at the same position.
        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'hifu', 'label' => 'A posledná', 'price' => '10', 'is_hidden' => false,
        ])->assertCreated()->assertJsonPath('data.sort_order', 50);

        $this->assertSame(
            ['test-hifu-a', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-c', 'hifu-a-posledna'],
            SitePrice::query()->where('service_id', 'hifu')->ordered()->pluck('id')->all()
        );
    }

    public function test_a_service_cannot_get_more_items_than_one_reorder_accepts(): void
    {
        $now = now();
        $rows = [];
        for ($i = 5; $i <= SitePriceReorderRequest::ITEMS_MAX; $i++) {
            $rows[] = ['id' => "test-hifu-x{$i}", 'service_id' => 'hifu', 'label' => "Testovacia {$i}", 'price_cents' => 100,
                'is_hidden' => true, 'sort_order' => 1000 + $i, 'lock_version' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        SitePrice::query()->insert($rows);
        $this->assertSame(SitePriceReorderRequest::ITEMS_MAX, SitePrice::query()->where('service_id', 'hifu')->count());

        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'hifu', 'label' => 'Navyše', 'price' => '10', 'is_hidden' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors(['service_id']);

        // The full list still fits into one reorder.
        $ids = SitePrice::query()->where('service_id', 'hifu')->ordered()->pluck('id')->all();
        $this->reorder('hifu', array_reverse($ids), $ids)->assertOk();
    }

    public function test_an_order_saved_meanwhile_in_another_window_is_not_overwritten(): void
    {
        $loaded = ['test-hifu-a', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-c'];
        $other = ['test-hifu-b', 'test-hifu-a', 'test-hifu-hidden', 'test-hifu-c'];
        $this->reorder('hifu', $other)->assertOk();

        $response = $this->reorder('hifu', ['test-hifu-c', 'test-hifu-a', 'test-hifu-b', 'test-hifu-hidden'], $loaded)
            ->assertConflict()
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('items.*.id', $other);
        $this->assertStringContainsString('другом окне', $response->json('message'));

        $this->assertSame($other, SitePrice::query()->where('service_id', 'hifu')->ordered()->pluck('id')->all());
    }

    public function test_an_item_added_meanwhile_is_not_lost(): void
    {
        $loaded = ['test-hifu-a', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-c'];
        $this->asAdmin()->postJson(self::URL, [
            'service_id' => 'hifu', 'label' => 'Pridaná', 'price' => '10', 'is_hidden' => false,
        ])->assertCreated();

        $this->reorder('hifu', array_reverse($loaded), $loaded)
            ->assertConflict()
            ->assertJsonPath('items.*.id', [...$loaded, 'hifu-pridana']);

        $this->assertSame([10, 20, 30, 40, 50], SitePrice::query()->where('service_id', 'hifu')->ordered()->pluck('sort_order')->all());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidOrders(): iterable
    {
        $all = ['test-hifu-a', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-c'];

        yield 'item of another service' => [['ids' => [...$all, 'test-peeling-a'], 'expected_ids' => [...$all, 'test-peeling-a']]];
        yield 'unknown item' => [['ids' => [...$all, 'missing-item'], 'expected_ids' => [...$all, 'missing-item']]];
        yield 'repeated item' => [['ids' => [...$all, 'test-hifu-a'], 'expected_ids' => [...$all, 'test-hifu-a']]];
        yield 'item missing from the new order' => [['ids' => ['test-hifu-b', 'test-hifu-a', 'test-hifu-c'], 'expected_ids' => $all]];
        yield 'item not in the loaded order' => [['ids' => [...$all, 'test-peeling-a'], 'expected_ids' => $all]];
        yield 'unknown service' => [['service_id' => 'massage']];
        yield 'empty order' => [['ids' => [], 'expected_ids' => []]];
        yield 'not a list' => [['ids' => ['x' => 'test-hifu-a']]];
        yield 'id not a string' => [['ids' => [1, 2, 3, 4], 'expected_ids' => [1, 2, 3, 4]]];
        yield 'missing loaded order' => [['expected_ids' => null]];
    }

    #[DataProvider('invalidOrders')]
    public function test_an_invalid_order_is_refused_and_changes_nothing(array $overrides): void
    {
        $all = ['test-hifu-a', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-c'];

        $this->asAdmin()->postJson(self::URL.'/reorder', [
            'service_id' => 'hifu', 'ids' => array_reverse($all), 'expected_ids' => $all, ...$overrides,
        ])->assertUnprocessable();

        $this->assertUntouched();
    }

    public function test_items_of_another_service_cannot_be_moved_through_this_one(): void
    {
        $this->reorder('peeling', ['test-hifu-a'], ['test-hifu-a'])->assertUnprocessable();

        $this->assertUntouched();
    }

    public function test_a_guest_and_a_master_are_refused(): void
    {
        $payload = ['service_id' => 'hifu', 'ids' => ['test-hifu-c', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-a'], 'expected_ids' => ['test-hifu-a', 'test-hifu-b', 'test-hifu-hidden', 'test-hifu-c']];

        $this->postJson(self::URL.'/reorder', $payload)->assertUnauthorized();
        $master = User::factory()->create(['role' => UserRole::MASTER->value]);
        $this->actingAs($master)->postJson(self::URL.'/reorder', $payload)->assertForbidden();

        $this->assertUntouched();
    }

    private function asAdmin(): self
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN->value]));
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string>|null  $expected  the order the admin loaded; the current one by default
     */
    private function reorder(string $serviceId, array $ids, ?array $expected = null): TestResponse
    {
        $expected ??= SitePrice::query()->where('service_id', $serviceId)->ordered()->pluck('id')->all();

        return $this->asAdmin()->postJson(self::URL.'/reorder', [
            'service_id' => $serviceId, 'ids' => $ids, 'expected_ids' => $expected,
        ]);
    }

    private function assertUntouched(): void
    {
        $this->assertSame(
            [
                ['test-hifu-a', 10, 1], ['test-hifu-b', 20, 1], ['test-hifu-hidden', 30, 1], ['test-hifu-c', 40, 1],
                ['test-peeling-a', 50, 1],
            ],
            SitePrice::query()->orderBy('sort_order')->get()
                ->map(fn (SitePrice $p): array => [$p->id, $p->sort_order, $p->lock_version])->all()
        );
    }

    /**
     * @return list<string>
     */
    private function publicIds(string $url, string $serviceId): array
    {
        $response = $this->get($url)->assertOk();
        $this->assertSame(1, preg_match(
            '#<script type="application/json" id="bz-page-data">(.*?)</script>#s',
            $response->getContent(),
            $match
        ));
        $prices = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['prices'];

        return array_column(collect($prices)->firstWhere('serviceId', $serviceId)['items'], 'id');
    }
}
