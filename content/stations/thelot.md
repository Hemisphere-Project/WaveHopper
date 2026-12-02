---
id: thelot
name: The Lot Radio
site: https://www.thelotradio.com/
status: added
last_checked: 2026-12-02
---

## Channels
- [x] main (Brooklyn) — https://live-test.thelotradio.com/live/vaudio/index.m3u8
  (audio-only rendition; was Livepeer until Nov 2026, see the last section)

## Extraction notes
Next.js site (`/_next/static/chunks/...`), but the player config is inlined in
the homepage HTML as a JSON blob:

```
"title":"The Lot Live","src":[
  {"type":"hls","src":"https://livepeercdn.studio/hls/85c28sa2o8wppm58/index.m3u8"},
  {"type":"webrtc","src":"https://livepeercdn.studio/webrtc/85c28sa2o8wppm58"}
]
```

Caught by `grep -oE '.{80}livepeercdn[^" ]+' /tmp/thelot_home.html` over the raw
HTML — no need to crack the JS chunks.

The Lot is a live video broadcast from a shipping container in Brooklyn (Tue–Sat
afternoons/evenings ET). The HLS feed carries the video+audio mix; there is
**no separate audio-only Icecast fallback** visible on the site (unlike Dublab).

The page also exposes 8 `link.storjshare.io/raw/.../thelot-archive/episodes/<id>/hls/index.m3u8`
URLs — these are archived episodes (Storj decentralized storage, served over HLS),
not part of the live feed. Skipped per skill rules.

When checked at 2026-05-03 16:57 UTC (Sunday afternoon NYC), the manifest
returned `#EXT-X-ERROR: Stream open failed` + `#EXT-X-ENDLIST` — broadcaster
offline. The URL itself is correct (HTTP 200, audio/HLS content-type, CORS `*`,
307s to playback.livepeer.studio). Pattern previously documented from Dublab.

## Verification
- Format: HLS (application/vnd.apple.mpegurl), video+audio
- Scheme: https
- CORS: `Access-Control-Allow-Origin: *`
- Mixed-content risk: none
- Live state at check: offline (between broadcasts) — URL still valid
- WebRTC alternative also exposed: https://livepeercdn.studio/webrtc/85c28sa2o8wppm58

## Now-playing
- Source type: `thelot-html`
- Endpoint: `https://www.thelotradio.com/` — the homepage's React Flight payload embeds
  today's lineup as event objects; no dedicated now-playing JSON/XHR endpoint was found.
- Mapping: current event `summary` -> `title`; `subtitle` -> `null`; event `start`/`end`
  -> `starts`/`ends`; next event `summary`/`start` -> `next.title` / `next.starts`.
- Cache key: `thelot-html` (30 s, show-level)
- Caveats: this is schedule-level metadata, not per-track data. `ffprobe` against the live
  HLS variant exposed audio/video streams only, with no visible ID3/data stream to parse.

## Open questions
- WaveHopper's player needs to handle HLS (hls.js) and tolerate offline live
  streams gracefully — the manifest can return an empty/error playlist when no
  show is on air.
- Are the archived episodes worth pulling into a separate "shows" view? Out of
  scope for this skill.

## M5 device playback attempt (2026-07-05)

`?video=false` gives a pure AAC master (mp4a.40.2, ~194 kbps) and the device
follows redirects + tokenized variant fine, but ESP32-audioI2S's TS demuxer
fails on Livepeer's segment muxing: "PES not found" (Audio.cpp ts_parsePacket).
Web-only until fixed upstream — file with schreibfaul1 using this repro.

## RESOLVED (2026-07-05): device playback works with a forked lib

Root cause found via on-device TS diagnostics: Livepeer emits AFC=3
adaptation-field-only packets on the audio PID that stock ESP32-audioI2S
3.4.6 reads out of bounds ("PES not found"). Fixed in the vendored fork
(players/m5cores3/lib/ESP32-audioI2S, see WAVEHOPPER-PATCHES.md). m5Url set
to the ?video=false master. Note The Lot is often idle (physical-space
station) — expect auto-skip outside broadcast hours.

## Device throughput note (2026-07-05)

The Lot's Livepeer master offers a single 194 kbps AAC variant (24.5 KB/s).
On-device measurement shows arrival often lags that on this connection
(18-24 KB/s) — the stream drains its cushion and rebuffers ~once/50s when the
CDN isn't bursting. This is a stream/network ceiling, not a firmware bug;
firmware now degrades gracefully (rare big-cushion refill, HLS-aware). If it's
too disruptive in practice, drop thelot.m5Url to make it web-only again.

## m5Url skips the first redirect hop (2026-09-26)
`livepeercdn.studio/hls/…` 307s to `playback.livepeer.studio/hls/…`, which 307s
again to a geo-picked catalyst node (`fra-prod-catalyst-0.lp-playback.studio`
from Europe). Each hop is a fresh TLS handshake on the CoreS3 (0.5–2 s on a
marginal link), so m5Url now starts at `playback.livepeer.studio` — one
handshake saved, Livepeer's geo edge selection kept (don't pin the catalyst
node). Web `url` unchanged. The CDN window is now 23 × 2 s segments (~46 s),
not the ~5 s noted in July; the lib starts at the oldest segment.

## Moved off Livepeer (2026-11-26)
Both players failed to connect: `livepeercdn.studio/hls/…` answered 504 at
its bunny.net edge ("could not establish a connection to livepeercdn.studio")
and `playback.livepeer.studio` timed out. The Lot's homepage no longer
references Livepeer at all: the `streams[0].src` blob now carries a
self-hosted HLS, `https://live-test.thelotradio.com/live/index.m3u8`
(also in `og:video`), behind Cloudflare, CORS `*`.

The master is an ffmpeg ladder (1080p ~4.8 Mbps and 480p ~1.2 Mbps H.264)
with the audio as a separate `EXT-X-MEDIA TYPE=AUDIO` rendition,
`vaudio/index.m3u8`: a plain media playlist of MPEG-TS segments, AAC-LC
48 kHz stereo ~196 kbps, 6 s segments, ~10 in the window (~60 s), with
`EXT-X-PROGRAM-DATE-TIME`. Both players now use that rendition, not the
master, so neither pulls video: `url` over HTTPS (web, mixed content),
`m5Url` over plain HTTP (answers 200 without a redirect; frees the TLS heap,
contract use 2). The station now streams 24/7 (restreams fill the gaps
between live shows), so "offline" playlists should be rarer.

The host is named `live-test`: likely provisional. If it breaks again,
re-read `streams[0].src` / `og:video` on the homepage and take the
`TYPE=AUDIO` URI from the new master. Now-playing (`thelot-html`) was
unaffected: the schedule events still parse from the same page.

## Now-playing parser no longer field-order bound (2026-12-02)
The web player showed no now-playing for The Lot: `/api/now-playing.php?id=thelot`
answered 204 while a show was on air. The homepage's schedule events had gained a
`description` field between `summary` and `start`, and `thelot-html` matched
`summary`, `start`, `end` as adjacent keys with one regex, so it matched nothing.
The stream move of 26/11 had nothing to do with it.

The fetcher now finds the `schedule` array (decoding the
`self.__next_f.push([1,"…"])` string literals first) and reads it as JSON, so
added or reordered fields no longer matter. Side gain: show titles holding `&`,
quotes or other escaped characters (e.g. "The Jump Off with Jin & Juice") used
to be skipped by the old regex and now display. The array covers about four
weeks around today, and the gaps between live shows appear as `RESTREAM` events.
