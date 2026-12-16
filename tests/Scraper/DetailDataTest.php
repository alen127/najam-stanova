<?php

declare(strict_types=1);

namespace App\Tests\Scraper;

use App\Entity\LocationPrecision;
use App\Scraper\DetailData;
use PHPUnit\Framework\TestCase;

final class DetailDataTest extends TestCase
{
    public function testAFloorWithoutItsUpperEndIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DetailData('7727451', floor: 1.0);
    }

    public function testAPointOutsideCroatiaIsAPlaceholderAndRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DetailData('7727451', lat: 1.0, lon: 1.0, precision: LocationPrecision::Exact);
    }

    public function testAPhotoWithoutHttpsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DetailData('7727451', photos: ['https://example.invalid/1.jpg', 'http://example.invalid/2.jpg']);
    }
}
