<?php

declare(strict_types=1);

namespace App\Twig;

use App\Source\LabelParser;
use App\Source\Source;
use Twig\Attribute\AsTwigFilter;

final class LabelExtension
{
    #[AsTwigFilter('floor_label')]
    public function floorLabel(float $floor, float $floorTo): string
    {
        if ($floor !== $floorTo) {
            return \sprintf('%d. - %d. kat', $floor, $floorTo);
        }
        $label = array_search($floor, LabelParser::NAMED_FLOORS, true);

        return false === $label ? \sprintf('%d. kat', $floor) : $label;
    }

    #[AsTwigFilter('rooms_label')]
    public function roomsLabel(float $rooms): string
    {
        return match (true) {
            0.0 === $rooms => 'garsonijera',
            5.0 <= $rooms => '5+',
            default => str_replace('.', ',', (string) $rooms),
        };
    }

    #[AsTwigFilter('source_label')]
    public function sourceLabel(Source $source): string
    {
        return match ($source) {
            Source::Oglasnik => 'Oglasnik',
            Source::Index => 'Index oglasi',
            Source::Njuskalo => 'Njuškalo',
        };
    }
}
