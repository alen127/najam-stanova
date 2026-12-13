<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\SourcePlace;

final class NjuskaloAdapter implements SourceAdapter
{
    public function source(): Source
    {
        return Source::Njuskalo;
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        throw new \LogicException('The prototype parses saved responses only.');
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        if (200 !== $response->status) {
            throw new SourceBlocked('HTTP '.$response->status);
        }
        $document = new Node(json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR));
        $included = [];
        foreach ($document->at('included')->items() as $resource) {
            $included[$resource->at('type')->string().' '.$resource->at('id')->id()] = $resource;
        }
        $items = $skipped = [];
        foreach ($document->at('data')->items() as $ad) {
            try {
                $items[] = $this->item($ad, $included, $place);
            } catch (\Throwable $e) {
                $skipped[] = \sprintf('ad %s: %s', $ad->at('id')->describe(), $e->getMessage());
            }
        }

        return new ParsedPage($items, $document->at('links', 'next')->isNull(), $skipped);
    }

    /** @param array<string, Node> $included the resources that the ads point to, by "type id" */
    private function item(Node $resource, array $included, SourcePlace $searched): ListingData
    {
        $ad = $resource->at('attributes');
        $related = static fn (Node $from, string $relation, string $type): Node => $from->at('relationships', $relation, 'data', 'id')->isNull()
            ? new Node(null)
            : $included[$type.' '.$from->at('relationships', $relation, 'data', 'id')->id()] ?? new Node(null);
        $area = 0.0;
        foreach ($ad->at('highlights')->items() as $highlight) {
            if ('livingArea' === $highlight->at('id')->string()) {
                $area = $highlight->at('label')->number();
            }
        }
        $floor = $rooms = null;
        foreach ($ad->at('abstract')->items() as $abstract) {
            $floor ??= Labels::floor($abstract->at('value')->string());
            // Some agencies put "Soba: 3-3.5" on the card. Most cards have no room count.
            $rooms ??= str_starts_with($abstract->at('value')->string(), 'Soba:') ? Labels::rooms($abstract->at('value')->string()) : null;
        }
        // `location` is text, the two lowest levels of the site's tree: "settlement - city or municipality".
        // The second name can hold " - " itself ("Vrbani - Trešnjevka - Jug"), the first never did in 294 names.
        // No ids. Below a county both names are ours to keep, below a city only the settlement.
        $names = array_reverse(explode(' - ', $ad->at('location')->string(), 2));
        if (2 === \count($names) && 1 === $searched->depth() && $names[0] !== $searched->name) {
            throw new \UnexpectedValueException('The ad is not in the place that was searched.');
        }
        $places = [];
        foreach (\array_slice($names, 2 === \count($names) ? $searched->depth() : 0) as $name) {
            $places[] = new PlaceRef(null, $name);
        }
        $price = (int) round($ad->at('price')->number());

        return new ListingData(
            externalId: $resource->at('id')->id(),
            url: $ad->at('webUrl')->string(),
            title: $ad->at('title')->string(),
            places: $places,
            priceEur: $ad->at('isPriceOnRequest')->bool() || $ad->at('hidePrice')->bool() || $price <= 1 ? null : $price,
            previousPriceEur: null,
            areaM2: $area > 1 ? $area : null,
            // Without a room count on the card, the title is the only source, and a guess. The detail has "Broj soba".
            rooms: $rooms ?? Labels::roomsInTitle($ad->at('title')->string()),
            floor: $floor[0] ?? null,
            floorTo: $floor[1] ?? null,
            lat: null,
            lon: null,
            precision: null,
            privateSeller: $related($resource, 'user', 'ad-user')->at('attributes', 'isAdOwnerResidentialSeller')->bool(),
            photoUrl: $related($related($resource, 'mainImage', 'ad-image'), 'browseVariation', 'ad-image-variation')->at('attributes', 'url')->stringOrNull(),
            publishedAt: new \DateTimeImmutable($ad->at('firstCreatedAt')->string()),
            bumpedAt: new \DateTimeImmutable($ad->at('createdAt')->string()),
            promoted: false,
        );
    }
}
