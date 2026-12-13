<?php

declare(strict_types=1);

namespace App\Source;

enum Source: string
{
    case Oglasnik = 'oglasnik';
    case Index = 'index';
    case Njuskalo = 'njuskalo';
}
