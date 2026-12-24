<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Service;
use App\Models\SiteServiceContent;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Public service texts edited in the admin ("Услуги и цены" → "Описания"). Synthetic data only,
 * isolated SQLite in-memory database (phpunit.xml).
 */
class AdminSiteServiceContentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/site-service-contents';

    private const DEFAULT_SUMMARY = 'Ošetrenie fokusovaným ultrazvukom pre oblasť tváre aj tela.';

    private const DEFAULT_DESCRIPTION = 'Rozsah ošetrenia a odporúčaný postup dohodneme individuálne.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_only_admins_can_read_and_save(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL.'/hifu', $this->payload())->assertUnauthorized();

        $this->actingAs($this->user(UserRole::MASTER));
        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL.'/hifu', $this->payload())->assertForbidden();

        $this->assertSame(0, SiteServiceContent::query()->count());
    }

    public function test_the_admin_gets_every_catalog_service_with_default_texts(): void
    {
        $response = $this->asAdmin()->getJson(self::URL)->assertOk();

        $this->assertSame(array_column(config('site_catalog.services'), 'id'), array_column($response->json('services'), 'id'));
        $this->assertSame([
            'id' => 'hifu',
            'name' => 'HIFU lifting',
            'url' => '/sluzby/hifu-lifting',
            'default_summary' => self::DEFAULT_SUMMARY,
            'default_description' => self::DEFAULT_DESCRIPTION,
            'summary' => null,
            'description' => null,
            'lock_version' => 0,
            'updated_at' => null,
        ], collect($response->json('services'))->firstWhere('id', 'hifu'));
    }

    public function test_without_saved_texts_the_site_shows_the_default_ones(): void
    {
        $data = $this->pageData($this->get('/sluzby/hifu-lifting'));

        $this->assertSame(self::DEFAULT_SUMMARY, $this->publicService($data, 'hifu')['summary']);
        $this->assertSame(self::DEFAULT_DESCRIPTION, $data['serviceDescription']);
    }

    public function test_saved_texts_are_shown_on_the_site_and_nothing_else_changes(): void
    {
        $before = $this->pageData($this->get('/sluzby/hifu-lifting'))['catalog'];

        $this->save('hifu', ['summary' => 'Nový krátky text.', 'description' => "Prvý odsek.\n\nDruhý odsek.\nNový riadok."])
            ->assertOk()
            ->assertJsonPath('data.summary', 'Nový krátky text.')
            ->assertJsonPath('data.lock_version', 1);

        $response = $this->get('/sluzby/hifu-lifting');
        $response->assertSee('<meta name="description" content="Nový krátky text.">', false);
        $data = $this->pageData($response);
        $this->assertSame("Prvý odsek.\n\nDruhý odsek.\nNový riadok.", $data['serviceDescription']);

        // Only this service's summary differs: ids, slugs, URLs, names, categories and other services are the same.
        $expected = $before;
        foreach ($expected['services'] as $index => $service) {
            if ($service['id'] === 'hifu') {
                $expected['services'][$index]['summary'] = 'Nový krátky text.';
            }
        }
        $this->assertSame($expected, $data['catalog']);
        $this->assertSame($expected, $this->pageData($this->get('/sluzby'))['catalog']);
        $this->assertSame($expected, $this->pageData($this->get('/objednavka?sluzba=hifu-lifting'))['catalog']);
        $this->assertSame(self::DEFAULT_DESCRIPTION, $this->pageData($this->get('/sluzby/peelingy'))['serviceDescription']);

        // Internal services for visits are a different table.
        $this->assertSame(0, Service::query()->count());
    }

    public function test_an_empty_or_default_text_returns_the_default(): void
    {
        $this->save('hifu', ['summary' => 'Dočasný text.', 'description' => 'Dočasný opis.'])->assertOk();

        $this->save('hifu', ['summary' => '  ', 'description' => self::DEFAULT_DESCRIPTION, 'lock_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.summary', null)
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.lock_version', 2);

        $data = $this->pageData($this->get('/sluzby/hifu-lifting'));
        $this->assertSame(self::DEFAULT_SUMMARY, $this->publicService($data, 'hifu')['summary']);
        $this->assertSame(self::DEFAULT_DESCRIPTION, $data['serviceDescription']);
    }

    public function test_line_breaks_are_normalized(): void
    {
        $this->save('hifu', ['summary' => "Prvá\r\nčasť", 'description' => "A  \r\n\r\n\r\n\r\nB\rC"])
            ->assertOk()
            ->assertJsonPath('data.summary', 'Prvá časť')
            ->assertJsonPath('data.description', "A\n\nB\nC");
    }

    public function test_markup_is_never_sent_to_the_page_as_html(): void
    {
        $html = '"><script>alert(1)</script></script><img src=x onerror=alert(2)>';
        $this->save('hifu', ['summary' => $html, 'description' => $html])->assertOk();

        foreach (['/sluzby', '/sluzby/hifu-lifting'] as $url) {
            $response = $this->get($url)->assertOk();
            $response->assertDontSee('<script>alert(1)', false);
            $response->assertDontSee('<img src=x', false);
        }
        // The text itself is kept as typed; the page shows it as text.
        $this->assertSame($html, $this->pageData($this->get('/sluzby/hifu-lifting'))['serviceDescription']);
    }

    public function test_an_outdated_save_is_refused_and_returns_the_current_text(): void
    {
        $this->save('hifu', ['summary' => 'Prvý.'])->assertOk();

        // Both editors were opened before the first save; then one is based on version 1, already replaced.
        $this->save('hifu', ['summary' => 'Druhý.'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.summary', 'Prvý.')
            ->assertJsonPath('item.lock_version', 1);

        $this->save('hifu', ['summary' => 'Tretí.', 'lock_version' => 1])->assertOk();
        $this->save('hifu', ['summary' => 'Štvrtý.', 'lock_version' => 1])->assertStatus(409);

        $this->assertSame('Tretí.', SiteServiceContent::query()->sole()->summary);
    }

    public function test_saving_the_current_text_fences_a_timed_out_write_even_when_unchanged(): void
    {
        $base = ['summary' => self::DEFAULT_SUMMARY, 'description' => self::DEFAULT_DESCRIPTION];

        // First save can fence an earlier request even if both texts use their defaults.
        $this->save('hifu', $base)->assertOk()->assertJsonPath('data.lock_version', 1);
        $this->save('hifu', ['summary' => 'Delayed first write.'])->assertStatus(409);

        // A later save must still advance the version when neither text has changed.
        $this->save('hifu', [...$base, 'lock_version' => 1])->assertOk()->assertJsonPath('data.lock_version', 2);
        $this->save('hifu', ['summary' => 'Delayed later write.', 'lock_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('item.lock_version', 2);

        $data = $this->pageData($this->get('/sluzby/hifu-lifting'));
        $this->assertSame(self::DEFAULT_SUMMARY, $this->publicService($data, 'hifu')['summary']);
        $this->assertSame(self::DEFAULT_DESCRIPTION, $data['serviceDescription']);
    }

    public function test_after_a_conflict_the_retry_keeps_both_admins_edits(): void
    {
        $this->save('hifu', ['summary' => 'Základ.', 'description' => 'Základný opis.'])->assertOk();
        $this->save('hifu', ['summary' => 'Základ.', 'description' => 'Cudzí opis.', 'lock_version' => 1])->assertOk();

        // The second admin edited the other field from version 1: refused whole, with everything needed to merge.
        $stale = $this->save('hifu', ['summary' => 'Môj text.', 'description' => 'Základný opis.', 'lock_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('item.summary', 'Základ.')
            ->assertJsonPath('item.description', 'Cudzí opis.');

        $this->save('hifu', [
            'summary' => 'Môj text.',
            'description' => $stale->json('item.description'),
            'lock_version' => $stale->json('item.lock_version'),
        ])->assertOk()->assertJsonPath('data.lock_version', 3);

        $saved = SiteServiceContent::query()->sole();
        $this->assertSame(['Môj text.', 'Cudzí opis.'], [$saved->summary, $saved->description]);
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function savedVersions(): iterable
    {
        yield 'first save' => [0];
        yield 'later save' => [1];
    }

    #[DataProvider('savedVersions')]
    public function test_the_answer_is_the_own_save_even_if_another_admin_saves_right_after(int $version): void
    {
        if ($version > 0) {
            SiteServiceContent::query()->create(['service_id' => 'hifu', 'summary' => 'Pôvodný.']);
        }

        // Another admin saves at the first moment the database lets them: when the written row is no
        // longer held by an open transaction (level 1 is the one RefreshDatabase wraps the test in).
        $written = $intruded = false;
        $intrude = function () use (&$written, &$intruded): void {
            if (! $written || $intruded || DB::transactionLevel() > 1) {
                return;
            }
            $intruded = true;
            DB::table('site_service_contents')->where('service_id', 'hifu')
                ->update(['summary' => 'Cudzí.', 'lock_version' => DB::raw('lock_version + 1')]);
        };
        DB::listen(function (QueryExecuted $query) use (&$written, $intrude): void {
            if (preg_match('/^(insert into|update) "site_service_contents"/', $query->sql) === 1) {
                $written = true;
            }
            $intrude();
        });
        Event::listen(TransactionCommitted::class, $intrude);

        $this->save('hifu', ['summary' => 'Môj.', 'lock_version' => $version])
            ->assertOk()
            ->assertJsonPath('data.summary', 'Môj.')
            ->assertJsonPath('data.lock_version', $version + 1);

        $this->assertTrue($intruded);
        $this->assertSame('Cudzí.', SiteServiceContent::query()->sole()->summary);

        // The next save from this answer is refused instead of silently replacing the other admin's text.
        $this->save('hifu', ['summary' => 'Môj druhý.', 'lock_version' => $version + 1])
            ->assertStatus(409)
            ->assertJsonPath('item.summary', 'Cudzí.');
    }

    public function test_a_save_refused_with_503_can_be_repeated_unchanged(): void
    {
        Schema::drop('site_service_contents');
        $this->save('hifu', ['summary' => 'Môj text.'])->assertStatus(503);

        (require database_path('migrations/2026_12_22_120000_create_site_service_contents_table.php'))->up();

        $this->save('hifu', ['summary' => 'Môj text.'])->assertOk()->assertJsonPath('data.summary', 'Môj text.');
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'summary too long' => [['summary' => str_repeat('á', 256)], 'summary'];
        yield 'summary not a string' => [['summary' => ['x']], 'summary'];
        yield 'description too long' => [['description' => str_repeat('á', 5001)], 'description'];
        yield 'negative version' => [['lock_version' => -1], 'lock_version'];
        yield 'no version' => [['lock_version' => null], 'lock_version'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function test_it_rejects_invalid_texts(array $overrides, string $field): void
    {
        $this->save('hifu', $overrides)->assertUnprocessable()->assertJsonValidationErrors([$field]);

        $this->assertSame(0, SiteServiceContent::query()->count());
    }

    public function test_a_missing_field_does_not_reset_a_text(): void
    {
        $this->asAdmin()->patchJson(self::URL.'/hifu', ['summary' => 'Text.', 'lock_version' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['description']);
    }

    public function test_texts_of_the_longest_allowed_length_are_saved(): void
    {
        $this->save('hifu', ['summary' => str_repeat('á', 255), 'description' => str_repeat('á', 5000)])->assertOk();

        $this->get('/sluzby/hifu-lifting')->assertOk();
    }

    public function test_an_unknown_service_is_not_created(): void
    {
        $this->save('new-service', [])->assertNotFound();

        $this->assertSame(0, SiteServiceContent::query()->count());
    }

    public function test_unusable_or_foreign_rows_do_not_break_the_site(): void
    {
        SiteServiceContent::query()->create(['service_id' => 'hifu', 'summary' => ' ', 'description' => ' ']);
        SiteServiceContent::query()->create(['service_id' => 'removed-service', 'summary' => 'Starý text.']);

        $data = $this->pageData($this->get('/sluzby/hifu-lifting'));

        $this->assertCount(9, $data['catalog']['services']);
        $this->assertSame(self::DEFAULT_SUMMARY, $this->publicService($data, 'hifu')['summary']);
        $this->assertSame(self::DEFAULT_DESCRIPTION, $data['serviceDescription']);
    }

    public function test_before_the_migration_the_site_works_and_the_editor_is_unavailable(): void
    {
        Schema::drop('site_service_contents');

        $data = $this->pageData($this->get('/sluzby/hifu-lifting'));
        $this->assertSame(self::DEFAULT_SUMMARY, $this->publicService($data, 'hifu')['summary']);
        $this->assertSame(self::DEFAULT_DESCRIPTION, $data['serviceDescription']);

        $this->asAdmin()->getJson(self::URL)
            ->assertStatus(503)
            ->assertJsonPath('code', 'site_service_contents_unavailable');
        $this->save('hifu', [])->assertStatus(503);
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->user(UserRole::ADMIN));
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role->value]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function save(string $serviceId, array $overrides): TestResponse
    {
        return $this->asAdmin()->patchJson(self::URL.'/'.$serviceId, $this->payload($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return ['summary' => 'Testovací text.', 'description' => null, 'lock_version' => 0, ...$overrides];
    }

    /**
     * @param  array<string, mixed>  $pageData
     * @return array<string, mixed>
     */
    private function publicService(array $pageData, string $id): array
    {
        return array_column($pageData['catalog']['services'], null, 'id')[$id];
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
