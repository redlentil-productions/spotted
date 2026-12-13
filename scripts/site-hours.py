#!/usr/bin/env python3
"""Prints which sites with live cams are within camera hours right now.

Exits 0 if at least one is open, 1 if none are. The watcher workflow uses this to
skip runs early without installing anything (standard library only).
"""
from __future__ import annotations

import datetime as dt
import json
import sys
from pathlib import Path
from zoneinfo import ZoneInfo


def open_sites(cfg: dict, now: dt.datetime) -> list[str]:
    live = {c.get("site") for c in cfg["cams"] if c.get("enabled")}
    out = []
    for z in cfg["sites"]:
        if z["slug"] not in live:
            continue
        local = now.astimezone(ZoneInfo(z["timezone"])).time()
        if dt.time.fromisoformat(z["hours"]["start"]) <= local <= dt.time.fromisoformat(z["hours"]["end"]):
            out.append(z["slug"])
    return out


def main() -> int:
    path = Path(sys.argv[1] if len(sys.argv) > 1 else Path(__file__).resolve().parent.parent / "cams.json")
    sites = open_sites(json.loads(path.read_text()), dt.datetime.now(dt.timezone.utc))
    print("Open: " + ", ".join(sites) if sites else "No site is within camera hours.")
    return 0 if sites else 1


if __name__ == "__main__":
    sys.exit(main())
