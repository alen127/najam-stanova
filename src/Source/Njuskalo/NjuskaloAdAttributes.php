<?php

declare(strict_types=1);

namespace App\Source\Njuskalo;

final class NjuskaloAdAttributes
{
    public string $title;
    public string $webUrl;
    /** "settlement - level above", such as "Vrbani - Trešnjevka - Jug": the level above can hold " - " itself. */
    public string $location;
    /** In euros. 1 when the seller left the price empty. Null is allowed for a price on request, never seen yet. */
    public int|float|null $price;
    public bool $isPriceOnRequest;
    public bool $hidePrice;
    /** @var list<NjuskaloHighlight> */
    public array $highlights;
    /** @var list<NjuskaloAbstract> the lines of the card, such as "65.00 m²" and "6. kat" */
    public array $abstract;
    /** The last renewal, which "new" sorts by. */
    public \DateTimeImmutable $createdAt;
    /** The first publication, kept across renewals. */
    public \DateTimeImmutable $firstCreatedAt;
}
