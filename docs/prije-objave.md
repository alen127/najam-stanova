# Prije objave repozitorija

Repozitorij je privatan i dok traje razvoj nosi stvarne podatke s oglasnika. Prije nego postane javan:

- Ukloniti `prototype/out/`: stvarni odgovori oglasnika s imenima, brojevima telefona, opisima, kolačićima i
  tokenima. Za testove i mockove ostaviti samo anonimizirane primjerke s istom strukturom.
- Ukloniti `client_secret` Njuškalove aplikacije iz `prototype/Njuškalo-apk/NOTES.md`; adapter ga čita iz
  konfiguracije.
- Pregledati `prototype/mockups/` i `docs/` na stvarne podatke.
- Ukloniti ili zamutiti `docs/research/screenshots/providers/`: snimke oglasnika sa stvarnim imenima i
  korisničkim imenima oglašivača, brojevima telefona na fotografijama, fotografijama stanova i opisima oglasa.
- Prepisati povijest (npr. `git filter-repo`), jer su ti podaci u starim commitima. Stari `docs/sources/oglasnik.md`
  imao je broj telefona oglašivača, a `docs/research/apify-njuskalo-scraper.md` broj iz primjera.
- Provjeriti cijelu povijest na uzorke telefona, e-mailova i tokena prije prvog javnog pusha.
