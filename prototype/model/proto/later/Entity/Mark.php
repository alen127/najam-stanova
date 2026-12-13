<?php

declare(strict_types=1);

namespace App\Later\Entity;

/** What a user decided about a listing in "Novo za pregled": Z, N, K. No row means unseen. */
enum Mark: string
{
    case Saved = 'saved';
    case Hidden = 'hidden';
    case Later = 'later';
}
