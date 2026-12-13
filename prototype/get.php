<?php
// php get.php <url> <name>: one request, raw body saved to out/raw/<name>
require __DIR__ . '/http.php';
[$s, $h, $b] = polite_get($argv[1], array_slice($argv, 3));
file_put_contents(__DIR__ . "/out/raw/$argv[2]", $b);
file_put_contents(__DIR__ . "/out/raw/$argv[2].headers", implode("\n", $h));
echo "$s ", strlen($b), "\n", implode("\n", array_filter($h, fn ($x) => preg_match('/^(HTTP|content-type|set-cookie|location|server|cf-|x-)/i', $x))), "\n";
