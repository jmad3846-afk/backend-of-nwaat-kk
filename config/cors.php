<?php

return ['paths' => ['api/*'], 'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'], 'allowed_origins' => array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))), 'allowed_origins_patterns' => [], 'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'X-Request-ID'], 'exposed_headers' => ['X-Request-ID', 'Server-Timing'], 'max_age' => 600, 'supports_credentials' => false];
