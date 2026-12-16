<?php

// ReadOnlyImageTest runs this script in a process of its own, with the environment of the image.
// "warmup" builds the cache, as the Dockerfile does. "run" then does what the worker does with what the build left
// in the cache: it reads an Oglasnik page and stores an entry in Doctrine's query cache.

declare(strict_types=1);

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Scraper\Oglasnik\OglasnikAdapter;
use App\Scraper\RawResponse;
use App\Scraper\Source;
use App\Tests\Config\ProdKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new ProdKernel('prod', false);

if ('warmup' === ($argv[1] ?? null)) {
    exit(new Application($kernel)->run(new ArrayInput(['command' => 'cache:warmup'])));
}

$kernel->boot();
$container = $kernel->getContainer();
$adapter = $container->get(OglasnikAdapter::class); // @phpstan-ignore symfonyContainer.privateService (ProdKernel makes it public)
$zagreb = new SourcePlace(Source::Oglasnik, '7442', 'Grad Zagreb', null, new Location(LocationKind::City, 'Zagreb', 'osm:n1551865419', new Location(LocationKind::County, 'Grad Zagreb', 'osm:r226224')));
$page = $adapter->parse(new RawResponse('https://oglasnik.hr/stanovi-najam', 200, [], (string) file_get_contents(__DIR__.'/../fixtures/oglasnik/zagreb.html')), $zagreb);

$queryCache = $container->get('doctrine.orm.entity_manager')->getConfiguration()->getQueryCache() ?? throw new LogicException('Doctrine has no query cache.');
if (!$queryCache->save($queryCache->getItem('read-only-image-test')->set(1))) {
    fwrite(STDERR, "Doctrine's query cache could not store an entry.\n");
    exit(1);
}
printf("%d listings\n", count($page->listings));
