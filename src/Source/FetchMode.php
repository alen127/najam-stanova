<?php

declare(strict_types=1);

namespace App\Source;

enum FetchMode: string
{
    /** From page 1 down to the watermark. Only this mode moves the watermark. */
    case Newest = 'newest';
    /**
     * A number of pages from where the last reconcile run stopped, whatever is known already. It is the only way an
     * old listing is read again: a price that changes without a renewal never comes back to page 1.
     */
    case Reconcile = 'reconcile';
}
