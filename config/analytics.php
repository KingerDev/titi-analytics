<?php

return [
    'username' => env('ANALYTICS_USERNAME', 'admin'),
    'password' => env('ANALYTICS_PASSWORD', 'admin123'),
    'notify_email' => env('ANALYTICS_NOTIFY_EMAIL', null),

    // Interné/testovacie účty vylúčené z analytiky
    'excluded_customer_ids' => [2, 8169, 14595, 12453, 32, 12, 8147, 8150],

    // Kurz na prepočet nákladov OpenAI (USD) na eurá – stránka AI vo vyhľadávaní
    'usd_eur' => (float) env('ANALYTICS_USD_EUR', 0.86),

    // SEO kontrola: web e-shopu, stará doména, ktorá naň má presmerovať, a veľkosť vzorky
    // kategórií a produktov zo sitemapy (produkcia zle znáša veľa dopytov naraz)
    'eshop_url' => env('ANALYTICS_ESHOP_URL', 'https://titi.shopweb.sk'),
    'eshop_old_domain' => env('ANALYTICS_ESHOP_OLD_DOMAIN', 'https://titi.sk/'),
    'seo_sample' => (int) env('ANALYTICS_SEO_SAMPLE', 10),
];
