<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SitePrice;
use App\Models\SitePromotion;
use App\Models\User;
use App\Services\Site\PromotionPeriod;
use App\Services\Site\PromotionPricing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

/**
 * Promotions in the admin ("Акции") and their server-side price. Synthetic data only, isolated SQLite
 * in-memory database (phpunit.xml). The clock is fixed to the salon's time zone.
 */
class AdminSitePromotionTest extends TestCase
{
    use RefreshDatabase;
    use UsesSitePrices;

    private const URL = '/api/admin/site-promotions';

    private const TZ = 'Europe/Bratislava';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->usePrices([
            ['id' => 'test-hifu-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 12050],
            ['id' => 'test-hifu-hidden', 'service_id' => 'hifu', 'label' => 'Skrytá položka', 'price_cents' => 5000, 'hidden' => true],
            ['id' => 'test-peel-zone', 'service_id' => 'peeling', 'label' => 'Testovacia zóna', 'price_cents' => 3000],
        ]);
        $this->at('2027-03-10 12:00');
    }

    /* ----- Access ----- */

    public function test_a_guest_cannot_read_or_change_promotions(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, $this->newPromotion())->assertUnauthorized();
        $this->assertSame(0, SitePromotion::query()->count());
    }

    public function test_a_master_cannot_read_or_change_promotions(): void
    {
        $promotion = $this->createPromotion();
        $master = User::factory()->create(['role' => UserRole::MASTER->value]);

        $this->actingAs($master)->getJson(self::URL)->assertForbidden();
        $this->actingAs($master)->postJson(self::URL, $this->newPromotion(['price_id' => 'test-peel-zone', 'promo_price' => '20']))->assertForbidden();
        $this->actingAs($master)->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '50', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-25', 'lock_version' => 1, 'expected_regular_price_cents' => 12050])->assertForbidden();
        $this->actingAs($master)->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])->assertForbidden();
        $this->actingAs($master)->postJson(self::URL.'/'.$promotion->id.'/enable', ['lock_version' => 1, 'expected_regular_price_cents' => 12050])->assertForbidden();

        $this->assertSame(1, SitePromotion::query()->count());
        $this->assertSame(1, $promotion->refresh()->lock_version);
        $this->assertTrue($promotion->is_enabled);
    }

    /* ----- List and create ----- */

    public function test_the_admin_list_offers_every_item_with_its_regular_price(): void
    {
        $response = $this->asAdmin()->getJson(self::URL)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('timezone', 'Europe/Bratislava')
            ->assertJsonPath('today', '2027-03-10')
            ->assertJsonPath('next_boundary', '2027-03-11T00:00:00+01:00')
            ->assertJsonPath('now', '2027-03-10T11:00:00+00:00')
            ->assertJsonPath('max_end', '2029-03-10')
            ->assertJsonPath('items', []);

        $this->assertSame(['test-hifu-face', 'test-hifu-hidden', 'test-peel-zone'], array_column($response->json('prices'), 'id'));
        $this->assertSame(
            ['id' => 'test-hifu-hidden', 'service_id' => 'hifu', 'service_name' => 'HIFU lifting', 'label' => 'Skrytá položka', 'price_cents' => 5000, 'price_formatted' => "50\u{00A0}€", 'is_hidden' => true],
            $response->json('prices.1')
        );
    }

    public function test_an_admin_creates_a_promotion_from_the_regular_price_of_an_existing_item(): void
    {
        $response = $this->asAdmin()->postJson(self::URL, $this->newPromotion([
            // The regular price is not sent: it is the item's own.
            'regular_price' => '1',
            'promo_price' => ' 99,90 ',
        ]))->assertCreated();

        $response->assertJsonPath('data.price_id', 'test-hifu-face')
            ->assertJsonPath('data.service_name', 'HIFU lifting')
            ->assertJsonPath('data.label', 'Testovacia položka')
            ->assertJsonPath('data.regular_price_cents', 12050)
            ->assertJsonPath('data.regular_price_formatted', "120,50\u{00A0}€")
            ->assertJsonPath('data.promo_price_cents', 9990)
            ->assertJsonPath('data.promo_price', '99.90')
            ->assertJsonPath('data.promo_price_formatted', "99,90\u{00A0}€")
            ->assertJsonPath('data.discount_percent', 17)
            ->assertJsonPath('data.starts_on', '2027-03-20')
            ->assertJsonPath('data.ends_on', '2027-03-31')
            // Midnight to midnight in the salon's zone, across the spring clock change.
            ->assertJsonPath('data.starts_at', '2027-03-20T00:00:00+01:00')
            ->assertJsonPath('data.ends_before', '2027-04-01T00:00:00+02:00')
            ->assertJsonPath('data.state', 'scheduled')
            ->assertJsonPath('data.applies_now', false)
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.applicable', true)
            ->assertJsonPath('data.warnings', [])
            ->assertJsonPath('data.lock_version', 1);

        $promotion = SitePromotion::query()->sole();
        $this->assertSame(SitePromotion::SLOT, $promotion->open_slot);
        $this->assertSame(12050, SitePrice::query()->findOrFail('test-hifu-face')->price_cents);
    }

    public function test_a_promotion_may_start_today_and_is_active_at_once(): void
    {
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-10']))
            ->assertCreated()
            ->assertJsonPath('data.state', 'active');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidPromotions(): array
    {
        return [
            'no item' => [['price_id' => ''], 'price_id'],
            'unknown item' => [['price_id' => 'no-such-item'], 'price_id'],
            'no price' => [['promo_price' => ''], 'promo_price'],
            'zero' => [['promo_price' => '0'], 'promo_price'],
            'zero cents' => [['promo_price' => '0,00'], 'promo_price'],
            'negative' => [['promo_price' => '-10'], 'promo_price'],
            'three decimals' => [['promo_price' => '10,999'], 'promo_price'],
            'text' => [['promo_price' => 'zadarmo'], 'promo_price'],
            'number type' => [['promo_price' => 99.9], 'promo_price'],
            'equal to the regular price' => [['promo_price' => '120,50'], 'promo_price'],
            'above the regular price' => [['promo_price' => '1 200'], 'promo_price'],
            'no start' => [['starts_on' => ''], 'starts_on'],
            'start in the past' => [['starts_on' => '2027-03-09'], 'starts_on'],
            'start with a time' => [['starts_on' => '2027-03-20 10:00'], 'starts_on'],
            'no such day' => [['starts_on' => '2027-02-29', 'ends_on' => '2027-03-31'], 'starts_on'],
            'end before start' => [['starts_on' => '2027-03-20', 'ends_on' => '2027-03-19'], 'ends_on'],
            'end beyond the horizon' => [['ends_on' => '2029-03-11'], 'ends_on'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPromotions')]
    public function test_an_invalid_promotion_is_refused_and_nothing_is_saved(array $overrides, string $field): void
    {
        $this->asAdmin()->postJson(self::URL, $this->newPromotion($overrides))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, SitePromotion::query()->count());
    }

    public function test_messages_are_in_russian_and_name_the_regular_price(): void
    {
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['promo_price' => '150']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.promo_price.0', "Акционная цена должна быть ниже обычной: сейчас позиция стоит od 120,50\u{00A0}€.");
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['starts_on' => '2027-03-09']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.starts_on.0', 'Начало не может быть раньше сегодняшнего дня (10.03.2027, время салона).');
    }

    public function test_the_salon_date_decides_what_today_is(): void
    {
        // 23:30 UTC on 9 March is already 10 March 00:30 in Bratislava.
        $this->travelTo(CarbonImmutable::parse('2027-03-09T23:30:00+00:00'));

        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['starts_on' => '2027-03-09', 'ends_on' => '2027-03-12']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_on');
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-12']))
            ->assertCreated()
            ->assertJsonPath('data.state', 'active');
    }

    public function test_items_of_a_service_that_left_the_catalog_cannot_get_a_promotion(): void
    {
        SitePrice::query()->create(['id' => 'test-orphan', 'service_id' => 'no-longer-offered', 'label' => 'Stará položka', 'price_cents' => 4000]);

        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['price_id' => 'test-orphan', 'promo_price' => '30']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_id');
        $this->asAdmin()->getJson(self::URL)->assertOk()->assertJsonMissing(['id' => 'test-orphan']);
    }

    /* ----- One active or scheduled promotion per item ----- */

    public function test_an_item_holds_one_active_or_scheduled_promotion_even_without_overlap(): void
    {
        $this->createPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-15']);

        // A later, non-overlapping promotion of the same item still waits until the first one is off or over.
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['starts_on' => '2027-04-01', 'ends_on' => '2027-04-10']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.price_id.0', "У этой позиции уже есть активная акция: od 99\u{00A0}€ с 10.03.2027 по 15.03.2027. Одновременно допускается одна: выключите её или дождитесь её окончания.");
        // Another item is independent.
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['price_id' => 'test-peel-zone', 'promo_price' => '25']))->assertCreated();

        $this->assertSame(2, SitePromotion::query()->count());
    }

    public function test_a_switched_off_or_ended_promotion_frees_its_item(): void
    {
        $first = $this->createPromotion(['starts_on' => '2027-03-20', 'ends_on' => '2027-03-25']);

        $this->asAdmin()->postJson(self::URL.'/'.$first->id.'/disable', ['lock_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.state', 'disabled')
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.lock_version', 2);
        $this->assertNull($first->refresh()->open_slot);

        $second = $this->createPromotion(['starts_on' => '2027-03-20', 'ends_on' => '2027-03-21']);

        // The first one cannot come back while the second one holds the item.
        $this->asAdmin()->postJson(self::URL.'/'.$first->id.'/enable', ['lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_id');

        // The day after the second one ended, the item is free again: the first one can be switched on.
        $this->at('2027-03-22 00:00');
        $this->asAdmin()->getJson(self::URL)->assertJsonPath('items.0.id', $first->id); // disabled before ended
        $this->asAdmin()->postJson(self::URL.'/'.$first->id.'/enable', ['lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertOk()
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.lock_version', 3);
        $this->assertNull($second->refresh()->open_slot);
        $this->assertSame(1, $second->lock_version);
    }

    public function test_the_database_refuses_a_second_open_promotion_of_an_item_written_past_the_checks(): void
    {
        $this->createPromotion();

        // As if two saves had passed the check at the same moment.
        $this->expectException(UniqueConstraintViolationException::class);
        SitePromotion::query()->create([
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'price_id' => 'test-hifu-face',
            'promo_price_cents' => 5000,
            'starts_on' => '2027-05-01',
            'ends_on' => '2027-05-02',
            'open_slot' => SitePromotion::SLOT,
        ]);
    }

    public function test_switched_off_promotions_do_not_collide_in_the_database(): void
    {
        foreach (range(1, 3) as $index) {
            $promotion = $this->createPromotion();
            $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])->assertOk();
        }

        $this->assertSame(3, SitePromotion::query()->whereNull('open_slot')->count());
    }

    /* ----- Concurrent saves ----- */

    /**
     * Review P1 (confirmed): an edit sent at 23:59:59 waits for the item lock while a save after midnight frees
     * the ended promotion's place and gives it to a new promotion. The waiting edit must see the moment it
     * writes (after midnight), not the moment it was sent, or it would extend the ended promotion into a
     * second open promotion of the item.
     */
    public function test_an_edit_that_waited_past_midnight_cannot_revive_the_ended_promotion(): void
    {
        $ended = $this->createPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-10']);

        // The concurrent save committed after midnight while the edit waited: it freed the ended promotion's
        // place and gave it to a new promotion.
        $this->at('2027-03-11 00:00:01');
        $newId = $this->createPromotion(['starts_on' => '2027-03-11', 'ends_on' => '2027-03-12', 'promo_price' => '90'])->id;
        $this->assertNull($ended->refresh()->open_slot);

        // The edit was sent at 23:59:59 and gets the lock at 00:00:01.
        $this->at('2027-03-10 23:59:59');
        $this->whileLockingTheItem('test-hifu-face', fn () => $this->at('2027-03-11 00:00:01'));

        $this->asAdmin()->patchJson(self::URL.'/'.$ended->id, ['promo_price' => '95', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-15', 'lock_version' => 1, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion');

        $this->assertSame('2027-03-10', substr((string) $ended->refresh()->ends_on, 0, 10));
        $this->assertSame(1, $ended->lock_version);
        $this->assertSame([$newId], $this->openPromotionIds('test-hifu-face'));
    }

    public function test_a_create_that_waited_past_midnight_checks_the_dates_against_the_new_day(): void
    {
        $this->at('2027-03-10 23:59:59');
        $this->whileLockingTheItem('test-hifu-face', fn () => $this->at('2027-03-11 00:00:01'));

        // Sent on 10 March for 10 March, written on 11 March: it would be born ended and hold the item's place.
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-10']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_on', 'ends_on']);
        $this->assertSame(0, SitePromotion::query()->count());
    }

    public function test_an_enabled_promotion_without_its_place_takes_it_back_only_when_it_is_free(): void
    {
        $promotion = $this->createPromotion();
        $other = $this->createPromotion(['price_id' => 'test-peel-zone', 'promo_price' => '20']);
        // As if the place had been lost and taken by another promotion of the same item.
        SitePromotion::query()->whereKey($promotion->id)->toBase()->update(['open_slot' => null]);
        SitePromotion::query()->whereKey($other->id)->toBase()->update(['price_id' => 'test-hifu-face']);
        $payload = ['promo_price' => '95', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-31', 'lock_version' => 1, 'expected_regular_price_cents' => 12050];

        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_id');
        $this->assertSame([$other->id], $this->openPromotionIds('test-hifu-face'));

        $this->asAdmin()->postJson(self::URL.'/'.$other->id.'/disable', ['lock_version' => 1])->assertOk();
        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, $payload)->assertOk();
        $this->assertSame([$promotion->id], $this->openPromotionIds('test-hifu-face'));
        $this->assertSame(SitePromotion::SLOT, $promotion->refresh()->open_slot);
    }

    public function test_a_save_that_keeps_losing_against_concurrent_saves_is_refused_with_409_not_500(): void
    {
        $payload = $this->newPromotion();
        $this->failWhileLockingTheItem('test-hifu-face', PHP_INT_MAX);

        $this->asAdmin()->postJson(self::URL, $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'busy')
            ->assertJsonPath('message', 'Не сохранено: эту позицию в этот момент сохраняют в другом окне. Обновите список и попробуйте ещё раз.');
        $this->assertSame(0, SitePromotion::query()->count());
    }

    public function test_a_save_that_lost_a_few_times_is_retried_and_saved_once(): void
    {
        $payload = $this->newPromotion();
        $this->failWhileLockingTheItem('test-hifu-face', 2);

        $this->asAdmin()->postJson(self::URL, $payload)->assertCreated();
        $this->assertSame(1, SitePromotion::query()->count());
    }

    /* ----- Edit, versions ----- */

    public function test_an_admin_edits_a_scheduled_promotion(): void
    {
        $promotion = $this->createPromotion();

        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, [
            'promo_price' => '89,50',
            'starts_on' => '2027-03-11',
            'ends_on' => '2027-04-30',
            'lock_version' => 1,
            'expected_regular_price_cents' => 12050,
        ])->assertOk()
            ->assertJsonPath('data.promo_price_cents', 8950)
            ->assertJsonPath('data.starts_on', '2027-03-11')
            ->assertJsonPath('data.ends_on', '2027-04-30')
            ->assertJsonPath('data.lock_version', 2);
    }

    public function test_a_running_promotion_keeps_its_past_start_but_cannot_be_moved_into_the_past(): void
    {
        $promotion = $this->createPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-20']);
        $this->at('2027-03-15 09:00');

        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '95', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-25', 'lock_version' => 1, 'expected_regular_price_cents' => 12050])
            ->assertOk()
            ->assertJsonPath('data.state', 'active');
        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '95', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-25', 'lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_on');
        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '95', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-14', 'lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ends_on');
    }

    public function test_an_ended_promotion_can_neither_be_edited_nor_switched_on(): void
    {
        $promotion = $this->createPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-11']);
        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])->assertOk();
        $this->at('2027-03-12 00:00');

        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '95', 'starts_on' => '2027-03-12', 'ends_on' => '2027-03-14', 'lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion');
        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/enable', ['lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promotion');
        $this->assertSame(2, $promotion->refresh()->lock_version);
    }

    public function test_a_save_based_on_an_old_version_is_refused_and_returns_the_current_promotion(): void
    {
        $promotion = $this->createPromotion();
        $payload = ['promo_price' => '80', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-31', 'lock_version' => 1, 'expected_regular_price_cents' => 12050];

        // Another window saved first.
        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, $payload)->assertOk();

        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '70'] + $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.promo_price_cents', 8000)
            ->assertJsonPath('item.lock_version', 2);
        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.is_enabled', true);

        $promotion->refresh();
        $this->assertSame(8000, $promotion->promo_price_cents);
        $this->assertTrue($promotion->is_enabled);
        $this->assertSame(2, $promotion->lock_version);
    }

    public function test_unknown_ids_and_missing_versions(): void
    {
        $this->asAdmin()->patchJson(self::URL.'/999', ['promo_price' => '80', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-31', 'lock_version' => 1, 'expected_regular_price_cents' => 12050])->assertNotFound();
        $this->asAdmin()->postJson(self::URL.'/abc/disable', ['lock_version' => 1])->assertNotFound();
        $promotion = $this->createPromotion();
        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/disable', [])->assertUnprocessable()->assertJsonValidationErrors('lock_version');
        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '80', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-31'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lock_version');
    }

    /* ----- Regular price changes, hidden items, warnings ----- */

    public function test_a_regular_price_lowered_to_the_promotion_price_makes_it_inapplicable_with_a_warning(): void
    {
        $promotion = $this->createPromotion(['starts_on' => '2027-03-10', 'promo_price' => '99']);
        $this->asAdmin()->getJson(self::URL)->assertJsonPath('items.0.applies_now', true);

        $this->saveRegularPrice('test-hifu-face', '99');

        $this->asAdmin()->getJson(self::URL)->assertOk()
            ->assertJsonPath('items.0.state', 'active')
            ->assertJsonPath('items.0.applicable', false)
            ->assertJsonPath('items.0.applies_now', false)
            ->assertJsonPath('items.0.discount_percent', null)
            ->assertJsonPath('items.0.regular_price_cents', 9900)
            ->assertJsonPath('items.0.warnings.0', "Обычная цена (od 99\u{00A0}€) не выше акционной — акция не применяется. Измените акционную цену или обычную цену в «Услуги и цены».");
        $this->assertSame(9900, $this->priceNow('test-hifu-face')['priceCents']);
        $this->assertNull($this->priceNow('test-hifu-face')['promotion']);

        // Another promotion price has to be below the new regular one.
        $this->asAdmin()->patchJson(self::URL.'/'.$promotion->id, ['promo_price' => '99,50', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-31', 'lock_version' => 1, 'expected_regular_price_cents' => 9900])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('promo_price');

        $this->saveRegularPrice('test-hifu-face', '110');
        $this->assertSame(9900, $this->priceNow('test-hifu-face')['priceCents']);
    }

    public function test_a_hidden_item_gets_no_promotion_and_hiding_an_item_stops_its_promotion(): void
    {
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['price_id' => 'test-hifu-hidden', 'promo_price' => '40']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.price_id.0', 'Позиция скрыта на сайте. Сначала покажите её в «Услуги и цены».');
        $this->assertSame(0, SitePromotion::query()->count());

        $promotion = $this->createPromotion(['starts_on' => '2027-03-10']);
        SitePrice::query()->whereKey('test-hifu-face')->update(['is_hidden' => true]);

        $this->asAdmin()->getJson(self::URL)
            ->assertJsonPath('items.0.state', 'active')
            ->assertJsonPath('items.0.applies_now', false)
            ->assertJsonPath('items.0.warnings', ['Позиция скрыта на сайте — акцию по ней не увидят, пока её не покажут.']);
        $this->assertNull($this->priceNow('test-hifu-face')['promotion']);

        // Switched off, it cannot come back while the item is hidden.
        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])->assertOk();
        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/enable', ['lock_version' => 2, 'expected_regular_price_cents' => 12050])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_id');
    }

    public function test_the_list_shows_running_then_scheduled_then_switched_off_then_ended(): void
    {
        $ended = $this->createPromotion(['price_id' => 'test-peel-zone', 'promo_price' => '20', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-10']);
        $disabled = $this->createPromotion(['promo_price' => '40']);
        $this->asAdmin()->postJson(self::URL.'/'.$disabled->id.'/disable', ['lock_version' => 1])->assertOk();
        $this->at('2027-03-11 08:00');
        $scheduled = $this->createPromotion(['starts_on' => '2027-03-20']);
        $active = $this->createPromotion(['price_id' => 'test-peel-zone', 'promo_price' => '25', 'starts_on' => '2027-03-11']);

        $response = $this->asAdmin()->getJson(self::URL)->assertOk();

        $this->assertSame([$active->id, $scheduled->id, $disabled->id, $ended->id], array_column($response->json('items'), 'id'));
        $this->assertSame(['active', 'scheduled', 'disabled', 'ended'], array_column($response->json('items'), 'state'));
    }

    /* ----- Server-side price ----- */

    public function test_the_promotion_price_applies_exactly_from_the_first_midnight_to_the_midnight_after_the_last_day(): void
    {
        $this->createPromotion(['starts_on' => '2027-03-27', 'ends_on' => '2027-03-28', 'promo_price' => '99']);

        $cases = [
            '2027-03-26 23:59:59' => 12050,
            '2027-03-27 00:00:00' => 9900,
            // The spring clock change happens inside the period (02:00 → 03:00 on 28.03).
            '2027-03-28 03:00:00' => 9900,
            '2027-03-28 23:59:59' => 9900,
            '2027-03-29 00:00:00' => 12050,
        ];
        foreach ($cases as $local => $cents) {
            $this->at($local);
            $this->assertSame($cents, $this->priceNow('test-hifu-face')['priceCents'], $local);
        }

        $this->at('2027-03-28 23:59:59');
        $this->assertSame(
            ['regularCents' => 12050, 'priceCents' => 9900, 'promotion' => [
                'id' => SitePromotion::query()->sole()->id,
                'priceCents' => 9900,
                'startsOn' => '2027-03-27',
                'endsOn' => '2027-03-28',
                'endsBefore' => '2027-03-29T00:00:00+02:00',
            ]],
            $this->priceNow('test-hifu-face')
        );
    }

    public function test_the_autumn_clock_change_day_is_a_whole_promotion_day(): void
    {
        $this->at('2027-10-01 10:00');
        $this->createPromotion(['starts_on' => '2027-10-31', 'ends_on' => '2027-10-31', 'promo_price' => '99']);

        foreach (['2027-10-30T21:59:59+00:00' => 12050, '2027-10-30T22:00:00+00:00' => 9900, '2027-10-31T22:59:59+00:00' => 9900, '2027-10-31T23:00:00+00:00' => 12050] as $utc => $cents) {
            $this->travelTo(CarbonImmutable::parse($utc));
            $this->assertSame($cents, $this->priceNow('test-hifu-face')['priceCents'], $utc);
        }
    }

    public function test_nothing_is_kept_between_calls_so_a_finished_promotion_is_not_extended(): void
    {
        $this->createPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-10', 'promo_price' => '99']);
        $pricing = app(PromotionPricing::class);
        $items = [['id' => 'test-hifu-face', 'price_cents' => 12050]];

        $this->at('2027-03-10 23:59:59');
        $this->assertSame(9900, $pricing->forItems($items, CarbonImmutable::now())['test-hifu-face']['priceCents']);
        $this->assertSame('2027-03-11T00:00:00+01:00', PromotionPeriod::nextBoundaryAfter(CarbonImmutable::now())->toIso8601String());

        $this->at('2027-03-11 00:00:00');
        $this->assertSame(12050, $pricing->forItems($items, CarbonImmutable::now())['test-hifu-face']['priceCents']);
    }

    public function test_a_switched_off_promotion_is_not_priced(): void
    {
        $promotion = $this->createPromotion(['starts_on' => '2027-03-10']);
        $this->assertSame(9900, $this->priceNow('test-hifu-face')['priceCents']);

        $this->asAdmin()->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])->assertOk();

        $this->assertSame(12050, $this->priceNow('test-hifu-face')['priceCents']);
    }

    /* ----- Repeats after a lost answer ----- */

    public function test_a_repeated_create_returns_the_saved_promotion_whatever_has_changed_since(): void
    {
        $payload = $this->newPromotion(['starts_on' => '2027-03-10', 'ends_on' => '2027-03-11']);
        $id = $this->asAdmin()->postJson(self::URL, $payload)->assertCreated()->json('data.id');

        $this->asAdmin()->postJson(self::URL, $payload)->assertOk()->assertJsonPath('data.id', $id);

        // The promotion was switched off, the price changed, the item hidden and the period is over: still no second one.
        $this->asAdmin()->postJson(self::URL.'/'.$id.'/disable', ['lock_version' => 1])->assertOk();
        SitePrice::query()->whereKey('test-hifu-face')->update(['price_cents' => 5000, 'is_hidden' => true]);
        $this->at('2027-03-20 10:00');
        $this->asAdmin()->postJson(self::URL, $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.is_enabled', false);
        $this->assertSame(1, SitePromotion::query()->count());
    }

    public function test_a_key_used_for_other_data_is_refused(): void
    {
        $payload = $this->newPromotion();
        $this->asAdmin()->postJson(self::URL, $payload)->assertCreated();

        $this->asAdmin()->postJson(self::URL, [...$payload, 'promo_price' => '98'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'key_used');
        $this->asAdmin()->postJson(self::URL, [...$payload, 'idempotency_key' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(9900, SitePromotion::query()->sole()->promo_price_cents);
    }

    public function test_repeating_a_save_that_already_went_through_succeeds_without_a_new_version(): void
    {
        $url = self::URL.'/'.$this->createPromotion()->id;
        $edit = ['promo_price' => '95', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-31', 'lock_version' => 1, 'expected_regular_price_cents' => 12050];

        // Each request is sent twice with the version the admin saw before the first one.
        foreach ([1, 2] as $time) {
            $this->asAdmin()->patchJson($url, $edit)->assertOk()->assertJsonPath('data.lock_version', 2);
        }
        foreach ([1, 2] as $time) {
            $this->asAdmin()->postJson($url.'/disable', ['lock_version' => 2])->assertOk()->assertJsonPath('data.lock_version', 3);
        }
        foreach ([1, 2] as $time) {
            $this->asAdmin()->postJson($url.'/enable', ['lock_version' => 3, 'expected_regular_price_cents' => 12050])
                ->assertOk()->assertJsonPath('data.lock_version', 4);
        }
    }

    /* ----- The regular price changed meanwhile ----- */

    public function test_a_discount_set_for_another_regular_price_is_not_saved(): void
    {
        $payload = $this->newPromotion(['promo_price' => '96,40']);
        $this->saveRegularPrice('test-hifu-face', '200');

        $this->asAdmin()->postJson(self::URL, $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'regular_price_changed')
            ->assertJsonPath('price.price_cents', 20000)
            ->assertJsonPath('item', null);
        $this->assertSame(0, SitePromotion::query()->count());

        $id = $this->createPromotion()->id;
        $this->saveRegularPrice('test-hifu-face', '300');
        $this->asAdmin()->patchJson(self::URL.'/'.$id, ['promo_price' => '150', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-31', 'lock_version' => 1, 'expected_regular_price_cents' => 20000])
            ->assertStatus(409)
            ->assertJsonPath('code', 'regular_price_changed')
            ->assertJsonPath('item.regular_price_cents', 30000);

        // Switching off never depends on the price; switching on does.
        $this->asAdmin()->postJson(self::URL.'/'.$id.'/disable', ['lock_version' => 1])->assertOk();
        $this->asAdmin()->postJson(self::URL.'/'.$id.'/enable', ['lock_version' => 2])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_regular_price_cents');
        $this->asAdmin()->postJson(self::URL.'/'.$id.'/enable', ['lock_version' => 2, 'expected_regular_price_cents' => 20000])
            ->assertStatus(409)
            ->assertJsonPath('code', 'regular_price_changed');
        $this->assertFalse(SitePromotion::query()->sole()->is_enabled);
    }

    public function test_the_lowest_and_highest_prices(): void
    {
        SitePrice::query()->whereKey('test-hifu-face')->update(['price_cents' => 2]);
        $this->createPromotion(['promo_price' => '0,01', 'starts_on' => '2027-03-10']);
        $this->assertSame(1, $this->priceNow('test-hifu-face')['priceCents']);

        SitePrice::query()->whereKey('test-peel-zone')->update(['price_cents' => 99_999_999]);
        $this->createPromotion(['price_id' => 'test-peel-zone', 'promo_price' => '999 999,98', 'starts_on' => '2027-03-10']);
        $this->assertSame(99_999_998, $this->priceNow('test-peel-zone')['priceCents']);

        // Free and one-cent items have no price below them.
        SitePrice::query()->whereKey('test-hifu-hidden')->update(['price_cents' => 1, 'is_hidden' => false]);
        $this->asAdmin()->postJson(self::URL, $this->newPromotion(['price_id' => 'test-hifu-hidden', 'promo_price' => '0,01']))
            ->assertUnprocessable()->assertJsonValidationErrors('promo_price');
    }

    /* ----- Before the migration ----- */

    public function test_without_the_promotions_table_the_editor_answers_503_and_the_site_still_works(): void
    {
        Schema::drop('site_promotions');

        $this->asAdmin()->getJson(self::URL)
            ->assertStatus(503)
            ->assertJsonPath('code', 'site_promotions_unavailable');
        $this->asAdmin()->postJson(self::URL, $this->newPromotion())->assertStatus(503);
        $this->get('/cennik')->assertOk();
        $this->assertSame(12050, $this->priceNow('test-hifu-face')['priceCents']);
    }

    /* ----- Helpers ----- */

    /**
     * Runs $meanwhile once, right after a save has read (locked) the given price item: what another save could
     * have done while this one was waiting for the lock.
     */
    private function whileLockingTheItem(string $priceId, callable $meanwhile): void
    {
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $priceId, $meanwhile): void {
            if ($armed && str_contains($query->sql, 'from "site_prices"') && in_array($priceId, $query->bindings, true)) {
                $armed = false;
                $meanwhile();
            }
        });
    }

    /**
     * The lock of the given price item fails $times times as SQLite does under concurrent writers.
     */
    private function failWhileLockingTheItem(string $priceId, int $times): void
    {
        DB::listen(function (QueryExecuted $query) use (&$times, $priceId): void {
            if ($times > 0 && str_contains($query->sql, 'from "site_prices"') && in_array($priceId, $query->bindings, true)) {
                $times--;
                throw new QueryException('sqlite', $query->sql, $query->bindings, new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
            }
        });
    }

    /**
     * Enabled promotions of an item that hold its place.
     *
     * @return list<int>
     */
    private function openPromotionIds(string $priceId): array
    {
        return SitePromotion::query()->where('price_id', $priceId)->where('is_enabled', true)->whereNotNull('open_slot')
            ->orderBy('id')->pluck('id')->all();
    }

    private function at(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, self::TZ));
    }

    private function asAdmin(): self
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN->value]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newPromotion(array $overrides = []): array
    {
        $priceId = $overrides['price_id'] ?? 'test-hifu-face';

        return [
            'idempotency_key' => (string) Str::uuid(),
            'price_id' => $priceId,
            'promo_price' => '99',
            'expected_regular_price_cents' => SitePrice::query()->find($priceId)?->price_cents ?? 0,
            'starts_on' => '2027-03-20',
            'ends_on' => '2027-03-31',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createPromotion(array $overrides = []): SitePromotion
    {
        $response = $this->asAdmin()->postJson(self::URL, $this->newPromotion($overrides))->assertCreated();

        return SitePromotion::query()->findOrFail($response->json('data.id'));
    }

    private function saveRegularPrice(string $id, string $price): TestResponse
    {
        $item = SitePrice::query()->findOrFail($id);

        return $this->asAdmin()->patchJson('/api/admin/site-prices/'.$id, [
            'label' => $item->label,
            'price' => $price,
            'is_hidden' => $item->is_hidden,
            'lock_version' => $item->lock_version,
        ])->assertOk();
    }

    /**
     * The server-side price of a visible item now, from the current regular price.
     *
     * @return array{regularCents: int, priceCents: int, promotion: ?array<string, mixed>}
     */
    private function priceNow(string $id): array
    {
        $price = SitePrice::query()->findOrFail($id);

        return app(PromotionPricing::class)->forItems(
            [['id' => $id, 'price_cents' => $price->price_cents, 'hidden' => $price->is_hidden]],
            CarbonImmutable::now()
        )[$id];
    }

    /**
     * @return array<string, mixed>
     */
    private function inquiryPayload(int $expectedCents): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'service_id' => 'hifu',
            'price_id' => 'test-hifu-face',
            'expected_price_cents' => $expectedCents,
            'expected_price_label' => 'Testovacia položka',
            'name' => 'Testovacie Meno',
            'phone' => '+421 900 000 001',
            'preferred_date' => null,
            'comment' => null,
        ];
    }
}
