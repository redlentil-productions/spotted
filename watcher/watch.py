#!/usr/bin/env python3
"""Spotted watcher: checks the cams in cams.json for animal activity.

Each run takes a short burst of snapshots from every enabled cam (see
sources.py for how each kind of cam is fetched), looks for movement between them, and
when a cam shows movement on enough consecutive runs, posts the annotated
snapshot to the Spotted web app, which notifies subscribers.

Environment:
  SPOTTED_ENDPOINT  URL of api/sighting.php (alerts are only sent when set)
  SPOTTED_SECRET    shared secret for signing alerts
  DRY_RUN           "1" to detect and save images without sending alerts
"""
from __future__ import annotations

import argparse
import concurrent.futures as cf
import datetime as dt
import hashlib
import hmac
import json
import os
import sys
import time
from pathlib import Path
from zoneinfo import ZoneInfo

import cv2
import numpy as np
import requests

from sources import UA, make_source

ROOT = Path(__file__).resolve().parent.parent


def load_config(path: Path) -> dict:
    return json.loads(path.read_text())


def within_hours(site: dict, now: dt.datetime) -> bool:
    """Whether it's camera hours at a site, in the site's own time zone."""
    local = now.astimezone(ZoneInfo(site["timezone"])).time()
    start = dt.time.fromisoformat(site["hours"]["start"])
    end = dt.time.fromisoformat(site["hours"]["end"])
    return start <= local <= end


def decode(jpeg: bytes) -> np.ndarray | None:
    img = cv2.imdecode(np.frombuffer(jpeg, np.uint8), cv2.IMREAD_COLOR)
    return img


