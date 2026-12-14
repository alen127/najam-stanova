# Before the repository goes public

The repository is private, and while the app is built it holds real data from the sites. Before it goes public:

- Remove what is left of `prototype/out/`: real responses with names, phone numbers, descriptions and seller
  ids. The detail scripts read `details/`, `cities/`, `raw/`, `njuskalo-app/0[234]-*.body`, `oglasnik-*.html`
  and `series/oglasnik/`. Cookies and tokens that the deleted research scripts left on disk are ignored by git,
  not deleted.
- Replace the pages in `tests/fixtures/` with anonymized pages of the same structure: they are real responses,
  with phone numbers and seller names. The tests replace the structured personal fields of the detail fixtures with
  made-up values, but the descriptions stay as the sellers wrote them: the description in
  `tests/fixtures/njuskalo/detail/35871494.json` has a real phone number. Replace the descriptions of the detail
  fixtures (`index/detail-*.data`, `njuskalo/detail/*.json`) and of the Oglasnik pages with made-up text.
- Give no copy of the database with the repository: `listing_detail.description` holds the descriptions as the
  sellers wrote them.
- Check `prototype/mockups/` and `docs/` for real data.
- Rewrite the history (for example with `git filter-repo`), because older commits hold real data: all of
  `prototype/out/`, the screenshots of `docs/research/` (names, user names, phone numbers in photos), the client
  secret of Njuškalo's app in `prototype/Njuškalo-apk/NOTES.md`, a seller's phone number in an old
  `docs/sources/oglasnik.md`, and an example number in `docs/research/apify-njuskalo-scraper.md`.
- Search the whole history for phone numbers, e-mail addresses and tokens before the first public push.
