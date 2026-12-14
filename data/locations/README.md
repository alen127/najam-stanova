# Locations

`bin/console app:locations:seed` reads the `*.json` files here. Each file holds one city of our tree and the places
of the sites that stand for it.

`elements` are in the Overpass JSON format, with only the tags that the seed reads: the county (a relation of
`admin_level=4`), the city (a relation of `admin_level=7`, or the `place=city` node for Zagreb) and its districts
(relations of `admin_level=9`, where OpenStreetMap has them: Varaždin has none). OpenStreetMap draws the City of
Zagreb once, as the county, so the city of Zagreb is its `place=city` node.

`sites` gives, per site, the place that stands for the city (`city`) and, when the site has the city below a county,
the place of that county (`county`). The ids are the sites' own. The seed creates the places that are missing and sets
`watched` on every city place: the hourly fetch asks the site for each watched place. A county place is never
watched. On every site but Zagreb's, the city is below its county.

The `elements` are cut from the OpenStreetMap extracts in `osm/`: `osm-hr.json` has every county and city of
Croatia, and `osm-<city>.json` has one city with the areas and places inside it. To add a city:

1. Find the ids of the city and its county on each site, and write them to `data/locations/<city>.json` as `sites`.
   - Oglasnik: `https://oglasnik.hr/bapi/location/county` lists the counties, and
     `https://oglasnik.hr/bapi/location/county/<county id>` lists the cities of one county.
   - Index: `https://www.index.hr/oglasi/lokacije.json?query=<name>&q=<name>&text=<name>&term=<name>&search=<name>`
     (the site's search box sends all five) lists the places with that name. The city is the entry with
     `level` 2, and its `countyId` is the county.
   - Njuškalo: the app API (`docs/sources/njuskalo.md`) lists the counties at
     `/ccapi/v2/form-data/choice/location` and the cities of a county at
     `/ccapi/v2/form-data/choice/location?filter[parent]=<county id>`.
2. Find the city's relation in `osm/osm-hr.json` (`jq '.elements[] | select(.tags.admin_level == "7" and .tags.name
   == "Grad Varaždin") | .id'`), and fetch its extract from Overpass:

   ```sh
   curl -sS https://overpass-api.de/api/interpreter --data-urlencode 'data=[out:json][timeout:180];rel(<relation id>)->.c;.c map_to_area->.a;(.c;rel(area.a)[boundary=administrative][admin_level~"^(8|9|10|11)$"];nwr(area.a)[place~"^(suburb|quarter|neighbourhood|city_block|village|hamlet|isolated_dwelling|locality|town|city)$"];);out tags center;' > data/locations/osm/osm-<city>.json
   ```

   `osm-hr.json` comes from `[out:json][timeout:180];area["ISO3166-1"="HR"][admin_level=2]->.hr;rel(area.hr)[boundary=administrative][admin_level~"^(4|7)$"];out tags center;`.
3. Add the city and its county code (`ISO3166-2`) to the loop below and run it.

```sh
L=data/locations/osm
keep='def keep: {type, id, tags: (.tags | with_entries(select(.key | IN("name", "admin_level", "place"))))};'
f=data/locations/zagreb.json
jq --slurpfile hr $L/osm-hr.json --slurpfile city $L/osm-zagreb.json "$keep"'
  .osm3s = $city[0].osm3s | .elements = (
      [$hr[0].elements[] | select(.type == "relation" and .tags.admin_level == "4" and .tags["ISO3166-2"] == "HR-21")]
    + [$city[0].elements[] | select((.type == "node" and .id == 1551865419) or (.type == "relation" and .tags.admin_level == "9"))]
    | map(keep))' $f > $f.new && mv $f.new $f
for c in varazdin:HR-05 split:HR-17 rijeka:HR-08 osijek:HR-14 zadar:HR-13; do
  f=data/locations/${c%:*}.json
  jq --slurpfile hr $L/osm-hr.json --slurpfile city $L/osm-${c%:*}.json --arg county ${c#*:} "$keep"'
    .osm3s = $city[0].osm3s | .elements = (
        [$hr[0].elements[] | select(.type == "relation" and .tags.admin_level == "4" and .tags["ISO3166-2"] == $county)]
      + [$city[0].elements[] | select(.type == "relation" and (.tags.admin_level | IN("7", "9")))]
      | map(keep))' $f > $f.new && mv $f.new $f
done
```

The data is © OpenStreetMap contributors, under the ODbL: https://www.openstreetmap.org/copyright.
