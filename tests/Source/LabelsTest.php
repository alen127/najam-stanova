<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Source\Labels;
use PHPUnit\Framework\TestCase;

final class LabelsTest extends TestCase
{
    public function testFloorsAreRangesOnOneScaleWithTheAtticsAboveEveryNumber(): void
    {
        self::assertSame([6.0, 10.0], Labels::floor('6. - 10. kat'));
        self::assertSame([0.5, 0.5], Labels::floor('Visoko prizemlje'));
        self::assertSame([100.0, 100.0], Labels::floor('Potkrovlje'));
        self::assertSame([101.0, 101.0], Labels::floor('Penthouse'));
        self::assertSame([2.0, 2.0], Labels::floor('Stan u stambenoj zgradi, 2. kat'));
        self::assertNull(Labels::floor('130.00 m²'));
    }

    public function testAnAreaIsANumberWithOrWithoutItsUnit(): void
    {
        self::assertSame([32.0, 64.5, 64.5, null, null], array_map(Labels::area(...), ['32', '64.5', '64.5 m²', '', 'oko 60 m²']));
    }

    public function testRoomsAreALowerBound(): void
    {
        self::assertSame(
            [3.0, 4.0, 2.0, 5.0, 0.0, 2.5, null],
            array_map(Labels::rooms(...), ['Soba: 3-3.5', 'Soba: 4+', '2-sobni', '5-sobni i više', 'Garsonijera', '2,5-sobni', 'jednoetažni']),
        );
    }

    public function testATitleGivesRoomsOnlyWhenItNamesThem(): void
    {
        self::assertSame(
            [2.0, 3.0, 3.0, 0.0, 1.5, 4.0, null, null],
            array_map(Labels::roomsInTitle(...), ['Dvosoban Stan: Zagreb (Maksimir)', 'Najam, 3-soban stan', 'Vrbani, moderan 3-sob. stan', 'Iznajmljujem garsonjeru', 'Jednoiposobni stan', 'Sveti Duh, 4-sob stan', 'Najam, Šalata, 3 spavaće sobe', 'NAJAM STANA, 4S, 138 m2']),
        );
    }
}
