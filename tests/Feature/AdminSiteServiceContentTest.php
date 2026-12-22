<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Service;
use App\Models\SiteServiceContent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
