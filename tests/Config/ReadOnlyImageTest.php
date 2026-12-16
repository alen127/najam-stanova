<?php

declare(strict_types=1);

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Production runs the image with a read-only root filesystem (homelab, kubernetes/apps/najam-stanova): only the
 * volume at var/data/ and /tmp can be written. This test builds the cache of the prod kernel with the directories
 * that the prod stage of the Dockerfile sets, makes the build read-only, and runs what the worker runs.
 */
final class ReadOnlyImageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/read-only-image-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->chmod($this->root, 0o700, 0, true);
        new Filesystem()->remove($this->root);
    }

    public function testTheWorkerWritesNothingIntoTheBuild(): void
    {
        preg_match_all('/\b(APP_BUILD_DIR|APP_CACHE_DIR)=(\S+)/', explode('AS prod', (string) file_get_contents(__DIR__.'/../../Dockerfile'), 2)[1], $set);
        $set = array_combine($set[1], $set[2]);
        // Symfony's defaults: the build is in the cache directory, var/cache/ of the project.
        $cache = $set['APP_CACHE_DIR'] ?? 'var/cache';
        $build = $set['APP_BUILD_DIR'] ?? $cache;
        // The paths of the image under $this->root: an absolute path stays one, and a relative path is in /app.
        $inRoot = fn (string $dir): string => $this->root.('/' === $dir[0] ? $dir : '/app/'.$dir);
        $env = ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => 'test', 'APP_BUILD_DIR' => $inRoot($build), 'APP_CACHE_DIR' => $inRoot($cache)];

        $warmup = new Process([\PHP_BINARY, __DIR__.'/prod-kernel.php', 'warmup'], null, $env, null, 120);
        self::assertSame(0, $warmup->run(), $warmup->getOutput().$warmup->getErrorOutput());
        new Filesystem()->chmod($inRoot($build), 0o555, 0, true);
        $run = new Process([\PHP_BINARY, __DIR__.'/prod-kernel.php', 'run'], null, $env, null, 120);
        $run->run();

        self::assertSame("100 listings\n", $run->getOutput(), $run->getErrorOutput());
        self::assertSame('', $run->getErrorOutput());
    }
}
