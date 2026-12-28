#!/usr/bin/env python3
"""Draws covers for articles that have a "cover" field and no image file yet.
"cover": {"kinds": ["satellite", "phone"], "label": "Direct to Cell"}   kinds: node chip satellite phone house tower battery solar chart antenna panel"""
import glob, hashlib, json, math, os, random
from PIL import Image, ImageDraw, ImageFilter, ImageFont
os.chdir(os.path.dirname(os.path.abspath(__file__)))
W, H = 1600, 900
PAL = [(56, 189, 248), (167, 139, 250), (250, 176, 5), (74, 222, 128)]
DARK, EDGE = (12, 22, 36), (44, 66, 92)
FONT = next((p for p in ('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', 'DejaVuSans-Bold.ttf') if os.path.exists(p)), None)
def font(s): return ImageFont.truetype(FONT, s) if FONT else ImageFont.load_default(s)

def node(d, x, y, c, r):
    d.line([(x - 60, y - 150), (x - 60, y - 270)], fill=c, width=12); d.ellipse([x - 71, y - 288, x - 49, y - 266], fill=c)
    d.rounded_rectangle([x - 105, y - 150, x + 105, y + 190], 26, fill=DARK, outline=c, width=6)
    d.rounded_rectangle([x - 78, y - 118, x + 78, y + 10], 10, fill=(6, 12, 20), outline=EDGE, width=2)
    for i in range(3): d.line([(x - 60, y - 90 + i * 32), (x - 60 + r.randint(60, 118), y - 90 + i * 32)], fill=c, width=8)
    for i in range(3): d.ellipse([x - 57 + i * 42, y + 70, x - 27 + i * 42, y + 100], fill=EDGE)
def chip(d, x, y, c, r):
    for i in range(-3, 4):
        o = i * 44
        for a in ([x + o - 9, y - 215, x + o + 9, y + 215], [x - 215, y + o - 9, x + 215, y + o + 9]): d.rectangle(a, fill=EDGE)
    d.rounded_rectangle([x - 170, y - 170, x + 170, y + 170], 18, fill=DARK, outline=c, width=6)
    d.rounded_rectangle([x - 90, y - 90, x + 90, y + 90], 10, outline=c, width=4); d.ellipse([x - 150, y - 150, x - 126, y - 126], fill=c)
def satellite(d, x, y, c, r):
    for s in (-1, 1):
        a, b = sorted((x + s * 75, x + s * 255)); d.rectangle([a, y - 70, b, y + 70], fill=DARK, outline=c, width=5)
        for i in range(1, 4): d.line([(a + i * 45, y - 70), (a + i * 45, y + 70)], fill=EDGE, width=3)
        d.line([(a, y), (b, y)], fill=EDGE, width=3)
    d.rounded_rectangle([x - 62, y - 95, x + 62, y + 95], 14, fill=DARK, outline=c, width=6)
    d.pieslice([x - 60, y + 80, x + 60, y + 200], 180, 360, fill=c)
def phone(d, x, y, c, r):
    d.rounded_rectangle([x - 110, y - 210, x + 110, y + 210], 34, fill=DARK, outline=c, width=7)
    for i in range(4):
        w = r.randint(70, 130); left = i % 2 == 0; x0 = x - 86 if left else x + 86 - w
        d.rounded_rectangle([x0, y - 150 + i * 72, x0 + w, y - 104 + i * 72], 16, fill=c if left else EDGE)
    d.line([(x - 32, y + 180), (x + 32, y + 180)], fill=EDGE, width=7)
def house(d, x, y, c, r):
    d.rectangle([x - 150, y - 30, x + 150, y + 190], fill=DARK, outline=c, width=6)
    d.polygon([(x - 195, y - 25), (x, y - 185), (x + 195, y - 25)], fill=DARK, outline=c, width=6)
    d.rectangle([x - 95, y + 30, x - 25, y + 100], fill=(250, 176, 5)); d.rectangle([x + 30, y + 40, x + 100, y + 190], fill=EDGE)
    d.line([(x + 100, y - 105), (x + 100, y - 270)], fill=c, width=9)
def tower(d, x, y, c, r):
    d.line([(x - 95, y + 200), (x, y - 160)], fill=c, width=9); d.line([(x + 95, y + 200), (x, y - 160)], fill=c, width=9)
    for i in range(4):
        t = i / 4; w0, w1, y0, y1 = 95 * (1 - t), 95 * (1 - t - .25), y + 200 - 360 * t, y + 200 - 360 * (t + .25)
        d.line([(x - w0, y0), (x + w1, y1)], fill=EDGE, width=6); d.line([(x + w0, y0), (x - w1, y1)], fill=EDGE, width=6)
    d.line([(x, y - 160), (x, y - 270)], fill=c, width=14)
def battery(d, x, y, c, r):
    d.rounded_rectangle([x - 40, y - 225, x + 40, y - 180], 8, fill=EDGE); d.rounded_rectangle([x - 110, y - 190, x + 110, y + 200], 26, fill=DARK, outline=c, width=7)
    for i in range(r.randint(2, 4)): d.rounded_rectangle([x - 82, y + 105 - i * 78, x + 82, y + 168 - i * 78], 10, fill=c)
