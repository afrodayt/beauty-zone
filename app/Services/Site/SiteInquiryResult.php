<?php

namespace App\Services\Site;

use App\Models\SiteInquiry;

final class SiteInquiryResult
{
    public function __construct(
        public readonly SiteInquiry $inquiry,
        // True when the same attempt had already been saved and nothing new was written.
        public readonly bool $replayed,
    ) {}
}
