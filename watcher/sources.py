"""Camera sources: how the watcher gets a still image from each kind of cam.

A cam in cams.json names its source:

    "source": { "type": "ozolio", "id": "EMB_NMXR000006D3" }

Types: ozolio (id), hls (url of the .m3u8 playlist), twitch (channel),
ipcamlive (alias), camzone (channel), hdontap (snapshot).
Each type is a Source subclass registered in SOURCES. To add a provider, write a
subclass that sets `type` and `required` and implements fetch(), and prepare() if
it needs to look something up (a stream server, a token) before the burst starts.

Only use a provider's public, unrestricted still images. If a cam's owner has
limited where it can be shown (a domain lock, a sign-in), leave it out.

This module imports `requests` and OpenCV only when a fetch happens, so
scripts/check-cams.py can validate cams.json without the watcher's dependencies.
"""
from __future__ import annotations

import hashlib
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
    # A cam can also turn it on with "slow": true in its source (some Ozolio posters
    # only refresh every few minutes).
    slow = False

    def __init__(self, slug: str, conf: dict):
        self.slug = slug
        self.conf = conf
        self.slow = bool(conf.get("slow", type(self).slow))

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

    If the playlist offers several variants, picks the smallest one at least
    MIN_WIDTH wide (detection works on 480 px), and moves on to the next if a
    variant's playlist can't be fetched: some servers list variants they don't
    serve. Each fetch downloads one segment (a few seconds of video, which can be
    several MB).

    Each fetch logs the segment it used and a fingerprint of the frame, so a run log shows
    whether the stream is moving on or sending the same picture again.
    """

    type = "hls"
    required = ("url",)
    MAX_WIDTH = 1920  # downscale bigger frames
    MIN_WIDTH = 640

    def prepare(self) -> bool:
        self.media_url = self.conf["url"]
        r = self.get(self.media_url)
        if r is None:
            return False
        variants = parse_variants(r.text)
        if not variants:
            return True
        for _, _, uri in pick_order(variants, self.MIN_WIDTH):
            url = urljoin(self.media_url, uri)
            if self.get(url) is not None:
                self.media_url = url
                self.log(f"variant {uri}")
                return True
        return False

    def fetch(self) -> bytes | None:
        import cv2

        r = self.get(self.media_url)
        if r is None:
            return None
        segments = [l.strip() for l in r.text.splitlines() if l.strip() and not l.startswith("#")]
        if not segments:
            self.log("playlist has no segments")
            return None
        sequence = next((l.split(":", 1)[1].strip() for l in r.text.splitlines()
                         if l.startswith("#EXT-X-MEDIA-SEQUENCE:")), "?")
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
        self.log(f"sequence {sequence} ({len(segments)} segments), segment {segments[-1].rsplit('/', 1)[-1]} "
                 f"{len(seg.content)} bytes {hashlib.sha256(seg.content).hexdigest()[:10]}, "
                 f"frame {w}x{h} {hashlib.sha256(frame.tobytes()).hexdigest()[:10]} "
                 f"brightness {frame.mean():.1f} contrast {frame.std():.1f}")
        if w > self.MAX_WIDTH:
            frame = cv2.resize(frame, (self.MAX_WIDTH, round(h * self.MAX_WIDTH / w)), interpolation=cv2.INTER_AREA)
        ok, jpeg = cv2.imencode(".jpg", frame, [cv2.IMWRITE_JPEG_QUALITY, 90])
        return jpeg.tobytes() if ok else None


def parse_variants(playlist: str) -> list[tuple[int, int, str]]:
    """(bandwidth, width, uri) for each variant in a master playlist; [] for a media playlist.

    width is 0 when the playlist doesn't give a RESOLUTION.
    """
    out, info = [], None
    for line in playlist.splitlines():
        line = line.strip()
        if line.startswith("#EXT-X-STREAM-INF:"):
            info = [0, 0]
            for attr in line.split(":", 1)[1].split(","):
                if attr.startswith("BANDWIDTH="):
                    info[0] = int(attr.split("=", 1)[1])
                elif attr.startswith("RESOLUTION=") and "x" in attr:
                    info[1] = int(attr.split("=", 1)[1].split("x")[0])
        elif line and not line.startswith("#") and info is not None:
            out.append((info[0], info[1], line))
            info = None
    return out


def pick_order(variants: list[tuple[int, int, str]], min_width: int) -> list[tuple[int, int, str]]:
    """Variants in the order to try: the ones at least min_width wide (or of unknown
    width) from the lowest bandwidth up, then the narrower ones from the widest down."""
    big = sorted(v for v in variants if v[1] == 0 or v[1] >= min_width)
    small = sorted((v for v in variants if 0 < v[1] < min_width), reverse=True)
    return big + small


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


class IPCamLive(Source):
    """IPCamLive cams: the player's public snapshot of the live stream, refreshed about once a minute.

    The cam's state is checked first: a cam whose owner turned on IPCamLive's domain
    lock is skipped (we only use unrestricted cams), and so is one that isn't streaming.
    """

    type = "ipcamlive"
    required = ("alias",)
    STATE = "https://g1.ipcamlive.com/player/getcamerastreamstate.php?alias={alias}"
    SNAPSHOT = "https://g1.ipcamlive.com/player/snapshot.php?alias={alias}"

    def prepare(self) -> bool:
        r = self.get(self.STATE.format(alias=self.conf["alias"]))
        if r is None:
            return False
        try:
            details = r.json()["details"]
        except (ValueError, KeyError, TypeError):
            self.log("unexpected stream state")
            return False
        if str(details.get("domainlockenabled")) != "0":
            self.log("domain-locked by its owner: not used")
            return False
        if str(details.get("streamavailable")) != "1":
            self.log("not streaming")
            return False
        return True

    def fetch(self) -> bytes | None:
        return self.get_image(self.SNAPSHOT.format(alias=self.conf["alias"]))


class Camzone(Source):
    """Camzone cams (San Diego Zoo Wildlife Alliance, SeaWorld): the player's public
    preview image, 1280x720, refreshed about once a minute."""

    type = "camzone"
    required = ("channel",)
    URL = "https://{channel}.preview.api.camzonecdn.com/previewimage"

    def fetch(self) -> bytes | None:
        return self.get_image(self.URL.format(channel=self.conf["channel"]))


class HDOnTap(Source):
    """HDOnTap cams (the Pennsylvania Game Commission's, among others): the public snapshot
    of a stream, 500x281 or 640x360, refreshed about every 2.5 minutes.

    "snapshot" is the name in the stream page's player settings (previewImg, or previews on
    pages with several cameras). portal.hdontap.com's robots.txt allows /snapshot/ only.
    """

    type = "hdontap"
    required = ("snapshot",)
    slow = True
    URL = "https://portal.hdontap.com/snapshot/{snapshot}"

    def fetch(self) -> bytes | None:
        return self.get_image(self.URL.format(snapshot=self.conf["snapshot"]))


SOURCES: dict[str, type[Source]] = {cls.type: cls for cls in (Ozolio, HLS, Twitch, IPCamLive, Camzone, HDOnTap)}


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
