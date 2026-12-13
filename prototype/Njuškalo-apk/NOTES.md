# Njuškalo Android API investigation

## Verdict

The Android API can currently be reproduced from a server without running Android.

Five requests from `john` succeeded with HTTP 200. The requests used the app's public client-credentials flow, a fixed synthetic Android fingerprint, the returned bearer token, and the returned cookies. The requests did not send the dynamic ShieldSquare signature headers.

For this project, the API is preferable to scraping the website for listing ingestion. It returns typed JSON, supports server-side pagination and filters, and exposes a full image gallery and structured detail elements. Keep the website implementation as a fallback because this API is undocumented and protected by the same anti-bot system as the website.

## Application build

| Item | Value |
|---|---|
| Package | `com.undabot.android.njuskalo` |
| Version name | `7.21.0g` |
| Version code | `10005613` |
| Minimum SDK | `29` |
| Target SDK | `37` |
| Production host | `https://iapi.njuskalo.hr` |

The XAPK metadata is in `xapk/manifest.json`.

## Base URLs

`kv0.java` defines these production endpoints:

- Resource and authentication base: `https://iapi.njuskalo.hr/ccapi/`
- Nuka base: `https://iapi.njuskalo.hr/`

`bz7.java` appends `v2/` to the Retrofit base. Relative routes therefore start at:

```text
https://iapi.njuskalo.hr/ccapi/v2/
```

Routes whose annotation starts with `/ccapi/...` are absolute from the host root. For example, `/ccapi/v4/ad-browse` does not use the appended `/v2/` path.

## Authentication

### Public session

The app creates an anonymous public session with OAuth client credentials:

```http
POST /ccapi/v2/token
Authorization: Basic base64(client_id:client_secret)
Accept: application/json
Content-Type: application/x-www-form-urlencoded;charset=UTF-8
User-Agent: <Android user agent>
X-Fingerprint: <Android ID>

grant_type=client_credentials
```

The embedded production credentials are:

```text
client_id=<client id removed>
client_secret=<client secret removed>
```

The verified response contained:

```json
{
  "access_token": "<redacted>",
  "token_type": "Bearer",
  "expires_in": 21600,
  "scope": ""
}
```

`expires_in=21600` is six hours. Cache and reuse the token until shortly before expiry.

### Resource requests

Resource requests use:

```http
Authorization: Bearer <redacted>
Accept: application/vnd.api+json
Content-Type: application/vnd.api+json
User-Agent: <Android user agent>
X-Client-Application-Version: 10005613
X-Fingerprint: <stable installation fingerprint>
Cookie: <cookies returned by the API>
```

`X-Fingerprint` is the Android `Settings.Secure.ANDROID_ID` in the app. A fixed synthetic 16-character hexadecimal value worked in the live test. Use one stable random value per installation. Do not copy a real device identifier.

`X-Recommender-Fingerprint` is optional and is sent only when recommender consent exists.

### Private session

User login and refresh also use `/ccapi/v2/token`:

- `grant_type=password` for a private session.
- `grant_type=refresh_token` with `refresh_token` to refresh it.

Private authentication is not needed to browse public ads. It was not tested.

## ShieldSquare protection

The app installs `ShieldSquareInterceptor` before its normal API interceptors. The SDK uses:

- API cookies such as `__uzma`, `__uzmb`, `__uzmc`, and `__uzmd`.
- SDK-host cookies such as `__uzmaj`, `__uzmbj`, `__uzmcj`, and `__uzmdj`.
- Dynamic headers `zpst`, `zpsh1`, `zpsh2`, `zpset61`, and, after SDK initialization, `uzl`, `uzla`, and `uzlb`.
- Android ID, a timestamp, request path, device information, cookies, and SDK state when calculating signatures.

The embedded ShieldSquare configuration is:

```text
CID=<removed>
SDK secret=<SDK secret removed>
service=https://rwscus.shieldsquare.net/
```

The five live requests omitted every dynamic ShieldSquare header. All five returned HTTP 200. The token and detail responses issued `__uzm*` cookies, and the cookies were reused on later requests.

