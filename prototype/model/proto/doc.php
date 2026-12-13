<?php

declare(strict_types=1);

// docs/model.md shows the code of this folder. Every block that starts with "// proto/<file>" (or "-- proto/<file>"
// for SQL) is that file without
// its header lines. `php doc.php` writes the blocks again from the files, `php doc.php --check` fails when one differs.

$doc = dirname(__DIR__, 3).'/docs/model.md';
$old = (string) file_get_contents($doc);
$stale = [];
$new = preg_replace_callback('~```(php\n//|sql\n--) proto/(\S+)\n.*?\n```~s', static function (array $m) use (&$stale): string {
    [$open, $file] = [$m[1], $m[2]];
    $lines = array_filter(
        file(__DIR__.'/'.$file, FILE_IGNORE_NEW_LINES) ?: throw new RuntimeException("docs/model.md shows $file, which is not here."),
        static fn (string $line): bool => !str_starts_with($line, '<?php') && !str_starts_with($line, 'declare(') && !str_starts_with($line, 'use '),
    );
    $block = "```$open proto/$file\n".trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)))."\n```";
    $block === $m[0] || $stale[] = $file;

    return $block;
}, $old, -1, $count);

if (in_array('--check', $argv, true)) {
    echo [] === $stale ? "docs/model.md shows the code of $count files as it is\n" : 'docs/model.md is behind: '.implode(', ', $stale)."\n";
    exit([] === $stale ? 0 : 1);
}
file_put_contents($doc, $new);
echo count($stale), " of $count blocks written again\n";
