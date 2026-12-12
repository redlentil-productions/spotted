#!/usr/bin/env python3
"""Spotted watcher: checks the Beardsley Zoo cams for animal activity.

Each run takes a short burst of snapshots from every enabled cam (the Ozolio
snapshot refreshes about once a minute), looks for movement between them, and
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

ROOT = Path(__file__).resolve().parent.parent
UA = "spotted-watcher/1.0 (+https://spotted.lentil.red)"


def load_config(path: Path) -> dict:
    return json.loads(path.read_text())


def within_hours(cfg: dict, now: dt.datetime) -> bool:
    start = dt.time.fromisoformat(cfg["hours"]["start"])
    end = dt.time.fromisoformat(cfg["hours"]["end"])
    return start <= now.time() <= end


def fetch_snapshot(url: str) -> bytes | None:
    try:
        r = requests.get(url, headers={"User-Agent": UA}, timeout=30)
        if r.status_code == 200 and r.headers.get("content-type", "").startswith("image/"):
            return r.content
        print(f"  snapshot {r.status_code} {r.headers.get('content-type')}", file=sys.stderr)
    except requests.RequestException as e:
        print(f"  snapshot error: {e}", file=sys.stderr)
    return None


def decode(jpeg: bytes) -> np.ndarray | None:
    img = cv2.imdecode(np.frombuffer(jpeg, np.uint8), cv2.IMREAD_COLOR)
    return img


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
    return {"gray": gray, "chroma": chroma, "total": total[..., 0]}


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
    blobs, shadows, kept_px = [], [], 0
    if not lighting:
        evidence = color_change(a, b, det) if det.get("shadow_filter") else None
        contours, _ = cv2.findContours(binary, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
        for c in contours:
            if cv2.contourArea(c) / area < det["min_blob_frac"]:
                continue
            box = cv2.boundingRect(c)
            blob = np.zeros_like(binary)
            cv2.drawContours(blob, [c], -1, 255, thickness=cv2.FILLED)
            inside = (blob > 0) & (binary > 0)
            px = int(inside.sum())
            if evidence is not None and px and float(evidence[inside].mean()) < det["min_evidence_frac"]:
                shadows.append(box)  # only brightness changed: a shadow or light patch
                continue
            blobs.append(box)
            kept_px += px
    score = kept_px / area
    moving = (not lighting) and bool(blobs) and score >= det["min_total_frac"]
    return {"changed": score, "raw_changed": changed, "blobs": blobs, "shadows": shadows,
            "lighting": lighting, "moving": moving}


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


def send_alert(endpoint: str, secret: str, cam: dict, jpeg: bytes, score: float, taken: str) -> bool:
    ts = str(int(time.time()))
    headers = {
        "User-Agent": UA,
        "X-Spotted-Timestamp": ts,
        "X-Spotted-Signature": sign(secret, ts, cam["slug"], jpeg),
    }
    data = {"cam": cam["slug"], "score": f"{score:.4f}", "taken_at": taken}
    files = {"image": (f"{cam['slug']}.jpg", jpeg, "image/jpeg")}
    try:
        r = requests.post(endpoint, headers=headers, data=data, files=files, timeout=60)
        print(f"  alert -> {r.status_code} {r.text[:200]}")
        return r.ok
    except requests.RequestException as e:
        print(f"  alert error: {e}", file=sys.stderr)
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
    tz = ZoneInfo(cfg["timezone"])
    now = dt.datetime.now(tz)
    if not args.force and not within_hours(cfg, now):
        print(f"Outside camera hours ({now:%H:%M %Z}); nothing to do.")
        return 0

    endpoint = os.environ.get("SPOTTED_ENDPOINT", "").strip()
    secret = os.environ.get("SPOTTED_SECRET", "").strip()
    dry = os.environ.get("DRY_RUN", "") in ("1", "true", "yes") or not (endpoint and secret)
    if dry:
        print("Dry run: detections are logged and saved, no alerts are sent.")

    state_path = Path(args.state)
    state = json.loads(state_path.read_text()) if state_path.exists() else {}
    out_dir = Path(args.out)
    out_dir.mkdir(parents=True, exist_ok=True)

    cams = [c for c in cfg["cams"] if c.get("enabled") and c.get("oid")]
    if args.cam:
        cams = [c for c in cams if c["slug"] in args.cam]
    base_det = cfg["detection"]
    n_frames = args.frames or base_det["burst_frames"]
    interval = base_det["burst_interval_s"] if args.interval is None else args.interval

    # Take the burst: every cam at each tick, fetched in parallel.
    bursts: dict[str, list[tuple[bytes, np.ndarray]]] = {c["slug"]: [] for c in cams}
    for i in range(n_frames):
        if i:
            time.sleep(interval)
        with cf.ThreadPoolExecutor(max_workers=len(cams) or 1) as pool:
            urls = {c["slug"]: cfg["snapshot_url"].format(oid=c["oid"]) for c in cams}
            results = dict(zip(urls, pool.map(fetch_snapshot, urls.values())))
        for slug, jpeg in results.items():
            img = decode(jpeg) if jpeg else None
            if img is not None:
                bursts[slug].append((jpeg, img))

    summary = []
    for cam in cams:
        slug = cam["slug"]
        det = {**base_det, **cam.get("detection", {})}
        frames = bursts[slug]
        st = state.setdefault(slug, {"streak": 0, "last_alert": 0})
        if len(frames) < 2:
            print(f"{slug}: not enough frames ({len(frames)})")
            summary.append((slug, "no frames", 0.0, st["streak"], ""))
            continue

        work = [work_frame(img, det["work_width"]) for _, img in frames]
        mask = build_mask(work[0]["gray"].shape, cam.get("ignore", []))
        pairs = [motion_between(work[i], work[i + 1], mask, det) for i in range(len(work) - 1)]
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
                    note = "would alert"
                    st["last_alert"] = time.time()
                elif send_alert(endpoint, secret, cam, enc.tobytes(), score, now.isoformat(timespec="seconds")):
                    note = "alerted"
                    st["last_alert"] = time.time()
                else:
                    note = "alert failed"
            elif not cooldown_ok:
                note = "cooldown"
            else:
                note = f"confirming {st['streak']}/{det['confirm_runs']}"
        n_shadow = sum(len(p["shadows"]) for p in pairs)
        print(f"{slug}: {status} score={score:.4f} streak={st['streak']} "
              f"pairs={[round(p['changed'], 4) for p in pairs]}"
              f"{f' shadows_ignored={n_shadow}' if n_shadow else ''} {note}")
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
