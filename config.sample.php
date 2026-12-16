<?php
// Kopieer dit bestand naar config.php en vul je eigen gratis Google API-sleutel in.
// Zonder sleutel werkt de Lighthouse-check vaak niet, omdat de anonieme limiet van Google snel op is.
// Sleutel aanmaken: https://developers.google.com/speed/docs/insights/v5/get-started > "Get a Key".
return [
    'pagespeed_key' => '',
    // Gratis Wordfence Intelligence-sleutel (wordfence.com > account > Integrations).
    // Hiermee worden WordPress, plugins en thema's vergeleken met bekende lekken (CVE's).
    'wordfence_key' => '',
    // Wachtwoord voor de tool. Leeg = geen login (prima lokaal, NIET online).
    'password' => '',
    // Database. Leeg laten = lokaal SQLite-bestand in storage/ (geen installatie nodig).
    // Online vult de deploy dit in uit de GitHub-secrets DB_HOST, DB_NAME, DB_USER, DB_PASSWORD.
    'db' => [
        'host' => '',
        'name' => '',
        'user' => '',
        'password' => '',
        'port' => '',
    ],
];
