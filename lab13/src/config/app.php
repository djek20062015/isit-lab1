<?php
declare(strict_types=1);

return [
    'search' => [
        'url' => rtrim(getenv('OPENSEARCH_URL') ?: 'http://127.0.0.1:'.(getenv('OPENSEARCH_PORT') ?: '9200'), '/'),
        'alias' => 'eventmanager_events',
    ],
    'cache' => [
        'enabled' => getenv('CACHE_ENABLED') !== '0',
        'host' => getenv('REDIS_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('REDIS_PORT') ?: 6382),
        'prefix' => getenv('REDIS_PREFIX') ?: 'eventapp13:cache:',
        'debug' => getenv('APP_DEBUG') === '1',
    ],
];