This proves that the dynamic ShieldSquare signature was not required for these low-rate requests. It does not prove that the headers will remain optional. Stop if a future response signals a block or captcha. Do not reproduce or bypass a challenge flow.

No `CertificatePinner` or static `sha256/...` certificate pin was found in the searched app code.

## Verified Zagreb rental recipe

The saved website state identifies:

- Flat rental category: `10920`
- Grad Zagreb location: `1153`

### Fetch filter definitions

```http
GET /ccapi/v4/ad-filter?filter[context]=browse&filter[mainCategoryId]=10920
```

The verified response contained one `ad-filter` resource with 27 filter elements and these sort choices:

- `new`, newest, default
- `old`, oldest
- `cheap`, lower price first
- `expensive`, higher price first

The filter element names were:

```text
locationIds
videoCallOption
price
includeOtherCategories
livingArea
petsAllowed
adsWithImages
flatBuildingType
flatFloorCount
numberOfRooms
balconyInfo
heatingSource
airConditioning
subjectEnergyCertificate
numberOfParkingSpots
parkingSpotType
availableFromDate
yearlyAvailability
buildingInfo
furnishLevelAndCondition
buildingFloorPosition
buildingFloorCount
otherAreas
functionalities
yearOfConstruction
yearOfRenovation
virtualTour
```

Fetch this endpoint instead of hard-coding every choice. Choice sets and validation constraints can change by category and app version.

### Browse listings

```http
GET /ccapi/v4/ad-browse
    ?page[limit]=30
    &page[offset]=0
    &filter[mainCategoryId]=10920
    &filter[locationIds]=1153
    &include=adListItems.image.variations,badges,category,mainImage.browseVariation,user
```

The verified response returned 30 primary `ad` resources and `meta.total=3951`.

Pagination is offset based:

```text
page[limit]=30
page[offset]=0,30,60,...
```

### Price and sort filters

Ranges map to nested filter keys. This recipe was verified live:

```http
GET /ccapi/v4/ad-browse
    ?page[limit]=5
    &page[offset]=0
    &filter[mainCategoryId]=10920
    &filter[locationIds]=1153
    &filter[price][min]=500
    &filter[price][max]=800
    &sort=cheap
    &include=adListItems.image.variations,badges,category,mainImage.browseVariation,user
```

The response returned five ads, all within the requested range, in nondecreasing price order. The response reported `meta.total=1250`.

Other range filters use the same form:

```text
filter[livingArea][min]
filter[livingArea][max]
filter[yearOfConstruction][min]
filter[yearOfConstruction][max]
```

Boolean filters use `1`, for example `filter[petsAllowed]=1`. Use the live `ad-filter` response when constructing select and multiple-choice filters.

### Ad detail

The app calls the relative Retrofit route `classified-page/{classifiedId}` with `include=360View`. With the `/ccapi/v2/` base, the request is:

```http
GET /ccapi/v2/classified-page/<classifiedId>?include=360View
```

The verified detail response contained one `classified-page` resource and 249 included resources.

### Text search

Source-derived recipe, not included in the live request budget:

```http
GET /ccapi/v4/ad-search
    ?page[limit]=30
    &page[offset]=0
    &filter[search]=<term>
    &filter[adaptedCategoryId]=<category-id>
    &include=adListItems.image.variations,badges,category,mainImage.browseVariation,user
```

The app also supports `tags` and `filter[firstCreatedTs]`.

### Search aggregations

These routes accept the same mapped filter query:

```text
GET /ccapi/v4/ad-search/category-aggregations
GET /ccapi/v4/ad-search/location-aggregations
GET /ccapi/v4/ad-search/price-ranges
```

For a category aggregation, the source builds `filter[categoryId][<id>]=1`. Search-by-image uses `filter[searchByImageRequestId]` instead.

## Response fields

### Browse response

Each primary resource has `type=ad`.

