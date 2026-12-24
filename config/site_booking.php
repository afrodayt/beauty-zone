<?php

return [
    // Candidate assumption for a legacy master with unrestricted hours only.
    // Configure the salon's actual public hours before activating the calendar.
    'unrestricted_start' => env('SITE_BOOKING_UNRESTRICTED_START', '09:00'),
    'unrestricted_end' => env('SITE_BOOKING_UNRESTRICTED_END', '18:00'),
    // These known apparatus services must have a real required device configured.
    'required_device_services' => ['laser-epilation', 'endosphere'],
];
