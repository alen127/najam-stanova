<?php

declare(strict_types=1);

namespace App\Tests\Config;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\Yaml\Yaml;

final class ConfigTest extends KernelTestCase
{
    /** The framework.* keys that a component spells differently at the root (FrameworkBundle's CHANGELOG, 8.2). */
    private const array SPELLED = ['assets' => 'asset', 'translator' => 'translation', 'workflows' => 'workflow'];

    public function testEachComponentIsConfiguredAtItsOwnRootKey(): void
    {
        $roots = array_keys(self::configurations(self::container('test')));
        foreach (self::blocks(null) as [$file, $root, $config]) {
            foreach (array_keys('framework' === $root ? $config : []) as $key) {
                $own = self::SPELLED[$key] ?? $key;
                self::assertNotContains($own, $roots, \sprintf(
                    'Move framework.%s of %s to the root key "%s:". Since Symfony 8.2 each component has a bundle of its own, framework.%1$s is only an alias, and config/reference.php describes the option under "%3$s".',
                    $key,
                    $file,
                    $own,
                ));
            }
        }
    }

    /**
     * An option is set to its default when the bundle's processed configuration stays the same without it, in
     * every environment that reads it. A value that only an environment block overrides is not a default.
     */
    public function testNoOptionIsSetToItsDefaultValue(): void
    {
        $inEveryEnv = null;
        $inItsEnv = [];
        foreach (['dev', 'test', 'prod'] as $env) {
            $container = self::container($env);
            $resolve = static fn (array $config): array => self::sorted((array) $container->getParameterBag()->resolveValue($config));
            $blocks = self::blocks($env);

            $inThisEnv = [];
            foreach (self::configurations($container) as $root => $configuration) {
                $ofRoot = array_filter($blocks, static fn (array $block): bool => $block[1] === $root);
                $process = static fn (array $ofRoot): array => $resolve(new Processor()->processConfiguration($configuration, $resolve(array_column($ofRoot, 2))));
                try {
                    $all = $process($ofRoot);
                } catch (\Exception) {
                    // A configuration that another bundle completes by prepending to it, such as router.resource.
                    continue;
                }
                foreach ($ofRoot as $i => [$file, , $config]) {
                    foreach (self::leaves($config) as $path) {
                        $without = $ofRoot;
                        $without[$i][2] = self::without($config, $path);
                        try {
                            if ($process($without) !== $all) {
                                continue;
                            }
                        } catch (\Exception) {
                            continue;
                        }
                        $option = "$file: $root.".implode('.', $path);
                        if (str_contains($file, ' when@')) {
                            $inItsEnv[] = $option;
                        } else {
                            $inThisEnv[] = $option;
                        }
                    }
                }
            }
            $inEveryEnv = null === $inEveryEnv ? $inThisEnv : array_values(array_intersect($inEveryEnv, $inThisEnv));
        }

        self::assertSame([], [...$inEveryEnv, ...$inItsEnv], 'Remove these options: each is set to its default value, which config/reference.php shows.');
    }

    private static function container(string $env): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->getParameterBag()->add(self::getContainer()->getParameterBag()->all());
        $container->setParameter('kernel.environment', $env);
        $container->setParameter('kernel.debug', 'prod' !== $env);

        return $container;
    }

    /** @return array<string, ConfigurationInterface> by root key */
    private static function configurations(ContainerBuilder $container): array
    {
        $configurations = [];
        foreach (self::bootKernel()->getBundles() as $bundle) {
            $extension = $bundle->getContainerExtension();
            if ($extension instanceof ConfigurationExtensionInterface && ($configuration = $extension->getConfiguration([], $container)) instanceof ConfigurationInterface) {
                $configurations[$extension->getAlias()] = $configuration;
            }
        }

        return $configurations;
    }

    /**
     * @param ?string $env null for the blocks of every environment
     *
     * @return list<array{string, string, array<array-key, mixed>}> where each block is, its root key and its options
     */
    private static function blocks(?string $env): array
    {
        $blocks = [];
        foreach (glob(\dirname(__DIR__, 2).'/config/packages/*.yaml') ?: [] as $path) {
            $file = 'config/packages/'.basename($path);
            foreach ((array) Yaml::parseFile($path, Yaml::PARSE_CUSTOM_TAGS) as $key => $value) {
                $key = (string) $key;
                if (!str_starts_with($key, 'when@')) {
                    $blocks[] = [$file, $key, (array) $value];
                } elseif (null === $env || "when@$env" === $key) {
                    foreach ((array) $value as $root => $config) {
                        $blocks[] = ["$file $key", (string) $root, (array) $config];
                    }
                }
            }
        }

        return $blocks;
    }

    /**
     * @param array<array-key, mixed> $config
     * @param list<array-key>         $path
     *
     * @return iterable<list<array-key>> the paths of the options, a list of values being one option
     */
    private static function leaves(array $config, array $path = []): iterable
    {
        foreach ($config as $key => $value) {
            if (\is_array($value) && [] !== $value && !array_is_list($value)) {
                yield from self::leaves($value, [...$path, $key]);
            } else {
                yield [...$path, $key];
            }
        }
    }

    /**
     * @param array<array-key, mixed> $config
     * @param list<array-key>         $path
     *
     * @return array<array-key, mixed>
     */
    private static function without(array $config, array $path): array
    {
        $key = array_shift($path) ?? throw new \LogicException('An empty path.');
        if ([] === $path) {
            unset($config[$key]);
        } else {
            $config[$key] = self::without((array) $config[$key], $path);
        }

        return $config;
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<array-key, mixed> with the keys of every map in order, so that === compares the values only
     */
    private static function sorted(array $config): array
    {
        if (!array_is_list($config)) {
            ksort($config);
        }

        return array_map(static fn (mixed $value): mixed => \is_array($value) ? self::sorted($value) : $value, $config);
    }
}
