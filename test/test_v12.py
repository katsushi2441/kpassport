#!/usr/bin/env python3
"""1.2 で足した機能と、1.1 のデータからの移行の試験。手元に試験用のチェーン・窓口・画面・にせの AI を起こす（お金はかからない・外の AI は呼ばない）。

  python3 test/test_v12.py            # KP_SHOTS=出力先 を付けると、画面の写真と、確かめるページ（HTML）の試験もする（Playwright が要る）

1. 1.1 の画面で証明書・来歴・ラリー・案内を作る → ファイルを新しい版に替える → 前の QR・NFT の説明・スタンプ帳が同じ中身で開く
2. 日時の記録（まとめ・証明書・外で確かめるプログラム・書き換えを見つける・途中で止まったときの続き）
3. 産地の記録（会社ごとの記入・取り消し・伝票の AI の下書き・人の確かめ・にせの指示・1日の上限）
4. 作品の登録と似た画像　5. デジタル御朱印　6. デモ
"""
import http.server, io, json, os, re, shutil, signal, sqlite3, subprocess, sys, tempfile, threading, time, urllib.parse, urllib.request
sys.path[:0] = [os.path.dirname(os.path.abspath(__file__)), os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "web/verify")]
sys.dont_write_bytecode = True
import datetime as dt
from e2e import ROOT, ENV, ISSUER_KEY, TOKEN, ADMIN, Browser, check, csrf, free_port, start, wait_http, results, procs
from test_v11 import T, QR, upload, jpeg_with_gps
import kpassport_verify as kv

DAY = lambda n: (dt.date.today() + dt.timedelta(n)).isoformat()
SMP = os.path.join(ROOT, "web/samples/")
AI = {"mode": "ok", "seen": [], "reply": {}}


