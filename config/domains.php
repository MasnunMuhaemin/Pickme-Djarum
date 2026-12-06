<?php

/*
 * Pembagian peran per subdomain. Ketiganya diisi = mode subdomain tanpa awalan alamat:
 *   APP_DOMAIN=pickmedonk.com (peserta), PARTNER_DOMAIN=mitra.pickmedonk.com, ADMIN_DOMAIN=sipemburu.pickmedonk.com
 * Kosong (lokal dan test) = satu domain dengan awalan /participant, /mitra, /admin.
 */
return [
    'participant' => env('APP_DOMAIN'),
    'partner' => env('PARTNER_DOMAIN'),
    'admin' => env('ADMIN_DOMAIN'),
];
