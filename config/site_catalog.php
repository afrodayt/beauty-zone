<?php

/*
|--------------------------------------------------------------------------
| Public service catalog and price list (BeautyZone, stage 2)
|--------------------------------------------------------------------------
|
| The single source of public catalog data for this stage: no migrations
| yet. Later it can be replaced by a database table edited from the admin.
| Read it only through App\Services\Site\ServiceCatalog, which validates it.
|
| - services: stable `id` (never shown, never changes), URL `slug`, Slovak copy.
| - categories: group services only; they have no pages of their own.
|   One service may sit in several categories, but it stays one record
|   with one URL.
| - prices: `service_id` points to a service, `price_cents` is an integer
|   number of euro cents. Add only amounts from the confirmed price list;
|   while it is empty the price page shows the "no data" state.
|   Optional `hidden` => true withdraws an item from the Cenník and the
|   order form without deleting it; the order form then rejects it.
|
| Copy is a working draft and needs owner approval: no devices, medical
| promises or client results.
|
*/

return [

    'categories' => [
        [
            'id' => 'epilacia',
            'name' => 'Epilácia',
            'image' => '/images/beautyzone/card-laser-v1.webp',
            'services' => ['laser-epilation'],
        ],
        [
            'id' => 'tvar',
            'name' => 'Tvár',
            'image' => '/images/beautyzone/card-face-v1.webp',
            'services' => ['hifu', 'facial-cleansing', 'peeling', 'vascular-removal'],
        ],
        [
            'id' => 'telo',
            'name' => 'Telo',
            'image' => '/images/beautyzone/card-body-v1.webp',
            'services' => ['endosphere', 'pressotherapy', 'hifu', 'vascular-removal'],
        ],
        [
            'id' => 'obocie-pmu',
            'name' => 'Obočie a permanentný make-up',
            'image' => '/images/beautyzone/card-brow-v1.webp',
            'services' => ['brow-tint-shaping', 'permanent-makeup'],
        ],
    ],

    'services' => [
        [
            'id' => 'laser-epilation',
            'slug' => 'laserova-epilacia',
            'name' => 'Laserová epilácia',
            'summary' => 'Ošetrenie zamerané na redukciu nežiaduceho ochlpenia.',
        ],
        [
            'id' => 'hifu',
            'slug' => 'hifu-lifting',
            'name' => 'HIFU lifting',
            'summary' => 'Ošetrenie fokusovaným ultrazvukom pre oblasť tváre aj tela.',
        ],
        [
            'id' => 'facial-cleansing',
            'slug' => 'cistenie-pleti',
            'name' => 'Čistenie pleti',
            'summary' => 'Starostlivosť zameraná na dôkladné vyčistenie pleti.',
        ],
        [
            'id' => 'peeling',
            'slug' => 'peelingy',
            'name' => 'Peelingy',
            'summary' => 'Ošetrenie pleti s použitím peelingu.',
        ],
        [
            'id' => 'vascular-removal',
            'slug' => 'odstranenie-cievok',
            'name' => 'Odstránenie cievok',
            'summary' => 'Ošetrenie viditeľných cievok a žiliek na tvári a tele.',
        ],
        [
            'id' => 'endosphere',
            'slug' => 'endosfera',
            'name' => 'Endosféra',
            'summary' => 'Ošetrenie tela metódou endosféry.',
        ],
        [
            'id' => 'pressotherapy',
            'slug' => 'presoterapia',
            'name' => 'Presoterapia',
            'summary' => 'Ošetrenie tela tlakovou masážou.',
        ],
        [
            'id' => 'brow-tint-shaping',
            'slug' => 'farbenie-a-uprava-obocia',
            'name' => 'Farbenie a úprava obočia',
            'summary' => 'Farbenie obočia a úprava jeho tvaru.',
        ],
        [
            'id' => 'permanent-makeup',
            'slug' => 'permanentny-make-up',
            'name' => 'Permanentný make-up',
            'summary' => 'Permanentný make-up s postupom dohodnutým na konzultácii.',
        ],
    ],

    // Confirmed price list only. Item shape:
    // ['id' => 'laser-upper-lip', 'service_id' => 'laser-epilation', 'label' => 'Horná pera', 'price_cents' => 2500]
    'prices' => [],

];