| Group | Fields |
|---|---|
| Identity | `id`, `title`, `webUrl`, `mobileUrl` |
| Text | `description`, `abstract`, `highlights` |
| Price | `price`, `formattedPrice`, `flatSalePriceMin`, `flatSalePriceMax`, `hidePrice`, `isPriceOnRequest`, `priceGrade` |
| Time | `createdAt`, `firstCreatedAt`, `expiresAt`, `deadline` |
| Classification | `condition`, `itemSize`, `location`, `isVauVau`, `isComparable` |
| Relationships | `mainImage`, `category`, `rootCategory`, `badges`, `user`, `trackingBreadcrumbs` |

Included resource types observed:

- `ad-image` and `ad-image-variation`
- `ad-category`
- `ad-badge`
- `ad-user`

`ad-user.attributes.displayName` can contain a person's or store's name. Treat it as personal data.

### Detail response

The primary `classified-page` attributes were:

```text
categoryId
forceWeb
isOnlinePaymentEnabled
mobileUrl
ownerId
savedCount
state
title
userType
webUrl
```

The content is represented by polymorphic `displayElements` and `actions`. Important included types were:

| Type | Content |
|---|---|
| `media-gallery-display-element` | Full gallery relationship |
| `mediaItem`, `imageVariation` | Original and variant image URLs |
| `price-display-element` | Primary formatted price and price metadata |
| `text-display-element` | Title, section labels, description, and attribute text |
| `key-value-display-element` | Structured listing attributes |
| `map-display-element`, `map-classified-list-item` | Approximate map location and nearby ads |
| `contact-info-display-element` | Seller/contact presentation and actions |
| `dial-phone-number-action` | Phone numbers |
| `call-to-action-group-display-element` | Contact actions |

The tested detail contained:

- 18 media items and 54 image variations.
- 27 key-value elements.
- One contact-info element.
- One phone-number action.
- One map element and 51 map listing items.

Names and phone numbers are redacted from this report. A value-free schema inventory is in `prototype/out/njuskalo-app/schema-inventory.redacted.json`. A redacted example is in `prototype/out/njuskalo-app/examples.redacted.json`.

### Redacted shape

```json
{
  "data": {
    "type": "classified-page",
    "id": "<classified-id>",
    "attributes": {
      "title": "<listing-title>",
      "categoryId": "<category-id>",
      "state": "<state>"
    },
    "relationships": {
      "displayElements": "<polymorphic resources>",
      "actions": "<action resources>"
    }
  },
  "included": [
    {
      "type": "contact-info-display-element",
      "attributes": {
        "usernameLabel": "<redacted-name>"
      }
    },
    {
      "type": "dial-phone-number-action",
      "attributes": {
        "phoneNumbers": ["<redacted-phone>"]
      }
    }
  ]
}
```

## Live request results

The request cap was five. Every request ran on `john`. Consecutive requests started at least 30 seconds after the preceding request finished.

| Request | Gap | Result | Saved body size | Main observation |
|---|---:|---:|---:|---|
| Public token | n/a | 200 | 779 bytes | Bearer token valid for six hours |
| Zagreb browse, limit 30 | 51 s | 200 | 130,695 bytes | 30 ads, total 3951 |
| First ad detail | 49 s | 200 | 152,074 bytes | 249 included resources, including contact data |
| Browse filter definition | 50 s | 200 | 110,706 bytes | 27 filters and four sort choices |
| Price-filtered browse | 185 s | 200 | 24,723 bytes | Five results, range and sort accepted |

No response was a captcha, authentication failure, rate-limit response, or block page. No retry was made.

Raw artifacts are under `prototype/out/njuskalo-app/`:

```text
01-token.*
02-browse.*
03-detail.*
04-filter.*
05-browse-filtered.*
```

The raw artifacts contain a bearer token, cookies, names, and a phone number. Never commit or publish them.

## Website comparison

The existing website prototype uses:

```text
https://www.njuskalo.hr/iznajmljivanje-stanova/zagreb?sort=new
```

It extracts `window.__INITIAL_STATE__` from HTML.

