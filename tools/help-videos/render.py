#!/usr/bin/env python3
"""Turn a recorder.js output folder into a captioned 1080p video.

    python3 render.py <shots folder> <output.mp4> [--stills folder]

Draws what a screen recording cannot: a large pointer, a halo and arrow on the thing
to click, a spotlight that dims the rest, a click ripple, smooth zoom, captions and
chapter cards. Also writes <output>.vtt (captions) and <output>.chapters.txt.
Run narrate.py first for a voiceover; without it the video is silent.
Needs ffmpeg, numpy, pillow and opencv-python-headless (and soundfile for a voiceover).
"""
import bisect, json, math, os, re, subprocess, sys, tempfile
from concurrent.futures import ProcessPoolExecutor
from functools import lru_cache
import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFilter, ImageFont

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '../..')
W, H, FPS = 1920, 1080, 30
SCREEN_H, BAND_H = 920, 160
ACCENT = (255, 122, 26)       # halo, arrow, ripple
GOLD = (255, 202, 104)        # words to click, in the captions
NAVY, NAVY2 = (17, 24, 39), (30, 41, 66)
DIM = 0.60                    # brightness outside the spotlight
cv2.setNumThreads(1)


def font(weight, size):
    for p in (f'/usr/share/fonts/opentype/inter/Inter-{weight}.otf', os.environ.get('HELP_VIDEO_FONT', ''),
              '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'):
        if p and os.path.exists(p):
            return ImageFont.truetype(p, size)
    return ImageFont.load_default(size)


def ease(t):
    t = min(1.0, max(0.0, t))
    return t * t * (3 - 2 * t)


# ---- timing ---------------------------------------------------------------------
def plain(s):
    return s.replace('**', '')


VOICE_LEAD = 0.35             # the voice starts this long after a step appears


def duration(s):
    quiet = silent_duration(s)
    if not s.get('voice'):
        return quiet
    need = VOICE_LEAD + s['voice']['seconds'] + (0.8 if s['kind'] == 'click' else 0.55)   # finish speaking, then click
    if s['kind'] == 'card':
        return max(need, 2.2)
    shortest = 2.9 if s['kind'] == 'click' else 2.6
    if s['kind'] == 'type':
        shortest = 0.9 + len(s['img']) * 0.085 + 0.9
    return max(need, shortest + (0.7 if s['pre'] else 0))


def silent_duration(s):
    if s['kind'] == 'card':
        if s.get('items'):
            return 2.0 + 0.75 * len(s['items'])
        return 3.6 if s.get('opener') else 2.6
    words = len(plain(s['caption']).split())
    d = max(3.0, 1.5 + words * 0.34)
    if s['kind'] == 'click':
        d += 0.4
    if s['kind'] == 'type':
        d = max(d, 1.0 + len(s['img']) * 0.085 + 1.5)
    return d + (0.7 if s['pre'] else 0)


# ---- camera: (centre x, centre y, zoom) in page coordinates --------------------------
def camera_for(s, view):
    vw, vh = view['width'], view['height']
    if s.get('flat'):                           # a composed picture: never crop it
        return (vw / 2, vh / 2, 1.0)
    if not s.get('camera'):                     # whole page: lean in a little on small targets
        x0, y0 = min(r[0] for r in s['rects']), min(r[1] for r in s['rects'])
        x1, y1 = max(r[0] + r[2] for r in s['rects']), max(r[1] + r[3] for r in s['rects'])
        if x1 - x0 > 560 or y1 - y0 > 330:
            return (vw / 2, vh / 2, 1.0)
        z, hw, hh = 1.22, vw / 2.44, vh / 2.44
        return (min(vw - hw, max(hw, (x0 + x1) / 2)), min(vh - hh, max(hh, (y0 + y1) / 2)), z)
    x, y, w, h = s['camera']
    z = max(1.0, min(s['maxZoom'], vw / (w + 60), vh / (h + 24)))
    cx, cy = x + w / 2, y + h / 2
    hw, hh = vw / z / 2, vh / z / 2
    return (min(vw - hw, max(hw, cx)), min(vh - hh, max(hh, cy)), z)


def project(cam, view, x, y):
    k = W / view['width'] * cam[2]
    return ((x - cam[0]) * k + W / 2, (y - cam[1]) * k + SCREEN_H / 2)


