# Before the repository goes public

The repository is private, and while the app is built it holds real data from the sites. Before it goes public:

- Remove what is left of `prototype/out/`: real responses with names, phone numbers, descriptions and seller
  ids. The detail scripts read `details/`, `cities/`, `raw/`, `njuskalo-app/0[234]-*.body`, `oglasnik-*.html`
  and `series/oglasnik/`. Cookies and tokens that the deleted research scripts left on disk are ignored by git,
  not deleted.
- Replace the pages in `tests/fixtures/` with anonymized pages of the same structure: they are real responses,
  with phone numbers and seller names.
- Check `prototype/mockups/` and `docs/` for real data.
- Rewrite the history (for example with `git filter-repo`), because older commits hold real data: all of
  `prototype/out/`, the screenshots of `docs/research/` (names, user names, phone numbers in photos), the client
  secret of Njuškalo's app in `prototype/Njuškalo-apk/NOTES.md`, a seller's phone number in an old
  `docs/sources/oglasnik.md`, and an example number in `docs/research/apify-njuskalo-scraper.md`.
- Search the whole history for phone numbers, e-mail addresses and tokens before the first public push.
