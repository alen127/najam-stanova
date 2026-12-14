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

The `elements` are cut from the OpenStreetMap extracts in `prototype/out/locations/`. To make them again (a new city
starts as a file with its `sites` only, and a line below):

```sh
L=prototype/out/locations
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
