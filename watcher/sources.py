"""Camera sources: how the watcher gets a still image from each kind of cam.

A cam in cams.json names its source:

    "source": { "type": "ozolio", "id": "EMB_NMXR000006D3" }

Types: ozolio (id), hls (url of the .m3u8 playlist), twitch (channel).
Each type is a Source subclass registered in SOURCES. To add a provider, write a
subclass that sets `type` and `required` and implements fetch(), and prepare() if
it needs to look something up (a stream server, a token) before the burst starts.

Only use a provider's public, unrestricted still images. If a cam's owner has
limited where it can be shown (a domain lock, a sign-in), leave it out.

This module imports `requests` and OpenCV only when a fetch happens, so
scripts/check-cams.py can validate cams.json without the watcher's dependencies.
"""
from __future__ import annotations

import os
import sys
import tempfile
from urllib.parse import urljoin

UA = "spotted-watcher/1.0 (+https://spotted.lentil.red)"
TIMEOUT = 30


class Source:
    """A still-image source for one cam."""

    type = ""
    # Keys that must be set in the cam's "source" object, besides "type".
    required: tuple[str, ...] = ()
    # True when the image changes less often than the burst spans (a few minutes).
    # The watcher then also compares against the image kept from the previous run,
    # and a run that sees no new image leaves the cam's streak as it was.
    slow = False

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

    def get(self, url: str, **kw):
        """GET with our user agent; the response, or None after logging why."""
        import requests

        try:
            r = requests.get(url, headers={"User-Agent": UA}, timeout=TIMEOUT, **kw)
            if r.status_code == 200:
                return r
            self.log(f"{url} -> {r.status_code}")
        except requests.RequestException as e:
            self.log(f"{url}: {e}")
        return None

    def get_image(self, url: str, **kw) -> bytes | None:
        r = self.get(url, **kw)
        if r is not None and r.headers.get("content-type", "").startswith("image/"):
            return r.content
        if r is not None:
            self.log(f"not an image: {r.headers.get('content-type')}")
        return None


class Ozolio(Source):
    """Ozolio cams: the public "poster" image, 1920x1080, refreshed about once a minute."""

    type = "ozolio"
    required = ("id",)
    URL = "https://relay.ozolio.com/pub.api?cmd=poster&oid={id}"

    def fetch(self) -> bytes | None:
        return self.get_image(self.URL.format(id=self.conf["id"]))


class HLS(Source):
    """A public HLS stream (.m3u8): the first frame of the newest segment.

    Picks the lowest-bandwidth variant if the playlist offers several. Each fetch
    downloads one segment (a few seconds of video, which can be several MB).
    """

    type = "hls"
    required = ("url",)
    MAX_WIDTH = 1920  # downscale bigger frames; detection works on 480 px anyway

    def prepare(self) -> bool:
        self.media_url = self.conf["url"]
        r = self.get(self.media_url)
        if r is None:
            return False
        variants = parse_variants(r.text)
        if variants:
            self.media_url = urljoin(self.media_url, min(variants)[1])
        return True

    def fetch(self) -> bytes | None:
        import cv2

        r = self.get(self.media_url)
        if r is None:
            return None
        segments = [l.strip() for l in r.text.splitlines() if l.strip() and not l.startswith("#")]
        if not segments:
            self.log("playlist has no segments")
            return None
        seg = self.get(urljoin(self.media_url, segments[-1]))
        if seg is None:
            return None
        fd, path = tempfile.mkstemp(suffix=".ts")
        try:
            with os.fdopen(fd, "wb") as f:
                f.write(seg.content)
            cap = cv2.VideoCapture(path)
            ok, frame = cap.read()
            cap.release()
        finally:
            os.unlink(path)
        if not ok:
            self.log("could not decode a frame from the segment")
            return None
        h, w = frame.shape[:2]
        if w > self.MAX_WIDTH:
            frame = cv2.resize(frame, (self.MAX_WIDTH, round(h * self.MAX_WIDTH / w)), interpolation=cv2.INTER_AREA)
        ok, jpeg = cv2.imencode(".jpg", frame, [cv2.IMWRITE_JPEG_QUALITY, 90])
        return jpeg.tobytes() if ok else None


def parse_variants(playlist: str) -> list[tuple[int, str]]:
    """(bandwidth, uri) for each variant in a master playlist; [] for a media playlist."""
    out, bandwidth = [], None
    for line in playlist.splitlines():
        line = line.strip()
        if line.startswith("#EXT-X-STREAM-INF:"):
            bandwidth = 0
            for attr in line.split(":", 1)[1].split(","):
                if attr.startswith("BANDWIDTH="):
                    bandwidth = int(attr.split("=", 1)[1])
        elif line and not line.startswith("#") and bandwidth is not None:
            out.append((bandwidth, line))
            bandwidth = None
    return out


class Twitch(Source):
    """A Twitch channel's public preview image, which Twitch refreshes about every 5 minutes.

    When the channel is offline Twitch redirects to a placeholder; that counts as no image.
    """

    type = "twitch"
    required = ("channel",)
    slow = True
    URL = "https://static-cdn.jtvnw.net/previews-ttv/live_user_{channel}-1280x720.jpg"

    def fetch(self) -> bytes | None:
        import requests

        url = self.URL.format(channel=self.conf["channel"].lower())
        try:
            r = requests.get(url, headers={"User-Agent": UA}, timeout=TIMEOUT, allow_redirects=False)
        except requests.RequestException as e:
            self.log(f"{url}: {e}")
            return None
        if r.is_redirect:
            self.log("channel is offline")
            return None
        if r.status_code == 200 and r.headers.get("content-type", "").startswith("image/"):
            return r.content
        self.log(f"{url} -> {r.status_code} {r.headers.get('content-type')}")
        return None


SOURCES: dict[str, type[Source]] = {cls.type: cls for cls in (Ozolio, HLS, Twitch)}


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
