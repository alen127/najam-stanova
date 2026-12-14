<?php

declare(strict_types=1);

namespace App\Archive;

/** The body of a response is missing, damaged or removed by retention. No parser is to blame for that. */
final class ArchiveUnreadable extends \RuntimeException
{
}
