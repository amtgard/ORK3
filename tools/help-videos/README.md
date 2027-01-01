# Help videos

Makes the "So You've Become a …" help videos: a script drives the real ORK screens on a
local dev site, and a renderer adds the pointer, halo, arrow, spotlight, zoom, captions
and voiceover.
When a screen changes, re-run it and the video is current again.

| File | What it does |
| --- | --- |
| `seed-demo-park.php` | Builds a fictional Kingdom, park and players, so no real player is ever on screen |
| `recorder.js` | The recording steps a scene can use: `click`, `type`, `point`, `scrollTo`, `frame`, `chapter`, `card` |
| `park-officer.js` | The scenes and captions for "So You've Become a Park Officer" |
| `narrate.py` | Speaks each step's line with the Kokoro text-to-speech voice |
| `render.py` | Turns a recording into a 1080p MP4, a caption file (`.vtt`) and a chapter list |

Scripts and storyboards live in `docs/superpowers/specs/`. Finished videos are not committed.

## Make the video

You need a local dev site, Playwright with Chromium, `ffmpeg`, and Python with
`numpy`, `pillow`, `opencv-python-headless`, `soundfile` and `kokoro-onnx`. The voiceover also
needs two model files in one folder, `kokoro-v1.0.onnx` and `voices-v1.0.bin`, from the
[kokoro-onnx](https://github.com/thewh1teagle/kokoro-onnx) releases page. Do not commit them. Captions use the Inter font when it is
installed; set `HELP_VIDEO_FONT` to use another.

```bash
docker exec ork3-php8-app php tools/help-videos/seed-demo-park.php > /tmp/demo.json
node tools/help-videos/park-officer.js /tmp/demo.json /tmp/park-officer
python3 tools/help-videos/narrate.py /tmp/park-officer <model folder>
python3 tools/help-videos/render.py /tmp/park-officer park-officer.mp4
```

Skip `narrate.py` for a silent video with captions.

Seed again before every recording. The scenes create a player, a court and a survey, and a
second run over the same data would find them already there.

| Variable | Use |
| --- | --- |
| `ORK_LOCAL` | Address of the dev site (default `127.0.0.1:19080`) |
| `CHROMIUM_PATH` | Use this Chromium instead of Playwright's own |
| `DRAFT=1` | Quick low-resolution pass that reports every broken chapter instead of stopping at the first |
| `ONLY=3,5` | Record only these chapters |

To check a recording without rendering it all, write one frame per step:

```bash
python3 tools/help-videos/render.py /tmp/park-officer x --stills /tmp/stills
```

## Before you publish one

- **Look for real people.** The search boxes reach the whole local database. The recorder
  removes anyone outside the demo Kingdom from search lists, and the survey scene hides the
  Amtgard-wide list, but a new scene can reach a screen neither of them covers.
- **Check each caption against the screen.** A caption must use the words on the button.

## The voice

The narrator reads the caption, or a step's `say` text when there is one. The model takes no
direction such as "sound warm", so tone comes from the writing: contractions, short sentences,
encouragement. Listen to the whole video, and respell a word in `SPOKEN` in `narrate.py` if it
is said wrong.

## Make another video

Copy `park-officer.js`, change the scenes, and write its script first. In captions, put
`**` around the thing to click; it prints in gold. `click` shows the step and then really
performs it, so each scene follows from the one before. `phone` opens a second,
signed-out visitor and shows their screen inside a drawn phone.
