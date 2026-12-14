<?php

declare(strict_types=1);

// Times the table query of `/` on a variant's database, through the app's own repository.
// Run from the scratch app on the variant's branch: php bench.php <app dir> <database file> <variant: base, A, B, C or D>

use App\Kernel;
use App\Listing\ListingFilter;
use App\Listing\ListingSort;
use App\Listing\SortDirection;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

[, $app, $db, $variant] = $argv;
require $app.'/vendor/autoload.php';
$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///'.$db;
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($app.'/.env');

final class BenchKernel extends Kernel
{
    public function getProjectDir(): string
    {
        return $GLOBALS['app'];
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition('doctrine.debug_data_holder')->setPublic(true);
            }
        });
    }
}

$kernel = new BenchKernel('dev', true);
$kernel->boot();
$container = $kernel->getContainer();
$repository = $container->get('doctrine')->getRepository($variant === 'A' ? App\Entity\ListingEffective::class : App\Entity\Listing::class);
$em = $container->get('doctrine')->getManager();
$queries = $container->get('doctrine.debug_data_holder');

$scenarios = [
    'newest, page 1' => [ListingSort::FirstSeen, SortDirection::Desc, 1, new ListingFilter()],
    'rooms=2, 500-900 EUR, by price, page 1' => [ListingSort::Price, SortDirection::Asc, 1, new ListingFilter(2.0, 500, 900)],
    'rooms=2, 500-900 EUR, by price, page 10' => [ListingSort::Price, SortDirection::Asc, 10, new ListingFilter(2.0, 500, 900)],
    'by rooms, page 1' => [ListingSort::Rooms, SortDirection::Asc, 1, new ListingFilter()],
];
$runs = 30;
foreach ($scenarios as $name => [$sort, $dir, $page, $filter]) {
    $times = [];
    for ($i = 0; $i < $runs + 3; ++$i) {
        $em->clear();
        $queries->reset();
        $start = hrtime(true);
        [$rows, $total] = $repository->findInCity('Zagreb', $sort, $dir, $page, 100, $filter);
        $elapsed = (hrtime(true) - $start) / 1e6;
        $i >= 3 && $times[] = $elapsed;
    }
    sort($times);
    $count = array_sum(array_map('count', $queries->getData()));
    $main = array_values(array_filter($queries->getData()['default'], static fn (array $q): bool => str_contains($q['sql'], 'LIMIT')))[0];
    $connection = $em->getConnection();
    $raw = [];
    for ($i = 0; $i < $runs; ++$i) {
        $start = hrtime(true);
        $connection->executeQuery($main['sql'], $main['params'], $main['types'])->fetchAllAssociative();
        $raw[] = (hrtime(true) - $start) / 1e6;
    }
    sort($raw);
    $plans[$name] = implode(' / ', array_column($connection->fetchAllAssociative('EXPLAIN QUERY PLAN '.$main['sql'], $main['params'], $main['types']), 'detail'));
    $first = $rows[0] ?? null;
    $rooms = $first instanceof App\Listing\ListingRow ? $first->rooms : $first?->rooms;
    printf("%-42s median %6.2f ms  min %6.2f  p90 %6.2f  page SQL alone %5.2f ms  queries %3d  rows %3d of %5d  first rooms %s\n", $name, $times[intdiv($runs, 2)], $times[0], $times[(int) ($runs * 0.9)], $raw[intdiv($runs, 2)], $count, count($rows), $total, var_export($rooms, true));
}
foreach ($plans as $name => $plan) {
    echo "  plan of '$name': $plan\n";
}
