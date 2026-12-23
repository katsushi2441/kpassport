#!/usr/bin/env python3
"""Kurage 製品パスポートの通しの試験。

手元に試験用のチェーン（hardhat）・発行の窓口（signer）・画面（php -S）を空いているポートで起こし、
登録 → 発行 → 照会 → 持ち主の登録 → 二重の登録を断る → 譲る → 財布へ移す → NFT の説明 → コピーの注意 → デモの上限
を実際の HTTP で確かめる。お金はかからない。

  python3 test/e2e.py
"""
import html
import json
import os
import re
import shutil
import signal
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request
import http.cookiejar

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
# node は PATH から探す。別の場所の node を使うときは KP_NODE_BIN にそのフォルダを書く
NODE_BIN = os.environ.get("KP_NODE_BIN", "")
ENV = dict(os.environ, PATH=(NODE_BIN + os.pathsep if NODE_BIN else "") + os.environ.get("PATH", ""))
# hardhat の既定の試験用の鍵（公開されている。本物のチェーンでは使わない）
ISSUER_KEY = "0xac0974bec39a17e36ba4a6b4d238ff944bacb478cbed5efcae784d7bf4f2ff80"
USER_KEY = "0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d"
TOKEN = "test-token"
ADMIN = "test-admin-pass"

results = []
procs = []


def check(name, cond, detail=""):
    results.append((name, bool(cond)))
    print(("OK  " if cond else "NG  ") + name + ("" if cond else f"  … {detail}"))


_used = set()


def free_port():
    for p in list(range(18300, 18500)):
        if p in _used:
            continue
        with socket.socket() as s:
            try:
                s.bind(("127.0.0.1", p))
                _used.add(p)
                return p
            except OSError:
                continue
    raise SystemExit("空きポートが無い")


def wait_http(url, t=30):
    end = time.time() + t
    while time.time() < end:
        try:
            urllib.request.urlopen(url, timeout=2)
            return True
        except urllib.error.HTTPError:
            return True
        except Exception:
            time.sleep(0.3)
    return False


def start(cmd, cwd=ROOT, env=ENV, log=None):
    p = subprocess.Popen(cmd, cwd=cwd, env=env, stdout=log or subprocess.DEVNULL, stderr=subprocess.STDOUT, start_new_session=True)
    procs.append(p)
    return p


class Browser:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def get(self, url):
        try:
            r = self.op.open(url, timeout=120)
            return r.status, r.geturl(), r.read().decode()
        except urllib.error.HTTPError as e:
            return e.code, url, e.read().decode()

    def post(self, url, data):
        try:
            r = self.op.open(urllib.request.Request(url, data=urllib.parse.urlencode(data).encode()), timeout=120)
            return r.status, r.geturl(), r.read().decode()
        except urllib.error.HTTPError as e:
            return e.code, url, e.read().decode()


def csrf(page):
    m = re.search(r'name="csrf" value="([a-f0-9]+)"', page)
    return m.group(1) if m else ""


