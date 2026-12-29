<?php

declare(strict_types=1);

$autoload = $argv[1] ?? '';
$cacheDir = $argv[2] ?? '';

if (!is_string($autoload) || $autoload === '' || !is_string($cacheDir) || $cacheDir === '') {
    fwrite(STDERR, "Missing autoload or cache dir arguments\n");
    exit(2);
}

require $autoload;

$cache = new TGbotPHP\Cache\FileCache($cacheDir);
for ($i = 0; $i < 50; $i++) {
    $cache->update('shared-counter', static fn(mixed $value): int => (int) $value + 1);
}
