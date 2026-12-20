#!/usr/bin/env python3
"""公開デモで、見本を1個出荷 → 照会 → 受け取り → 譲る → 受け取る を実際に通す（本物の Polygon に NFT が1個できる）。
  python3 scripts/live_check.py [https://proto.exbridge.jp/kpassport/kpassport.php]
"""
import sys, re, html, urllib.request, urllib.parse, http.cookiejar
BASE = sys.argv[1] if len(sys.argv) > 1 else "https://proto.exbridge.jp/kpassport/kpassport.php"
class B:
    def __init__(s): s.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    def get(s, u): r = s.op.open(u, timeout=180); return r.geturl(), r.read().decode()
    def post(s, u, d): r = s.op.open(urllib.request.Request(u, data=urllib.parse.urlencode(d).encode()), timeout=180); return r.geturl(), r.read().decode()
cs = lambda p: re.search(r'name="csrf" value="([a-f0-9]+)"', p).group(1)
def ok(name, c, extra=""): print(("OK  " if c else "NG  ") + name + ("" if c else "  " + extra[:300]))
a = B()
_, pg = a.get(BASE + "?p=admin")
url, pg = a.post(BASE + "?p=admin", {"csrf": cs(pg), "act": "demo"})
ok("出荷（NFT の発行）", "出荷しました" in pg, re.sub(r"<[^>]+>", " ", pg)[-600:])
m = re.search(r'NFT #(\d+)', pg); tx = re.search(r'/tx/(0x[0-9a-f]+)', pg)
print("NFT", m and m.group(1), "tx", tx and tx.group(1))
qr = [html.unescape(x) for x in re.findall(r'data-qr="([^"]+)"', pg)]
_, v = B().get(qr[0]); ok("照会: 本物の登録", "本物の登録があります" in v)
_, c = a.get(qr[1]); url, o = a.post(qr[1], {"csrf": cs(c), "label": "試験"})
ok("受け取り → 持ち主のページ", "持ち主として登録しました" in o, url)
url, o = a.post(url.split("&new")[0], {"csrf": cs(o), "act": "offer"})
t = html.unescape(re.search(r'data-qr="([^"]+p=take[^"]+)"', o).group(1))
b = B(); _, tp = b.get(t); url2, o2 = b.post(t, {"csrf": cs(tp), "label": "次"})
ok("譲る → 受け取る", "持ち主として登録しました" in o2, url2)
_, v = B().get(qr[0]); ok("照会: 譲渡の記録", "譲渡" in v and "次＊＊" in v)
print("照会の URL", qr[0])
