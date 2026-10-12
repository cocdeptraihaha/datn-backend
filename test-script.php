<?php
// Simple CLI script to hit the DB multiple times via Tinker context
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$start = microtime(true);
$requests = 500;
$successful = 0;

for ($i = 0; $i < $requests; $i++) {
    try {
        $result = \Illuminate\Support\Facades\DB::table('products')->limit(10)->get();
        if ($result) {
            $successful++;
        }
    } catch (\Exception $e) {
        // fail silently
    }
}

$end = microtime(true);
$duration = $end - $start;

echo "Total Requests: $requests\n";
echo "Successful: $successful\n";
echo "Duration: " . number_format($duration, 2) . "s\n";
echo "Requests/s: " . number_format($requests / $duration, 2) . "\n";
