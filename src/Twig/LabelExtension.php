<?php

declare(strict_types=1);

namespace App\Twig;

use App\Scraper\LabelParser;
use App\Scraper\Source;
use Twig\Attribute\AsTwigFilter;

final class LabelExtension
{
    /** The name of each city of data/locations/ after "u": Croatian declension is too irregular for a rule. */
    private const array LOCATIVES = [
        'Osijek' => 'Osijeku',
        'Rijeka' => 'Rijeci',
        'Split' => 'Splitu',
        'Varaždin' => 'Varaždinu',
        'Zadar' => 'Zadru',
        'Zagreb' => 'Zagrebu',
    ];

    #[AsTwigFilter('locative')]
    public function locative(string $city): string
    {
        return self::LOCATIVES[$city] ?? $city;
    }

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
