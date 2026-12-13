# Locations

`bin/console app:locations:seed` reads the `*.json` files here. Each file holds one city of our tree: its
county (a relation of `admin_level=4`), the city (a relation of `admin_level=7`, or the `place=city` node for
Zagreb) and its districts (relations of `admin_level=9`). The files are in the Overpass JSON format, with only the
tags that the seed reads.

`zagreb.json` is cut from the OpenStreetMap extracts in `prototype/out/locations/`. OpenStreetMap draws the City of
Zagreb once, as the county, so the city of Zagreb is its `place=city` node. To make the file again:

```sh
L=prototype/out/locations
jq -n --slurpfile hr $L/osm-hr.json --slurpfile city $L/osm-zagreb.json '
  def keep: {type, id, tags: (.tags | with_entries(select(.key | IN("name", "admin_level", "place"))))};
  {osm3s: $city[0].osm3s, elements: (
      [$hr[0].elements[] | select(.type == "relation" and .tags.admin_level == "4" and .tags["ISO3166-2"] == "HR-21")]
    + [$city[0].elements[] | select((.type == "node" and .id == 1551865419) or (.type == "relation" and .tags.admin_level == "9"))]
    | map(keep))}' > data/locations/zagreb.json
```

The data is © OpenStreetMap contributors, under the ODbL: https://www.openstreetmap.org/copyright.
