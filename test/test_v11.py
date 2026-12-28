#!/usr/bin/env python3
"""1.1 で足した機能と、1.0 のデータからの移行の試験。手元に試験用のチェーン・窓口・画面を起こす（お金はかからない）。

  python3 test/test_v11.py

1. 1.0 の画面で発行・受け取り・譲るリンク・財布への移動まで行う → ファイルだけを新しい版に替える → 前の QR・持ち主のページ・譲るリンク・NFT の説明が同じ中身で開く
2. 作品証明書・限定品・修了証・表彰状・来歴・写真・案内・取り消し・氏名の公開の範囲・スタンプラリーと記念証
"""
import html, io, json, os, re, shutil, signal, sqlite3, subprocess, sys, tempfile, threading, time, urllib.parse, urllib.request, uuid
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import e2e
from e2e import ROOT, ENV, ISSUER_KEY, USER_KEY, TOKEN, ADMIN, Browser, check, csrf, free_port, start, wait_http, results, procs

T = lambda p: html.unescape(re.sub(r"<[^>]+>", " ", re.sub(r"<(script|style).*?</\1>", "", p, flags=re.S)))
QR = lambda p: [html.unescape(u) for u in re.findall(r'data-qr="([^"]+)"', p)]
sign = lambda key, msg: json.loads(subprocess.run(["node", "test/sign.mjs", key, msg], cwd=ROOT, env=ENV, capture_output=True, text=True).stdout)


def upload(br, url, fields, name, fn, data, ctype):
    b = uuid.uuid4().hex; body = b""
    for k, v in fields.items():
        body += f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
    body += f'--{b}\r\nContent-Disposition: form-data; name="{name}"; filename="{fn}"\r\nContent-Type: {ctype}\r\n\r\n'.encode() + data + f"\r\n--{b}--\r\n".encode()
    r = br.op.open(urllib.request.Request(url, data=body, headers={"Content-Type": f"multipart/form-data; boundary={b}"}), timeout=60)
    return r.status, r.geturl(), r.read().decode()


def jpeg_with_gps():
    """位置情報（GPS の付帯の記録）が入った JPEG を作る"""
    from PIL import Image
    im = Image.new("RGB", (900, 600), (200, 120, 60)); ex = Image.Exif(); ex[0x010F] = "SECRET-CAMERA"; gps = ex.get_ifd(0x8825); gps[1] = "N"; gps[2] = (35.0, 10.0, 0.0); o = io.BytesIO(); im.save(o, "JPEG", exif=ex); return o.getvalue()


def main():
    tmp = tempfile.mkdtemp(prefix="kpassport-v11-")
    try:
        run(tmp)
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
    ng = [n for n, ok in results if not ok]
    print(f"\n{len(results) - len(ng)}/{len(results)} OK"); [print("NG:", n) for n in ng]
    sys.exit(1 if ng else 0)


