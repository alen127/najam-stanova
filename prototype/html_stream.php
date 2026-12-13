<?php
// Pull the turbo-stream that React Router inlines in the HTML (streamController.enqueue("...")) and decode it.
require __DIR__ . '/turbo.php';
$html = file_get_contents($argv[1]);
preg_match_all('/streamController\.enqueue\((".*?")\);/s', $html, $m);
$stream = implode('', array_map(fn ($s) => json_decode($s), $m[1]));
echo json_encode(turbo_decode($stream), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
