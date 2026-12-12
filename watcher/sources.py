"""Camera sources: how the watcher gets a still image from each kind of cam.

A cam in cams.json names its source:

    "source": { "type": "ozolio", "id": "EMB_NMXR000006D3" }

Each type is a Source subclass registered in SOURCES. To add a provider, write a
subclass that sets `type` and `required` and implements fetch(), and prepare() if
it needs to look something up (a stream server, a token) before the burst starts.

Only use a provider's public, unrestricted still images. If a cam's owner has
limited where it can be shown (a domain lock, a sign-in), leave it out.

This module only needs `requests`, imported when a fetch happens, so
scripts/check-cams.py can validate cams.json without the watcher's dependencies.
"""
from __future__ import annotations

import sys

UA = "spotted-watcher/1.0 (+https://spotted.lentil.red)"
TIMEOUT = 30


class Source:
    """A still-image source for one cam."""

    type = ""
    # Keys that must be set in the cam's "source" object, besides "type".
    required: tuple[str, ...] = ()

    def __init__(self, slug: str, conf: dict):
        self.slug = slug
        self.conf = conf

    def prepare(self) -> bool:
        """Runs once before the burst. Return False to skip the cam this run."""
        return True

    def fetch(self) -> bytes | None:
        """One still image (JPEG bytes), or None if it couldn't be fetched."""
        raise NotImplementedError

    def log(self, msg: str) -> None:
        print(f"  {self.slug} ({self.type}): {msg}", file=sys.stderr)

    def get_image(self, url: str) -> bytes | None:
        import requests

        try:
            r = requests.get(url, headers={"User-Agent": UA}, timeout=TIMEOUT)
            if r.status_code == 200 and r.headers.get("content-type", "").startswith("image/"):
                return r.content
            self.log(f"snapshot {r.status_code} {r.headers.get('content-type')}")
        except requests.RequestException as e:
            self.log(f"snapshot error: {e}")
        return None


class Ozolio(Source):
    """Ozolio cams: the public "poster" image, 1920x1080, refreshed about once a minute."""

    type = "ozolio"
    required = ("id",)
    URL = "https://relay.ozolio.com/pub.api?cmd=poster&oid={id}"

    def fetch(self) -> bytes | None:
        return self.get_image(self.URL.format(id=self.conf["id"]))


SOURCES: dict[str, type[Source]] = {cls.type: cls for cls in (Ozolio,)}


def problems(conf: object) -> list[str]:
    """What's wrong with a cam's "source" object, if anything."""
    if not isinstance(conf, dict):
        return ['needs a "source" object with a "type"']
    cls = SOURCES.get(conf.get("type", ""))
    if cls is None:
        return [f"unknown source type {conf.get('type')!r} (known: {', '.join(sorted(SOURCES))})"]
    return [f'{cls.type} source needs "{k}"' for k in cls.required if not conf.get(k)]


def make_source(cam: dict) -> Source:
    conf = cam["source"]
    return SOURCES[conf["type"]](cam["slug"], conf)