class FakeAI(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        b = json.loads(self.rfile.read(int(self.headers["Content-Length"]))); AI["seen"].append((b, self.headers.get("Authorization")))
        if AI["mode"] == "down": self.send_response(500); self.end_headers(); return
        t = "これは JSON ではありません" if AI["mode"] == "text" else "```json\n" + json.dumps(AI["reply"], ensure_ascii=False) + "\n```"
        o = json.dumps({"choices": [{"message": {"content": t}}]}).encode(); self.send_response(200); self.send_header("Content-Type", "application/json"); self.end_headers(); self.wfile.write(o)
    def log_message(self, *a): pass


def main():
    tmp = tempfile.mkdtemp(prefix="kpassport-v12-")
    try: run(tmp)
    finally:
        for p in procs:
            try: os.killpg(p.pid, signal.SIGTERM)
            except ProcessLookupError: pass
        for p in procs:
            try: p.wait(5)
            except Exception:
                try: os.killpg(p.pid, signal.SIGKILL)
                except ProcessLookupError: pass
        shutil.rmtree(tmp, ignore_errors=True)
    ng = [n for n, ok in results if not ok]; print(f"\n{len(results) - len(ng)}/{len(results)} OK"); [print("NG:", n) for n in ng]; sys.exit(1 if ng else 0)


def fails(cert, file=None, **k):
    try: kv.verify(cert, file, say=lambda *_: None, **k); return ""
    except kv.NG as e: return str(e)


def run(tmp):
    check("keccak256: 知られた値と同じ", kv.keccak256(b"").hex() == "c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470" and kv.keccak256(b"abc").hex() == "4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45")
    subprocess.run(["npx", "hardhat", "compile", "--quiet"], cwd=ROOT, env=ENV, check=True)
    cp, wp, sp, ap = free_port(), free_port(), free_port(), free_port(); rpc = f"http://127.0.0.1:{cp}"
    start(["npx", "hardhat", "node", "--port", str(cp)]); wait_http(rpc, 60)
    out = subprocess.run(["node", "scripts/deploy.mjs"], cwd=ROOT, env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_BASE_URI=f"http://127.0.0.1:{wp}/kpassport.php?p=meta&id="), capture_output=True, text=True); dep = json.loads(out.stdout.strip().splitlines()[-1])
    sg = lambda: start(["node", "signer/signer.mjs"], env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_CONTRACT=dep["contract"], KP_TOKEN=TOKEN, KP_PORT=str(sp), KP_DEPLOY_BLOCK=dep["deployBlock"])); signer = sg(); wait_http(f"http://127.0.0.1:{sp}/health")
    ai = http.server.ThreadingHTTPServer(("127.0.0.1", ap), FakeAI); threading.Thread(target=ai.serve_forever, daemon=True).start()
    CRON = "cron-key-0123456789abcdef"

    def site(name, demo=False, old=False, ai_on=True, extra=""):
        d = os.path.join(tmp, name); shutil.copytree(os.path.join(ROOT, "web"), d)
        if old: shutil.copy(os.path.join(ROOT, "test/old_1_1/kpassport.php"), d + "/kpassport.php"); [os.remove(d + "/" + f) for f in ("kpassport_kiroku.php", "kpassport_goshuin.php")]; shutil.rmtree(d + "/verify")
        c = {"KP_ORG_NAME": "試験株式会社", "KP_ADMIN_PASS": ADMIN, "KP_SECRET": "test-secret-0123456789abcdef0123456789", "KP_SIGNER_URL": f"http://127.0.0.1:{sp}", "KP_SIGNER_TOKEN": TOKEN, "KP_CONTRACT": dep["contract"], "KP_PUBLIC_RPC": rpc, "KP_CRON_KEY": CRON, "KP_AI_BASE": f"http://127.0.0.1:{ap}/v1" if ai_on else "", "KP_AI_KEY": "ai-key"}
        open(d + "/kpassport_config.php", "w").write("<?php\n" + "".join(f"define('{k}','{v}');\n" for k, v in c.items()) + f"define('KP_CHAIN_ID',31337);\ndefine('KP_DEMO',{'true' if demo else 'false'});\n" + extra); return d

    def login(base): b = Browser(); _, _, pg = b.get(base + "?p=admin"); b.post(base + "?p=admin", {"csrf": csrf(pg), "pass": ADMIN}); return b
    post = lambda br, u, **k: br.post(u, dict({"csrf": csrf(br.get(u)[2])}, **k))
    up = lambda br, u, fn, data, **k: upload(br, u, dict({"csrf": csrf(br.get(u)[2])}, **k), "photo", fn, data, "image/jpeg")
    strip = lambda p: re.sub(r"\s+", " ", re.sub(r"30日で \d+ 回", "", T(re.sub(r"<footer>.*", "", p, flags=re.S))))

    # ---------- 1. 1.1 のデータからの移行 ----------
    S = site("main", old=True, extra="define('KP_AI_PER_DAY',9);\ndefine('KP_AI_PER_PERSON',6);\n"); start(["php", "-S", f"127.0.0.1:{wp}", "-t", S]); base = f"http://127.0.0.1:{wp}/kpassport.php"; wait_http(base); ad = base + "?p=admin"; adm = login(base)
    for k, c in (("product", "OLD-1,前のバッグ,L1"), ("artwork", "ART-1,朝の港,見本 花子,2026,油彩,53×45cm,1/1"), ("limited", "LTD-1,見本の酒,見本酒造,12/300,2026-12-01,2026-A"), ("completion", "CMP-1,安全講習,修了 太郎,見本協会,2026-12-01")): post(adm, ad, act="add", kind=k, csv=c)
    post(adm, ad, act="issue"); post(adm, base + "?p=item&id=2", act="prov", author="学芸担当", pkind="展示", on="2026-10", body="秋の企画展"); post(adm, base + "?p=notices", title="前の案内", body="本文", kind="artwork")
    lab = {i: QR(adm.get(base + f"?p=labels&id={i}")[2]) for i in (1, 2, 3, 4)}; A = Browser(); _, _, pg = A.get(lab[2][1]); _, u, _ = A.post(lab[2][1], {"csrf": csrf(pg), "label": "山田"}); own = u.split("&new")[0]
    _, ru, pg = post(adm, base + "?p=rally", act="new", title="前のラリー", starts=DAY(0), ends=DAY(9), spots="広場\n入口", need="2", nft_limit="5"); rq = QR(pg); V = Browser(); _, cu, _ = post(V, rq[0]); cu = cu.split("&got")[0]
    dbf = S + "/kpassport_data/kpassport.sqlite"; q = lambda sql, *a: sqlite3.connect(dbf).execute(sql, a).fetchall(); TB = ("products", "owners", "offers", "events", "provenance", "notices", "rallies", "rally_spots", "rally_cards", "rally_stamps"); cols = {t: ",".join(r[1] for r in q(f"PRAGMA table_info({t})")) for t in TB}; dump = lambda: {t: q(f"SELECT {cols[t]} FROM {t}") for t in TB}  # 前からある列だけを比べる
    check("前の版（1.1）で用意", q("PRAGMA user_version")[0][0] == 2 and len(q("SELECT 1 FROM products WHERE token_id IS NOT NULL")) == 4)
    m0 = [A.get(base + f"?p=meta&id={i}")[2] for i in range(1, 5)]; v0 = [strip(Browser().get(lab[i][0])[2]) for i in lab]; o0 = strip(A.get(own)[2]); c0 = strip(V.get(cu)[2]); before = dump()  # 持ち主のページを開くと「チェーンを確かめた時刻」だけが進むので、開いたあとの行と比べる
    for f in ("kpassport.php", "kpassport_kiroku.php", "kpassport_goshuin.php"): shutil.copy(f"{ROOT}/web/{f}", S)
    time.sleep(3)  # PHP の opcache が前のファイルを数秒おぼえているので待つ
    shutil.copytree(ROOT + "/web/verify", S + "/verify")  # ← 版上げ（ファイルを置くだけ）
    v1 = [strip(Browser().get(lab[i][0])[2]) for i in lab]; check("移行: 前に配った照会の QR 4種類が同じ中身で開く", v0 == v1, [(a, b) for a, b in zip(v0, v1) if a != b][:1])
    check("移行: NFT の説明が1字も変わらない", m0 == [A.get(base + f"?p=meta&id={i}")[2] for i in range(1, 5)]); check("移行: 元の行が変わらない", dump() == before, [(k, x, y) for k in before for x, y in zip(before[k], dump()[k]) if x != y][:3] if isinstance(before, dict) else [(x, y) for x, y in zip(before, dump()) if x != y][:1]); check("移行: 版の番号は 5", q("PRAGMA user_version")[0][0] == 5)
    check("移行: 持ち主のページとスタンプ帳が同じ中身で開く", o0 == strip(A.get(own)[2]) and c0 == strip(V.get(cu)[2])); pg = post(V, rq[1])[2]; check("移行: 途中のスタンプ帳の続きが押せる・記念証を受け取れる", "集まりました" in pg and "NFT #" in V.post(cu, {"csrf": csrf(pg), "act": "nft"})[2])
    check("移行: 前に配った受け取りの QR で登録できる", "持ち主として登録しました" in post(Browser(), lab[1][1], label="鈴木")[2]); check("移行: ログインは入り直し不要・新しい画面が開く", all(x in adm.get(base + "?p=" + p)[2] for p, x in (("stamps", "指紋を記録する"), ("lots", "伝票の写真から"), ("works", "作品を登録する"), ("temples", "寺社を足す"))))
    S2 = shutil.copytree(S, tmp + "/back"); shutil.copy(ROOT + "/test/old_1_1/kpassport.php", S2 + "/kpassport.php"); bp = free_port(); start(["php", "-S", f"127.0.0.1:{bp}", "-t", S2]); wait_http(f"http://127.0.0.1:{bp}/kpassport.php"); check("移行: 前の版のファイルに戻しても開く", "作品証明書の登録があります" in Browser().get(lab[2][0].replace(f":{wp}/", f":{bp}/"))[2])

    # ---------- 2. 日時の記録 ----------
    su = base + "?p=stamps"; files = [f"書類その{i}".encode() * 50 for i in range(7)]; add = lambda br, u, fs: post(br, u, act="add", items=json.dumps([{"h": kv.sha(f), "t": f"書類{i}.pdf"} for i, f in enumerate(fs)]))
    check("記録: ログインが要る", all("合言葉" in Browser().get(base + "?p=" + p)[2] for p in ("stamps", "lots", "works", "temples")))
    pg = add(adm, su, files)[2]; check("記録: 指紋だけを記録する", "7 件の指紋を記録しました" in pg and "ファイルは受け取っていません" in pg); check("記録: 形の違う指紋は断る", "指紋を読めませんでした" in post(adm, su, act="add", items='[{"h":"xyz"},{"h":["a"]},5]')[2] and len(q("SELECT 1 FROM stamps")) == 7)
    key = lambda i: q("SELECT key FROM stamps WHERE id=?", i)[0][0]; tsu = lambda i: base + "?p=ts&k=" + key(i); pg = Browser().get(tsu(1))[2]; check("記録: 残す前の証明書は「まだ」と出る・証明書のファイルは出ない", "まだチェーンに残していません" in pg and "証明書のファイルを保存" not in pg and Browser().get(tsu(1) + "&json=1")[2].startswith("<!doctype"))
    # 窓口が止まっている間に実行 → 記録は残り、次の実行で同じ回の続きから
    os.killpg(signer.pid, signal.SIGTERM); signer.wait(); pg = post(adm, su, act="anchor")[2]; check("記録: 窓口が止まっていると、残せなかったと出て、記録は消えない", "チェーンに残せませんでした" in pg and len(q("SELECT 1 FROM stamps")) == 7 and len(q("SELECT 1 FROM batches WHERE token_id IS NULL")) == 1)
    root0 = q("SELECT root FROM batches")[0][0]; add(adm, su, [b"later"]); check("記録: 止まったあとの記録は、次の回に入る", len(q("SELECT 1 FROM stamps WHERE batch_id IS NULL")) == 1); signer = sg(); wait_http(f"http://127.0.0.1:{sp}/health")
    pg = post(adm, su, act="anchor")[2]; check("記録: 続きから残せる（まとめた値は同じ）", "7 件の記録を1つにまとめて" in pg and q("SELECT root FROM batches WHERE token_id IS NOT NULL") == [(root0,)], T(pg)[:300]); pg = post(adm, su, act="anchor")[2]; check("記録: 1件だけの回も残せる", "1 件の記録を1つに" in pg); check("記録: 残すものが無ければ何もしない", "新しく残す記録はありません" in adm.post(su, {"csrf": csrf(pg), "act": "anchor"})[2])
    cert = lambda i: json.loads(Browser().get(tsu(i) + "&json=1")[2]); cs = [cert(i) for i in range(1, 9)]; ok = [fails(c, f, rpcs=[rpc]) for c, f in zip(cs, files + [b"later"])]; check("外で確かめる: 8件とも、証明書とファイルとチェーンだけで合う（7件の回と1件の回）", ok == [""] * 8, ok); check("道筋の段の数", [len(c["path"]) for c in cs] == [3] * 6 + [2, 0], [len(c["path"]) for c in cs])
    bt = q("SELECT block_time, block FROM batches WHERE id=1")[0]; t = kv.verify(cs[0], files[0], [rpc], say=lambda *_: None); check("ブロックの日時が、画面と検証で同じ", bt[0] == t and abs(t - time.time()) < 900 and dt.datetime.fromtimestamp(t, dt.timezone(dt.timedelta(hours=9))).strftime("%H:%M:%S") in Browser().get(tsu(1))[2], (bt, t))
    bad = lambda **k: fails(dict(cs[2], **k), files[2], rpcs=[rpc]); check("書き換えを見つける: ファイル・指紋・salt・道筋・まとめた値・取引・契約", all((fails(cs[2], files[2] + b" ", rpcs=[rpc]), bad(sha256="0" * 64), bad(salt="0" * 32), bad(path=cs[2]["path"][::-1]), bad(path=[]), bad(root="1" * 64), bad(tx=cs[7]["tx"]), bad(contract="0x" + "1" * 40), bad(path=[dict(cs[2]["path"][0], side="up")])))); check("書き換えを見つける: root と道筋を作り直しても、チェーンに無い", "記録がありません" in bad(path=[], root=kv.sha(b"\0" + bytes.fromhex(cs[2]["salt"] + cs[2]["sha256"]))))
    fp = tmp + "/c.json"; open(fp, "w").write(json.dumps(cs[0])); open(tmp + "/f.bin", "wb").write(files[0]); r = subprocess.run([sys.executable, S + "/verify/kpassport_verify.py", fp, tmp + "/f.bin", "--rpc", rpc], capture_output=True, text=True); r2 = subprocess.run([sys.executable, S + "/verify/kpassport_verify.py", fp, fp, "--offline"], capture_output=True, text=True); check("検証プログラム（コマンド）: 合うと日時が出て 0、合わないと 1", r.returncode == 0 and "までにありました" in r.stdout and r2.returncode == 1 and "合いません" in r2.stdout, r.stdout + r.stderr)
    tx = lambda h: json.loads(urllib.request.urlopen(urllib.request.Request(rpc, data=json.dumps({"jsonrpc": "2.0", "id": 1, "method": "eth_getTransactionByHash", "params": [h]}).encode(), headers={"Content-Type": "application/json"})).read())["result"]["input"]; j = tx(cs[0]["tx"]); check("チェーンに題名・会社の名前・個々の指紋は書いていない", not any(x.encode().hex() in j for x in ("書類0", "試験株式会社")) and cs[0]["sha256"] not in j)
    m = json.loads(Browser().get(base + f"?p=meta&id={cs[0]['token_id']}")[2]); check("まとめの NFT の説明: 値と件数だけ", m["attributes"][0]["value"] == root0 and "書類0" not in json.dumps(m, ensure_ascii=False))
    nb = json.dumps(cs[2]["path"]); check("ほかの人の証明書に、自分の指紋そのものは出ない", all(c["sha256"] not in nb for c in cs))
    add(adm, su, [b"cron"]); g = lambda k: Browser().get(base + "?p=cron&k=" + k); check("定期の実行: 合言葉が違うと動かない", g("x")[0] == 404 and g("")[0] == 404 and q("SELECT COUNT(*) FROM stamps WHERE batch_id IS NULL")[0][0] == 1); check("定期の実行: URL", "1 件の記録" in g(CRON)[2])
    add(adm, su, [b"cli"]); r = subprocess.run(["php", "kpassport.php", "anchor"], cwd=S, capture_output=True, text=True); check("定期の実行: コマンド", r.returncode == 0 and "1 件の記録" in r.stdout, r.stdout + r.stderr); check("新しいファイルだけを開いても何も出ない", all(Browser().get(f"http://127.0.0.1:{wp}/{f}")[0] == 404 for f in ("kpassport_kiroku.php", "kpassport_goshuin.php")))
    add(adm, su, [b"par%d" % i for i in range(5)]); n0 = q("SELECT COUNT(*) FROM batches")[0][0]; th = [threading.Thread(target=g, args=(CRON,)) for _ in range(4)]; [x.start() for x in th]; [x.join() for x in th]; check("同時に実行しても、1つの回にまとまる", q("SELECT COUNT(*) FROM batches")[0][0] == n0 + 1 and not q("SELECT 1 FROM batches WHERE tx=''"))
    i = q("SELECT MAX(id) FROM batches")[0][0]; c = sqlite3.connect(dbf); c.execute("UPDATE batches SET tx='', block_time=NULL WHERE id=?", (i,)); c.commit(); k = q("SELECT id FROM stamps WHERE batch_id=? ORDER BY id LIMIT 1", i)[0][0]; Browser().get(tsu(k)); check("取引の番号を残す前に止まっても、チェーンの記録から読み直す", fails(cert(k), b"par0", rpcs=[rpc]) == "")

    # ---------- 3. 産地の記録 ----------
    lu = base + "?p=lots"; post(adm, lu, act="writer", name="見本漁協"); post(adm, lu, act="writer", name="見本水産"); post(adm, lu, act="writer", name="ほかの会社"); wl = re.findall(r"<code>(http[^<]+p=w[^<]+)</code>", adm.get(lu)[2]); wl = [x.replace("&amp;", "&") for x in wl][::-1]
    G, K, H = Browser(), Browser(), Browser(); pg = G.get(wl[0])[2]; check("産地: 会社は自分のリンクだけで入れる・管理画面には入れない", "見本漁協" in pg and "伝票の写真から" in pg and "合言葉" in G.get(ad)[2] and "合言葉" in G.get(su)[2] and "記入の会社" not in pg); K.get(wl[1]); H.get(wl[2])
    _, u, pg = post(G, lu, act="new", fish="マアジ", code="L-1", on=DAY(-1), area="見本湾の沖", method="定置網", qty="120kg"); lot = u.split("&done")[0]; shop = [x for x in QR(pg) if "p=lot&" in x][0]; check("産地: 漁獲を記録して始める", "記録しました" in pg and "見本湾の沖" in pg)
    check("産地: 要る項目と日付を確かめる", all(x in post(G, lot, act="event", step="landing", **k)[2] for x, k in (("水揚げ港", {"on": DAY(0)}), ("今日までの日", {"on": DAY(3), "port": "p"}), ("今日までの日", {"on": "昨日", "port": "p"}))) and "段を選んで" in post(G, lot, act="event", step="void", on=DAY(0))[2]); post(G, lot, act="event", step="landing", on=DAY(-1), port="見本港<b>x</b>", number="", qty="118kg")
    check("産地: ほかの会社は、QR を読むまで書けない", K.get(lot)[0] == 404); pg = K.get(shop)[2]; check("産地: 店頭の QR を読むと、次の会社が書ける", "見本水産 として記入できます" in pg); post(K, lot, act="event", step="process", on=DAY(0), work="三枚おろし", place="加工場")
    pg = Browser().get(shop)[2]; tx_ = T(pg); check("産地: だれでも見られる・書いた会社と日時・HTML は効かない", all(x in tx_ for x in ("マアジ", "見本湾の沖", "書いた会社: 見本漁協", "書いた会社: 見本水産", "書いた日時")) and "<b>x</b>" not in pg and "記入できます" not in pg); check("産地: 内容の正しさと法定の表示について書いてある", "最初に書かれた内容が本当かどうかは" in tx_ and "表示の代わりになるものでもありません" in tx_)
    check("産地: ほかの会社の記録は取り消せない", "自分の会社が書いた" in post(K, lot, act="void", seq="1")[2]); pg = post(G, lot, act="void", seq="2")[2]; check("産地: 取り消しても元の記録は残る", "取り消しの印を付けました" in pg and "<s>" in Browser().get(shop)[2] and "見本港" not in T(re.search(r'<dl class="kv">.*?</dl>', Browser().get(shop)[2], re.S).group(0)) and "まだ取り消していない" in post(G, lot, act="void", seq="2")[2])
    post(adm, su, act="anchor"); ev = q("SELECT stamp_id FROM lot_events ORDER BY seq"); lc = [cert(x[0]) for x in ev]; check("産地: 1行ずつの証明書が、外で合う", [fails(c, rpcs=[rpc]) for c in lc] == [""] * 4); cc = [json.loads(c["content"]) for c in lc]; check("産地: 前の行の指紋でつながっている・会社と日時が指紋に入る", all(b["prev"] == a["sha256"] for a, b in zip(lc, cc[1:])) and cc[2]["written_by"] == "見本水産" and cc[3]["voids_seq"] == 2 and "written_at" in cc[0]); check("産地: 証明書の文を1文字変えると合わない", "書き換えられて" in fails(dict(lc[0], content=lc[0]["content"].replace("120kg", "130kg")), rpcs=[rpc])); check("産地: 記録を直す口は無い", not re.search(r"UPDATE lot_events", open(S + "/kpassport_kiroku.php").read()))
    # 伝票の写真
    AI["reply"] = {"fish": "ブリ", "area": "見本湾沖", "catch_date": DAY(-2), "method": "定置網", "vessel": "第三くらげ丸", "port": "見本港", "landing_date": DAY(-1), "number": "不明", "qty": "240 kg", "price": "9999", "memo": "余計"}; raw = open(SMP + "sample-slip1.jpg", "rb").read(); n0 = q("SELECT COUNT(*) FROM lots")[0][0]
    _, u, pg = up(G, lu, "s.jpg", jpeg_with_gps(), act="slip"); b, au = AI["seen"][-1]; sent = b["messages"][0]["content"][1]["image_url"]["url"]; import base64; img = base64.b64decode(sent.split(",")[1]); check("伝票: AI に画像を送る・合言葉つき・位置の記録は落ちている", sent.startswith("data:image/jpeg;base64,") and b"SECRET-CAMERA" not in img and au == "Bearer ai-key" and b["max_tokens"] <= 900)
    check("伝票: 下書きが出るだけで、記録はまだ無い", "AI の下書きです" in pg and 'value="ブリ"' in pg and q("SELECT COUNT(*) FROM lots")[0][0] == n0); check("伝票: 決めた項目だけを使う（値段は捨てる・不明は空）", "9999" not in pg and "余計" not in pg and "漁獲番号" in T(pg).split("項目:")[1][:40]); sid = u.split("slip=")[1]; im = base + "?p=slip&id=" + sid; check("伝票: 写真は書いた人だけが見られる", all(b_.get(im)[0] == 404 for b_ in (Browser(), K)) and "写真" not in Browser().get(im)[2]); fn = q("SELECT file FROM slips")[0][0]; check("伝票: 公開の写真の口からも読めない", Browser().get(base + "?p=img&f=" + fn)[0] == 404)
    cf = dict(act="confirm", slip=sid, fish="ブリ", c_on=DAY(-2), c_area="見本湾沖", c_method="定置網", c_qty="24 kg", l_on=DAY(-1), l_port="見本港"); pg = post(G, u, **cf)[2]; check("伝票: 確かめた印が無いと登録しない・直しかけは残る", "確かめた印を付けて" in pg and 'value="24 kg"' in pg and q("SELECT COUNT(*) FROM lots")[0][0] == n0); check("伝票: 日付の前後を確かめる", "漁獲の日より前" in post(G, u, **dict(cf, seen="1", l_on=DAY(-3)))[2]); check("伝票: ほかの会社は、下書きを登録できない", "下書きが見つかりません" in post(K, lu, **dict(cf, seen="1"))[2])
    _, u2, pg = post(G, u, **dict(cf, seen="1")); check("伝票: 人が直した内容で登録する", "24 kg" in pg and "240 kg" not in pg and "人が確かめて登録" in pg); check("伝票: 登録したら写真と下書きを消す", not q("SELECT 1 FROM slips") and not os.path.exists(S + "/kpassport_data/slips/" + fn)); c = json.loads(q("SELECT s.content FROM lot_events e JOIN stamps s ON s.id=e.stamp_id WHERE e.source='ai'")[0][0]); check("伝票: 元の写真の指紋と、AI が読んだことが記録に残る", re.match("^[0-9a-f]{64}$", c["slip_sha256"]) and "AI" in c["entry"])
    AI["reply"] = {"fish": {"x": 1}, "area": "あ" * 300, "catch_date": "2999-01-01", "landing_date": "令和8年", "port": "<script>alert(1)</script>"}; pg = up(G, lu, "s.jpg", raw, act="slip")[2]; check("伝票: 形の違う答えは空にする・長さを切る・タグは効かない", "<script>alert" not in pg and "2999-01" not in pg and "令和8年" not in pg and "あ" * 41 not in pg)
    AI["mode"] = "text"; check("伝票: JSON でない答えは、手で入れる画面になる", "答えを読めませんでした" in up(G, lu, "s.jpg", raw, act="slip")[2]); AI["mode"] = "down"; check("伝票: AI が止まっていても、手で入れられる", "手で入れてください" in up(G, lu, "s.jpg", raw, act="slip")[2]); AI["mode"] = "ok"; _, u, pg = up(G, lu, "s.jpg", raw, act="slip"); post(G, lu, act="drop", slip=u.split("slip=")[1]); check("伝票: やめると写真も消える", len(os.listdir(S + "/kpassport_data/slips")) == len(q("SELECT 1 FROM slips")))
    from PIL import Image; bio = io.BytesIO(); Image.frombytes("RGB", (1050, 1050), os.urandom(1050 * 1050 * 3)).save(bio, "JPEG", quality=95); big = bio.getvalue()
    check("伝票: 画像でないものは断る", "写真を読めませんでした" in up(G, lu, "s.jpg", b"<?php echo 1;", act="slip")[2]); up(G, lu, "s.jpg", big, act="slip"); n = len(AI["seen"]); z = len(AI["seen"][-1][0]["messages"][0]["content"][1]["image_url"]["url"]) * 3 // 4; check("伝票: 大きい写真は、AI に送る写しだけを小さくする", len(big) > 900000 and z <= 240100, (len(big), z)); pg = up(G, lu, "s.jpg", raw, act="slip")[2]; check("伝票: 1つの接続元の1日の上限（6枚）で止まる", "6 枚までです" in pg and len(AI["seen"]) == n == 6, (len(AI["seen"]), T(pg)[:200])); pr = AI["seen"][0][0]["messages"][0]["content"][0]["text"]; check("伝票: 頼む文に、写真の中の指示に従わないことが入っている", "従わず" in pr and "推測で埋めない" in pr)
    wid = q("SELECT id FROM writers WHERE name='見本水産'")[0][0]; post(adm, lu, act="writer_stop", id=wid); check("産地: 止めたリンクは、入ったままの画面でも使えない", "合言葉" in K.get(lot)[2] and Browser().get(wl[1])[0] == 404)

    # ---------- 4. 作品 ----------
    wu = base + "?p=works"; rd = lambda n: open(SMP + f"sample-{n}.jpg", "rb").read(); pg = up(adm, wu, "a.jpg", rd("w1"), act="add", title="波と月", author="見本 花子", made="2026-11")[2]; check("作品: 登録すると証明書のページができる", "作品を登録しました" in pg and "日時の証明書のページ" in pg); [up(adm, wu, "a.jpg", rd(n), act="add", title=t) for n, t in (("w2", "赤い花"), ("w3", "三つの山"))]
    sc = lambda p: [(int(a), T(b)) for a, b in re.findall(r"font-size:22px\">(\d+)</b><small[^>]*>(.*?)</small>", p)]; r = sc(up(adm, wu, "q.jpg", rd("w1b"), act="sim")[2]); check("似た画像: 色を変えて端を切った写しが1番に出る", "波と月" in r[0][1] and r[0][0] >= 60 and r[1][0] < 40, r); r2 = sc(up(adm, wu, "q.jpg", rd("w2b"), act="sim")[2]); check("似た画像: 左右を反転して縮めた写しが1番に出る", "赤い花" in r2[0][1] and "反転" in r2[0][1] and r2[0][0] >= 90, r2); r3 = sc(up(adm, wu, "q.jpg", rd("w3"), act="sim")[2]); check("似た画像: 同じ画像は 100", r3[0][0] == 100 and "三つの山" in r3[0][1], r3); print("   似ている度合い", r, r2, r3)
    pg = up(adm, wu, "q.jpg", rd("w1b"), act="sim")[2]; check("似た画像: 盗用の判定をしない・登録した中だけと書いてある", "盗用かどうかを決めるものではありません" in T(pg) and "インターネットの画像は探しません" in T(pg)); check("似た画像: 比べた画像は残らない", len(os.listdir(S + "/kpassport_data/images")) == 3)
    post(adm, wu, act="writer", name="作者あ"); post(adm, wu, act="writer", name="作者い"); al = [x.replace("&amp;", "&") for x in re.findall(r"<code>(http[^<]+p=w[^<]+)</code>", adm.get(wu)[2])][::-1]; P, Q_ = Browser(), Browser(); P.get(al[0]); Q_.get(al[1]); up(P, wu, "a.jpg", rd("g1"), act="add", title="ひみつの新作"); pg = up(Q_, wu, "q.jpg", rd("g1"), act="sim")[2]; check("作品: ほかの作者の作品は、一覧にも似た画像にも出ない", "ひみつの新作" not in pg + Q_.get(wu)[2] and "ひみつの新作" in P.get(wu)[2] and "ひみつの新作" in adm.get(wu)[2]); check("作品: 作者のリンクでは産地の記録に入れない", "合言葉" in P.get(lu)[2])
    post(adm, su, act="anchor"); w = q("SELECT stamp_id, file_sha FROM works ORDER BY id")[0]; c = cert(w[0]); check("作品: 証明書が、元のファイルと合わせて外で合う", w[1] == kv.sha(rd("w1")) and fails(c, rd("w1"), rpcs=[rpc]) == "" and "見本 花子" in c["content"]); check("作品: 保存し直した画像では合わない", "元のファイルの指紋が合いません" in fails(c, rd("w1b"), rpcs=[rpc])); check("証明書のページに、わからないことが書いてある", all(x in T(Browser().get(tsu(w[0]))[2]) for x in ("だれが作ったか", "意匠や商標の出願の代わりにはなりません", "認定を受けたタイムスタンプとも別")))

    # ---------- 5. 御朱印 ----------
    tu = base + "?p=temples"; _, u, _ = post(adm, tu, act="new", name="見本寺", area="見本市", note=""); one = u; t2 = post(adm, tu, act="new", name="見本神社")[1]; dz = lambda u_, n, **k: up(adm, u_, "g.jpg", rd(n), act="design", **k)[2]; ym = dt.date.today().strftime("%Y-%m"); last = (dt.date.today().replace(day=1) - dt.timedelta(1)).strftime("%Y-%m")
    check("御朱印: 月替わりの絵柄", "絵柄を足しました" in dz(one, "g1", title="今月の絵柄", month=ym, nft_limit="1") and "絵柄を足しました" in dz(one, "g2", title="先月の絵柄", month=last)); check("御朱印: 時期の片方だけ・逆は断る", all("時期を確かめて" in dz(one, "g1", title="x", starts=a, ends=b) for a, b in ((DAY(0), ""), (DAY(0), DAY(-1))))); dz(t2, "g3", title="いつでもの絵柄")
    desk = re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", adm.get(one)[2]).group(1).replace("&amp;", "&"); desk2 = re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", adm.get(t2)[2]).group(1).replace("&amp;", "&"); qr = lambda d=desk: json.loads(Browser().get(d + "&j=1")[2])["u"]; check("御朱印: 受付の画面は合言葉なし・鍵が要る", "見本寺" in Browser().get(desk)[2] and Browser().get(desk[:-4] + "0000")[0] == 404)
    N = Browser(); pg = N.get(qr())[2]; check("御朱印: いまの絵柄だけが出る・開いただけでは受け取らない", "今月の絵柄" in pg and "先月の絵柄" not in pg and not q("SELECT 1 FROM goshuin_got")); d1 = re.search(r'name="design" value="(\d+)"', pg).group(1); _, bu, pg = N.post(qr(), {"csrf": csrf(pg), "design": d1}); bu = bu.split("&got")[0]; check("御朱印: 会員登録なしで受け取り、帳面に入る", "御朱印を受け取りました" in pg and "p=gb" in bu)
    pg = N.get(qr())[2]; check("御朱印: 同じ人に同じ絵柄は1つ", "もう受け取っています" in pg and "もう受け取っています" in N.post(qr(), {"csrf": csrf(N.get(bu)[2]), "design": d1})[2] and len(q("SELECT 1 FROM goshuin_got")) == 1); check("御朱印: 期間の外の絵柄は、番号を送っても受け取れない", "いま受け取れません" in N.post(qr(), {"csrf": csrf(N.get(bu)[2]), "design": "2"})[2])
    pg = N.get(qr(desk2))[2]; _, b2, pg = N.post(qr(desk2), {"csrf": csrf(pg), "design": re.search(r'name="design" value="(\d+)"', pg).group(1)}); check("御朱印: 別の寺社の御朱印も同じ帳面に集まる", b2.split("&got")[0] == bu and re.search(r"集めた御朱印:\s*2", T(pg)), (b2,bu,T(pg)[:700]))
    ur = urllib.parse.urlparse(qr()); pr = dict(urllib.parse.parse_qsl(ur.query)); mk = lambda **k: base + "?" + urllib.parse.urlencode(dict(pr, **k)); check("御朱印: 記号・区切り・寺社を変えた QR は使えない", all(Browser().get(x)[0] == 410 for x in (mk(m="0" * 20), mk(w=int(pr["w"]) + 1), mk(w=int(pr["w"]) - 9), mk(d=2), mk(w="abc"))))
    post(adm, one, act="rotate", rotate="20"); o = qr(); L = Browser(); L.get(o); t0 = time.time(); check("御朱印: 切り替わる前は使える", Browser().get(o)[0] == 200); time.sleep(41); check("御朱印: 2回切り替わると、写真の QR は使えない", qr() != o and Browser().get(o)[0] == 410 and "時間で切り替わります" in Browser().get(o)[2]); pg = L.get(o)[2]; check("御朱印: 先に開いた人は、少しの間は受け取れる", "御朱印を受け取る" in pg)
    c = sqlite3.connect(dbf); _, _, pg = N.get(bu); gid = re.search(r'name="got" value="(\d+)"', pg).group(1); _, u, pg = N.post(bu, {"csrf": csrf(pg), "act": "nft", "got": gid}); check("御朱印: NFT にする", "p=o" in u and "NFT #" in pg and "今月の絵柄" in pg, T(pg)[:300]); s = q("SELECT serial, token_id, name FROM products WHERE kind='goshuin'")[0]; ow = json.loads(urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{sp}/owner/{s[1]}", headers={"Authorization": f"Bearer {TOKEN}"})).read()); check("御朱印: チェーンに発行され、会社が預かっている", ow["custody"]); mt = json.loads(Browser().get(base + f"?p=meta&id={s[1]}")[2]); check("御朱印: NFT の説明に寺社と時期が出る", {"見本寺", f"{int(ym[:4])}年{int(ym[5:])}月"} <= {a["value"] for a in mt["attributes"]}, mt)
    N.post(bu, {"csrf": csrf(N.get(bu)[2]), "act": "nft", "got": gid}); check("御朱印: 1つの御朱印に NFT は1つ", len(q("SELECT 1 FROM products WHERE kind='goshuin'")) == 1); _, lb, pg = L.post(o, {"csrf": csrf(L.get(o)[2]), "design": d1}); lb = lb.split("&got")[0]; g2 = re.search(r'name="got" value="(\d+)"', pg).group(1); check("御朱印: 絵柄ごとの NFT の上限", "用意した数の発行が終わりました" in L.post(lb, {"csrf": csrf(pg), "act": "nft", "got": g2})[2]); check("御朱印: ほかの人の帳面の御朱印は NFT にできない", "この帳面にありません" in L.post(lb, {"csrf": csrf(pg), "act": "nft", "got": gid})[2]); R = Browser(); pg = post(R, bu, act="keep")[2]; check("御朱印: 新しいスマホに帳面を移せる", "このスマホの帳面にしました" in pg and "この帳面を、このスマホで使う" not in pg, T(pg)[:900])
    cv = adm.get(one + "&csv=1")[2]; check("御朱印: 日ごとの数（CSV）", ',"今月の絵柄",2,1' in cv, cv); check("御朱印: 代金を受け取るしくみは無い", "代金を受け取るしくみは入っていません" in adm.get(tu)[2] and not re.search(r"stripe|paypal|決済", open(S + "/kpassport_goshuin.php").read(), re.I)); od = desk; post(adm, one, act="desk"); check("御朱印: 受付の URL を作り直すと、前の URL は使えない", Browser().get(od)[0] == 404); desk = re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", adm.get(one)[2]).group(1).replace("&amp;", "&"); post(adm, one, act="stop"); check("御朱印: 止めると、受付の画面にも QR が出ない", "u" not in json.loads(Browser().get(desk + "&j=1")[2])); post(adm, one, act="stop")
    def par():  # 同時に押しても1つ
        Z = Browser(); x = qr(desk2); pg = Z.get(x)[2]; d = re.search(r'name="design" value="(\d+)"', pg).group(1); _, zb, pg = Z.post(x, {"csrf": csrf(pg), "design": d}); n = len(q("SELECT 1 FROM goshuin_got")); f = csrf(Z.get(zb)[2]); th = [threading.Thread(target=lambda: Z.post(x, {"csrf": f, "design": d})) for _ in range(4)]; [i.start() for i in th]; [i.join() for i in th]; return len(q("SELECT 1 FROM goshuin_got")) == n
    check("御朱印: 同時に送っても1つ", par()); check("CSRF: 印のない送信では何も変わらない", all("開き直して" in br.post(u_, d)[2] for br, u_, d in ((adm, su, {"act": "anchor"}), (adm, lu, {"act": "writer", "name": "x"}), (adm, wu, {"act": "add"}), (adm, tu, {"act": "new", "name": "x"}), (N, bu, {"act": "nft", "got": "1"}))))
    NS = site("nosecret", ai_on=False); f = NS + "/kpassport_config.php"; x = open(f).read().replace("test-secret-0123456789abcdef0123456789", "short"); open(f, "w").write(x); np = free_port(); start(["php", "-S", f"127.0.0.1:{np}", "-t", NS]); nb_ = f"http://127.0.0.1:{np}/kpassport.php"; wait_http(nb_); na = login(nb_); u = post(na, nb_ + "?p=temples", act="new", name="x")[1]; dk = re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", na.get(u)[2]).group(1).replace("&amp;", "&"); check("秘密の文字列が短いと、受付の QR を作らない", "KP_SECRET" in Browser().get(dk + "&j=1")[2]); pg = up(na, nb_ + "?p=lots", "s.jpg", raw, act="slip")[2]; check("AI の設定が無くても、写真を見ながら手で入れられる", "AI の送り先が設定されていません" in pg and "伝票と見比べる" in pg)

    # ---------- 6. デモ ----------
    DM = site("demo", demo=True); dp = free_port(); start(["php", "-S", f"127.0.0.1:{dp}", "-t", DM]); b2 = f"http://127.0.0.1:{dp}/kpassport.php"; wait_http(b2); E_, F_ = Browser(), Browser(); pg = E_.get(b2)[2]; check("デモ: 入口に新しい機能が出る", all(x in pg for x in ("デジタル御朱印", "産地の記録", "日時の記録", "作品の登録"))); check("デモ: 見本のロットと作品と寺社", "マアジ（見本）" in E_.get(b2 + "?p=lots")[2] and "三つの山" in E_.get(b2 + "?p=works")[2] and "見本神社" in E_.get(b2 + "?p=temples")[2])
    AI["reply"] = {"fish": "ブリ", "area": "見本湾沖", "catch_date": DAY(-2), "port": "見本港", "landing_date": DAY(-1)}; _, u, pg = post(E_, b2 + "?p=lots", act="slip", sample="sample-slip1.jpg"); check("デモ: 見本の伝票から下書き", "AI の下書きです" in pg); _, u, pg = post(E_, u, act="confirm", slip=u.split("slip=")[1], seen="1", fish="ブリ", c_on=DAY(-2), c_area="見本湾沖", l_on=DAY(-1), l_port="見本港"); check("デモ: 確かめて登録できる・ほかの人は触れない", "記録しました" in pg and F_.get(u)[0] == 404); check("デモ: 見本のロットは書き換えられない", E_.get(b2 + "?p=lots&id=1")[0] == 404); check("デモ: 用意した見本のほかは受け付けない", "見本を選んで" in post(E_, b2 + "?p=lots", act="slip", sample="../kpassport_config.php")[2] and "見本を選んで" in post(E_, b2 + "?p=works", act="add", sample="../x")[2])
    pg = post(E_, b2 + "?p=works", act="add", sample="sample-w1b.jpg", title="いたずら")[2]; check("デモ: 作品の登録と似た画像・文字は書けない", "作品を登録しました" in pg and "いたずら" not in pg and sc(pg)[0][0] >= 60, (sc(pg), T(pg)[:900])); pg = add(E_, b2 + "?p=stamps", [b"demo"])[2]; check("デモ: 題名は決まった文だけ", "見本の書類 1" in pg and "書類0.pdf" not in pg and "見本の書類 1" not in F_.get(b2 + "?p=stamps")[2], (T(pg)[:900], T(F_.get(b2 + "?p=stamps")[2])[:900])); pg = E_.post(b2 + "?p=stamps", {"csrf": csrf(pg), "act": "anchor"})[2]; check("デモ: まとめて残せる", "件の記録を1つにまとめて" in pg, T(pg)[:300]); check("デモ: 残すものが無いときは、数の上限に数えない", "新しく残す記録はありません" in E_.post(b2 + "?p=stamps", {"csrf": csrf(pg), "act": "anchor"})[2]); ddb = DM + "/kpassport_data/kpassport.sqlite"; dn = lambda: sqlite3.connect(ddb).execute("SELECT SUM(n) FROM demo_issues").fetchone()[0]; check("デモ: 発行の数に入れる", dn() == 1)
    pg = E_.get(b2 + "?p=temples&id=1")[2]; dk = re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", pg).group(1).replace("&amp;", "&"); x = json.loads(E_.get(dk + "&j=1")[2])["u"]; pg = E_.get(x)[2]; _, gb, pg = E_.post(x, {"csrf": csrf(pg), "design": re.search(r'name="design" value="(\d+)"', pg).group(1)}); _, u, pg = E_.post(gb.split("&got")[0], {"csrf": csrf(pg), "act": "nft", "got": re.search(r'name="got" value="(\d+)"', pg).group(1)}); check("デモ: 御朱印を受け取って NFT にする", "NFT #" in pg and "p=o" in u, T(pg)[:300]); check("デモ: 寺社や絵柄は変えられない・会社は足せない", "変えられません" in E_.post(b2 + "?p=temples", {"csrf": csrf(E_.get(b2 + "?p=lots")[2]), "act": "new", "name": "x"})[2] and "足せません" in post(E_, b2 + "?p=lots", act="writer", name="x")[2], (T(E_.post(b2 + "?p=temples", {"csrf": csrf(E_.get(b2 + "?p=lots")[2]), "act": "new", "name": "x"})[2])[:500],T(post(E_, b2 + "?p=lots", act="writer", name="x")[2])[:500]))
    pg = [post(E_, b2 + "?p=lots", act="slip", sample="sample-slip2.jpg")[2] for _ in range(5)][-1]; check("デモ: AI は1つの接続元で1日5枚まで", "5 枚までです" in pg, T(pg)[:700]); c = sqlite3.connect(ddb); c.execute("UPDATE stamps SET created_at='2020-01-01 00:00:00' WHERE demo_by NOT IN ('','seed')"); c.execute("UPDATE lots SET created_at='2020-01-01 00:00:00' WHERE demo_by<>'seed'"); c.commit(); os.utime(DM + "/kpassport_data/demo_sweep.txt", (1, 1)); E_.get(b2 + "?p=lots"); d = lambda s_: sqlite3.connect(ddb).execute(s_).fetchone()[0]; check("デモ: 3日たった文字は消え、見本と指紋は残る", d("SELECT COUNT(*) FROM lots") == 1 and d("SELECT COUNT(*) FROM stamps WHERE content<>'' AND demo_by<>'seed'") == 0 and d("SELECT COUNT(*) FROM stamps") == 17, (d("SELECT COUNT(*) FROM lots"), d("SELECT COUNT(*) FROM stamps")))
    sk = d("SELECT key FROM stamps WHERE demo_by='seed' ORDER BY id LIMIT 1"); check("デモ: 文字を消したあとも、同じ回の証明書は合う", fails(json.loads(Browser().get(b2 + f"?p=ts&k={sk}&json=1")[2]), rpcs=[rpc]) == "")
    ni = lambda u_: 'content="noindex"' in Browser().get(u_)[2]; check("デモ: 機能の入口は検索に載せる・訪問者のページと本番の管理画面は載せない", not any(ni(b2 + "?p=" + x) for x in ("temples", "lots", "stamps", "works", "rally")) and ni(b2 + f"?p=ts&k={sk}") and ni(b2 + "?p=temples&id=1") and all(ni(base + "?p=" + x) for x in ("temples", "lots", "stamps", "works", "rally")))
    pgs = [(adm, su), (adm, lu), (adm, wu), (adm, tu), (adm, one), (Browser(), desk), (N, bu), (Browser(), shop), (Browser(), tsu(1)), (G, lot), (E_, b2), (E_, b2 + "?p=lots"), (E_, b2 + "?p=works"), (E_, b2 + "?p=stamps")]; bad_ = [u_ for br, u_ in pgs if re.search(r"(Warning|Notice|Fatal error|Deprecated)</b>|Uncaught", br.get(u_)[2])]; check("どの画面にも PHP のエラーが出ていない", not bad_, bad_)
    if os.environ.get("KP_SHOTS"): shots(os.environ["KP_SHOTS"], {"stamps": pgs[0], "lots": pgs[1], "works": pgs[2], "temples": pgs[3], "temple": pgs[4], "desk": pgs[5], "book": pgs[6], "lot_shop": pgs[7], "ts": pgs[8], "ts_work": (Browser(), tsu(w[0])), "lot_edit": pgs[9], "slip": (E_, b2 + "?p=lots&slip=2"), "receive": (Browser(), qr(desk2)), "d_home": pgs[10], "d_lots": pgs[11], "d_works": pgs[12]}, cs[0], files[0], rpc, S, su, adm)


def shots(out, pages, cert, file, rpc, S, su, adm):
    from playwright.sync_api import sync_playwright
    os.makedirs(out, exist_ok=True); cj, fb = out + "/cert.json", out + "/file.bin"; open(cj, "w").write(json.dumps(cert, ensure_ascii=False)); open(fb, "wb").write(file)
    with sync_playwright() as p:
        b = p.chromium.launch()
        for n, (br, url) in pages.items():
            cx = b.new_context(viewport={"width": 390, "height": 844}); cx.add_cookies([{"name": c.name, "value": c.value, "domain": "127.0.0.1", "path": c.path} for c in br.jar]); pg = cx.new_page(); er = []; pg.on("pageerror", lambda e: er.append(str(e))); pg.goto(url, wait_until="networkidle"); w = pg.evaluate("document.documentElement.scrollWidth"); check(f"スマホの幅 {n}", w <= 390 and not er, (w, er)); pg.screenshot(path=f"{out}/{n}.png", full_page=True)
            if n == "desk": check("受付の画面に QR が出る", pg.locator("#gq svg").count() == 1)
            if n == "ts": pg.set_input_files("#cf", fb); pg.wait_for_selector(".ok-msg"); pg.set_input_files("#cf", cj); pg.wait_for_selector("#cm.err"); check("証明書のページで、手元のファイルと比べられる", True)
            if n == "stamps": pg.set_input_files("#sx", [fb, cj]); pg.click("text=指紋を記録する"); pg.wait_for_selector("text=2 件の指紋を記録しました"); h = pg.content(); check("画面で選んだファイルの指紋が記録される", "file.bin" in h)
            cx.close()
        pg = b.new_page(); pg.goto("file://" + S + "/verify/kpassport_verify.html"); pg.set_input_files("#c", cj); pg.set_input_files("#f", fb); pg.fill("#u", rpc); pg.click("#go"); pg.wait_for_selector("#r.ok"); check("確かめるページ（HTML を手元で開く）: 合う", "までに、この内容がありました" in pg.inner_text("#r")); pg.screenshot(path=out + "/verify_html.png"); pg.set_input_files("#f", cj); pg.click("#go"); pg.wait_for_selector("#r.ng"); check("確かめるページ: 違うファイルは合わない", "指紋が合いません" in pg.inner_text("#r")); b.close()


if __name__ == "__main__":
    main()
