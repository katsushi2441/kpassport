#!/usr/bin/env python3
"""公開デモで、1.2 の機能を実際に通す（本物の Polygon に NFT が2つできる＝御朱印1・日時のまとめ1）。
  python3 scripts/live_check_v12.py [https://proto.exbridge.jp/kpassport/kpassport.php]"""
import datetime, html, json, os, re, subprocess, sys, tempfile, urllib.error, urllib.parse
sys.argv = sys.argv[:2]; R = os.path.dirname(os.path.dirname(os.path.abspath(__file__))); sys.path.insert(0, R + "/test"); sys.dont_write_bytecode = True
from e2e import Browser, csrf
T = lambda p: re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", re.sub(r"<(script|style).*?</\1>", "", p, flags=re.S))))
B = sys.argv[1] if len(sys.argv) > 1 else "https://proto.exbridge.jp/kpassport/kpassport.php"; ng = 0
def ok(n, c, x=""):
    global ng; ng += not c; print(("OK  " if c else "NG  ") + n + ("" if c else "  " + str(x)[:500]), flush=True)
a = Browser(); post = lambda u, **k: a.post(u, dict({"csrf": csrf(a.get(u)[2])}, **k))
print("版", re.search(r"Kurage 製品パスポート (\d+\.\d+\.\d+)", a.get(B)[2])[1])
# 御朱印
pg = a.get(B + "?p=temples&id=1")[2]; desk = html.unescape(re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", pg)[1]); q = json.loads(a.get(desk + "&j=1")[2])["u"]; pg = a.get(q)[2]; ok("御朱印: 受付の画面の QR から受け取りの画面", "御朱印を受け取る" in pg, T(pg))
_, bk, pg = a.post(q, {"csrf": csrf(pg), "design": re.search(r'name="design" value="(\d+)"', pg)[1]}); ok("御朱印: 帳面に入った", "御朱印を受け取りました" in pg, T(pg)); bk = bk.split("&got")[0]; ok("御朱印: 番号を変えた QR は使えない", Browser().get(re.sub(r"m=[0-9a-f]{4}", "m=0000", q))[0] == 410)
_, ow, pg = a.post(bk, {"csrf": csrf(pg), "act": "nft", "got": re.search(r'name="got" value="(\d+)"', pg)[1]}); m = re.search(r"NFT #(\d+)", T(pg)); ok("御朱印: NFT にした", bool(m) and "p=o" in ow, T(pg)); print("   NFT", m and m[1])
# 産地（本物の AI）
for f, w in (("sample-slip1.jpg", ("ブリ", "見本湾沖", "2026-12-25", "見本港")), ("sample-slip2.jpg", ("ヒラメ", "架空海", "2026-12-24", "北見本漁港")), ("sample-slip3.jpg", ("サバ", "見本灘", "2026-12-25", "東見本港"))):
    _, u, pg = post(B + "?p=lots", act="slip", sample=f); v = re.findall(r'value="([^"]*)"', pg); ok("伝票の AI の下書き " + f, "AI の下書きです" in pg and all(any(x in y for y in v) for x in w) and "本マグロ" not in "".join(v), (T(pg)[300:700], v[:20])); last = (u, f)
_, u, pg = post(last[0], act="confirm", slip=last[0].split("slip=")[1], seen="1", fish="サバ", c_on="2026-12-25", c_area="見本灘", c_method="まき網", l_on="2026-12-26", l_port="東見本港"); ok("産地: 確かめて登録・店頭のページ", "記録しました" in pg, T(pg)); s = [html.unescape(x) for x in re.findall(r'data-qr="([^"]+)"', pg)]; ok("産地: だれでも見られる", "東見本港" in Browser().get(s[0])[2])
# 作品・日時の記録
_, _, pg = post(B + "?p=works", act="add", sample="sample-w1b.jpg"); ok("作品: 登録と似た画像", "作品を登録しました" in pg and "波と月" in pg, T(pg)); ts = html.unescape(re.search(r'href="([^"]*p=ts&amp;k=[^"]+)"', pg)[1]); ts = urllib.parse.urljoin(B, ts)
_, _, pg = post(B + "?p=stamps", act="anchor"); ok("日時: まとめてチェーンに残した", "件の記録を1つにまとめて" in pg, T(pg)[:900]); pg = Browser().get(ts)[2]; ok("日時: 証明書のページに日時が出る", bool(re.search(r"20\d\d年\d+月\d+日 \d\d:\d\d:\d\d", T(pg))), T(pg)[:400]); print("   証明書", ts)
d = tempfile.mkdtemp(); ng and sys.exit(1); c = d + "/c.json"; open(c, "w").write(Browser().get(ts + "&json=1")[2]); p = subprocess.run([sys.executable, R + "/web/verify/kpassport_verify.py", c, R + "/web/samples/sample-w1b.jpg"], capture_output=True, text=True); ok("公開の RPC だけで証明書を確かめた（付属のプログラム）", p.returncode == 0, p.stdout + p.stderr); print(p.stdout.strip()[-500:]); j = json.load(open(c)); print("   tx", j["tx"], "NFT", j.get("token_id"))
p = subprocess.run([sys.executable, R + "/web/verify/kpassport_verify.py", c, R + "/web/samples/sample-w1.jpg"], capture_output=True, text=True); ok("別の画像では合わない", p.returncode == 1); print("NG", ng); sys.exit(1 if ng else 0)
