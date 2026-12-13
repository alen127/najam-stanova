<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Entity\LocationPrecision;
use App\Source\ListingData;
use PHPUnit\Framework\TestCase;

final class ListingDataTest extends TestCase
{
    public function testAPointOutsideCroatiaIsAPlaceholderAndRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::listing(price: 500, lat: 1.0, lon: 1.0);
    }

    public function testAPlaceholderPriceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::listing(price: 1, lat: 45.8, lon: 16.0);
    }

    private static function listing(int $price, float $lat, float $lon): ListingData
    {
        return new ListingData('1', 'https://oglasnik.hr/x', 't', [], $price, null, 50.0, 2.0, 1.0, 1.0, $lat, $lon, LocationPrecision::Approximate, true, null, null, new \DateTimeImmutable(), false);
    }
}
