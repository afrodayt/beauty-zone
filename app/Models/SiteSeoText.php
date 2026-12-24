<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Title and description of one public page saved in the admin, laid over the defaults of
 * App\Services\Site\SeoPages. The primary key is the page key.
 */
class SiteSeoText extends Model
{
    // Column sizes of the migration. Search engines show less; the editor recommends shorter texts.
    public const TITLE_MAX = 100;

    public const DESCRIPTION_MAX = 300;

    public $incrementing = false;

    protected $primaryKey = 'page';

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'page',
        'title',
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
     * Whether the site_seo_texts migration has run. Any other database error is not hidden.
     */
    public static function tableExists(): bool
    {
        $model = new self;

        return Schema::connection($model->getConnectionName())->hasTable($model->getTable());
    }
}