| Property | Website prototype | Android API |
|---|---|---|
| List transport | HTML plus embedded state | JSON:API |
| Saved list payload | 300,883-byte HTML | 130,695-byte JSON for 30 ads |
| Page composition | 25 regular and 6 promoted listings | 30 primary `ad` resources |
| Total at capture time | 3950 | 3951, captured later |
| Pagination | Website page number | `page[limit]` and `page[offset]` |
| Filtering | Web query and page state | Typed filter definition plus nested query filters |
| Main image | Present | Present with image variations |
| Full gallery in saved decode | Not present, only the listing image | 18 media items in the tested detail |
| Detail attributes | Description, 18 basic details, coordinates, owner metadata | 27 key-value elements plus polymorphic display elements |
| Phone in saved initial state | Not present | Present in a phone action |
| Parsing stability | Depends on page state and frontend layout | Depends on undocumented API schema and app version |
| Protection | `__uzm*` anti-bot cookies; prototype warns about 2-3 requests per minute | Same cookie family and ShieldSquare SDK; five low-rate requests succeeded |

The API list response is smaller and easier to normalize. The API detail response was larger than the saved detail HTML because it included the full gallery, map data, and nearby listings.

## Recommendation

Use the Android API behind a dedicated Njuškalo adapter.

Implementation rules:

1. Create one stable synthetic fingerprint per self-hosted installation.
2. Obtain and cache a public token. Refresh it before the six-hour expiry.
3. Reuse cookies and one HTTP session.
4. Fetch `ad-filter` for the category and map user filters from that response.
5. Browse with a conservative page size and request interval.
6. Store only fields needed by the application. Do not store phone numbers or seller names by default.
7. Detect 401, 403, 429, captcha headers, redirects, and non-JSON responses. Stop instead of retrying.
8. Keep the website parser behind the same adapter contract as a fallback.
9. Add fixture-based contract tests for the JSON:API resource types and required fields.
10. Recheck the APK configuration when the app version changes.

## Risks

- The API is undocumented and has no stability guarantee.
- The client ID, client secret, app version, base URL, endpoint versions, or response schema can change.
- ShieldSquare can start requiring its dynamic signatures or a captcha flow.
- The detail schema is polymorphic and can add unknown display-element types.
- Detail responses contain personal data, including names and phone numbers.
- Both the website and API can impose lower rate limits than the five-request test revealed.
- Njuškalo terms and applicable privacy rules still apply even when the data is technically accessible.

## Evidence in the decompile

| Finding | Source |
|---|---|
| Host and embedded OAuth credentials | `jadx/c5/sources/defpackage/kv0.java` |
| `/v2/` base path construction | `jadx/c5/sources/defpackage/bz7.java` |
| Basic authorization header | `jadx/c5/sources/defpackage/s51.java` |
| Token routes and grants | `jadx/c5/sources/com/undabot/android/session/service/auth/AuthApi.java`, `SessionController.java` |
| Resource headers | `jadx/c5/sources/com/undabot/android/adio/service/ResourceApiInterceptor.java` |
| Fingerprint source | `jadx/c5/sources/com/undabot/android/adio/service/FingerprintHeaders.java` |
| Browse/search endpoints | `jadx/c4/sources/defpackage/k10.java` |
| Browse/search query maps | `jadx/c4/sources/defpackage/vna.java`, `xna.java`, `zna.java` |
| Filter query mapping | `jadx/c4/sources/defpackage/bt5.java` and filter-value providers |
| Detail endpoint and include value | `jadx/c4/sources/defpackage/cd.java`, `hna.java` |
| Filter endpoint | `jadx/c4/sources/defpackage/rs5.java`, `NetworkFormElementsRepository.java` |
| Aggregation endpoints | `jadx/c5/sources/com/undabot/android/adio/service/JSONResourceApi.java` |
| ShieldSquare integration | `jadx/c4/sources/com/undabot/android/adio/service/auth/ShieldSquareCaptchaManagerImpl.java`, `defpackage/s6f.java`, `defpackage/r6f.java` |
| Browse and detail models | `jadx/c4/sources/defpackage/z00.java`, `AdDetailsResource.java` |

## Local inventory tool

`inventory.py` prints resource types and field names without printing values:

```bash
prototype/Njuškalo-apk/inventory.py \
  prototype/out/njuskalo-app/02-browse.body \
  prototype/out/njuskalo-app/03-detail.body \
  prototype/out/njuskalo-app/04-filter.body
```
