#!/usr/bin/env python3
"""Checks cams.json for mistakes: unknown sites or animals, duplicate slugs, bad hours.

Cams with "alerts": false are links to feeds Spotted can't watch (YouTube, sign-ins, locked players,
fish tanks): never enabled, with a "via" saying why. A site with only those needs no hours.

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

# Why a feed can't be watched (see "via" on cams with "alerts": false). Keep in step with FEED_VIA in lib.php.
VIA = {"youtube", "zoolife", "earthcam", "zoo-site", "busy", "hdontap"}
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

    sites = slugs(cfg.get("sites", []), "site")
    animals = slugs(cfg.get("animals", []), "animal")
    slugs(cfg.get("cams", []), "cam")
    if not sites:
        errors.append("no sites listed")

    watched_sites = {c.get("site") for c in cfg.get("cams", []) if c.get("enabled")}
    for z in cfg.get("sites", []):
        if z.get("slug") not in watched_sites and "hours" not in z and "timezone" not in z:
            continue
        try:
            ZoneInfo(z.get("timezone", ""))
        except Exception:
            errors.append(f"site {z.get('slug')!r}: unknown timezone {z.get('timezone')!r}")
        try:
            start = dt.time.fromisoformat(z["hours"]["start"])
            end = dt.time.fromisoformat(z["hours"]["end"])
            if start >= end:
                errors.append(f"site {z['slug']!r}: hours start after they end")
        except (KeyError, TypeError, ValueError):
            errors.append(f"site {z.get('slug')!r}: hours need start and end as HH:MM")

    used_animals: set[str] = set()
    for c in cfg.get("cams", []):
        s = c.get("slug")
        if c.get("site") not in sites:
            errors.append(f"cam {s!r}: site {c.get('site')!r} is not in sites")
        cam_animals = c.get("animals") or []
        if not cam_animals:
            errors.append(f"cam {s!r}: list at least one animal")
        for a in cam_animals:
            if a not in animals:
                errors.append(f"cam {s!r}: animal {a!r} is not in animals")
        used_animals.update(cam_animals)
        if c.get("alerts") is False:
            if c.get("enabled"):
                errors.append(f"cam {s!r}: a cam without alerts can't be enabled")
            if c.get("via") not in VIA:
                errors.append(f"cam {s!r}: via must be one of {', '.join(sorted(VIA))}")
            if "youtube" in c and not re.match(r"^[A-Za-z0-9_-]{11}$", str(c["youtube"])):
                errors.append(f"cam {s!r}: youtube must be an 11-character video id")
            if "youtube_channel" in c and not re.match(r"^UC[A-Za-z0-9_-]{22}$", str(c["youtube_channel"])):
                errors.append(f"cam {s!r}: youtube_channel must be a channel id (UC…)")
            if "why" in c and not (isinstance(c["why"], str) and c["why"].strip()):
                errors.append(f"cam {s!r}: why must be a short sentence")
            if not str(c.get("page", "")).startswith("https://"):
                errors.append(f"cam {s!r}: a cam without alerts needs an https page to link to")
        if c.get("hidden") and c.get("enabled"):
            errors.append(f"cam {s!r}: a hidden cam can't be enabled")
        if c.get("enabled"):
            errors.extend(f"cam {s!r}: {p}" for p in source_problems(c.get("source")))
        color = (c.get("detection") or {}).get("ignore_color")
        if color is not None:
            ranges = [color.get("hsv_min"), color.get("hsv_max")]
            if not all(isinstance(r, list) and len(r) == 3 and all(isinstance(v, int) and 0 <= v <= 255 for v in r)
                       for r in ranges) or not 0 < color.get("min_frac", 0) <= 1:
                errors.append(f"cam {s!r}: ignore_color needs hsv_min and hsv_max (3 numbers, 0-255) and min_frac (0-1)")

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
