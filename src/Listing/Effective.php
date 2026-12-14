<?php

declare(strict_types=1);

namespace App\Listing;

/**
 * The one place that says whether a reader gets the list's or the detail's value: DQL over a listing "l"
 * LEFT JOINed with its ListingDetail "d". The detail wins for rooms, floor and point. A floor and a point are
 * taken whole from one side. The first publication is the earlier of the two. Everything else is the list's.
 *
 * An expression has no column affinity in SQLite and DBAL binds a float as text. Compare an expression with
 * ":param + 0", never with ":param": "rooms = 2" matches nothing otherwise (prototype/effective/README.md).
 * An expression has no Doctrine type either: a date comes back as text and an enum as its value.
 */
final class Effective
{
    public const string ROOMS = 'COALESCE(d.rooms, l.rooms)';
    public const string FLOOR = 'CASE WHEN d.floor IS NOT NULL THEN d.floor ELSE l.floor END';
    public const string FLOOR_TO = 'CASE WHEN d.floor IS NOT NULL THEN d.floorTo ELSE l.floorTo END';
    public const string LAT = 'CASE WHEN d.lat IS NOT NULL THEN d.lat ELSE l.lat END';
    public const string LON = 'CASE WHEN d.lat IS NOT NULL THEN d.lon ELSE l.lon END';
    public const string LOCATION_PRECISION = 'CASE WHEN d.lat IS NOT NULL THEN d.locationPrecision ELSE l.locationPrecision END';
    public const string PUBLISHED_AT = 'CASE WHEN d.publishedAt IS NULL THEN l.publishedAt WHEN l.publishedAt IS NULL OR d.publishedAt < l.publishedAt THEN d.publishedAt ELSE l.publishedAt END';
}
