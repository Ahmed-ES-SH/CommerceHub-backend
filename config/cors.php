<?php

/*
 * No browser origin may read the API, not even the frontend's. Browsers talk to the Next.js BFF on
 * its own origin, and the BFF calls this API server to server, where CORS does not apply. Laravel's
 * default without this file is every origin (`*`).
 */

return [

    'paths' => ['api/*'],

    'allowed_methods' => [],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [],

    'allowed_headers' => [],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
