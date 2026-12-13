<?php

declare(strict_types=1);

namespace App\Twig;

use App\Source\Labels;
use Twig\Attribute\AsTwigFilter;

/** The values of a listing as the table shows them, in Croatian. */
final class ListingFormat
{
    /** -1 is "suteren", 3 is "3. kat", and a range is "6. - 10. kat". */
    #[AsTwigFilter('floor_label')]
    public function floor(float $floor, float $floorTo): string
    {
        if ($floor !== $floorTo) {
            return \sprintf('%d. - %d. kat', $floor, $floorTo);
        }
        $label = array_search($floor, Labels::FLOORS, true);

        return false === $label ? \sprintf('%d. kat', $floor) : $label;
    }

    /** 0 is a studio and 5 means five or more (ListingData). */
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
