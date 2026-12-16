<?php
// Kopieer dit bestand naar config.php en vul je eigen gratis Google API-sleutel in.
// Zonder sleutel werkt de Lighthouse-check vaak niet, omdat de anonieme limiet van Google snel op is.
// Sleutel aanmaken: https://developers.google.com/speed/docs/insights/v5/get-started > "Get a Key".
return [
    'pagespeed_key' => '',
    // Wachtwoord voor de tool. Leeg = geen login (prima lokaal, NIET online).
    'password' => '',
];
