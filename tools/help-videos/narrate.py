#!/usr/bin/env python3
"""Record the narration for a recorder.js output folder.

    python3 narrate.py <shots folder> <folder with the Kokoro model files>

Speaks each step's `say` text (or its caption) and notes the length in shots.json, which
render.py uses to time the picture to the voice. Lines already spoken are reused.

The voice model takes no direction such as "sound friendly": tone comes from the words, the
punctuation and the pace, so write `say` lines the way a friendly person would talk.
"""
import hashlib, json, os, re, sys
import numpy as np
import soundfile as sf
from kokoro_onnx import Kokoro

VOICE, SPEED = 'af_heart', 0.96
SPOKEN = [(r'\bORK\b', 'Ork'), (r'\bGMR\b', 'G M R'), (r'\bQR\b', 'Q R'), (r'&', 'and'), (r'\*\*', '')]


def words(shot):
    return shot.get('say') or shot.get('caption') or shot.get('title')


def main():
    folder, model = sys.argv[1], sys.argv[2]
    path = os.path.join(folder, 'shots.json')
    data = json.load(open(path))
    cache = os.path.join(model, 'spoken'); os.makedirs(cache, exist_ok=True)
    k = None
    for shot in data['shots']:
        text = words(shot)
        for a, b in SPOKEN:
            text = re.sub(a, b, text)
        text = text.replace('’', "'")
        wav = os.path.join(cache, hashlib.sha1(f'{VOICE}{SPEED}{text}'.encode()).hexdigest() + '.wav')
        if not os.path.exists(wav):
            k = k or Kokoro(os.path.join(model, 'kokoro-v1.0.onnx'), os.path.join(model, 'voices-v1.0.bin'))
            audio, rate = k.create(text, voice=VOICE, speed=SPEED, lang='en-us')
            loud = np.flatnonzero(np.abs(audio) > 0.01)                 # trim silence, keep a breath
            audio = audio[max(0, loud[0] - rate // 50):loud[-1] + rate // 10]
            sf.write(wav, audio, rate)
        info = sf.info(wav)
        shot['voice'] = {'file': os.path.abspath(wav), 'seconds': info.frames / info.samplerate}
        print(f"{shot['voice']['seconds']:5.1f}s  {text}")
    json.dump(data, open(path, 'w'), ensure_ascii=False, indent=1)
    print(f"total speech {sum(s['voice']['seconds'] for s in data['shots']):.0f}s")


if __name__ == '__main__':
    main()
