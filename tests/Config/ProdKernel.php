<?php

declare(strict_types=1);

namespace App\Tests\Config;

use App\Kernel;
use App\Scraper\Oglasnik\OglasnikAdapter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** The kernel of the app, with the Oglasnik adapter public, so that prod-kernel.php can call it in the prod environment. */
final class ProdKernel extends Kernel implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(OglasnikAdapter::class)->setPublic(true);
    }
}
