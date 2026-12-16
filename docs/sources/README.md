# Sources

The app reads Njuškalo, Index Oglasi and Oglasnik. Each file here is the reference for one site: the requests, the fields and what was measured in them.

The measurements were made on responses saved in `prototype/out/`. They hold personal data, so the repository does not
have them.

No existing service does what the app does:

- najam.hr searches 8 sites, but it does not read them. It builds filtered links to the sites and shows only the
  ads that agencies send it as XML feeds, so private ads are missing.
- Njuškalo's own saved searches notify about every six hours, and they cover Njuškalo only.
- The paid aggregators with notifications (Rentbird, Stekkies, RentHunter) cover the Netherlands. flathunter
  (open source, self-hosted) reads German, Spanish and Italian sites. notify-me reads Njuškalo and Index, not
  Oglasnik.
- Trackers (Huntr, NestTrack, CazaHQ) keep the ads that a person finds by hand. They do not fetch.

What the sites show a person, and the app's table has to handle:

- Only Index shows whether the seller is a business, and only Index shows a price cut (the old price and a
  percentage). Njuškalo says "private" only on the ad page. Oglasnik does not show it.
- The date on a card means different things. Index shows the first publication on a promoted ad and the last
  renewal on the others. Njuškalo's "Oglas objavljen" is the last renewal. Oglasnik shows no date.
- Promoted ads come first on Index ("Promovirano") and Njuškalo ("Istaknuto", also inside the list by date).
- Titles and fields disagree on area and rooms on Index and Oglasnik. The app reads the field where the site has one.
- Index and Njuškalo draw a circle for an approximate location. Njuškalo's map leaves out the ads without an
  exact location, about 70% of them.
