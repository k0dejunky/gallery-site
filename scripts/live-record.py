#!/usr/bin/env python3
"""Live stream recorder for the gallery.

Triggered by MediaMTX's runOnReady when a stream becomes live. MediaMTX serves
low-latency HLS (fMP4): an init segment plus 1-2 second fMP4 segments (with
200 ms parts in the live playlist). The recorder downloads the init segment
and each completed segment through the internal 'rec' reader
(?rec=1&recpass=<hash>) and concatenates them into one fragmented MP4 in
storage/live-recordings/<key>.mp4. The importer remuxes that into a
faststart MP4; a legacy <key>.ts file is still accepted by LiveRecording.
"""
import hashlib
import os
import re
import sys
import time
import urllib.request
import urllib.error

KEY = sys.argv[1]
if not re.match(r"^[A-Za-z0-9]+$", KEY):
    sys.exit(1)

MEDIA_KEY = ""
for line in open("/var/www/gallery/.env", encoding="utf-8", errors="replace"):
    if line.startswith("GALLERY_MEDIA_KEY="):
        MEDIA_KEY = line.split("=", 1)[1].strip()
        break
if not MEDIA_KEY:
    sys.exit(1)
REC_PASS = hashlib.sha256(MEDIA_KEY.encode()).hexdigest()

BASE = "http://127.0.0.1:8888/" + KEY
OUT = "/var/www/gallery/storage/live-recordings/" + KEY + ".mp4"


def fetch(rel):
    url = BASE + "/" + rel + "?rec=1&recpass=" + REC_PASS
    req = urllib.request.Request(url)
    with urllib.request.urlopen(req, timeout=10) as resp:
        return resp.read()


def media_playlist():
    master = fetch("index.m3u8").decode("utf-8", "replace")
    for line in master.splitlines():
        line = line.strip()
        if line and not line.startswith("#") and line.endswith(".m3u8"):
            return line
    return "stream.m3u8"


def playlist_parts(text):
    """Return (init_uri, [segment uris]) from a low-latency HLS playlist.

    #EXT-X-GAP placeholders (the first slots of a fresh muxer's playlist) are
    skipped. #EXT-X-PART entries are lines starting with '#', so only the
    completed segments listed as standalone .mp4 URIs are recorded.
    """
    init_uri = None
    segments = []
    gap = False
    for raw in text.splitlines():
        line = raw.strip()
        if line.startswith("#EXT-X-MAP:"):
            m = re.search(r'URI="([^"]+)"', line)
            if m:
                init_uri = m.group(1)
            continue
        if line == "#EXT-X-GAP":
            gap = True
            continue
        if not line or line.startswith("#"):
            continue
        if line == "gap.mp4" or gap:
            gap = False
            continue
        if line.endswith(".mp4"):
            segments.append(line)
            gap = False
    return init_uri, segments


def main():
    os.makedirs(os.path.dirname(OUT), exist_ok=True)
    seen = set()
    map_uri = None
    last_new = time.time()
    with open(OUT, "wb") as outf:
        while True:
            try:
                media = media_playlist()
                playlist = fetch(media).decode("utf-8", "replace")
            except Exception:
                # The HLS muxer may not be ready the moment runOnReady fires;
                # retry until a quiet window elapses instead of losing the
                # whole recording to a transient 404.
                if time.time() - last_new > 30:
                    break
                time.sleep(0.3)
                continue

            init_uri, segments = playlist_parts(playlist)
            if init_uri and init_uri != map_uri:
                try:
                    init_data = fetch(init_uri)
                except Exception:
                    if time.time() - last_new > 30:
                        break
                    time.sleep(0.3)
                    continue
                outf.write(init_data)
                outf.flush()
                map_uri = init_uri
                last_new = time.time()

            wrote = False
            for seg in segments:
                if seg in seen:
                    continue
                try:
                    data = fetch(seg)
                except Exception:
                    break
                outf.write(data)
                outf.flush()
                seen.add(seg)
                last_new = time.time()
                wrote = True

            if not wrote and time.time() - last_new > 30:
                # No new segment for a while -> the publisher is gone (or the
                # first segment is unusually late).
                break
            time.sleep(0.2)


try:
    main()
except KeyboardInterrupt:
    # MediaMTX stops the runOnReady child (SIGINT) when the publisher ends.
    # That is a normal end-of-stream, not an error: exit quietly and leave the
    # recording for /live/stop or the orphan importer to finalize.
    pass
