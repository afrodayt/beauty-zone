<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SiteSeoText;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Page titles and descriptions edited in the admin ("Услуги и цены" → "SEO"). Synthetic data only.
 */
class AdminSiteSeoTextTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/site-seo-texts';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_only_admins_can_read_and_save(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL.'/home', $this->payload())->assertUnauthorized();

        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER->value]));
        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL.'/home', $this->payload())->assertForbidden();

        $this->assertSame(0, SiteSeoText::query()->count());
    }

    public function test_the_editor_lists_every_public_page_with_its_defaults(): void
    {
        $response = $this->asAdmin()->getJson(self::URL)->assertOk()
            ->assertJsonPath('limits', ['title' => 100, 'description' => 300])
            ->assertJsonPath('indexing', ['origin' => null, 'blocked_by' => 'environment']);

        $services = array_map(fn (string $id): string => 'service-'.$id, array_column(config('site_catalog.services'), 'id'));
        $this->assertSame(['home', 'services', 'pricing', 'inquiry', 'shop', ...$services], array_column($response->json('pages'), 'id'));
        $this->assertSame([
            'id' => 'service-hifu',
            'name' => 'HIFU lifting',
            'url' => '/sluzby/hifu-lifting',
            'default_title' => 'HIFU lifting | Beauty Zone Poprad',
            'default_description' => 'Ošetrenie fokusovaným ultrazvukom pre oblasť tváre aj tela.',
            'title' => null,
            'description' => null,
            'lock_version' => 0,
            'updated_at' => null,
        ], collect($response->json('pages'))->firstWhere('id', 'service-hifu'));
    }

    public function test_every_listed_page_shows_its_saved_texts(): void
    {
        foreach ($this->asAdmin()->getJson(self::URL)->json('pages') as $page) {
            $this->save($page['id'], ['title' => 'Názov '.$page['id'], 'description' => 'Popis '.$page['id']])->assertOk();
            $this->get($page['url'])->assertOk()
                ->assertSee('<title>Názov '.$page['id'].'</title>', false)
                ->assertSee('<meta name="description" content="Popis '.$page['id'].'">', false);
        }
    }

    public function test_an_empty_text_returns_the_default_and_spacing_is_cleaned(): void
    {
        $this->save('home', ['title' => "  Prvý\r\n\u{00A0} názov\u{200B} ", 'description' => 'Popis'])->assertOk()
            ->assertJsonPath('data.title', 'Prvý názov');

        $this->save('home', ['title' => " \u{00A0}\u{200B}\n", 'description' => null, 'lock_version' => 1])->assertOk()
            ->assertJsonPath('data.title', null)
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.lock_version', 2);
        $this->get('/')->assertSee('<title>Beauty Zone Poprad | Estetická starostlivosť o tvár a telo</title>', false);
    }

    public function test_a_zero_is_a_text_not_an_empty_field(): void
    {
        $this->save('home', ['title' => '0', 'description' => ' 0 '])->assertOk()
            ->assertJsonPath('data.title', '0')
            ->assertJsonPath('data.description', '0');

        $saved = collect($this->asAdmin()->getJson(self::URL)->json('pages'))->firstWhere('id', 'home');
        $this->assertSame(['0', '0'], [$saved['title'], $saved['description']]);
        $this->get('/')->assertSee('<title>0</title>', false)->assertSee('<meta name="description" content="0">', false);
    }

    public function test_an_outdated_save_is_refused_and_returns_the_current_text(): void
    {
        $this->save('home', ['title' => 'Prvý'])->assertOk();
        // Two editors opened before the first save, then one based on an older version.
        $this->save('home', ['title' => 'Druhý'])->assertStatus(409)
            ->assertJsonPath('code', 'stale')
            ->assertJsonPath('item.title', 'Prvý')
            ->assertJsonPath('item.lock_version', 1);
        $this->save('home', ['title' => 'Tretí', 'lock_version' => 1])->assertOk();
        $this->save('home', ['title' => 'Štvrtý', 'lock_version' => 1])->assertStatus(409);

        $this->assertSame('Tretí', SiteSeoText::query()->sole()->title);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'title too long' => [['title' => str_repeat('á', 101)], 'title'];
        yield 'title not a string' => [['title' => ['x']], 'title'];
        yield 'description too long' => [['description' => str_repeat('á', 301)], 'description'];
        yield 'negative version' => [['lock_version' => -1], 'lock_version'];
        yield 'no version' => [['lock_version' => null], 'lock_version'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function test_it_rejects_invalid_texts(array $overrides, string $field): void
    {
        $this->save('home', $overrides)->assertUnprocessable()->assertJsonValidationErrors([$field]);
        $this->assertSame(0, SiteSeoText::query()->count());
    }

    public function test_a_missing_field_or_unknown_page_saves_nothing(): void
    {
        $this->asAdmin()->patchJson(self::URL.'/home', ['title' => 'x', 'lock_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['description']);
        $this->asAdmin()->patch(self::URL.'/home', $this->payload(['title' => "\xFF"]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title']);
        $this->save('admin', [])->assertNotFound();
        $this->save('hifu', [])->assertNotFound();

        $this->assertSame(0, SiteSeoText::query()->count());
    }

    public function test_the_longest_allowed_texts_are_saved_and_shown(): void
    {
        $this->save('home', ['title' => str_repeat('á', 100), 'description' => str_repeat('á', 300)])->assertOk();
        $this->get('/')->assertSee('<title>'.str_repeat('á', 100).'</title>', false);
    }

    public function test_before_the_migration_the_editor_is_unavailable_and_the_migration_can_be_repeated(): void
    {
        $migration = require database_path('migrations/2026_12_24_170000_create_site_seo_texts_table.php');
        $migration->down();

        $this->asAdmin()->getJson(self::URL)->assertStatus(503)->assertJsonPath('code', 'site_seo_texts_unavailable');
        $this->save('home', [])->assertStatus(503);
        $this->get('/')->assertOk();

        $migration->up();
        $this->assertTrue(Schema::hasTable('site_seo_texts'));
        $this->save('home', [])->assertOk();
    }

    private function asAdmin(): static
    {
        return $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN->value]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function save(string $page, array $overrides): TestResponse
    {
        return $this->asAdmin()->patchJson(self::URL.'/'.$page, $this->payload($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return ['title' => 'Testovací názov', 'description' => null, 'lock_version' => 0, ...$overrides];
    }
}
