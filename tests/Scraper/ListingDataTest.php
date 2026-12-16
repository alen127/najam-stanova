<?php

declare(strict_types=1);

namespace App\Tests\Scraper;

use App\Entity\LocationPrecision;
use App\Tests\Factory\ListingDataFactory;
use PHPUnit\Framework\TestCase;

final class ListingDataTest extends TestCase
{
    public function testAPointOutsideCroatiaIsAPlaceholderAndRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ListingDataFactory::createOne(['priceEur' => 500, 'lat' => 1.0, 'lon' => 1.0, 'precision' => LocationPrecision::Approximate]);
    }

    public function testAPlaceholderPriceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ListingDataFactory::createOne(['priceEur' => 1, 'lat' => 45.8, 'lon' => 16.0, 'precision' => LocationPrecision::Approximate]);
    }
}
