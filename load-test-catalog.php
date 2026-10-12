<?php
require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$request = Illuminate\Http\Request::create('/api/products', 'GET', [], [], [], [
    'HTTP_HOST' => 'loishop' 
]);

$start = microtime(true);
$requests = 50; // Reduce to 50 for /api/products as it's slower
$successful = 0;
$times = [];

for ($i = 0; $i < $requests; $i++) {
    $rStart = microtime(true);
    $response = $kernel->handle($request);
    $rEnd = microtime(true);
    
    $kernel->terminate($request, $response);
    
    $times[] = $rEnd - $rStart;
    
    if ($response->getStatusCode() === 200) {
        $successful++;
    } else {
        if ($i === 0) {
            file_put_contents('catalog-error.log', $response->getContent());
        }
    }
}

$end = microtime(true);
$duration = $end - $start;

sort($times);
$avg = array_sum($times) / count($times);
$p95 = $times[floor(count($times) * 0.95)] ?? 0;
$max = max($times);

echo json_encode([
    'total_requests' => $requests,
    'successful' => $successful,
    'duration_s' => round($duration, 2),
    'rps' => round($requests / $duration, 2),
    'avg_ms' => round($avg * 1000, 2),
    'p95_ms' => round($p95 * 1000, 2),
    'max_ms' => round($max * 1000, 2),
], JSON_PRETTY_PRINT);