def is_smeared(img: np.ndarray) -> bool:
    """A partly decoded video frame: the last good row is repeated down the rest of the picture."""
    gray = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY).astype(np.float32)
    bottom = gray[-max(2, gray.shape[0] // 5):]
    if bottom[-1].std() < 10:  # a plain last row (a dark cam, a black bar) says nothing
        return False
    return float(np.abs(bottom - bottom[-1]).mean(axis=1).max()) < 4


def work_frame(img: np.ndarray, width: int) -> dict:
    """Downscaled versions of a snapshot used for comparison."""
    h, w = img.shape[:2]
    small = cv2.resize(img, (width, round(h * width / w)), interpolation=cv2.INTER_AREA)
    small = cv2.GaussianBlur(small, (5, 5), 0)
    gray = cv2.cvtColor(small, cv2.COLOR_BGR2GRAY)
    # Normalized color (chromaticity): a shadow changes brightness but barely
    # changes the mix of red, green and blue; an animal arriving or leaving does.
    col = small.astype(np.float32)
    total = col.sum(axis=2, keepdims=True)
    chroma = col / np.maximum(total, 1.0)
    hsv = cv2.cvtColor(small, cv2.COLOR_BGR2HSV)
    return {"gray": gray, "chroma": chroma, "total": total[..., 0], "hsv": hsv,
            "saturation": float(hsv[..., 1].mean())}


def night_switch(a: dict, b: dict) -> bool:
    """Whether the camera went between color and black-and-white night vision."""
    low, high = sorted((a["saturation"], b["saturation"]))
    return low < 12 and high > 30


def ignored_color(a: dict, b: dict, color: dict) -> np.ndarray:
    """Pixels that have the ignored color (such as a floating toy's) in either frame."""
    lo, hi = np.array(color["hsv_min"], np.uint8), np.array(color["hsv_max"], np.uint8)
    return (cv2.inRange(a["hsv"], lo, hi) | cv2.inRange(b["hsv"], lo, hi)) > 0


def build_mask(shape: tuple[int, int], ignore: list) -> np.ndarray:
    """255 where we look for motion; polygons in `ignore` (0..1 coords) are excluded."""
    h, w = shape
    mask = np.full((h, w), 255, np.uint8)
    for poly in ignore:
        pts = np.array([[round(x * w), round(y * h)] for x, y in poly], np.int32)
        cv2.fillPoly(mask, [pts], 0)
    return mask


def color_change(a: dict, b: dict, det: dict) -> np.ndarray:
    """Pixels whose color changed strongly, not just their brightness."""
    lit = (a["total"] > det["chroma_min_brightness"]) & (b["total"] > det["chroma_min_brightness"])
    chroma = np.abs(a["chroma"] - b["chroma"]).sum(axis=2)
    return lit & (chroma > det["chroma_threshold"])


def motion_between(a: dict, b: dict, mask: np.ndarray, det: dict) -> dict:
    """Compare two work frames. Returns changed fraction and motion blobs."""
    m = mask > 0
    area = int(m.sum()) or 1
    ga, gb = a["gray"], b["gray"]
    # Compensate for global brightness drift (clouds, auto-exposure).
    ma, mb = float(ga[m].mean()), float(gb[m].mean())
    gain = (ma / mb) if mb > 1 else 1.0
    gb_adj = np.clip(gb.astype(np.float32) * gain, 0, 255).astype(np.uint8)
    diff = cv2.absdiff(ga, gb_adj)
    _, binary = cv2.threshold(diff, det["pixel_threshold"], 255, cv2.THRESH_BINARY)
    binary = cv2.bitwise_and(binary, mask)
    kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (3, 3))
    binary = cv2.morphologyEx(binary, cv2.MORPH_OPEN, kernel)
    binary = cv2.dilate(binary, kernel, iterations=2)
    changed = float((binary > 0).sum()) / area
    lighting = changed > det["lighting_frac"]
    blobs, shadows, toys, kept_px = [], [], [], 0
    if not lighting:
        evidence = color_change(a, b, det) if det.get("shadow_filter") else None
        color = det.get("ignore_color")
        toy = ignored_color(a, b, color) if color else None
        contours, _ = cv2.findContours(binary, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
        for c in contours:
            if cv2.contourArea(c) / area < det["min_blob_frac"]:
                continue
            box = cv2.boundingRect(c)
            blob = np.zeros_like(binary)
            cv2.drawContours(blob, [c], -1, 255, thickness=cv2.FILLED)
            inside = (blob > 0) & (binary > 0)
            px = int(inside.sum())
            if toy is not None and px and float(toy[inside].mean()) >= color["min_frac"]:
                toys.append(box)  # mostly the floating toy, where it was or where it went
                continue
            if evidence is not None and px and float(evidence[inside].mean()) < det["min_evidence_frac"]:
                shadows.append(box)  # only brightness changed: a shadow or light patch
                continue
            blobs.append(box)
            kept_px += px
    score = kept_px / area
    moving = (not lighting) and bool(blobs) and score >= det["min_total_frac"]
    return {"changed": score, "raw_changed": changed, "blobs": blobs, "shadows": shadows, "toys": toys,
            "lighting": lighting, "moving": moving}


def with_previous_image(frames: list, st: dict, prev_path: Path, now: dt.datetime, det: dict) -> list:
    """For slow sources: drop repeated images and put the previous run's image first.

    The previous image is used only if it was seen within streak_gap_min. The newest
    image is saved for the next run.
    """
    distinct = [frames[0]]
    for f in frames[1:]:
        if f[0] != distinct[-1][0]:
            distinct.append(f)
    prev_at = st.get("prev_image_at")
    fresh = prev_at and (now - dt.datetime.fromisoformat(prev_at)).total_seconds() <= det["streak_gap_min"] * 60
    if fresh and prev_path.exists():
        prev = prev_path.read_bytes()
        img = decode(prev) if prev != distinct[0][0] else None
        if img is not None:
            distinct.insert(0, (prev, img))
    if distinct[-1][0] != (prev_path.read_bytes() if prev_path.exists() else b""):
        prev_path.parent.mkdir(parents=True, exist_ok=True)
        prev_path.write_bytes(distinct[-1][0])
        st["prev_image_at"] = now.isoformat(timespec="seconds")
    return distinct


def annotate(img: np.ndarray, blobs: list, work_width: int) -> np.ndarray:
    out = img.copy()
    scale = img.shape[1] / work_width
    for x, y, w, h in blobs:
        p1 = (int(x * scale), int(y * scale))
        p2 = (int((x + w) * scale), int((y + h) * scale))
        cv2.rectangle(out, p1, p2, (40, 200, 255), max(2, int(3 * scale / 2)))
    return out


def sign(secret: str, ts: str, cam: str, body: bytes) -> str:
    msg = f"{ts}.{cam}.{hashlib.sha256(body).hexdigest()}".encode()
    return hmac.new(secret.encode(), msg, hashlib.sha256).hexdigest()


ALERT_RETRY_WAITS = (10, 30)  # seconds before the 2nd and 3rd tries


def send_alert(endpoint: str, secret: str, cam: dict, jpeg: bytes, score: float, taken: str) -> bool:
    """Post a sighting. Network errors and 5xx answers are tried again a couple of
    times (brief blips were costing a whole run); a 4xx answer is final.
    A trial cam's sighting is flagged so the site shows it (as a calibrating cam) without alerting anyone."""
    data = {"cam": cam["slug"], "score": f"{score:.4f}", "taken_at": taken}
    if cam.get("trial"):
        data["trial"] = "1"
    for attempt in range(len(ALERT_RETRY_WAITS) + 1):
        if attempt:
            time.sleep(ALERT_RETRY_WAITS[attempt - 1])
        ts = str(int(time.time()))  # signed fresh each try
        headers = {
            "User-Agent": UA,
            "X-Spotted-Timestamp": ts,
            "X-Spotted-Signature": sign(secret, ts, cam["slug"], jpeg),
        }
        files = {"image": (f"{cam['slug']}.jpg", jpeg, "image/jpeg")}
        try:
            r = requests.post(endpoint, headers=headers, data=data, files=files, timeout=60)
        except requests.RequestException as e:
            print(f"  alert error (try {attempt + 1}): {e}", file=sys.stderr)
            continue
        print(f"  alert -> {r.status_code} {r.text[:200]}")
        if r.ok or r.status_code < 500:
            return r.ok
    return False


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--config", default=str(ROOT / "cams.json"))
    ap.add_argument("--state", default=str(ROOT / "state" / "state.json"))
    ap.add_argument("--out", default=str(ROOT / "out"))
    ap.add_argument("--force", action="store_true", help="run outside camera hours")
    ap.add_argument("--frames", type=int, help="override burst frame count")
    ap.add_argument("--interval", type=float, help="override seconds between frames")
    ap.add_argument("--cam", action="append", help="only these cam slugs")
    args = ap.parse_args()

    cfg = load_config(Path(args.config))
    sites = {s["slug"]: s for s in cfg["sites"]}
    now = dt.datetime.now(dt.timezone.utc)

    endpoint = os.environ.get("SPOTTED_ENDPOINT", "").strip()
    secret = os.environ.get("SPOTTED_SECRET", "").strip()
    dry = os.environ.get("DRY_RUN", "") in ("1", "true", "yes") or not (endpoint and secret)
    if dry:
        print("Dry run: detections are logged and saved, no alerts are sent.")

    state_path = Path(args.state)
    state = json.loads(state_path.read_text()) if state_path.exists() else {}
    out_dir = Path(args.out)
    out_dir.mkdir(parents=True, exist_ok=True)
    frames_dir = state_path.parent / "frames"

    cams = [c for c in cfg["cams"] if c.get("enabled")]
    if args.cam:
        cams = [c for c in cams if c["slug"] in args.cam]
    if not args.force:
        closed = sorted({c["site"] for c in cams if not within_hours(sites[c["site"]], now)})
        if closed:
            print(f"Outside camera hours at: {', '.join(closed)}")
        cams = [c for c in cams if c["site"] not in closed]
        if not cams:
            print("No site is within camera hours; nothing to do.")
            return 0
    base_det = cfg["detection"]
    n_frames = args.frames or base_det["burst_frames"]
    interval = base_det["burst_interval_s"] if args.interval is None else args.interval

    # Take the burst: every cam at each tick, fetched in parallel.
    all_sources = {c["slug"]: make_source(c) for c in cams}
    with cf.ThreadPoolExecutor(max_workers=len(all_sources) or 1) as pool:
        ready = dict(zip(all_sources, pool.map(lambda s: s.prepare(), all_sources.values())))
    sources = {slug: s for slug, s in all_sources.items() if ready[slug]}
    bursts: dict[str, list[tuple[bytes, np.ndarray]]] = {c["slug"]: [] for c in cams}
    for i in range(n_frames):
        if i:
            time.sleep(interval)
        with cf.ThreadPoolExecutor(max_workers=len(sources) or 1) as pool:
            results = dict(zip(sources, pool.map(lambda s: s.fetch(), sources.values())))
        for slug, jpeg in results.items():
            img = decode(jpeg) if jpeg else None
            if img is not None and is_smeared(img):
                print(f"{slug}: broken frame skipped")
                continue
            if img is not None:
                bursts[slug].append((jpeg, img))

    summary = []
    for cam in cams:
        slug = cam["slug"]
        det = {**base_det, **cam.get("detection", {})}
        frames = bursts[slug]
        st = state.setdefault(slug, {"streak": 0, "last_alert": 0})
        slow = all_sources[slug].slow
        if slow and frames:
            frames = with_previous_image(frames, st, frames_dir / f"{slug}.jpg", now, det)
            if len(frames) < 2:
                # No new image since the last run: keep the streak as it is.
                print(f"{slug}: no new image yet streak={st['streak']}")
                summary.append((slug, "no new image", 0.0, st["streak"], ""))
                continue
        if len(frames) < 2:
            print(f"{slug}: not enough frames ({len(frames)})")
            summary.append((slug, "no frames", 0.0, st["streak"], ""))
            continue

        work = [work_frame(img, det["work_width"]) for _, img in frames]
        masks: dict = {}
        pairs = []
        for a, b in zip(work, work[1:]):
            shape = a["gray"].shape
            if b["gray"].shape != shape:
                # The feed switched resolution mid-burst (a different camera or a
                # placeholder image): the two frames can't be compared.
                pairs.append({"changed": 0.0, "raw_changed": 0.0, "blobs": [], "shadows": [],
                              "lighting": False, "moving": False, "resized": True})
                continue
            if night_switch(a, b):
                pairs.append({"changed": 0.0, "raw_changed": 0.0, "blobs": [], "shadows": [],
                              "lighting": False, "moving": False, "night": True})
                continue
            if shape not in masks:
                masks[shape] = build_mask(shape, cam.get("ignore", []))
            pairs.append(motion_between(a, b, masks[shape], det))
        stale = all(frames[i][0] == frames[i + 1][0] for i in range(len(frames) - 1))
        moving_pairs = [p for p in pairs if p["moving"]]
        active = bool(moving_pairs) and not stale
        score = max((p["changed"] for p in moving_pairs), default=0.0)
        # A streak only counts consecutive runs; a long gap starts it over.
        last = st.get("last_run")
        if last and (now - dt.datetime.fromisoformat(last)).total_seconds() > det["streak_gap_min"] * 60:
            st["streak"] = 0
        st["streak"] = st["streak"] + 1 if active else 0
        st["last_score"] = round(score, 5)
        st["last_run"] = now.isoformat(timespec="seconds")

        status = "stale" if stale else ("moving" if active else "still")
        if any(p["lighting"] for p in pairs):
            status += " (lighting change ignored)"
        if any(p.get("resized") for p in pairs):
            status += " (frame size changed)"
        if any(p.get("night") for p in pairs):
            status += " (night vision switched)"
        note = ""
        cooldown_ok = time.time() - st["last_alert"] >= det["cooldown_min"] * 60
        if active:
            # Save the frame with the most motion, boxes drawn on it.
            best = max(range(len(pairs)), key=lambda i: pairs[i]["changed"] if pairs[i]["moving"] else -1)
            jpeg, img = frames[best + 1]
            marked = annotate(img, pairs[best]["blobs"], det["work_width"])
            ok, enc = cv2.imencode(".jpg", marked, [cv2.IMWRITE_JPEG_QUALITY, 85])
            stamp = now.strftime("%Y%m%d-%H%M%S")
            (out_dir / f"{slug}-{stamp}.jpg").write_bytes(enc.tobytes())
            if st["streak"] >= det["confirm_runs"] and cooldown_ok:
                if dry:
                    note = "would alert" + (" (trial cam)" if cam.get("trial") else "")
                    st["last_alert"] = time.time()
                elif send_alert(endpoint, secret, cam, enc.tobytes(), score, now.isoformat(timespec="seconds")):
                    # A trial cam's sighting is only saved and shown: no emails or pushes.
                    note = "saved (trial cam)" if cam.get("trial") else "alerted"
                    st["last_alert"] = time.time()
                else:
                    note = "alert failed"
            elif not cooldown_ok:
                note = "cooldown"
            else:
                note = f"confirming {st['streak']}/{det['confirm_runs']}"
        n_shadow = sum(len(p["shadows"]) for p in pairs)
        n_toy = sum(len(p.get("toys", [])) for p in pairs)
        print(f"{slug}: {status} score={score:.4f} streak={st['streak']} "
              f"pairs={[round(p['changed'], 4) for p in pairs]}"
              f"{f' shadows_ignored={n_shadow}' if n_shadow else ''}"
              f"{f' toys_ignored={n_toy}' if n_toy else ''} {note}")
        summary.append((slug, status, score, st["streak"], note))

    state_path.parent.mkdir(parents=True, exist_ok=True)
    state_path.write_text(json.dumps(state, indent=2))

    gh_summary = os.environ.get("GITHUB_STEP_SUMMARY")
    if gh_summary:
        with open(gh_summary, "a") as f:
            f.write(f"### Spotted run {now:%Y-%m-%d %H:%M %Z}{' (dry run)' if dry else ''}\n\n")
            f.write("| Cam | Status | Score | Streak | Note |\n|---|---|---|---|---|\n")
            for slug, status, score, streak, note in summary:
                f.write(f"| {slug} | {status} | {score:.4f} | {streak} | {note} |\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
