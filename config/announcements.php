<?php

return [
    'cache_store' => env('ANNOUNCEMENTS_CACHE_STORE', env('CACHE_STORE', 'database')),
    'cache_ttl' => 900,
];
