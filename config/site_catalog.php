<?php

/*
|--------------------------------------------------------------------------
| Public service catalog (BeautyZone)
|--------------------------------------------------------------------------
|
| Services and categories of the public site. The price list lives in the
| site_prices table and is edited in the admin ("Услуги и цены").
| Read both only through App\Services\Site\ServiceCatalog, which validates them.
|
| - services: stable `id` (never shown, never changes), URL `slug`, Slovak copy.
|   `summary` is the default short text; a text saved in the admin ("Услуги и
|   цены" → "Описания", table site_service_contents) replaces it on the site.
| - default_description: full text of a service page until one is saved there.
| - categories: group services only; they have no pages of their own.
|   One service may sit in several categories, but it stays one record
|   with one URL.
| - default_prices: the starting price list, copied once into site_prices by
|   its migration (ids kept). Until that migration has run, the site shows
|   this list as before. After it, changing the list does not change the site:
|   edit prices in the admin. Item shape as below; `price_cents` is an integer
|   number of euro cents, optional `hidden` => true keeps an item off the
|   Cenník and the order form. Add only amounts from the confirmed price list.
|   Removing a service here also takes its price items off the site (the rows
|   stay in site_prices and come back if the service returns).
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

    'default_description' => 'Rozsah ošetrenia a odporúčaný postup dohodneme individuálne.',

    // Confirmed price list only. Item shape:
    // ['id' => 'laser-upper-lip', 'service_id' => 'laser-epilation', 'label' => 'Horná pera', 'price_cents' => 2500]
    'default_prices' => [],

];
