<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Indexing opens only with an explicit APP_ENV=production. Each case is a new PHP process: the environment
 * is read while the application starts, so changing it in a running test would miss Laravel's default.
 */
class SeoEnvironmentTest extends TestCase
{
    // Relative: Laravel takes a Windows drive path for a relative one.
    private const CONFIG_CACHE = 'storage/framework/cache/seo-environment-test.php';

    protected function tearDown(): void
    {
        @unlink(base_path(self::CONFIG_CACHE));

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string|false, 1: string|false|null, 2: bool}>
     */
    public static function environments(): iterable
    {
        // APP_ENV of the request, APP_ENV of config:cache (null: no config cache), open.
        yield 'missing' => [false, null, false];
        yield 'empty' => ['', null, false];
        yield 'local' => ['local', null, false];
        yield 'staging' => ['staging', null, false];
        yield 'production' => ['production', null, true];
        yield 'missing, cached config' => [false, false, false];
        yield 'staging, cached config' => ['staging', 'staging', false];
        yield 'production, cached config' => ['production', 'production', true];
        yield 'production after a config cache built without it' => ['production', false, false];
    }

    #[DataProvider('environments')]
    public function test_only_an_explicit_production_is_open(string|false $environment, string|false|null $cachedWith, bool $open): void
    {
        if ($cachedWith !== null) {
            $this->start($cachedWith, 'cache');
        }
        $result = json_decode($this->start($environment, 'requests'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($cachedWith !== null, $result['cached']);
        $robots = $result['answers']['/robots.txt'];
        $sitemap = $result['answers']['/sitemap.xml'];
        $this->assertSame(200, $robots['status']);

        if ($open) {
            $this->assertSame("User-agent: *\nDisallow:\n\nSitemap: https://www.salon-skuska.sk/sitemap.xml\n", $robots['body']);
            $this->assertNull($robots['robots']);
            $this->assertSame(200, $sitemap['status']);
            $this->assertStringContainsString('<loc>https://www.salon-skuska.sk/sluzby</loc>', $sitemap['body']);
        } else {
            $this->assertSame("User-agent: *\nDisallow: /\n", $robots['body']);
            $this->assertSame('noindex, nofollow', $robots['robots']);
            $this->assertSame(404, $sitemap['status']);
        }
        $this->assertSame(
            ['status' => 404, 'robots' => 'noindex, nofollow', 'body' => null],
            $result['answers']['/sluzby/neexistuje'],
        );
    }

    private function start(string|false $environment, string $mode): string
    {
        $process = new Process([PHP_BINARY, base_path('tests/Support/seo-cold-start.php'), $mode], base_path(), [
            // false removes the variable that PHPUnit has set.
            'APP_ENV' => $environment,
            'APP_KEY' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'APP_DEBUG' => 'false',
            'APP_CONFIG_CACHE' => self::CONFIG_CACHE,
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'null',
            'SEO_INDEXING_ENABLED' => 'true',
            'SEO_CANONICAL_ORIGIN' => 'https://www.salon-skuska.sk',
        ]);
        $process->setTimeout(60)->mustRun();

        return $process->getOutput();
    }
}