def solar(d, x, y, c, r):
    d.polygon([(x - 215, y + 110), (x - 150, y - 110), (x + 215, y - 110), (x + 150, y + 110)], fill=DARK, outline=c, width=6)
    for i in range(1, 5): d.line([(x - 215 + i * 73, y + 110), (x - 150 + i * 73, y - 110)], fill=EDGE, width=4)
    d.line([(x - 183, y), (x + 183, y)], fill=EDGE, width=4); d.line([(x, y + 110), (x, y + 200)], fill=c, width=12)
    d.ellipse([x + 130, y - 280, x + 220, y - 190], fill=(250, 176, 5))
def chart(d, x, y, c, r):
    d.line([(x - 210, y + 190), (x + 220, y + 190)], fill=EDGE, width=7); d.line([(x - 210, y + 190), (x - 210, y - 200)], fill=EDGE, width=7)
    for i in range(5): h = 70 + i * 62 + r.randint(-24, 24); d.rounded_rectangle([x - 180 + i * 80, y + 186 - h, x - 128 + i * 80, y + 186], 8, fill=c if i == 4 else EDGE)
def antenna(d, x, y, c, r):
    d.rounded_rectangle([x - 16, y - 280, x + 16, y + 90], 16, fill=c); d.rectangle([x - 34, y + 90, x + 34, y + 125], fill=EDGE); d.line([(x, y + 125), (x, y + 210)], fill=EDGE, width=16)
    for i in (1, 2, 3):
        q = 60 + i * 55; d.arc([x - q, y - 100 - q, x + q, y - 100 + q], -32, 32, fill=c, width=7); d.arc([x - q, y - 100 - q, x + q, y - 100 + q], 148, 212, fill=c, width=7)
def panel(d, x, y, c, r):
    d.rounded_rectangle([x - 200, y - 200, x + 200, y + 200], 30, fill=DARK, outline=c, width=7)
    lit = r.randint(0, 3)
    for i in range(4):
        a, b = x - 165 + (i % 2) * 172, y - 165 + (i // 2) * 172
        d.rounded_rectangle([a, b, a + 158, b + 158], 20, fill=c if i == lit else EDGE)
        d.ellipse([a + 24, b + 24, a + 58, b + 58], fill=DARK if i == lit else c); d.line([(a + 26, b + 118), (a + 112, b + 118)], fill=DARK, width=12)
KINDS = {f.__name__: f for f in (node, chip, satellite, phone, house, tower, battery, solar, chart, antenna, panel)}

def draw(slug, cover, out):
    r = random.Random(int(hashlib.sha1(slug.encode()).hexdigest()[:8], 16)); kinds = [k for k in cover.get('kinds', []) if k in KINDS][:3] or ['node']
    im = Image.new('RGB', (W, H)); d = ImageDraw.Draw(im)
    for y in range(H): d.line([(0, y), (W, y)], fill=(8 + 6 * y // H, 14 + 18 * y // H, 24 + 42 * y // H))
    cols = r.sample(PAL, len(PAL)); xs = {1: [800], 2: [470, 1130], 3: [320, 800, 1280]}[len(kinds)]
    glow = Image.new('RGB', (W // 4, H // 4)); g = ImageDraw.Draw(glow)
    for x, c in zip(xs, cols): g.ellipse([x // 4 - 75, 25, x // 4 + 75, 175], fill=tuple(v // 4 for v in c))
    glow = glow.filter(ImageFilter.GaussianBlur(28)).resize((W, H)); from PIL import ImageChops
    im = ImageChops.add(im, glow); d = ImageDraw.Draw(im)
    for _ in range(46): x, y = r.randint(0, W), r.randint(0, 640); s = r.choice((2, 2, 3)); d.ellipse([x, y, x + s, y + s], fill=(70, 96, 126))
    for a, b in zip(xs, xs[1:]) if len(xs) == 2 else []:
        for i in range(9): t = a + 250 + (b - a - 500) * i / 8; y = 400 + 26 * math.sin(i * 1.3 + r.random()); d.ellipse([t - 7, y - 7, t + 7, y + 7], fill=(90, 120, 154))
    for x, c, k in zip(xs, cols, kinds): KINDS[k](d, x, 400, c, r)
    label = str(cover.get('label', ''))[:40]; s = 62
    while s > 30 and d.textlength(label, font=font(s)) > 1400: s -= 4
    d.text((800, 775), label, font=font(s), fill=(240, 246, 252), anchor='mm'); im.save(out, quality=86)

if __name__ == '__main__':
    for f in glob.glob('20*/*/*.json'):
        a = json.load(open(f, encoding='utf8'))
        if a.get('cover') and a.get('image') and not os.path.exists(a['image']): draw(a['slug'], a['cover'], a['image']); print('cover', a['image'])
