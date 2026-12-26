#!/usr/bin/env python3
"""デモの見本の写真（作品・限定酒）を描く。実在の作品・銘柄・人は使わない。 → web/samples/"""
import os, random
from PIL import Image, ImageDraw, ImageFilter, ImageFont
D = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'web', 'samples'); os.makedirs(D, exist_ok=True)
random.seed(7)
W, H = 1000, 860
im = Image.new('RGB', (W, H)); d = ImageDraw.Draw(im)
for y in range(H):
    t = y / H; c = (int(250 - 70 * t), int(206 - 40 * t), int(150 + 60 * t)) if y < 430 else (int(60 + 40 * (1 - t)), int(120 + 50 * (1 - t)), int(150 + 40 * (1 - t))); d.line([(0, y), (W, y)], fill=c)
d.ellipse((640, 210, 780, 350), fill=(255, 238, 190))
for _ in range(900):
    x, y = random.randint(-40, W), random.randint(432, H - 1); w = random.randint(20, 120); g = random.randint(-22, 34); b = im.getpixel((min(max(x, 0), W - 1), y)); d.line([(x, y), (x + w, y + random.randint(-2, 2))], fill=tuple(max(0, min(255, v + g)) for v in b), width=random.randint(2, 6))
for _ in range(130):
    y = random.randint(440, H - 40); x = 710 + random.randint(-70, 70); d.line([(x, y), (x + random.randint(15, 60), y)], fill=(255, 226, 170), width=random.randint(3, 6))
for x, s in ((180, 1.0), (430, .7)):
    y = 520 if s == 1 else 470; d.polygon([(x - 90 * s, y), (x + 90 * s, y), (x + 60 * s, y + 40 * s), (x - 65 * s, y + 40 * s)], fill=(70, 50, 48)); d.line([(x, y), (x, y - 170 * s)], fill=(60, 45, 40), width=int(7 * s)); d.polygon([(x + 6, y - 165 * s), (x + 80 * s, y - 20 * s), (x + 6, y - 20 * s)], fill=(236, 224, 205)); d.polygon([(x - 6, y - 140 * s), (x - 60 * s, y - 20 * s), (x - 6, y - 20 * s)], fill=(205, 96, 72))
im = im.filter(ImageFilter.GaussianBlur(1.2)); f = Image.new('RGB', (W + 80, H + 80), (92, 66, 44)); ImageDraw.Draw(f).rectangle((18, 18, W + 61, H + 61), fill=(244, 238, 226)); f.paste(im.resize((W, H)), (40, 40)); f.save(D + '/sample-art.jpg', quality=84)
im = Image.new('RGB', (900, 1100), (238, 243, 244)); d = ImageDraw.Draw(im); d.rectangle((0, 900, 900, 1100), fill=(214, 200, 180))
d.rounded_rectangle((330, 360, 570, 980), 46, fill=(38, 78, 70)); d.polygon([(330, 420), (405, 260), (495, 260), (570, 420)], fill=(38, 78, 70)); d.rectangle((405, 130, 495, 280), fill=(38, 78, 70)); d.rounded_rectangle((396, 90, 504, 160), 10, fill=(196, 160, 90)); d.rectangle((352, 400, 368, 950), fill=(82, 128, 118))
d.rectangle((350, 500, 550, 860), fill=(250, 247, 238)); d.rectangle((350, 500, 550, 860), outline=(196, 160, 90), width=5)
F = ImageFont.truetype('/usr/share/fonts/opentype/noto/NotoSerifCJK-Bold.ttc', 56)
for i, c in enumerate('見本の酒'): d.text((450, 552 + i * 66), c, font=F, fill=(30, 40, 46), anchor='mm')
d.text((450, 822), '限定 300本', font=ImageFont.truetype('/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc', 26), fill=(150, 60, 50), anchor='mm')
im.filter(ImageFilter.GaussianBlur(.6)).save(D + '/sample-sake.jpg', quality=86)
