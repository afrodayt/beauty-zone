<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * A public price list item (Cenník and the order form). The primary key is the public item id;
 * it never changes, because site inquiries and links refer to it.
 *
 * Read it on the public site only through App\Services\Site\ServiceCatalog.
 */
class SitePrice extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'service_id',
        'label',
        'price_cents',
        'is_hidden',
        'sort_order',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_hidden' => false,
        'sort_order' => 0,
        'lock_version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_cents' => 'int',
            'is_hidden' => 'bool',
            'sort_order' => 'int',
            'lock_version' => 'int',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Whether the site_prices migration has run on this database. Until then the site keeps the
     * price list from the config and the admin editor is unavailable. Only the table's existence is
     * checked: any other database error is not hidden.
     */
    public static function tableExists(): bool
    {
        $model = new self;

        return Schema::connection($model->getConnectionName())->hasTable($model->getTable());
    }

    /**
     * Items of the given catalog services in display order, in the shape ServiceCatalog expects.
     * Rows of a service that was removed from the config are left out instead of breaking the site.
     *
     * With $lockId only that item is read, and it is locked against admin saves of its price, visibility and
     * promotions (they all lock the item first) until the caller's transaction ends.
     *
     * @param  list<string>  $serviceIds
     * @return list<array{id: string, service_id: string, label: string, price_cents: int, hidden: bool}>
     */
    public static function catalogRows(array $serviceIds, ?string $lockId = null): array
    {
        return self::query()
            ->whereIn('service_id', $serviceIds)
            ->when($lockId !== null, static fn (Builder $query) => $query->whereKey($lockId)->sharedLock())
            ->ordered()
            ->get(['id', 'service_id', 'label', 'price_cents', 'is_hidden'])
            ->map(static fn (self $price): array => [
                'id' => $price->id,
                'service_id' => $price->service_id,
                'label' => $price->label,
                'price_cents' => $price->price_cents,
                'hidden' => $price->is_hidden,
            ])
            ->all();
    }
}
