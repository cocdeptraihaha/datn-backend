<?php

$searchEnabled = filter_var(env('SEMANTIC_SEARCH_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
$indexingEnv = env('SEMANTIC_INDEXING_ENABLED');
$indexingEnabled = $indexingEnv === null || $indexingEnv === ''
    ? $searchEnabled
    : filter_var($indexingEnv, FILTER_VALIDATE_BOOLEAN);

return [
    'enabled' => $searchEnabled,
    'url' => env('EMBEDDING_API_URL', 'http://127.0.0.1:8100'),
    'model' => env('EMBEDDING_MODEL', 'embeddinggemma-300m-q4'),
    'dimensions' => (int) env('EMBEDDING_DIMENSIONS', 768),
    'connect_timeout' => (float) env('EMBEDDING_CONNECT_TIMEOUT', 0.3),
    'query_timeout' => (float) env('EMBEDDING_QUERY_TIMEOUT', 1),
    'product_timeout' => (float) env('EMBEDDING_PRODUCT_TIMEOUT', 5),
    'query_cache_ttl' => (int) env('EMBEDDING_QUERY_CACHE_TTL', 86400),
    'cache_ttl' => (int) env('SEMANTIC_SEARCH_CACHE_TTL', 300),
    'candidates' => (int) env('SEMANTIC_SEARCH_CANDIDATES', 50),
    'min_length' => (int) env('SEMANTIC_SEARCH_MIN_LENGTH', 3),
    'vi_filter_enabled' => filter_var(env('SEMANTIC_VI_FILTER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'vi_min_similarity' => env('SEMANTIC_VI_MIN_SIMILARITY', 0.61),
    'indexing_enabled' => $indexingEnabled,
];
