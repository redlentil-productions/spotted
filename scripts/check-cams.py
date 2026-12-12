#!/usr/bin/env python3
"""Checks cams.json for mistakes: unknown zoos or animals, duplicate slugs, bad hours.

Run before deploying (build-web.sh runs it). Exits 1 and lists the problems if any.
"""
from __future__ import annotations

import datetime as dt
import json
import re
import sys
from pathlib import Path
from zoneinfo import ZoneInfo

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "watcher"))
from sources import problems as source_problems  # noqa: E402

SLUG = re.compile(r"^[a-z0-9][a-z0-9-]{0,63}$")


def check(cfg: dict) -> list[str]:
    errors: list[str] = []

    def slugs(items: list, what: str) -> set[str]:
        seen: set[str] = set()
        for item in items:
            s = item.get("slug", "")
            if not SLUG.match(s):
                errors.append(f"{what} {s!r}: slug must be lowercase letters, digits and hyphens")
            if s in seen:
                errors.append(f"{what} {s!r}: duplicate slug")
            seen.add(s)
            if not item.get("name"):
                errors.append(f"{what} {s!r}: missing name")
        return seen

    zoos = slugs(cfg.get("zoos", []), "zoo")
    animals = slugs(cfg.get("animals", []), "animal")
    slugs(cfg.get("cams", []), "cam")
    if not zoos:
        errors.append("no zoos listed")

    for z in cfg.get("zoos", []):
        try:
            ZoneInfo(z.get("timezone", ""))
        except Exception:
            errors.append(f"zoo {z.get('slug')!r}: unknown timezone {z.get('timezone')!r}")
        try:
            start = dt.time.fromisoformat(z["hours"]["start"])
            end = dt.time.fromisoformat(z["hours"]["end"])
            if start >= end:
                errors.append(f"zoo {z['slug']!r}: hours start after they end")
        except (KeyError, TypeError, ValueError):
            errors.append(f"zoo {z.get('slug')!r}: hours need start and end as HH:MM")

    used_animals: set[str] = set()
    for c in cfg.get("cams", []):
        s = c.get("slug")
        if c.get("zoo") not in zoos:
            errors.append(f"cam {s!r}: zoo {c.get('zoo')!r} is not in zoos")
        cam_animals = c.get("animals") or []
        if not cam_animals:
            errors.append(f"cam {s!r}: list at least one animal")
        for a in cam_animals:
            if a not in animals:
                errors.append(f"cam {s!r}: animal {a!r} is not in animals")
        used_animals.update(cam_animals)
        if c.get("enabled"):
            errors.extend(f"cam {s!r}: {p}" for p in source_problems(c.get("source")))

    for a in sorted(animals - used_animals):
        errors.append(f"animal {a!r}: no cam shows it")
    return errors


def main() -> int:
    path = Path(sys.argv[1] if len(sys.argv) > 1 else Path(__file__).resolve().parent.parent / "cams.json")
    errors = check(json.loads(path.read_text()))
    for e in errors:
        print(f"cams.json: {e}", file=sys.stderr)
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
