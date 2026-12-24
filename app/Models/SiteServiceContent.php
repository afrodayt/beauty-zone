<?php

namespace App\Models;

use App\Services\Site\ServiceCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Public texts of one site service, laid over the texts from config/site_catalog.php.
 * The primary key is the stable service id of the catalog. Unrelated to App\Models\Service,
 * which serves internal visits.
 *
 * Only the texts can be overridden: ids, slugs, names and categories always come from the config.
 */
class SiteServiceContent extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'service_id';

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'service_id',
        'summary',
        'description',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'lock_version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lock_version' => 'int',
        ];
    }

    /**
     * Whether the site_service_contents migration has run. Until then the site shows the config texts
     * and the admin editor is unavailable. Any other database error is not hidden.
     */
    public static function tableExists(): bool
    {
        $model = new self;

        return Schema::connection($model->getConnectionName())->hasTable($model->getTable());
    }

    /**
     * The catalog config with the saved short texts in place of the default ones.
     * A missing or unusable saved text keeps the default; rows of unknown services are ignored.
     *
     * @param  array<string, mixed>  $config  config/site_catalog.php
     * @return array<string, mixed>
     */
    public static function overlay(array $config): array
    {
        if (! is_array($config['services'] ?? null) || ! self::tableExists()) {
            return $config;
        }

        $summaries = self::query()->whereNotNull('summary')->pluck('summary', 'service_id');

        foreach ($config['services'] as $index => $service) {
            $summary = is_string($service['id'] ?? null) ? $summaries->get($service['id']) : null;

            if (is_string($summary) && trim($summary) !== '' && mb_strlen($summary) <= ServiceCatalog::TEXT_MAX) {
                $config['services'][$index]['summary'] = $summary;
            }
        }

        return $config;
    }

    /**
     * Full text for the service page: the saved one or the default. Plain text, blank lines separate paragraphs.
     */
    public static function descriptionFor(string $serviceId): string
    {
        $saved = self::tableExists() ? self::query()->whereKey($serviceId)->value('description') : null;

        return is_string($saved) && trim($saved) !== '' ? $saved : self::defaultDescription();
    }

    public static function defaultDescription(): string
    {
        return (string) config('site_catalog.default_description', '');
    }
}
