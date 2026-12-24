<?php

namespace App\Models;

use App\Services\Site\PromotionPeriod;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * A promotion of one public price item ("Акции" in the admin). See the site_promotions migration.
 *
 * Its effective price is computed only by App\Services\Site\PromotionPricing.
 *
 * @property int $id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property string $price_id
 * @property int $promo_price_cents
 * @property string $starts_on
 * @property string $ends_on
 * @property bool $is_enabled
 * @property int|null $open_slot
 * @property int $lock_version
 */
class SitePromotion extends Model
{
    // Value of open_slot while the promotion holds its item's only place (see the migration).
    public const SLOT = 1;

    public const DISABLED = 'disabled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'idempotency_key',
        'request_hash',
        'price_id',
        'promo_price_cents',
        'starts_on',
        'ends_on',
        'is_enabled',
        'open_slot',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_enabled' => true,
        'lock_version' => 1,
    ];

    /**
     * Dates stay plain "Y-m-d" strings: they are salon-local days, not moments, and must not be shifted
     * by any time zone conversion.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'promo_price_cents' => 'int',
            'is_enabled' => 'bool',
            'open_slot' => 'int',
            'lock_version' => 'int',
        ];
    }

    /**
     * @return BelongsTo<SitePrice, $this>
     */
    public function price(): BelongsTo
    {
        return $this->belongsTo(SitePrice::class, 'price_id');
    }

    public function period(): PromotionPeriod
    {
        return PromotionPeriod::fromDates($this->dateString('starts_on'), $this->dateString('ends_on'));
    }

    /**
     * scheduled, active, ended (by the salon's clock) or disabled (switched off by an admin).
     */
    public function stateAt(CarbonInterface $at): string
    {
        return $this->is_enabled ? $this->period()->stateAt($at) : self::DISABLED;
    }

    /**
     * Whether the site_promotions migration has run on this database.
     */
    public static function tableExists(): bool
    {
        $model = new self;

        return Schema::connection($model->getConnectionName())->hasTable($model->getTable());
    }

    // Some drivers return a date column as "Y-m-d 00:00:00".
    private function dateString(string $key): string
    {
        return substr((string) $this->getAttribute($key), 0, 10);
    }
}
