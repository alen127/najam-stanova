-- The golden layer: one row per listing with the value a reader gets for every field.
-- This view is the only place that says who wins. Nothing is merged when a response is saved.
--   The list owns what changes while a listing lives: price, renewal, seller type, title, photo, place, sightings.
--   The detail wins where it is the site's structured value and the list may be a guess: rooms, floor, point.
--   A floor and a point are taken whole from one side, never half from each.
--   The first publication is the earliest date that either side has.
CREATE VIEW listing_effective AS
SELECT
    l.id AS listing_id,
    l.source, l.external_id, l.place_id, l.url, l.title, l.photo_url,
    l.price_eur, l.previous_price_eur, l.price_changed_at,
    l.private_seller, l.bumped_at, l.first_seen_at, l.last_seen_at,
    l.area_m2,
    COALESCE(d.rooms, l.rooms) AS rooms,
    CASE WHEN d.floor IS NOT NULL THEN d.floor ELSE l.floor END AS floor,
    CASE WHEN d.floor IS NOT NULL THEN d.floor_to ELSE l.floor_to END AS floor_to,
    CASE WHEN d.lat IS NOT NULL THEN d.lat ELSE l.lat END AS lat,
    CASE WHEN d.lat IS NOT NULL THEN d.lon ELSE l.lon END AS lon,
    CASE WHEN d.lat IS NOT NULL THEN d.location_precision ELSE l.location_precision END AS location_precision,
    CASE
        WHEN d.published_at IS NULL THEN l.published_at
        WHEN l.published_at IS NULL THEN d.published_at
        ELSE MIN(l.published_at, d.published_at)
    END AS published_at,
    d.id IS NOT NULL AS has_detail
FROM listing l
LEFT JOIN listing_detail d ON d.listing_id = l.id
