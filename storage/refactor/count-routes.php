<?php

$path = $argv[1] ?? null;
if (! $path || ! is_file($path)) {
    fwrite(STDERR, "usage: php count-routes.php <route-list.json>\n");
    exit(1);
}

$raw = file_get_contents($path);
$raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
$routes = json_decode($raw, true);
if (! is_array($routes)) {
    fwrite(STDERR, "invalid json\n");
    exit(1);
}

echo 'routes=', count($routes), PHP_EOL;

$keys = [];
foreach ($routes as $r) {
    $methods = is_array($r['method'] ?? null) ? $r['method'] : explode('|', (string) ($r['method'] ?? ''));
    sort($methods);
    $keys[] = implode('|', $methods).' '.($r['uri'] ?? '');
}
sort($keys);
file_put_contents(dirname($path).'/route-uris-baseline.txt', implode(PHP_EOL, $keys).PHP_EOL);
echo 'uris written:', count($keys), PHP_EOL;
