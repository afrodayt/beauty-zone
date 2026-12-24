<?php

namespace App\Models;

use App\Enums\InquiryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A contact request from the public order form. Not a booking: the visit is agreed by phone.
 */
class SiteInquiry extends Model
{
    /**
     * What the public form fills in. status and visit_id are set only by App\Services\Admin\InquiryService.
     *
     * @var list<string>
     */
    protected $fillable = [
        'idempotency_key',
        'request_hash',
        'service_id',
        'service_name',
        'price_id',
        'price_label',
        'price_cents',
        'regular_price_cents',
        'name',
        'phone',
        'preferred_date',
        'comment',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_cents' => 'int',
            'regular_price_cents' => 'int',
            'preferred_date' => 'date:Y-m-d',
            'status' => InquiryStatus::class,
            'visit_id' => 'int',
        ];
    }

    /**
     * The visit made from this inquiry, also after it was deleted.
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class)->withTrashed();
    }
}