def main():
    tmp = tempfile.mkdtemp(prefix="kpassport-e2e-")
    try:
        run(tmp)
    finally:
        # npx の子（hardhat node）まで止めるため、プロセスのグループごと止める
        for p in procs:
            try:
                os.killpg(p.pid, signal.SIGTERM)
            except ProcessLookupError:
                pass
        for p in procs:
            try:
                p.wait(5)
            except Exception:
                try:
                    os.killpg(p.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
        shutil.rmtree(tmp, ignore_errors=True)
    ng = [n for n, ok in results if not ok]
    print(f"\n{len(results) - len(ng)}/{len(results)} OK")
    sys.exit(1 if ng else 0)


def run(tmp):
    subprocess.run(["npx", "hardhat", "compile", "--quiet"], cwd=ROOT, env=ENV, check=True)
    chain_port = free_port()
    start(["npx", "hardhat", "node", "--port", str(chain_port)])
    check("試験用のチェーンが起きる", wait_http(f"http://127.0.0.1:{chain_port}", 60))
    rpc = f"http://127.0.0.1:{chain_port}"

    web_port_hint = free_port()  # 画面のポートを先に決めて、tokenURI に入れる
    base_meta = f"http://127.0.0.1:{web_port_hint}/kpassport.php?p=meta&id="
    out = subprocess.run(["node", "scripts/deploy.mjs"], cwd=ROOT, env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_BASE_URI=base_meta), capture_output=True, text=True)
    dep = json.loads(out.stdout.strip().splitlines()[-1])
    check("契約をチェーンに置ける", dep.get("contract", "").startswith("0x"), out.stderr)

    signer_port = free_port()
    start(["node", "signer/signer.mjs"], env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_CONTRACT=dep["contract"], KP_TOKEN=TOKEN, KP_PORT=str(signer_port), KP_DEPLOY_BLOCK=dep["deployBlock"]))
    check("発行の窓口が起きる", wait_http(f"http://127.0.0.1:{signer_port}/health"))
    try:
        urllib.request.urlopen(f"http://127.0.0.1:{signer_port}/owner/1", timeout=5)
        check("合言葉なしでは窓口が答えない", False)
    except urllib.error.HTTPError as e:
        check("合言葉なしでは窓口が答えない", e.code == 401, e.code)

    # 画面（本番と同じ1ファイル＋設定）
    def make_site(name, demo):
        d = os.path.join(tmp, name)
        shutil.copytree(os.path.join(ROOT, "web"), d)
        with open(os.path.join(d, "kpassport_config.php"), "w") as f:
            f.write("<?php\n" + "\n".join([
                "define('KP_ORG_NAME', '試験株式会社');",
                f"define('KP_ADMIN_PASS', '{ADMIN}');",
                "define('KP_SECRET', 'test-secret-0123456789abcdef0123456789');",
                f"define('KP_SIGNER_URL', 'http://127.0.0.1:{signer_port}');",
                f"define('KP_SIGNER_TOKEN', '{TOKEN}');",
                "define('KP_CHAIN_ID', 31337);",
                f"define('KP_CONTRACT', '{dep['contract']}');",
                f"define('KP_DEMO', {'true' if demo else 'false'});",
                "define('KP_WARN_PLACES', 3);",
            ]) + "\n")
        return d

    site = make_site("site", False)
    port = web_port_hint
    start(["php", "-S", f"127.0.0.1:{port}", "-t", site])
    base = f"http://127.0.0.1:{port}/kpassport.php"
    check("画面が起きる", wait_http(base))

    adm = Browser()
    st, _, pg = adm.get(base)
    check("トップが開く（200）", st == 200 and "Kurage 製品パスポート" in pg, st)
    st, _, pg = adm.get(base + "?p=admin")
    check("管理は合言葉が要る", "合言葉" in pg and "製品を登録する" not in pg)
    st, _, pg = adm.post(base + "?p=admin", {"csrf": csrf(pg), "pass": "wrong"})
    check("違う合言葉では入れない", "合言葉が違います" in pg)
    st, _, pg = adm.post(base + "?p=admin", {"csrf": csrf(pg), "pass": ADMIN})
    check("合言葉で入れる", "製品を登録する" in pg)
    st, _, pg = adm.post(base + "?p=admin", {"csrf": csrf(pg), "act": "add", "csv": "製造番号,名前,ロット\nKP-T-0001,試験のバッグ,L1\nKP-T-0002,試験の時計,L1\nKP-T-0001,重複,L1"})
    check("CSV で登録・重複は飛ばす", "2 件を登録しました" in pg and "1 件は" in pg, re.findall(r'ok-msg">([^<]+)', pg))
    st, _, pg = adm.post(base + "?p=admin", {"csrf": csrf(pg), "act": "issue"})
    check("NFT を発行できる", "2 件の NFT を発行しました" in html.unescape(pg), re.findall(r'(?:ok-msg|err)">([^<]+)', pg))

    db = sqlite3.connect(os.path.join(site, "kpassport_data", "kpassport.sqlite"))
    rows = db.execute("SELECT id, serial, token_id, claim_key FROM products ORDER BY id").fetchall()
    check("NFT の番号が 1・2", [r[2] for r in rows] == [1, 2], rows)
    pid, serial, token_id, claim_key = rows[0]

    st, _, pg = adm.get(base + f"?p=labels&id={pid}")
    urls = [html.unescape(u) for u in re.findall(r'data-qr="([^"]+)"', pg)]
    check("ラベルに2つの QR（照会・受け取り）", len(urls) == 2 and "p=v" in urls[0] and "p=claim" in urls[1], urls)
    verify_url, claim_url = urls[0].replace(f"127.0.0.1:{port}", f"127.0.0.1:{port}"), urls[1]

    a = Browser()
    st, _, pg = a.get(verify_url)
    check("照会: 本物の登録があります", "本物の登録があります" in pg and "まだ持ち主の登録はありません" in pg)
    st, _, pg = a.get(base + "?p=v&s=" + urllib.parse.quote(serial))
    check("照会: 手入力では記号なしの注意", "照合の記号がない" in pg)
    st, _, pg = a.get(base + "?p=v&s=KP-FAKE-9999")
    check("照会: 登録のない番号は「登録がありません」", "登録がありません" in pg)

    st, _, pg = a.get(claim_url.replace("k=" + claim_key, "k=" + "0" * 24))
    check("受け取り: 鍵が違うと使えない", "使えません" in pg)
    st, _, pg = a.get(claim_url)
    check("受け取り: 登録の画面", "持ち主として登録する" in pg)
    st, url, pg = a.post(claim_url, {"csrf": csrf(pg), "label": "山田", "email": "yamada@example.com"})
    check("受け取り: 持ち主のページへ", "p=o" in url and "持ち主として登録しました" in pg, url)
    owner1_url = url.split("&new")[0]

    b = Browser()
    st, _, pg = b.get(claim_url)
    check("受け取り: 2人目は「すでに持ち主がいます」", "すでに持ち主がいます" in pg)
    st, _, pg = a.get(claim_url)
    check("受け取り: 本人がもう一度開くと持ち主のページへ", "持ち主のページ" in pg)
    st, _, pg = b.get(verify_url)
    check("照会: 持ち主が登録済み（頭の1文字だけ）", "持ち主が登録済み" in pg and "山＊＊" in pg and "山田" not in pg)

    # 譲る
    st, _, pg = a.get(owner1_url)
    st, _, pg = a.post(owner1_url, {"csrf": csrf(pg), "act": "offer"})
    m = re.search(r'data-qr="([^"]+p=take[^"]+)"', pg)
    check("譲るリンクを作れる", m is not None)
    take_url = html.unescape(m.group(1))
    st, _, pg = b.get(take_url)
    check("受け取る画面", "を受け取る" in pg)
    st, url, pg = b.post(take_url, {"csrf": csrf(pg), "label": "佐藤"})
    check("受け取ると新しい持ち主のページ", "p=o" in url and "持ち主として登録しました" in pg, url)
    owner2_url = url.split("&new")[0]
    st, _, pg = a.get(owner1_url)
    check("前の持ち主のページは「譲渡済み」", "譲渡済み" in pg)
    c = Browser()
    st, _, pg = c.get(take_url)
    check("譲るリンクは1回だけ", "使えません" in pg)
    st, _, pg = c.get(verify_url)
    check("照会: 記録に「譲渡」", "譲渡" in pg and "佐＊＊" in pg)

    # 財布へ移す前に譲るリンクを作っておく（移したら取り消されること）
    st, _, pg = b.get(owner2_url)
    st, _, pg = b.post(owner2_url, {"csrf": csrf(pg), "act": "offer"})
    pending_take = html.unescape(re.search(r'data-qr="([^"]+p=take[^"]+)"', pg).group(1))
    # 財布へ移す（署名を確かめてから送る）
    st, _, pg = b.get(owner2_url)
    m = re.search(r'var msg=("(?:[^"\\]|\\.)*")\.replace', pg)
    check("財布へ移すボタンがある", m is not None)
    template = json.loads(m.group(1))
    addr = json.loads(subprocess.run(["node", "test/sign.mjs", USER_KEY, "x"], cwd=ROOT, env=ENV, capture_output=True, text=True).stdout)["address"]
    msg = template.replace("__ADDR__", addr)
    sig = json.loads(subprocess.run(["node", "test/sign.mjs", USER_KEY, msg], cwd=ROOT, env=ENV, capture_output=True, text=True).stdout)["signature"]
    bad = json.loads(subprocess.run(["node", "test/sign.mjs", ISSUER_KEY, msg], cwd=ROOT, env=ENV, capture_output=True, text=True).stdout)["signature"]
    st, _, pg = b.post(owner2_url, {"csrf": csrf(pg), "act": "wallet", "address": addr, "signature": bad})
    check("別の鍵の署名では送らない", "確かめられませんでした" in pg)
    st, _, pg = b.get(owner2_url)
    st, _, pg = b.post(owner2_url, {"csrf": csrf(pg), "act": "wallet", "address": addr, "signature": sig})
    check("署名が合えば財布へ送る", "あなたの財布へ送りました" in pg, re.findall(r'(?:ok-msg|err)">([^<]+)', pg))
    own = json.loads(urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{signer_port}/owner/{token_id}", headers={"Authorization": f"Bearer {TOKEN}"})).read())
    check("チェーン上の持ち主が財布に変わる", own["owner"].lower() == addr.lower() and not own["custody"], own)
    st, _, pg = c.get(verify_url)
    check("照会: 持ち主の財布にあります", "持ち主の財布にあります" in pg)
    st, _, pg = Browser().get(pending_take)
    check("財布へ移したら、前に作った譲るリンクは使えない", "使えません" in pg)
    st, _, pg = b.post(owner2_url, {"csrf": csrf(pg) or csrf(b.get(owner2_url)[2]), "act": "offer"})
    check("財布にある NFT は譲るリンクを作らない", "財布から相手の財布へ" in pg)

    # 窓口の合言葉が盗まれたときの歯止め（画面を通さず、合言葉だけで直接呼ぶ）
    def signer_post(path, body):
        req = urllib.request.Request(f"http://127.0.0.1:{signer_port}{path}", data=json.dumps(body).encode(), headers={"Authorization": f"Bearer {TOKEN}", "Content-Type": "application/json"})
        try:
            r = urllib.request.urlopen(req, timeout=60); return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read() or b"{}")
    st, r = signer_post("/issue", {"serial": "KP-STOLEN-1", "to": addr})
    health = json.loads(urllib.request.urlopen(f"http://127.0.0.1:{signer_port}/health").read())
    check("盗んだ合言葉で送り先を付けても、預かりの財布に発行される", st == 200 and r.get("to", "").lower() == health["custody"].lower(), r)
    check("/health に手数料の財布の残り", isinstance(health.get("pol"), (int, float)) and health["pol"] > 0, health)
    st, r = signer_post("/transfer", {"tokenId": str(r.get("tokenId")), "to": addr})
    check("署名なしの移動は窓口が断る", st == 400, (st, r))
    st, r = signer_post("/transfer", {"tokenId": "2", "to": addr, "message": msg, "signature": sig})
    check("別の NFT 向けの署名では移動しない", st == 400, (st, r))
    cc = json.loads(subprocess.run(["node", "test/contract_check.mjs", rpc, dep["contract"], ISSUER_KEY, USER_KEY, serial], cwd=ROOT, env=ENV, capture_output=True, text=True).stdout)
    check("契約: 発行の会社以外は発行できない", cc["other_cannot_issue"], cc)
    check("契約: 同じ製造番号の2つ目は出せない", cc["duplicate_reverts"], cc)
    check("契約: 空の番号は出せない", cc["empty_reverts"], cc)
    check("契約: matchesSerial が番号を照らし合わせる", cc["matches_true"] and cc["matches_false"], cc)

    # NFT の説明（tokenURI）
    st, _, body = c.get(base + f"?p=meta&id={token_id}")
    meta = json.loads(body)
    check("NFT の説明（JSON）", meta["name"].startswith("Kurage 製品パスポート #1") and "p=v" in meta["external_url"], meta)
    check("NFT の説明に照合の記号を載せない", "c=" not in meta["external_url"] and "c=" not in meta["description"], meta)
    st, _, body = c.get(base + "?p=meta&id=999")
    check("無い番号の説明は 404", st == 404, st)

    # コピーの見張り: 別々の場所からの照会が続くと注意
    pid2 = rows[1][0]
    for i, net in enumerate(["10.0.1.0/24", "10.0.2.0/24", "10.0.3.0/24"]):
        db.execute("INSERT INTO scans (product_id, serial, at, net, result) VALUES (?,?,datetime('now','localtime'),?,'qr')", (pid2, rows[1][1], net))
    db.commit()
    st, _, pg = adm.get(base + f"?p=labels&id={pid2}")
    v2 = html.unescape(re.findall(r'data-qr="([^"]+)"', pg)[0])
    st, _, pg = c.get(v2)
    check("照会: 3か所以上からの照会で注意", "本物の登録あり（注意）" in pg and "偽物に使われているおそれ" in pg)

    # デモ: 1日の上限
    demo = make_site("demo", True)
    dport = free_port()
    start(["php", "-S", f"127.0.0.1:{dport}", "-t", demo])
    dbase = f"http://127.0.0.1:{dport}/kpassport.php"
    wait_http(dbase)
    d = Browser()
    st, _, pg = d.get(dbase + "?p=admin")
    check("デモは合言葉なしで出荷画面", "見本を出荷する" in pg)
    ok = 0
    for i in range(3):
        st, url, pg = d.post(dbase + "?p=admin", {"csrf": csrf(pg), "act": "demo"})
        if "出荷しました" in pg:
            ok += 1
        st, _, pg = d.get(dbase + "?p=admin")
    check("デモで3個まで出荷できる", ok == 3, ok)
    st, _, pg = d.post(dbase + "?p=admin", {"csrf": csrf(pg), "act": "demo"})
    check("4個目は断る", "1日に 3 個まで" in pg)
    e = Browser()
    st, _, pg = e.get(dbase + "?p=admin")
    check("ほかの訪問者には見本が見えない", "まだありません" in pg)


if __name__ == "__main__":
    main()
