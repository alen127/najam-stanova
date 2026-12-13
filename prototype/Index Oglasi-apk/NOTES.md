# Index Oglasi Android app

There is no Index Oglasi Android app. The publisher has one app on Google Play,
and that app has no classifieds.

## Evidence

- Google Play developer page `Index.hr` lists one app: `hr.index.indexme`
  ("Index.hr", news, 100k+ installs, Play shows 1.5.6 from 3 Dec 2026).
- Play returns 404 for `hr.index.oglasi`, `hr.index.indexoglasi`, `hr.indexoglasi`,
  `hr.index.oglasi.android`, `com.index.oglasi`.
- Play, APKPure and APKMirror searches for "index oglasi" find no such app.
- App Store search (country hr): only "Index.me" (`com.plavatvornica.hr.IndexMe`),
  the iOS twin of the news app.
- index.hr/oglasi HTML links to no app store.

## The APK that exists

- `apk/hr.index.indexme-1.5.7.apk` from APKPure (single APK, not split).
- `jadx-indexme/`: jadx 1.5.7, `--no-res`, 9221 of 9278 classes (the JVM was
  killed by the 10 GB container near the end; `hr.index.*` is complete).
- Retrofit base URL `https://api3.index.hr/api/` (`L4/p.java`).
- All endpoints are in `hr/index/indexme/base/rest/RestInterface.java`:
  articles, breakingnews, comments, tags, weather, profile, settings/v2/menu,
  settings/midas, contact; push registration on `factorypush.index.hr`;
  login on `sso.index.hr`. No ads/classifieds, search of listings, or locations.
- The string "oglas" does not occur in the dex files. In `resources.arsc` it only
  means "advertisement" (AdMob, Didomi consent text).
- The menu model (`models/categories/Category.java`) has `id`, `parentId`,
  `title`; there is no URL field, so the menu cannot even link out to Oglasi.

## Requests sent

None to Index servers. No listings API exists to test.
