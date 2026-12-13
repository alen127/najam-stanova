<?php
// Pull the turbo-stream that React Router inlines in the HTML (streamController.enqueue("...")) and decode it.
require __DIR__ . '/decode.php';
echo json_encode(index_inline_stream(file_get_contents($argv[1])), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
