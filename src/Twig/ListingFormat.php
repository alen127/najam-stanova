<?php

declare(strict_types=1);

namespace App\Twig;

use App\Source\Labels;
use Twig\Attribute\AsTwigFilter;

final class ListingFormat
{
    #[AsTwigFilter('floor_label')]
    public function floor(float $floor, float $floorTo): string
    {
        if ($floor !== $floorTo) {
            return \sprintf('%d. - %d. kat', $floor, $floorTo);
        }
        $label = array_search($floor, Labels::FLOORS, true);

        return false === $label ? \sprintf('%d. kat', $floor) : $label;
    }

    #[AsTwigFilter('rooms_label')]
    public function rooms(float $rooms): string
    {
        return match (true) {
            0.0 === $rooms => 'garsonijera',
            5.0 <= $rooms => '5+',
            default => str_replace('.', ',', (string) $rooms),
        };
    }
}
