<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A contact request from the public order form. Not a booking: the visit is agreed by phone.
 */
class SiteInquiry extends Model
{
    /**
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
            'preferred_date' => 'date:Y-m-d',
        ];
    }
}