# ---- drawing ----------------------------------------------------------------------
@lru_cache(maxsize=40)
def load(path):
    return cv2.cvtColor(cv2.imread(path), cv2.COLOR_BGR2RGB)


def crop(img, cam, view):
    k = img.shape[1] / view['width']
    s = W / view['width'] * cam[2] / k          # source pixel -> output pixel
    m = np.float32([[s, 0, W / 2 - cam[0] * k * s], [0, s, SCREEN_H / 2 - cam[1] * k * s]])
    if s < 0.75:                                # shrink with area averaging so small text stays crisp
        half = cv2.resize(img, (img.shape[1] // 2, img.shape[0] // 2), interpolation=cv2.INTER_AREA) if img.shape[1] > 2000 else img
        f = img.shape[1] / half.shape[1]
        if f > 1 and abs(s * f - 1) < 0.01 and cam[2] == 1.0:
            return half[:SCREEN_H, :W].copy()
        m2 = m.copy(); m2[:, :2] *= f
        return cv2.warpAffine(half, m2, (W, SCREEN_H), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_REPLICATE)
    return cv2.warpAffine(img, m, (W, SCREEN_H), flags=cv2.INTER_AREA if s < 1 else cv2.INTER_CUBIC, borderMode=cv2.BORDER_REPLICATE)


def blit(frame, sprite, x, y, alpha=1.0):
    """Paste an RGBA sprite with its top left corner at x, y."""
    h, w = sprite.shape[:2]
    x, y = int(round(x)), int(round(y))
    x0, y0, x1, y1 = max(0, x), max(0, y), min(frame.shape[1], x + w), min(frame.shape[0], y + h)
    if x1 <= x0 or y1 <= y0 or alpha <= 0:
        return
    sp = sprite[y0 - y:y1 - y, x0 - x:x1 - x].astype(np.float32)
    a = sp[..., 3:4] / 255 * alpha
    frame[y0:y1, x0:x1] = (frame[y0:y1, x0:x1] * (1 - a) + sp[..., :3] * a).astype(np.uint8)


def shadowed(im, blur=8, dy=5, strength=0.55):
    sh = Image.new('RGBA', im.size, (0, 0, 0, 0))
    sh.putalpha(im.getchannel('A').point(lambda v: int(v * strength)))
    sh = sh.transform(im.size, Image.AFFINE, (1, 0, 0, 0, 1, -dy)).filter(ImageFilter.GaussianBlur(blur))
    return np.array(Image.alpha_composite(sh, im))


@lru_cache(maxsize=None)
def pointer(scale=100):
    k = 4
    im = Image.new('RGBA', (90 * k, 110 * k), (0, 0, 0, 0))
    pts = [(20, 16), (20, 78), (35, 64), (45, 87), (57, 82), (47, 59), (68, 59)]
    d = ImageDraw.Draw(im)
    p = [(x * k, y * k) for x, y in pts]
    d.line(p + p[:2], fill=(255, 255, 255, 255), width=9 * k, joint='curve')
    d.polygon(p, fill=(20, 24, 33, 255))
    im = im.resize((int(90 * scale / 100), int(110 * scale / 100)), Image.LANCZOS)
    return shadowed(im, 5, 4)


@lru_cache(maxsize=None)
def arrow(direction):
    """A chunky arrow whose tip touches the edge facing `direction`."""
    k = 3
    im = Image.new('RGBA', (170 * k, 130 * k), (0, 0, 0, 0))
    pts = [(150, 65), (92, 17), (92, 44), (22, 44), (22, 86), (92, 86), (92, 113)]
    d = ImageDraw.Draw(im)
    p = [(x * k, y * k) for x, y in pts]
    d.line(p + p[:2], fill=(255, 255, 255, 255), width=12 * k, joint='curve')
    d.polygon(p, fill=ACCENT + (255,))
    im = im.rotate({'right': 0, 'up': 90, 'left': 180, 'down': 270}[direction], expand=True)
    return shadowed(im.resize((im.width // k, im.height // k), Image.LANCZOS), 7, 5)


@lru_cache(maxsize=16)
def halo(w, h, glow):
    """Rounded ring with a soft outer glow. glow is 0..10."""
    pad = 46
    im = Image.new('RGBA', (w + pad * 2, h + pad * 2), ACCENT + (0,))
    r = min(16, h // 2)
    g = Image.new('L', im.size, 0)
    gd = ImageDraw.Draw(g)
    gd.rounded_rectangle([pad - 4, pad - 4, pad + w + 4, pad + h + 4], r + 4, outline=255, width=14 + glow)
    g = g.filter(ImageFilter.GaussianBlur(9 + glow * 0.5)).point(lambda v: min(255, int(v * (1.0 + glow * 0.05))))
    ImageDraw.Draw(g).rounded_rectangle([pad, pad, pad + w, pad + h], r, fill=0)   # never tint what we point at
    im.putalpha(g)
    d = ImageDraw.Draw(im)
    d.rounded_rectangle([pad - 3, pad - 3, pad + w + 3, pad + h + 3], r + 3, outline=(255, 255, 255, 255), width=3)
    d.rounded_rectangle([pad, pad, pad + w, pad + h], r, outline=ACCENT + (255,), width=5)
    return np.array(im), pad


@lru_cache(maxsize=8)
def spotlight(boxes):
    q = 4
    m = Image.new('L', (W // q, SCREEN_H // q), 0)
    d = ImageDraw.Draw(m)
    for x, y, w, h in boxes:
        d.rounded_rectangle([(x - 6) / q, (y - 6) / q, (x + w + 6) / q, (y + h + 6) / q], 5, fill=255)
    m = m.filter(ImageFilter.GaussianBlur(2.2)).resize((W, SCREEN_H), Image.BILINEAR)
    return np.array(m, dtype=np.float32)[..., None] / 255


@lru_cache(maxsize=6)
def band(caption, number, title, progress):
    im = Image.new('RGB', (W, BAND_H), NAVY)
    d = ImageDraw.Draw(im)
    f, fb, fs = font('Medium', 38), font('Bold', 38), font('Bold', 21)
    label = f'{number}   {title.upper()}' if number else 'ORK HELP'
    d.text((70, 17), label, font=fs, fill=GOLD)
    words, bold = [], False
    for part in re.split(r'(\*\*)', caption):
        if part == '**':
            bold = not bold
            continue
        for tok in re.findall(r'\S+\s*|\s+', part):
            words.append((tok, bold))
    total = sum((fb if b else f).getlength(tok) for tok, b in words)
    room = W - 70 - 190                                                      # clear of the corner mark
    limit = room if total <= room else min(room, total / 2 + 130)   # two even lines, no stray last word
    lines, line, width = [], [], 0
    for tok, b in words:
        w = (fb if b else f).getlength(tok.rstrip())
        glued = line and not line[-1][0].endswith(' ')
        if line and width + w > limit and not glued:
            lines.append(line); line, width = [], 0
        line.append((tok, b)); width += (fb if b else f).getlength(tok)
    lines.append(line)
    y = 49 if len(lines) > 1 else 68
    for ln in lines[:2]:
        x = 70
        for tok, b in ln:
            d.text((x, y), tok, font=fb if b else f, fill=GOLD if b else (255, 255, 255))
            x += (fb if b else f).getlength(tok)
        y += 47
    d.rectangle([0, BAND_H - 6, W, BAND_H], fill=(51, 62, 86))
    d.rectangle([0, BAND_H - 6, int(W * progress / 1000), BAND_H], fill=ACCENT)
    return np.array(im)


@lru_cache(maxsize=None)
def phoenix(size):
    """The ORK phoenix, cut out of its white background."""
    im = np.array(Image.open(os.path.join(ROOT, 'assets/images/clippy_large.png')).convert('RGB')).astype(np.float32)
    a = np.clip((250 - im[..., 2]) / 170, 0, 1)                 # the art is red to yellow: almost no blue
    n, lab, stats, _ = cv2.connectedComponentsWithStats((a > 0.1).astype(np.uint8))
    for i in range(1, n):
        if stats[i, cv2.CC_STAT_AREA] < 400:                    # stray specks
            a[lab == i] = 0
    rgb = np.clip((im - 255 * (1 - a[..., None])) / np.maximum(a[..., None], 0.05), 0, 255)
    out = np.dstack([rgb, a * 255]).astype(np.uint8)
    return np.array(Image.fromarray(out).resize((size, size), Image.LANCZOS))


def brand(frame):
    """Corner mark: on the right of the caption band, so it never covers the page."""
    blit(frame, phoenix(122), W - 122 - 34, H - BAND_H + 15)
    return frame


@lru_cache(maxsize=2)
def backdrop():
    yy, xx = np.mgrid[0:H, 0:W].astype(np.float32)
    t = np.clip((xx / W + yy / H) / 2, 0, 1)[..., None]
    img = (np.array(NAVY) * (1 - t) + np.array(NAVY2) * t).astype(np.uint8)
    im = Image.fromarray(img)
    d = ImageDraw.Draw(im, 'RGBA')             # a large, faint shield
    cx, top, hw, ht = 1560, 190, 290, 700
    pts = [(cx - hw, top), (cx + hw, top)]
    for i in range(41):
        a = i / 40 * math.pi / 2
        pts.append((cx + hw * math.cos(a) ** 0.8, top + ht * 0.45 + ht * 0.55 * i / 40))
    for i in range(40, -1, -1):
        a = i / 40 * math.pi / 2
        pts.append((cx - hw * math.cos(a) ** 0.8, top + ht * 0.45 + ht * 0.55 * i / 40))
    d.polygon(pts, fill=(255, 255, 255, 10))
    d.line(pts + pts[:1], fill=(255, 255, 255, 26), width=6)
    return np.array(im)


def text_sprite(draw_fn):
    im = Image.new('RGBA', (W, H), (0, 0, 0, 0))
    draw_fn(ImageDraw.Draw(im))
    return np.array(im)


@lru_cache(maxsize=24)
def card_layers(key):
    s = json.loads(key)
    layers, items = [], s.get('items')
    def add(fn):
        layers.append(text_sprite(fn))
    if items:
        add(lambda d: (d.text((150, 150), s['title'], font=font('Bold', 76), fill='white'),
                       d.rectangle([154, 258, 274, 265], fill=ACCENT),
                       d.text((150, 284), s.get('subtitle') or '', font=font('Medium', 36), fill=(203, 213, 225))))
        y0 = 360 if s.get('subtitle') else 320
        gap = min(88, 660 // len(items))
        for i, it in enumerate(items):
            def one(d, i=i, it=it):
                y = y0 + i * gap
                d.ellipse([150, y, 204, y + 54], fill=ACCENT)
                mark = '✓' if s.get('closer') else str(i + 1)
                if s.get('closer'):
                    d.line([(165, y + 28), (174, y + 38), (190, y + 17)], fill='white', width=6, joint='curve')
                else:
                    d.text((177, y + 27), mark, font=font('Bold', 30), fill='white', anchor='mm')
                d.text((234, y + 27), it, font=font('SemiBold', 42), fill='white', anchor='lm')
            add(one)
    elif s.get('number'):
        add(lambda d: d.text((150, 330), str(s['number']), font=font('Bold', 190), fill=ACCENT))
        add(lambda d: (d.text((150, 560), s['title'], font=font('Bold', 88), fill='white'),
                       d.text((153, 680), s['subtitle'], font=font('Medium', 42), fill=(203, 213, 225))))
    else:
        add(lambda d: d.text((152, 330), 'ORK HELP VIDEOS  ·  PARK OFFICERS', font=font('Bold', 30), fill=GOLD))
        def title(d):
            words, line, y = s['title'].split(), '', 390
            f = font('Bold', 104)
            for w in words:
                if f.getlength(line + w) > 1180:
                    d.text((150, y), line, font=f, fill='white'); y += 122; line = ''
                line += w + ' '
            d.text((150, y), line, font=f, fill='white')
            d.text((153, y + 150), s['subtitle'], font=font('Medium', 44), fill=(203, 213, 225))
        add(title)
    return layers


# ---- one frame ----------------------------------------------------------------------
class Film:
    def __init__(self, folder):
        data = json.load(open(os.path.join(folder, 'shots.json')))
        self.dir, self.view, self.shots = folder, data['view'], data['shots']
        logo = Image.open(os.path.join(folder, 'logo.png')).convert('RGBA')
        self.logo = np.array(logo.resize((460, round(460 * logo.height / logo.width)), Image.LANCZOS))
        self.start, t, cursor = [], 0.0, (W * 0.62, SCREEN_H * 0.62)
        for s in self.shots:
            s['dur'] = round(duration(s) * FPS) / FPS
            s['cam'] = camera_for(s, self.view) if s['kind'] != 'card' else None
            self.start.append(t); t += s['dur']
            if s['kind'] != 'card':
                if s['kind'] == 'click':
                    x, y, w, h = s['at']
                    s['cursor'] = (x + w - min(14, w * 0.25), y + h * 0.84)
                elif s['kind'] == 'type':
                    x, y, w, h = s['rects'][0]
                    s['cursor'] = (x + w * 0.9, y + h * 0.75)
                else:
                    s['cursor'] = None
        self.total = t
        last = None
        for s in self.shots:                    # where the pointer comes from, in page coordinates
            if s['kind'] == 'card':
                continue
            s['from'] = last or (self.view['width'] * 0.6, self.view['height'] * 0.75)
            if not s['cursor']:
                s['cursor'] = s['from']; s['rest'] = True
            last = s['cursor']

    def frame(self, n):
        t = n / FPS
        i = bisect.bisect_right(self.start, t + 1e-6) - 1
        s, u = self.shots[i], t - self.start[i]
        prev = self.shots[i - 1] if i else None
        out = self.card(s, u) if s['kind'] == 'card' else self.shot(s, u, prev, t)
        if prev and (s['kind'] == 'card' or prev['kind'] == 'card') and u < 0.35:
            before = self.card(prev, prev['dur']) if prev['kind'] == 'card' else self.shot(prev, prev['dur'] - 1e-3, None, t)
            out = cv2.addWeighted(before, 1 - ease(u / 0.35), out, ease(u / 0.35), 0)
        edge = min(1.0, t / 0.5, (self.total - t) / 0.6)
        brand(out)
        return out if edge >= 1 else (out * max(0, edge)).astype(np.uint8)

    def card(self, s, u):
        out = backdrop().copy()
        if not s.get('number'):                  # the logo sits in the shield on the first and last cards
            a = ease((u - 0.1) / 0.6) if s.get('opener') or s.get('closer') else 1.0
            blit(out, self.logo, 1560 - self.logo.shape[1] // 2, 450 - self.logo.shape[0] // 2, a)
        keep = {k: s.get(k) for k in ('title', 'subtitle', 'items', 'number', 'opener', 'closer')}
        for j, layer in enumerate(card_layers(json.dumps(keep))):
            a = ease((u - 0.15 - j * (0.28 if s.get('items') else 0.18)) / 0.45)
            if a > 0:
                blit(out, layer, int((1 - a) * -36), 0, a)
        return out

    def still(self, s, name, cam):
        return crop(load(os.path.join(self.dir, name)), cam, self.view)

    def shot(self, s, u, prev, t):
        lead = 0.7 if s['pre'] else 0.0
        v = u - lead                             # time since the scroll ended
        p = prev if prev and prev['kind'] != 'card' else None
        cam = s['cam']
        if p and v < 0.65:
            e = ease(max(0, v if s['pre'] else u) / 0.65)
            cam = tuple(a + (b - a) * e for a, b in zip(p['cam'], s['cam']))
        # the page itself
        if v < 0 and s['pre']:
            name = s['pre'][min(len(s['pre']) - 1, int(u / lead * len(s['pre'])))]
        elif s['kind'] == 'type':
            name = s['img'][min(len(s['img']) - 1, max(0, int((v - 0.9) / 0.085)))]
        else:
            name = s['img'][0]
        page = self.still(s, name, cam)
        if p and u < 0.28:
            page = cv2.addWeighted(self.still(p, p['img'][-1], cam), 1 - ease(u / 0.28), page, ease(u / 0.28), 0)

        # spotlight, halo, arrow
        boxes = []
        for x, y, w, h in s['rects']:
            x0, y0 = project(cam, self.view, x, y); x1, y1 = project(cam, self.view, x + w, y + h)
            x0, y0, x1, y1 = max(8, x0 - 7), max(8, y0 - 7), min(W - 8, x1 + 7), min(SCREEN_H - 8, y1 + 7)
            boxes.append((int(x0), int(y0), int(x1 - x0), int(y1 - y0)))
        end = s['dur'] - lead
        press = end - 0.55 if s['kind'] == 'click' else None
        on = ease((v - 0.45) / 0.35)
        if on > 0:
            m = spotlight(tuple(boxes))
            page = (page * (1 - on * (1 - DIM) * (1 - m))).astype(np.uint8)
            pulse = int(round(5 + 5 * math.sin(v * 2 * math.pi / 1.3)))
            for j, (x, y, w, h) in enumerate(boxes):
                a = ease((v - 0.45 - 0.22 * j) / 0.35)
                sp, pad = halo(w, h, pulse)
                blit(page, sp, x - pad, y - pad, a)
            if not s.get('noArrow'):
                main = min(range(len(boxes)), key=lambda j: boxes[j][0])
                if 'way' not in s:
                    final = s['rects'][main]
                    a, b = project(s['cam'], self.view, final[0], final[1]), project(s['cam'], self.view, final[0] + final[2], final[1] + final[3])
                    s['way'] = self.arrow_way(self.still(s, s['img'][-1], s['cam']), tuple(int(q) for q in (a[0], a[1], b[0] - a[0], b[1] - a[1])))
                self.arrow(page, boxes[main], v, on, s['way'])

        # pointer
        if not s.get('rest') and v > 0:
            e = ease((v - 0.15) / 0.85)
            x = s['from'][0] + (s['cursor'][0] - s['from'][0]) * e
            y = s['from'][1] + (s['cursor'][1] - s['from'][1]) * e
            px, py = project(cam, self.view, x, y)
            scale = 100
            if press is not None and v >= press:
                q = (v - press) / 0.5
                scale = 100 - int(18 * math.sin(min(1, q * 2.2) * math.pi))
                for d in (0, 0.22):
                    r = q - d
                    if 0 < r < 1:
                        ring = page.copy()
                        cv2.circle(ring, (int(px), int(py)), int(14 + 74 * ease(r)), ACCENT, max(2, int(11 * (1 - r))), cv2.LINE_AA)
                        cv2.circle(ring, (int(px), int(py)), int(9 + 22 * r), (255, 255, 255), -1, cv2.LINE_AA)
                        page = cv2.addWeighted(page, 1 - 0.85 * (1 - r), ring, 0.85 * (1 - r), 0)
            sp = pointer(scale)
            blit(page, sp, px - 20 * scale / 100, py - 16 * scale / 100, ease(v / 0.2))

        c = s['chapter']
        bar = band(s['caption'], c['n'], c['title'], int(1000 * t / self.total))
        if p and u < 0.25:
            bar = cv2.addWeighted(band(p['caption'], p['chapter']['n'], p['chapter']['title'], int(1000 * t / self.total)), 1 - ease(u / 0.25), bar, ease(u / 0.25), 0)
        return np.vstack([page, bar])

    @staticmethod
    def arrow_way(page, box):
        """The side with room for the arrow and the least on it to cover up. Returns the way it points."""
        x, y, w, h = box
        cx, cy = x + w // 2, y + h // 2
        zones = {'right': (x - 175, cy - 60, 165, 120), 'left': (x + w + 10, cy - 60, 165, 120),
                 'up': (cx - 60, y + h + 10, 120, 165), 'down': (cx - 60, y - 175, 120, 165)}
        best = None
        for way, (zx, zy, zw, zh) in zones.items():
            if zx < 0 or zy < 0 or zx + zw > W or zy + zh > SCREEN_H:
                continue
            patch = cv2.cvtColor(page[zy:zy + zh, zx:zx + zw], cv2.COLOR_RGB2GRAY)
            busy = np.abs(cv2.Laplacian(patch, cv2.CV_32F)).mean()
            if best is None or busy < best[0] - 0.5:
                best = (busy, way)
        return best[1] if best else ('left' if x < W / 2 else 'right')

    @staticmethod
    def arrow(page, box, v, on, way):
        x, y, w, h = box
        sp = arrow(way)
        sh, sw = sp.shape[:2]
        gap = 8 + 16 * abs(math.sin(v * math.pi / 0.62)) + (1 - on) * 60
        ax = {'right': x - sw - gap + 14, 'left': x + w + gap - 14}.get(way, x + w / 2 - sw / 2)
        ay = {'up': y + h + gap - 14, 'down': y - sh - gap + 14}.get(way, y + h / 2 - sh / 2)
        blit(page, sp, ax, ay, on)


# ---- render ----------------------------------------------------------------------------
def encode(job):
    folder, a, b, path = job
    film = Film(folder)
    cmd = ['ffmpeg', '-v', 'error', '-y', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-s', f'{W}x{H}', '-r', str(FPS), '-i', '-',
           '-vf', 'scale=out_color_matrix=bt709', '-c:v', 'libx264', '-preset', 'medium', '-crf', '19', '-pix_fmt', 'yuv420p',
           '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709', '-threads', '1', path]
    p = subprocess.Popen(cmd, stdin=subprocess.PIPE)
    for n in range(a, b):
        p.stdin.write(film.frame(n).tobytes())
    p.stdin.close()
    if p.wait():
        raise RuntimeError('ffmpeg failed')
    return path


def soundtrack(film, path):
    """Lay each spoken line at the start of its step."""
    import soundfile as sf
    rate = 24000
    track = np.zeros(int((film.total + 0.1) * rate), dtype=np.float32)
    for at, s in zip(film.start, film.shots):
        audio, r = sf.read(s['voice']['file'], dtype='float32')
        assert r == rate
        i = int((at + VOICE_LEAD) * rate)
        track[i:i + len(audio)] += audio
    sf.write(path, track, rate)


def stamp(t, sep='.'):
    return f'{int(t // 3600):02d}:{int(t // 60) % 60:02d}:{t % 60:06.3f}'.replace('.', sep)


def main():
    folder, out = sys.argv[1], sys.argv[2]
    film = Film(folder)
    if '--stills' in sys.argv:                   # one frame per shot, for checking
        d = sys.argv[sys.argv.index('--stills') + 1]
        os.makedirs(d, exist_ok=True)
        for i, s in enumerate(film.shots):
            at = film.start[i] + (s['dur'] - 0.4 if s['kind'] == 'click' else s['dur'] * 0.85)
            Image.fromarray(film.frame(int(at * FPS))).save(f'{d}/{i + 1:03d}.jpg', quality=88)
        return
    frames = int(round(film.total * FPS))
    workers = os.cpu_count() or 2
    size = max(150, frames // (workers * 4))
    tmp = tempfile.mkdtemp()
    jobs = [(folder, a, min(frames, a + size), f'{tmp}/{a:07d}.mp4') for a in range(0, frames, size)]
    with ProcessPoolExecutor(workers) as ex:
        parts = list(ex.map(encode, jobs))
    with open(f'{tmp}/list.txt', 'w') as f:
        f.writelines(f"file '{p}'\n" for p in parts)
    base = os.path.splitext(out)[0]
    chapters = [(film.start[i], s['title']) for i, s in enumerate(film.shots) if s.get('number')]
    with open(f'{tmp}/meta.txt', 'w') as f:
        f.write(';FFMETADATA1\ntitle=' + plain(film.shots[0]['title']) + '\n')
        marks = [(0, 'Introduction')] + chapters + [(film.total, '')]
        for (a, name), (b, _) in zip(marks, marks[1:]):
            f.write(f'[CHAPTER]\nTIMEBASE=1/1000\nSTART={int(a * 1000)}\nEND={int(b * 1000)}\ntitle={name}\n')
    cmd = ['ffmpeg', '-v', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', f'{tmp}/list.txt', '-i', f'{tmp}/meta.txt']
    sound = ['-map', '0:v']
    if all(s.get('voice') for s in film.shots):
        soundtrack(film, f'{tmp}/voice.wav')
        cmd += ['-i', f'{tmp}/voice.wav']
        # a little body, a little less edge, and an even level
        sound += ['-map', '2:a', '-af', 'highpass=f=70,equalizer=f=210:t=q:w=0.9:g=2,equalizer=f=6500:t=q:w=1:g=-1.5,loudnorm=I=-16:TP=-1.5:LRA=9',
                  '-c:a', 'aac', '-b:a', '160k', '-ar', '48000']
    subprocess.run(cmd + ['-map_metadata', '1', '-map_chapters', '1', *sound, '-c:v', 'copy', '-movflags', '+faststart', out], check=True)
    with open(base + '.chapters.txt', 'w') as f:
        f.write('0:00 Introduction\n' + ''.join(f'{int(a // 60)}:{int(a % 60):02d} {name}\n' for a, name in chapters))
    with open(base + '.vtt', 'w') as f:
        f.write('WEBVTT\n\n')
        for i, s in enumerate(film.shots):
            text = plain(s['say']) if s.get('say') else plain(s['caption']) if s['kind'] != 'card' else '\n'.join([s['title']] + (s.get('items') or [s['subtitle']]))
            f.write(f"{stamp(film.start[i])} --> {stamp(film.start[i] + s['dur'])}\n{text}\n\n")
    print(f'{out}: {int(film.total // 60)}m{int(film.total % 60):02d}s, {len(film.shots)} shots, {os.path.getsize(out) / 1e6:.1f} MB')


if __name__ == '__main__':
    main()
