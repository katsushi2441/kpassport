#!/usr/bin/env python3
"""デモの看板（OGP 1200x630）を作る → demo/kpassport-ogp.png"""
import os
from PIL import Image, ImageDraw, ImageFont
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
F = "/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc"
def f(n): return ImageFont.truetype(F, n, index=0)
W, H = 1200, 630
im = Image.new("RGB", (W, H), "#f2f8fa"); d = ImageDraw.Draw(im)
d.rectangle([0, 0, 18, H], fill="#0a7fa0")
d.text((80, 62), "Kurage 製品パスポート", font=f(40), fill="#075f78")
d.text((76, 128), "NFT で真贋証明", font=f(90), fill="#1b2f3a")
d.rounded_rectangle([80, 285, 700, 345], radius=30, fill="#e1f2f8", outline="#0a7fa0", width=3)
d.text((108, 293), "製品1個ごとに証明書・持ち主を記録", font=f(32), fill="#075f78")
for i, t in enumerate(["箱の QR で本物の登録と持ち主がわかる。", "財布なしで受け取り・中古の譲渡も記録。", "QR の写しは照会の場所の数で見つける。"]):
    d.text((80, 380 + i * 52), t, font=f(32), fill="#33454f")
d.text((80, 568), "株式会社エクスブリッジ", font=f(22), fill="#5d6b7a")
# 右上: 2つの QR を模したカード
for k, (x, lab) in enumerate([(840, "照会"), (1015, "受け取り")]):
    d.rounded_rectangle([x, 70, x + 160, 260], radius=14, fill="#fff", outline="#1b2f3a", width=3 if k == 0 else 2)
    import random; random.seed(7 + k)
    for r in range(9):
        for c in range(9):
            corner = (r < 3 and c < 3) or (r < 3 and c > 5) or (r > 5 and c < 3)
            if corner or random.random() < 0.45:
                d.rectangle([x + 17 + c * 14, 88 + r * 14, x + 29 + c * 14, 100 + r * 14], fill="#1b2f3a")
    d.text((x + 80, 232), lab, font=f(22), fill="#075f78", anchor="mm")
m = Image.open(os.path.join(ROOT, "..", "kurage_web", "images", "kurage-mascot-cutout.png")).convert("RGBA")
m.thumbnail((260, 260)); im.paste(m, (900, 330), m)
out = os.path.join(ROOT, "demo", "kpassport-ogp.png"); im.save(out, optimize=True); print(out)
