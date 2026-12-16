<?php

declare(strict_types=1);

namespace App\Scraper;

final class LabelParser
{
    private const array ROOM_WORDS = [
        'garsonijer' => 0.0, 'garsonjer' => 0.0, 'studio' => 0.0,
        'jednoiposob' => 1.5, 'jednosob' => 1.0, 'dvoiposob' => 2.5, 'dvosob' => 2.0,
        'troiposob' => 3.5, 'trosob' => 3.0, 'četverosob' => 4.0, 'peterosob' => 5.0,
    ];

    /**
     * A site's own label: "2-sobni", "1,5-sobni", "garsonijera", "5-sobni i više", "5+", and Njuškalo's
     * "Soba: 3-3.5" and "Soba: 4+". The number is a lower bound: of a range it is the lower end.
     */
    public static function parseRooms(string $label): ?float
    {
        $label = (string) preg_replace('/^soba:\s*/u', '', mb_strtolower(trim($label)));

        return match (true) {
            'garsonijera' === $label => 0.0,
            1 === preg_match('/^(\d)(?:[.,](5))?(?:-sobni|\+|-\d(?:[.,]5)?$)/u', $label, $m) => min(5.0, (float) $m[1] + (isset($m[2]) ? 0.5 : 0.0)),
            default => null,
        };
    }

    /** Free text, for a list without a room count: "Dvosoban stan", "Najam, 3-soban stan", "moderan 3-sob. stan". */
    public static function parseRoomsInTitle(string $title): ?float
    {
        $title = mb_strtolower($title);
        foreach (self::ROOM_WORDS as $word => $rooms) {
            if (str_contains($title, $word)) {
                return $rooms;
            }
        }
        if (1 === preg_match('/(?<!\d)(\d)(?:[.,](5))?\s?-?\s?sob/u', $title, $m)) {
            return min(5.0, (float) $m[1] + (isset($m[2]) ? 0.5 : 0.0));
        }

        return null;
    }

    /** "64.5", also with its unit: "64.5 m²". */
    public static function parseArea(string $text): ?float
    {
        $number = strtok($text, ' ');

        return is_numeric($number) ? (float) $number : null;
    }

    /**
     * The floors that have a name, on the scale of Listing::$floor. Numbered floors are 1 to 99.
     * The attics sit above every number, in the order of Njuškalo's own filter, so no label is left without a number.
     */
    public const array NAMED_FLOORS = [
        'suteren' => -1.0,
        'prizemlje' => 0.0,
        'visoko prizemlje' => 0.5,
        'potkrovlje' => 100.0,
        'visoko potkrovlje' => 100.5,
        'penthouse' => 101.0,
    ];

    /**
     * "Suteren", "3. kat", "3.", "Penthouse", Oglasnik's ranges such as "6. - 10. kat",
     * and the end of "Stan u stambenoj zgradi, 2. kat" (Njuškalo's website).
     *
     * @return ?array{float, float} the lowest and the highest floor it can be
     */
    public static function parseFloor(string $text): ?array
    {
        $text = mb_strtolower(trim($text));
        if (false !== $comma = strrpos($text, ', ')) {
            $text = substr($text, $comma + 2);
        }

        return match (true) {
            isset(self::NAMED_FLOORS[$text]) => [self::NAMED_FLOORS[$text], self::NAMED_FLOORS[$text]],
            1 === preg_match('/^(\d{1,2})\. - (\d{1,2})\. kat$/u', $text, $m) => [(float) $m[1], (float) $m[2]],
            1 === preg_match('/^(\d{1,2})\.(?: kat)?$/u', $text, $m) => [(float) $m[1], (float) $m[1]],
            default => null,
        };
    }
}
