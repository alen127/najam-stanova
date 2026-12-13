#!/usr/bin/env python3
"""Print a value-free schema inventory for saved Njuškalo JSON:API responses."""

from __future__ import annotations

import argparse
import json
from collections import Counter, defaultdict
from pathlib import Path
from typing import Any

SENSITIVE_TERMS = (
    "address",
    "contact",
    "email",
    "first_name",
    "firstname",
    "last_name",
    "lastname",
    "name",
    "phone",
    "seller",
    "telephone",
    "username",
)


def keys_by_type(resources: list[dict[str, Any]]) -> dict[str, dict[str, set[str]]]:
    inventory: dict[str, dict[str, set[str]]] = defaultdict(
        lambda: {"attributes": set(), "relationships": set()}
    )
    for resource in resources:
        resource_type = str(resource.get("type", "<missing>"))
        attributes = resource.get("attributes") or {}
        relationships = resource.get("relationships") or {}
        if isinstance(attributes, dict):
            inventory[resource_type]["attributes"].update(attributes)
        if isinstance(relationships, dict):
            inventory[resource_type]["relationships"].update(relationships)
    return inventory


def sensitive_paths(value: Any, path: str = "$") -> list[str]:
    paths: list[str] = []
    if isinstance(value, dict):
        for key, child in value.items():
            child_path = f"{path}.{key}"
            normalized = key.lower().replace("-", "_")
            if any(term in normalized for term in SENSITIVE_TERMS):
                paths.append(child_path)
            paths.extend(sensitive_paths(child, child_path))
    elif isinstance(value, list):
        for child in value:
            paths.extend(sensitive_paths(child, f"{path}[]"))
    return paths


def summarize(path: Path) -> dict[str, Any]:
    document = json.loads(path.read_text())
    data = document.get("data")
    primary = data if isinstance(data, list) else [data] if isinstance(data, dict) else []
    included = document.get("included") or []
    resources = [resource for resource in primary + included if isinstance(resource, dict)]
    inventory = keys_by_type(resources)

    return {
        "file": str(path),
        "top_level_keys": sorted(document),
        "primary_count": len(primary),
        "included_count": len(included),
        "resource_type_counts": dict(sorted(Counter(r.get("type", "<missing>") for r in resources).items())),
        "resource_fields": {
            resource_type: {
                "attributes": sorted(fields["attributes"]),
                "relationships": sorted(fields["relationships"]),
            }
            for resource_type, fields in sorted(inventory.items())
        },
        "sensitive_key_paths": sorted(set(sensitive_paths(document))),
    }


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("files", nargs="+", type=Path)
    parser.add_argument("--json", action="store_true", help="emit JSON instead of readable text")
    args = parser.parse_args()

    summaries = [summarize(path) for path in args.files]
    if args.json:
        print(json.dumps(summaries, ensure_ascii=False, indent=2))
        return

    for summary in summaries:
        print(f"# {summary['file']}")
        print(f"primary={summary['primary_count']} included={summary['included_count']}")
        print("types:")
        for resource_type, count in summary["resource_type_counts"].items():
            print(f"  {resource_type}: {count}")
        print("fields:")
        for resource_type, fields in summary["resource_fields"].items():
            print(f"  {resource_type}")
            print(f"    attributes: {', '.join(fields['attributes']) or '-'}")
            print(f"    relationships: {', '.join(fields['relationships']) or '-'}")
        print("sensitive key paths (values omitted):")
        for sensitive_path in summary["sensitive_key_paths"]:
            print(f"  {sensitive_path}")
        print()


if __name__ == "__main__":
    main()
