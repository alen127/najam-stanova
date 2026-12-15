<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CityHeadingTest extends WebTestCase
{
    public function testEveryCityOfTheSeedHasItsNameInTheLocative(): void
    {
        $client = self::createClient();
        $seed = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:locations:seed'));
        $seed->execute([]);
        $seed->assertCommandIsSuccessful();

        $crawler = $client->request('GET', '/');
        $headings = [];
        foreach ($crawler->filter('nav[aria-label="Grad"] a')->links() as $link) {
            $headings[] = $client->click($link)->filter('h1')->text();
        }

        self::assertSame(
            ['Najam stanova u Osijeku', 'Najam stanova u Rijeci', 'Najam stanova u Splitu', 'Najam stanova u Varaždinu', 'Najam stanova u Zadru', 'Najam stanova u Zagrebu'],
            $headings,
        );
    }
}
