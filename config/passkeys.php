<?php

$origin = env('ADMIN_PASSKEY_ORIGIN', config('app.url'));

return [
    'relying_party_id' => parse_url($origin, PHP_URL_HOST),
    'allowed_origins' => [$origin],
];