def run(tmp):
    subprocess.run(["npx", "hardhat", "compile", "--quiet"], cwd=ROOT, env=ENV, check=True)
    cp, wp, sp = free_port(), free_port(), free_port(); rpc = f"http://127.0.0.1:{cp}"
    start(["npx", "hardhat", "node", "--port", str(cp)]); wait_http(rpc, 60)
    out = subprocess.run(["node", "scripts/deploy.mjs"], cwd=ROOT, env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_BASE_URI=f"http://127.0.0.1:{wp}/kpassport.php?p=meta&id="), capture_output=True, text=True)
    dep = json.loads(out.stdout.strip().splitlines()[-1])
    start(["node", "signer/signer.mjs"], env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_CONTRACT=dep["contract"], KP_TOKEN=TOKEN, KP_PORT=str(sp), KP_DEPLOY_BLOCK=dep["deployBlock"])); wait_http(f"http://127.0.0.1:{sp}/health")

    def site(name, demo=False, old=False, notes=False):
        d = os.path.join(tmp, name); shutil.copytree(os.path.join(ROOT, "web"), d)
        if old: shutil.copy(os.path.join(ROOT, "test/old_1_0/kpassport.php"), d + "/kpassport.php")
        open(d + "/kpassport_config.php", "w").write("<?php\n" + "\n".join(["define('KP_ORG_NAME','試験株式会社');", f"define('KP_ADMIN_PASS','{ADMIN}');", "define('KP_SECRET','test-secret-0123456789abcdef0123456789');", f"define('KP_SIGNER_URL','http://127.0.0.1:{sp}');", f"define('KP_SIGNER_TOKEN','{TOKEN}');", "define('KP_CHAIN_ID',31337);", f"define('KP_CONTRACT','{dep['contract']}');", f"define('KP_DEMO',{'true' if demo else 'false'});", f"define('KP_OWNER_NOTES',{'true' if notes else 'false'});"]) + "\n")
        return d

    def login(base):
        b = Browser(); _, _, pg = b.get(base + "?p=admin"); b.post(base + "?p=admin", {"csrf": csrf(pg), "pass": ADMIN}); return b

    # ---------- 1. 1.0 のデータからの移行 ----------
    S = site("main", old=True, notes=True); start(["php", "-S", f"127.0.0.1:{wp}", "-t", S]); base = f"http://127.0.0.1:{wp}/kpassport.php"; wait_http(base)
    adm = login(base); _, _, pg = adm.get(base + "?p=admin")
    adm.post(base + "?p=admin", {"csrf": csrf(pg), "act": "add", "csv": "OLD-1,前のバッグ,L1\nOLD-2,前の時計,L1\nOLD-3,前の靴,L2,社内のメモ"}); adm.post(base + "?p=admin", {"csrf": csrf(pg), "act": "issue"})
    labels = {i: QR(adm.get(base + f"?p=labels&id={i}")[2]) for i in (1, 2, 3)}
    A = Browser(); _, _, pg = A.get(labels[1][1]); _, u, _ = A.post(labels[1][1], {"csrf": csrf(pg), "label": "山田"}); own1 = u.split("&new")[0]
    _, _, pg = A.get(own1); _, _, pg = A.post(own1, {"csrf": csrf(pg), "act": "offer"}); take1 = [x for x in QR(pg) if "p=take" in x][0]
    B = Browser(); _, _, pg = B.get(labels[2][1]); _, u, _ = B.post(labels[2][1], {"csrf": csrf(pg), "label": "鈴木"}); own2 = u.split("&new")[0]
    _, _, pg = B.get(own2); tpl = json.loads(re.search(r'var msg=("(?:[^"\\]|\\.)*")\.replace', pg).group(1)); addr = sign(USER_KEY, "x")["address"]; msg = tpl.replace("__ADDR__", addr)
    _, _, pg = B.post(own2, {"csrf": csrf(pg), "act": "wallet", "address": addr, "signature": sign(USER_KEY, msg)["signature"]})
    check("前の版: 財布へ移すところまで用意", "あなたの財布へ送りました" in pg)
    dbf = S + "/kpassport_data/kpassport.sqlite"
    dump = lambda: {t: sqlite3.connect(dbf).execute(q).fetchall() for t, q in (("products", "SELECT id,serial,name,lot,note,claim_key,token_id,issue_tx,issued_at,created_at FROM products"), ("owners", "SELECT * FROM owners"), ("offers", "SELECT * FROM offers"), ("events", "SELECT * FROM events"))}
    before = dump(); meta0 = [A.get(base + f"?p=meta&id={i}")[2] for i in (1, 2, 3)]
    strip = lambda p: re.sub(r"\s+", " ", re.sub(r"30日で \d+ 回", "", T(re.sub(r"<footer>.*", "", p, flags=re.S))))
    v0 = [strip(Browser().get(labels[i][0])[2]) for i in (1, 2, 3)]
    shutil.copy(os.path.join(ROOT, "web/kpassport.php"), S + "/kpassport.php")  # ← 版上げ（ファイルを替えるだけ）
    time.sleep(3)  # PHP の opcache が前のファイルを数秒おぼえているので待つ
    v1 = [strip(Browser().get(labels[i][0])[2]) for i in (1, 2, 3)]
    check("移行: 前に配った照会の QR 3つが同じ中身で開く", v0 == v1, [(a, b) for a, b in zip(v0, v1) if a != b][:1])
    check("移行: NFT の説明が1字も変わらない", meta0 == [A.get(base + f"?p=meta&id={i}")[2] for i in (1, 2, 3)])
    check("移行: 元の行が変わらない", dump() == before)
    check("移行: 版の番号が付き、2回目は何もしない", sqlite3.connect(dbf).execute("PRAGMA user_version").fetchone()[0] == 5)
    check("移行: 種類は「製品」", {r[0] for r in sqlite3.connect(dbf).execute("SELECT kind FROM products")} == {"product"})
    check("移行: 前の持ち主のページが開く", "の持ち主のページ" in A.get(own1)[2] and "あなたの財布" in B.get(own2)[2])
    C = Browser(); _, _, pg = C.get(take1); _, u, pg = C.post(take1, {"csrf": csrf(pg), "label": "佐藤"}); own1b = u.split("&new")[0]
    check("移行: 前に作った譲るリンクで受け取れる", "持ち主として登録しました" in pg, u)
    D = Browser(); _, _, pg = D.get(labels[3][1]); _, u, pg = D.post(labels[3][1], {"csrf": csrf(pg), "label": "高橋"})
    check("移行: 前に配った受け取りの QR で登録できる", "持ち主として登録しました" in pg)
    check("移行: 管理画面が開く・ログインは入り直し不要", "製品を登録する" in adm.get(base + "?p=admin")[2])
    S2 = shutil.copytree(S, tmp + "/back"); shutil.copy(os.path.join(ROOT, "test/old_1_0/kpassport.php"), S2 + "/kpassport.php"); bp = free_port(); start(["php", "-S", f"127.0.0.1:{bp}", "-t", S2]); wait_http(f"http://127.0.0.1:{bp}/kpassport.php")
    check("移行: 前の版のファイルに戻しても開く", "本物の登録があります" in Browser().get(labels[3][0].replace(f":{wp}/", f":{bp}/"))[2])

    # ---------- 2. 証明書の種類 ----------
    post = lambda br, u, **k: br.post(u, dict({"csrf": csrf(br.get(u)[2])}, **k)); ad = base + "?p=admin"
    pg = post(adm, ad, act="add", kind="artwork", csv="証明書番号,作品名\nART-1,朝の港,見本 花子,2026,油彩,53×45cm,1/1,仕入れは秘密")[2]; check("作品証明書を登録", "1 件を登録" in pg, T(pg)[:300])
    post(adm, ad, act="add", kind="limited", csv="LTD-1,見本の酒,見本酒造,12/300,2026-12-01,2026-A")
    pg = post(adm, ad, act="add", kind="completion", csv="CMP-1,安全講習,修了 太郎,見本協会,2026-12-01\nCMP-修了太郎,安全講習,修了 太郎,見本協会,2026-12-01\nCMP-3,修了太郎の講習,修了 太郎,見本協会,2026-12-01")[2]
    check("氏名が番号や講座名に入った行は登録しない", "1 件を登録" in pg and "2 件は、番号・名前・項目に氏名" in T(pg), T(pg)[:400])
    post(adm, ad, act="add", kind="award", csv="AWD-1,見本大会,表彰 花子,優勝,見本連盟,2026-12-01")
    post(adm, ad, act="add", kind="product", csv="NEW-1,新しい靴,L9\nTYPO-1,まちがい,L9")
    q = lambda sql, *a: sqlite3.connect(dbf).execute(sql, a).fetchall(); pid = {s: i for i, s in q("SELECT id,serial FROM products")}
    it = lambda s: base + f"?p=item&id={pid[s]}"
    pg = adm.post(it("TYPO-1"), {"csrf": csrf(adm.get(it("TYPO-1"))[2]), "act": "delete"})[2]; check("発行前の登録は消せる", "登録を消しました" in pg and not q("SELECT 1 FROM products WHERE serial='TYPO-1'"))
    pg = post(adm, ad, act="issue")[2]; check("5種類をまとめて発行", "5 件の NFT を発行しました" in T(pg), T(pg)[:300])
    lb = {s: QR(adm.get(base + f"?p=labels&id={pid[s]}")[2]) for s in ("ART-1", "LTD-1", "CMP-1", "AWD-1", "NEW-1")}
    pub = lambda s: Browser().get(lb[s][0])[2]; typed = lambda s: Browser().get(base + "?p=v&s=" + s)[2]; tok = {s: t for s, t in q("SELECT serial,token_id FROM products")}
    meta = lambda s: Browser().get(base + f"?p=meta&id={tok[s]}")[2]
    a = pub("ART-1"); check("作品証明書の照会: 作家名・技法・寸法", all(x in a for x in ("作品証明書の登録があります", "見本 花子", "油彩", "53×45cm")))
    check("社内のメモは照会にも NFT の説明にも出ない", "仕入れは秘密" not in a + meta("ART-1") and "仕入れは秘密" in adm.get(it("ART-1"))[2])
    check("限定品の照会: 限定番号", "12/300" in pub("LTD-1") and "12/300" in meta("LTD-1"))
    pr = T(adm.get(base + f"?p=cert&id={pid['AWD-1']}")[2]); check("表彰状の印刷", "表彰 花子 殿" in pr and "「優勝」を受賞されたことを証します" in pr, pr[:200])
    check("印刷の画面は、ログインなしでは出ない", Browser().get(base + f"?p=cert&id={pid['AWD-1']}")[0] == 404 and Browser().get(it("ART-1"))[2].count("合言葉") > 0)

    # ---------- 来歴 ----------
    pg = post(adm, it("ART-1"), act="prov", author="学芸担当 見本", pkind="展示", on="2026-10", body="秋の企画展に<b>出品</b>")[2]; check("発行元が来歴を足す", "来歴に足しました" in pg)
    a = pub("ART-1"); check("照会に来歴: いつ・だれが・書いた日時", all(x in a for x in ("2026-10", "学芸担当 見本", "書いた日時", "発行元の記入")) and "<b>出品" not in a)
    check("未来の日・形の違う日は断る", all("日付は" in post(adm, it("ART-1"), act="prov", author="x", pkind="展示", on=d, body="y")[2] for d in ("2999-01-01", "2026-13", "昨日")))
    G = Browser(); _, _, pg = G.get(lb["ART-1"][1]); _, u, _ = G.post(lb["ART-1"][1], {"csrf": csrf(pg), "label": "収集家"}); og = u.split("&new")[0]
    post(G, og, act="prov", pkind="修復・手入れ", on="2026-12-01", body="額を替えた"); a = pub("ART-1"); check("持ち主の記入は、発行元の記入と区別される", "持ち主の記入" in a and "収＊＊ さん（持ち主）" in a and "収集家" not in a and "発行元は内容を確かめていません" in a)
    pv = q("SELECT id FROM provenance WHERE written_by='owner'")[0][0]; post(adm, it("ART-1"), act="prov_void", pv=pv); a = pub("ART-1"); check("取り消しの印を付けても元の文は残る", "<s>額を替えた</s>" in a and "取り消し" in a)
    check("来歴を直す・消す口は無い", "UPDATE provenance SET body" not in open(S + "/kpassport.php").read())

    # ---------- 写真 ----------
    raw = jpeg_with_gps(); assert b"SECRET-CAMERA" in raw
    pg = upload(adm, it("ART-1"), {"csrf": csrf(adm.get(it("ART-1"))[2]), "act": "photo"}, "photo", "a.jpg", raw, "image/jpeg")[2]; check("写真を登録", "写真を登録しました" in pg)
    iu = json.loads(meta("ART-1"))["image"]; got = urllib.request.urlopen(iu).read(); check("写真が出て、付帯の記録が落ちている", got[:2] == b"\xff\xd8" and b"SECRET-CAMERA" not in got and b"Exif" not in got)
    pg = upload(adm, it("ART-1"), {"csrf": csrf(adm.get(it("ART-1"))[2]), "act": "photo"}, "photo", "a.php", b"<?php echo 1;", "image/jpeg")[2]; check("写真でないものは断る", "写真を読めません" in pg)
    check("写真の口から別のファイルは読めない", Browser().get(base + "?p=img&f=../kpassport.sqlite")[0] == 404)

    # ---------- 氏名の公開の範囲 ----------
    nm = "修了 太郎"; check("はじめは、QR でも番号でも氏名を出さない", nm not in pub("CMP-1") + typed("CMP-1") and "氏名は公開していません" in pub("CMP-1"))
    R = Browser(); _, _, pg = R.get(lb["CMP-1"][1]); check("受け取りの画面で公開の範囲を選べる・はじめは出さない", 'value="0" checked' in pg and "18歳未満" in pg)
    _, u, pg = R.post(lb["CMP-1"][1], {"csrf": csrf(pg), "show": "1"}); rc = u.split("&new")[0]; check("受け取った人のページ", "受け取りました" in pg and nm in pg)
    check("範囲1: QR を読んだ人にだけ出す", nm in pub("CMP-1") and nm not in typed("CMP-1"))
    post(R, rc, act="show", show="2"); check("範囲2: 番号で照会した人にも出す", nm in typed("CMP-1"))
    check("公開を選んでも NFT の説明に氏名は無い", nm not in meta("CMP-1") and "太郎" not in meta("CMP-1"))
    post(R, rc, act="show", show="0"); check("戻せば、だれにも出さない", nm not in pub("CMP-1") + typed("CMP-1"))
    post(R, rc, act="show", show="9"); check("おかしな値は「出さない」になる", nm not in pub("CMP-1"))
    pg = R.get(rc)[2]; check("修了証は譲る・財布へ移すが出ない", "譲るリンクを作る" not in pg and "財布をつないで" not in pg)
    check("修了証は直接送っても譲れない", "譲ったり財布へ移したりできません" in R.post(rc, {"csrf": csrf(pg), "act": "offer"})[2] and not q("SELECT 1 FROM offers WHERE product_id=?", pid["CMP-1"]))
    tx = q("SELECT issue_tx FROM products WHERE serial='CMP-1'")[0][0]
    j = json.loads(urllib.request.urlopen(urllib.request.Request(rpc, data=json.dumps({"jsonrpc": "2.0", "id": 1, "method": "eth_getTransactionByHash", "params": [tx]}).encode(), headers={"Content-Type": "application/json"})).read())["result"]["input"]
    check("発行の取引に氏名も番号も入っていない", nm.encode().hex() not in j and "太郎".encode().hex() not in j and "CMP-1".encode().hex() not in j)
    post(R, rc, act="show", show="2"); post(adm, it("CMP-1"), act="erase"); check("氏名を消すと、画面と DB の両方から無くなる", nm not in typed("CMP-1") + adm.get(it("CMP-1"))[2] and not any(nm.encode() in open(dbf + x, "rb").read() for x in ("", "-wal") if os.path.exists(dbf + x)))

    # ---------- 案内 ----------
    nu = base + "?p=notices"; post(adm, nu, title="作品の内覧", body="持ち主だけの内覧です", kind="artwork", url="https://example.com/a"); post(adm, nu, title="新酒の案内", body="先行です", kind="limited", alcohol="1", lot="2026-A"); post(adm, nu, title="別ロット", body="出ない", kind="limited", lot="X")
    check("案内: 当てはまる持ち主にだけ出る", "作品の内覧" in G.get(og)[2] and "新酒の案内" not in G.get(og)[2] and "作品の内覧" not in R.get(rc)[2])
    check("案内: 照会のページには出ない", "作品の内覧" not in pub("ART-1")); check("案内: 同じスマホで外の QR を読むと知らせる", "案内が 1 件" in T(G.get(lb["ART-1"][0])[2]))
    L = Browser(); _, _, pg = L.get(lb["LTD-1"][1]); _, u, _ = L.post(lb["LTD-1"][1], {"csrf": csrf(pg), "label": "酒好き"}); ol = u.split("&new")[0]; pg = L.get(ol)[2]
    check("案内: ロットで絞れる・お酒の文が付く", "新酒の案内" in pg and "別ロット" not in pg and "20歳未満の方の飲酒は法律で禁止" in pg)
    _, _, pg = L.post(ol, {"csrf": csrf(pg), "act": "offer"}); tk = [x for x in QR(pg) if "p=take" in x][0]; M = Browser(); _, _, pg = M.get(tk); _, u, _ = M.post(tk, {"csrf": csrf(pg), "label": "次"})
    check("案内: 譲ったあとは、前の持ち主に出ず、次の持ち主に出る", "新酒の案内" not in L.get(ol)[2] and "新酒の案内" in M.get(u.split("&new")[0])[2])
    check("案内: http や javascript のリンクは断る", all("https://" in T(post(adm, nu, title="a", body="b", url=x)[2]) and not q("SELECT 1 FROM notices WHERE url=?", x) for x in ("http://example.com", "javascript:alert(1)")))
    post(adm, nu, act="stop", id="1"); check("案内: 止めると出ない", "作品の内覧" not in G.get(og)[2])

    # ---------- 取り消し ----------
    _, _, pg = G.post(og, {"csrf": csrf(G.get(og)[2]), "act": "offer"}); tk = [x for x in QR(pg) if "p=take" in x][0]
    pg = post(adm, it("ART-1"), act="revoke", reason="0")[2]; check("証明書を取り消す", "取り消しました" in pg)
    a = pub("ART-1"); check("照会に取り消しと理由", "この証明書は取り消されています" in a and "記載の誤り" in a and "登録があります" not in T(a))
    check("NFT の説明にも取り消し", "【取り消し済み】" in meta("ART-1") and "取り消し済み" in json.dumps(json.loads(meta("ART-1"))["attributes"], ensure_ascii=False))
    check("取り消し後: 譲るリンクも、新しい操作も使えない", "使えません" in Browser().get(tk)[2] and "操作できません" in G.post(og, {"csrf": csrf(adm.get(it("ART-1"))[2]) and csrf(G.get(lb["NEW-1"][1])[2]), "act": "offer"})[2])
    check("取り消し後: 持ち主の印刷も出ない", G.get(base + "?p=cert&t=" + og.split("t=")[1])[0] == 404)
    post(adm, it("ART-1"), act="restore"); check("取り消しを戻すと、両方の記録が残る", "作品証明書の登録があります" in pub("ART-1") and "取り消しを戻した" in pub("ART-1") and "証明書の取り消し" in pub("ART-1"))
    post(adm, it("AWD-1"), act="revoke", reason="1"); check("取り消した表彰状は受け取れない", "取り消されています" in Browser().get(lb["AWD-1"][1])[2])

    # ---------- スタンプラリー ----------
    ru = base + "?p=rally"; import datetime as dt; day = lambda n: (dt.date.today() + dt.timedelta(n)).isoformat()
    mk = dict(act="new", title="駅前ラリー", starts=day(0), ends=day(7), spots="広場|時計台\n入口\n公園", need="2", nft_limit="2", pin="himitsu", reward="見本の品")
    check("ラリー: おかしな設定は断る", "集める数は" in post(adm, ru, **dict(mk, need="4"))[2] and "6文字以上" in post(adm, ru, **dict(mk, pin="12"))[2] and "日を確かめて" in post(adm, ru, **dict(mk, ends=day(-1)))[2])
    _, u, pg = post(adm, ru, **mk); ruid = u; sq = QR(pg); check("ラリー: 作ると場所ごとの QR", len(sq) == 3 and all("p=st" in x for x in sq), u)
    V = Browser(); V.get(sq[0]); check("ラリー: 開いただけでは押されない", not q("SELECT 1 FROM rally_stamps"))
    st = lambda br, i: post(br, sq[i]); _, cu, pg = st(V, 0); check("ラリー: ログインなしで押せる", "スタンプを押しました" in pg and "p=card" in cu)
    _, _, pg = st(V, 0); check("ラリー: 同じ場所は1つだけ", "もう押してあります" in pg and len(q("SELECT 1 FROM rally_stamps")) == 1)
    cu = cu.split("&got")[0]; pg = V.get(cu)[2]; check("ラリー: 集まる前は記念証を受け取れない", "記念証を受け取る" not in pg and "まだスタンプが集まっていません" in V.post(cu, {"csrf": csrf(V.get(sq[1])[2]), "act": "nft"})[2])
    _, _, pg = st(V, 1); check("ラリー: 決めた数で集め終わる", "集まりました" in pg and "記念証を受け取る" in pg)
    n0 = q("SELECT COUNT(*) FROM products")[0][0]; _, u, pg = V.post(cu, {"csrf": csrf(pg), "act": "nft"}); check("ラリー: 記念 NFT を受け取る", "p=o" in u and "駅前ラリー 来場記念" in pg and "NFT #" in pg, T(pg)[:300])
    V.post(cu, {"csrf": csrf(V.get(sq[2])[2]), "act": "nft"}); check("ラリー: 1冊に1つだけ", q("SELECT COUNT(*) FROM products")[0][0] == n0 + 1)
    s = q("SELECT serial,token_id FROM products ORDER BY id DESC LIMIT 1")[0]; ow = json.loads(urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{sp}/owner/{s[1]}", headers={"Authorization": f"Bearer {TOKEN}"})).read()); check("ラリー: チェーンに発行され、会社が預かっている", ow["custody"])
    check("ラリー: 記念証の照会", "記念証の発行の記録があります" in Browser().get(base + "?p=v&s=" + s[0])[2])
    pg = V.get(cu)[2]; check("ラリー: 係の合言葉が違うと引き換えられない", "合言葉が違います" in V.post(cu, {"csrf": csrf(pg), "act": "redeem", "pin": "xxxxxx"})[2]); pg = V.post(cu, {"csrf": csrf(pg), "act": "redeem", "pin": "himitsu"})[2]; check("ラリー: 引き換え済みになる", "引き換え済みにしました" in pg and "引き換え済みにする" not in pg)
    W = Browser(); st(W, 0); _, wu, pg = st(W, 2); wu = wu.split("&got")[0]; c = csrf(pg)
    for _ in range(10): W.post(wu, {"csrf": c, "act": "redeem", "pin": "aaaaaa"})
    check("ラリー: 合言葉は10回まで", "間違いが続いた" in W.post(wu, {"csrf": c, "act": "redeem", "pin": "himitsu"})[2])
    W.post(wu, {"csrf": c, "act": "nft"}); X = Browser(); st(X, 1); _, xu, pg = st(X, 2); check("ラリー: 用意した数で配布が終わる", "配布が終わりました" in X.post(xu.split("&got")[0], {"csrf": csrf(pg), "act": "nft"})[2])
    check("ラリー: ほかの人のスタンプ帳とは混ざらない", len(q("SELECT 1 FROM rally_cards")) == 3)
    csvt = adm.get(ruid + "&csv=1")[2]; check("ラリー: 日ごと・場所ごとの数（CSV）", "広場" in csvt and csvt.count("\r\n") == 4, csvt); check("ラリー: 集計はログインが要る", "合言葉" in Browser().get(ruid + "&csv=1")[2])
    post(adm, ruid, act="stop"); check("ラリー: 止めると押せない", "いま止めています" in Browser().get(sq[0])[2]); post(adm, ruid, act="stop")
    _, u, pg = post(adm, ru, **dict(mk, title="先の催し", starts=day(1), gap="10")); check("ラリー: 始まる前は押せない", "から始まります" in Browser().get(QR(pg)[0])[2])
    _, u, pg = post(adm, ru, **dict(mk, title="間を空ける", gap="10", nft_limit="0", pin="")); g2 = QR(pg); Y = Browser(); post(Y, g2[0]); check("ラリー: 決めた分だけ間を空ける", "10 分あとに" in post(Y, g2[1])[2])
    c = sqlite3.connect(dbf); c.execute("UPDATE rallies SET starts_on='2020-01-01', ends_on='2020-01-02' WHERE title='間を空ける'"); c.commit(); check("ラリー: 終わったら押せない", "で終わりました" in Browser().get(g2[1])[2])
    check("CSRF: 印のない送信では何も変わらない", "開き直して" in adm.post(it("LTD-1"), {"act": "revoke", "reason": "0"})[2] and not q("SELECT 1 FROM products WHERE serial='LTD-1' AND revoked_at IS NOT NULL"))
    def par(n):  # 同時に記念証を求めても、1冊に1つ
        Z = Browser(); r = post(adm, ru, **dict(mk, title="同時", need="1", nft_limit="1"))[2]; z = QR(r); _, zu, pg = post(Z, z[0]); th = [threading.Thread(target=lambda: Z.post(zu.split("&got")[0], {"csrf": csrf(pg), "act": "nft"})) for _ in range(n)]; [t.start() for t in th]; [t.join() for t in th]
        return q("SELECT COUNT(*) FROM products WHERE name='同時 来場記念'")[0][0]
    check("ラリー: 同時に送っても1つ", par(4) == 1)

    # ---------- 発行元だけの既定・デモ ----------
    D1 = site("strict"); dp = free_port(); start(["php", "-S", f"127.0.0.1:{dp}", "-t", D1]); b1 = f"http://127.0.0.1:{dp}/kpassport.php"; wait_http(b1)
    a1 = login(b1); post(a1, b1 + "?p=admin", act="add", kind="artwork", csv="ART-9,見本"); post(a1, b1 + "?p=admin", act="issue"); cl = QR(a1.get(b1 + "?p=labels&id=1")[2])[1]; N = Browser(); _, _, pg = N.get(cl); _, u, _ = N.post(cl, {"csrf": csrf(pg), "label": "x"}); pg = N.get(u)[2]
    N.post(u, {"csrf": csrf(pg), "act": "prov", "pkind": "展示", "on": "2026-01-01", "body": "勝手に書く"}); check("既定では、持ち主は来歴を書けない", "来歴に足す" not in pg and "勝手に書く" not in Browser().get(b1 + "?p=v&s=ART-9")[2])
    DM = site("demo", demo=True, notes=True); dp = free_port(); start(["php", "-S", f"127.0.0.1:{dp}", "-t", DM]); b2 = f"http://127.0.0.1:{dp}/kpassport.php"; wait_http(b2)
    H = Browser(); _, u, pg = post(H, b2 + "?p=admin", act="demo", kind="artwork"); hid = u.split("id=")[1]; check("デモ: 作品証明書の見本を発行", "出荷しました" in pg and "証明書に使う2つの QR" in pg, T(pg)[:300])
    iu = b2 + "?p=item&id=" + hid; pg = post(H, iu, act="prov", preset="0", body="いたずら", author="いたずら")[2]; check("デモ: 来歴は用意した文だけ", "くらげの間" in pg and "いたずら" not in pg)
    hc = csrf(H.get(b2 + "?p=admin")[2])
    check("デモ: ほかの人の見本は触れない", Browser().get(iu)[0] == 404); check("デモ: 案内とラリーは作れない", "書き込めません" in H.post(b2 + "?p=notices", {"csrf": hc, "title": "x", "body": "y"})[2] and "作ったり止めたりできません" in H.post(b2 + "?p=rally", {"csrf": hc, "act": "new", "title": "x"})[2])
    dq = QR(H.get(b2 + "?p=rally&id=1")[2]); [post(H, x) for x in dq]; cu = H.get(dq[0])[2]; cu = html.unescape(re.search(r'href="([^"]+p=card[^"]+)"', cu).group(1)); cu = f"http://127.0.0.1:{dp}" + cu; _, u, pg = H.post(cu, {"csrf": csrf(H.get(cu)[2]), "act": "nft"}); check("デモ: ラリーの記念証を受け取れ、案内が出る", "来場記念" in pg and "次の催しのご案内" in pg, T(pg)[:300])
    post(H, b2 + "?p=admin", act="demo", kind="award"); check("デモ: 記念証も1日の上限に数える", "1日に 3 個まで" in post(H, b2 + "?p=admin", act="demo", kind="limited")[2])
    bad = [p for br, p in ((adm, ad), (adm, nu), (adm, ruid), (adm, it("ART-1")), (H, b2), (H, b2 + "?p=admin"), (H, b2 + "?p=notices")) if re.search(r"(Warning|Notice|Fatal error|Deprecated)</b>|Uncaught", br.get(p)[2])]; check("どの画面にも PHP のエラーが出ていない", not bad, bad)

    if os.environ.get("KP_SHOTS"): shots(os.environ["KP_SHOTS"], {"admin": (adm, ad), "art_item": (adm, it("ART-1")), "art_verify": (Browser(), lb["ART-1"][0]), "cmp_owner": (R, rc), "awd_cert": (adm, base + f"?p=cert&id={pid['CMP-1']}"), "rally_new": (adm, ru), "rally": (adm, ruid), "notices": (adm, nu), "card": (V, base + "?" + [x for x in [wu] if x][0].split("?")[1]), "stamp": (Browser(), sq[1]), "d_home": (H, b2), "d_admin": (H, b2 + "?p=admin"), "d_owner": (H, u), "d_rally": (H, b2 + "?p=rally&id=1"), "ltd_owner": (M, ol)})


def shots(out, pages):
    """画面の写真（KP_SHOTS=出力先）。スマホの幅で横にはみ出していないかも見る"""
    from playwright.sync_api import sync_playwright
    os.makedirs(out, exist_ok=True)
    with sync_playwright() as p:
        b = p.chromium.launch()
        for n, (br, url) in pages.items():
            cx = b.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=1)
            cx.add_cookies([{"name": c.name, "value": c.value, "domain": "127.0.0.1", "path": c.path} for c in br.jar]); pg = cx.new_page(); pg.goto(url, wait_until="networkidle")
            w = pg.evaluate("document.documentElement.scrollWidth"); check(f"スマホの幅 {n}", w <= 390, w); pg.screenshot(path=f"{out}/{n}.png", full_page=True); cx.close()
        b.close()


if __name__ == "__main__":
    main()
