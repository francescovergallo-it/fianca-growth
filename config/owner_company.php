<?php

/*
|--------------------------------------------------------------------------
| Studio che eroga il servizio
|--------------------------------------------------------------------------
|
| Il soggetto che intrattiene il rapporto con il cliente finale: intesta i
| documenti, fattura la consulenza, è titolare del trattamento dei dati dei
| clienti. Oggi P.A.N. Srls.
|
| NON è il titolare del software, che è un soggetto distinto e si configura
| in config/fianca.php -> software_owner: lo stesso prodotto servirà più
| studi, e questo file è ciò che cambia da studio a studio.
|
*/

return [
    'display_name' => env('OWNER_COMPANY_NAME', 'P.A.N. Srls'),
    // Sottotitolo e amministratore compaiono in testa ai PDF. Erano scritti
    // nel codice del report interventi: ora cambiano da studio a studio.
    'subtitle' => env('OWNER_COMPANY_SUBTITLE', ''),
    'admin_name' => env('OWNER_COMPANY_ADMIN_NAME', ''),
    'address' => env('OWNER_COMPANY_ADDRESS', ''),
    'city' => env('OWNER_COMPANY_CITY', ''),
    'province' => env('OWNER_COMPANY_PROVINCE', ''),
    'vat_number' => env('OWNER_COMPANY_VAT', ''),
    'rea_number' => env('OWNER_COMPANY_REA', ''),
    'pec' => env('OWNER_COMPANY_PEC', ''),
    'email' => env('OWNER_COMPANY_EMAIL', ''),
    'sdi_code' => env('OWNER_COMPANY_SDI', ''),
    'website_url' => env('OWNER_COMPANY_WEBSITE', ''),
    'personal_website_url' => env('OWNER_PERSONAL_WEBSITE', ''),
];
