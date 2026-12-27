#!/usr/bin/env python3
"""1.3 で足した御朱印の機能と、1.2 のデータからの移行の試験。手元に試験用のチェーン・窓口・画面を起こす（お金はかからない）。

  python3 test/test_v13.py            # KP_SHOTS=出力先 を付けると、4つの言葉の画面の写真も撮る（Playwright が要る）

1. 1.2 の画面で寺社・帳面・NFT・譲るリンク・財布への移動まで行う → ファイルを新しい版に替える → 同じ中身で開く
2. NFT にしない絵柄では、受け取る人の画面に NFT の言葉が出ない
3. 寺社の名前とひとことを直す（NFT にした分の説明は変わらない）
4. 御朱印の NFT を譲ることを止める（画面・サーバー側・先に作ったリンク）
5. 受け取りと帳面を、英語・中国語・韓国語で出す　6. デモ
"""
import html, json, os, re, shutil, signal, sqlite3, subprocess, sys, tempfile, time, urllib.parse, urllib.request
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__))); sys.dont_write_bytecode = True
from e2e import ROOT, ENV, ISSUER_KEY, USER_KEY, TOKEN, ADMIN, Browser, check, csrf, free_port, start, wait_http, results, procs
from test_v11 import T, QR, sign, upload, jpeg_with_gps
FILES = ("kpassport.php", "kpassport_kiroku.php", "kpassport_goshuin.php"); JA = re.compile(r"[\u3041-\u3096\u30a1-\u30fa]")
DESK = lambda p: html.unescape(re.search(r"<code>(http[^<]+gdesk[^<]+)</code>", p)[1])
body = lambda p: T(re.sub(r"^.*?</style>", "", p, flags=re.S))


def main():
    tmp = tempfile.mkdtemp(prefix="kpassport-v13-")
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


def run(tmp):
    subprocess.run(["npx", "hardhat", "compile", "--quiet"], cwd=ROOT, env=ENV, check=True)
    cp, wp, sp = free_port(), free_port(), free_port(); rpc = f"http://127.0.0.1:{cp}"
    start(["npx", "hardhat", "node", "--port", str(cp)]); wait_http(rpc, 60)
    dep = json.loads(subprocess.run(["node", "scripts/deploy.mjs"], cwd=ROOT, env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_BASE_URI=f"http://127.0.0.1:{wp}/kpassport.php?p=meta&id="), capture_output=True, text=True).stdout.strip().splitlines()[-1])
    start(["node", "signer/signer.mjs"], env=dict(ENV, KP_RPC_URL=rpc, KP_CHAIN_ID="31337", KP_ISSUER_KEY=ISSUER_KEY, KP_CONTRACT=dep["contract"], KP_TOKEN=TOKEN, KP_PORT=str(sp), KP_DEPLOY_BLOCK=dep["deployBlock"])); wait_http(f"http://127.0.0.1:{sp}/health")

    def site(name, old=False, demo=False):
        d = os.path.join(tmp, name); shutil.copytree(os.path.join(ROOT, "web"), d)
        if old: [shutil.copy(f"{ROOT}/test/old_1_2/{f}", d) for f in FILES]; os.remove(d + "/kpassport_goshuin_lang.php")
        c = {"KP_ORG_NAME": "試験株式会社", "KP_ADMIN_PASS": ADMIN, "KP_SECRET": "test-secret-0123456789abcdef0123456789", "KP_SIGNER_URL": f"http://127.0.0.1:{sp}", "KP_SIGNER_TOKEN": TOKEN, "KP_CONTRACT": dep["contract"], "KP_PUBLIC_RPC": rpc}
        open(d + "/kpassport_config.php", "w").write("<?php\n" + "".join(f"define('{k}','{v}');\n" for k, v in c.items()) + f"define('KP_CHAIN_ID',31337);\ndefine('KP_DEMO',{'true' if demo else 'false'});\n"); return d

    S = site("main", old=True); start(["php", "-S", f"127.0.0.1:{wp}", "-t", S]); base = f"http://127.0.0.1:{wp}/kpassport.php"; wait_http(base); dbf = S + "/kpassport_data/kpassport.sqlite"
    q = lambda s, *a: sqlite3.connect(dbf).execute(s, a).fetchall()
    post = lambda br, u, **k: br.post(u, dict({"csrf": csrf(br.get(u)[2])}, **k))
    adm = Browser(); pg = adm.get(base + "?p=admin")[2]; adm.post(base + "?p=admin", {"csrf": csrf(pg), "pass": ADMIN}); tu = base + "?p=temples"; raw = jpeg_with_gps()
    def temple(name, note, designs):
        u = post(adm, tu, act="new", name=name, area="見本市", note=note)[1]
        for t, n in designs: upload(adm, u, {"csrf": csrf(adm.get(u)[2]), "act": "design", "title": t, "nft_limit": str(n)}, "photo", "g.jpg", raw, "image/jpeg")
        return u
    A = temple("見本時", "ひとこと一", [("絵柄あ", 9)]); B = temple("見本社", "ひとこと二", [("絵柄い", 0)]); C = temple("見本院", "", [("絵柄う", 9)])
    qr = lambda t: json.loads(Browser().get(DESK(adm.get(t)[2]) + "&j=1")[2])["u"]
    def take(br, t): u = qr(t); pg = br.get(u)[2]; r = br.post(u, {"csrf": csrf(pg), "design": re.search(r'name="design" value="(\d+)"', pg)[1]}); return r[1].split("&got")[0], r[2]
    def nft(br, bk): pg = br.get(bk)[2]; return br.post(bk, {"csrf": csrf(pg), "act": "nft", "got": re.search(r'name="got" value="(\d+)"', pg)[1]})
    def to_wallet(br, u):
        pg = br.get(u)[2]; m = json.loads(re.search(r'var msg=("(?:[^"\\]|\\.)*")\.replace', pg)[1]); a = sign(USER_KEY, "x")["address"]; return {"csrf": csrf(pg), "act": "wallet", "address": a, "signature": sign(USER_KEY, m.replace("__ADDR__", a))["signature"]}

    # ---------- 1. 1.2 のデータからの移行 ----------
    P1, P2, P3, P4, P5 = (Browser() for _ in range(5)); b1 = take(P1, A)[0]; o1 = nft(P1, b1)[1].split("&new")[0]; b2 = take(P2, A)[0]; o2 = nft(P2, b2)[1].split("&new")[0]; b3 = take(P3, A)[0]; o3 = nft(P3, b3)[1].split("&new")[0]; b4, pg4 = take(P4, B); b5 = take(P5, C)[0]; o5 = nft(P5, b5)[1].split("&new")[0]
    link = QR(post(P2, o2, act="offer")[2])[0]; pg = P3.post(o3, to_wallet(P3, o3))[2]; check("前の版（1.2）で用意", "あなたの財布へ送りました" in pg and q("PRAGMA user_version")[0][0] == 3 and len(q("SELECT 1 FROM products WHERE token_id IS NOT NULL")) == 4)
    upload(adm, base + "?p=admin", {"csrf": csrf(adm.get(base + "?p=admin")[2]), "act": "add", "serial": "KP-1", "name": "見本の品"}, "photo", "g.jpg", raw, "image/jpeg"); check("前の版: NFT にしない絵柄の帳面にも NFT の説明が出ていた", "NFT" in body(pg4))
    tabs = [r[0] for r in q("SELECT name FROM sqlite_master WHERE type='table' AND name NOT IN ('scans','sqlite_sequence')")]; cols = {t: ",".join(r[1] for r in q(f"PRAGMA table_info({t})")) for t in tabs}
    dump = lambda: {t: q(f"SELECT {cols[t]} FROM {t} ORDER BY 1,2") for t in tabs}; meta = lambda: [Browser().get(base + f"?p=meta&id={i}")[2] for i in range(1, 5)]; norm = lambda p: re.sub(r"\s+", " ", re.sub(r"30日で \d+ 回（\d+ か所から）", "", T(re.sub(r"<footer>.*|<nav class=\"tabs noprint.*?</nav>", "", p, flags=re.S))))
    pages = lambda: [norm(b.get(u)[2]) for b, u in ((P1, b1), (P1, o1), (P2, b2), (P2, o2), (P3, b3), (P3, o3), (P5, b5), (P5, o5))]; m0, p0, desk0 = meta(), pages(), DESK(adm.get(A)[2]); before = dump()
    for f in FILES + ("kpassport_goshuin_lang.php",): shutil.copy(f"{ROOT}/web/{f}", S)
    time.sleep(3); check("移行: 新しい版が動いている", "製品パスポート 1.3.0" in T(Browser().get(base)[2]))  # PHP の opcache が前のファイルを数秒おぼえているので待つ
    m1 = meta(); check("移行: NFT の説明が1字も変わらない", m0 == m1, (m0, m1)); check("移行: 元の行が変わらない", before == dump()); check("移行: 版の番号は 4", q("PRAGMA user_version")[0][0] == 4); check("移行: 帳面と証明書のページの文が変わらない（日本語）", p0 == pages(), [(a, b) for a, b in zip(p0, pages()) if a != b][:1]); check("移行: 受付の画面の URL がそのまま使える", DESK(adm.get(A)[2]) == desk0 and Browser().get(desk0)[0] == 200)
    check("移行: 譲ることの設定は、これまでどおり「できます」", q("SELECT DISTINCT no_transfer FROM temples") == [(0,)] and "いまの設定: できます" in re.sub(r"\s+", " ", T(adm.get(A)[2])).replace("設定:  ", "設定: "), T(adm.get(A)[2])[:900])
    d = tmp + "/back"; shutil.copytree(S, d); [shutil.copy(f"{ROOT}/test/old_1_2/{f}", d) for f in FILES]; bp = free_port(); start(["php", "-S", f"127.0.0.1:{bp}", "-t", d]); wait_http(f"http://127.0.0.1:{bp}/kpassport.php"); check("1.2 のファイルに戻しても、帳面が開く", "絵柄あ" in Browser().get(b1.replace(f":{wp}/", f":{bp}/"))[2])

    # ---------- 2. NFT にしない絵柄 ----------
    x = qr(B); pg = Browser().get(x)[2]; check("NFT なし: 受け取りの画面に NFT の言葉が出ない", "NFT" not in body(pg) and "ブロックチェーン" not in body(pg)); pg = P4.get(b4)[2]; check("NFT なし: 帳面に NFT の言葉が出ない", not re.search("NFT|ブロックチェーン|暗号資産", body(pg)) and "このページの URL は、あなたの帳面です" in pg, body(pg))
    for l in ("en", "zh", "ko"): check(f"NFT なし: 帳面に出ない（{l}）", not re.search("NFT|blockchain|区块链|블록체인|crypto", body(P4.get(b4 + "&lang=" + l)[2]), re.I))
    P4.get(b4 + "&lang=ja"); gid = q("SELECT g.id FROM goshuin_got g JOIN goshuin_designs d ON d.id=g.design_id WHERE d.nft_limit=0")[0][0]; pg = P4.post(b4, {"csrf": csrf(P4.get(qr(A))[2]), "act": "nft", "got": str(gid)})[2]; check("NFT なし: 番号を送っても断る・断りの文にも NFT と書かない", "証明書を作れません" in pg and "NFT" not in body(pg) and len(q("SELECT 1 FROM products WHERE kind='goshuin'")) == 4)
    check("NFT なし: 受付の画面に NFT の言葉が出ない", "NFT" not in body(Browser().get(DESK(adm.get(B)[2]))[2])); check("NFT なし: 管理画面では「NFT にしない」と出る", "NFT にしない" in T(adm.get(B)[2]).split("絵柄を足す")[0]); take(P4, A); pg = P4.get(b4)[2]; check("混ざった帳面: NFT にできる絵柄があるときだけ説明とボタンが出る", "暗号資産の財布はいりません" in pg and pg.count('name="act" value="nft"') == 1)

    # ---------- 3. 寺社の名前とひとこと ----------
    m0 = meta(); u0 = qr(A); pg = post(adm, A, act="edit", name="", area="", note="")[2]; check("直す: 名前が空なら断る", "名前を入れてください" in pg and q("SELECT name FROM temples WHERE id=1")[0][0] == "見本時"); pg = post(adm, A, act="edit", name="見本寺<b>", area="見本町", note="直したひとこと")[2]; check("直す: 名前・場所・ひとことが変わる", q("SELECT name, area, note FROM temples WHERE id=1") == [("見本寺<b>", "見本町", "直したひとこと")] and "見本寺&lt;b&gt;" in pg and "見本寺<b>" not in pg); check("直す: 発行ずみの数と、変わらないことが画面に出る", "この寺社は 3 個" in pg and "NFT にしたときの名前のまま" in pg)
    pg = Browser().get(u0)[2]; check("直す: 先に出ていた QR がそのまま使え、新しい名前とひとことが出る", "見本寺&lt;b&gt;" in pg and "直したひとこと" in pg and "見本時" not in pg); check("直す: 帳面は新しい名前", "見本寺&lt;b&gt;" in P1.get(b1)[2] and "見本時" not in P1.get(b1)[2]); check("直す: 発行ずみの NFT の説明は1字も変わらない", meta() == m0 and "見本時" in m0[0]); check("直す: 証明書のページと照会のページは、発行したときの名前", all("見本時" in b.get(u)[2] for b, u in ((P1, o1), (Browser(), base + "?p=v&s=" + q("SELECT serial FROM products WHERE token_id=1")[0][0]))))
    P6 = Browser(); b6 = take(P6, A)[0]; o6 = nft(P6, b6)[1].split("&new")[0]; mt = Browser().get(base + "?p=meta&id=5")[2]; check("直す: このあと NFT にした分は新しい名前", "見本寺<b>" in mt and "見本時" not in mt, mt); check("直す: 合言葉が無い人・印のない送信では直せない", (Browser().post(A, {"act": "edit", "name": "x"}), adm.post(A, {"act": "edit", "name": "x"}), q("SELECT name FROM temples WHERE id=1")[0][0])[2] == "見本寺<b>")

    # ---------- 4. 譲ることを止める ----------
    w1 = to_wallet(P1, o1); check("譲る: 止める前は、譲るリンクと財布への移動が出る", all(s in P1.get(o1)[2] for s in ("譲るリンクを作る", "財布をつないで移す"))); check("譲る: 止める前は、作ったリンクが開く", "受け取る" in T(Browser().get(link)[2]) and "使えません" not in Browser().get(link)[2]); pg = post(adm, A, act="hold", hold="1")[2]; check("譲る: 止めた", "財布への移動を止めました" in pg and "いまの設定: 止めています" in re.sub(r"\s+", " ", T(pg)), T(pg)[:700]); check("譲る: 財布に移った分は止められないと画面に出る", "すでに受け取った人の財布へ移った NFT は、このシステムでは止められません" in pg)
    pg = P1.get(o1)[2]; check("譲る: 証明書のページから、譲るリンクと財布への移動が消える", "譲るリンクを作る" not in pg and "財布をつないで移す" not in pg and "寺社の決まりで" in pg); n = len(q("SELECT 1 FROM offers")); pg = P1.post(o1, {"csrf": w1["csrf"], "act": "offer"})[2]; check("譲る: 送信しても、譲るリンクを作らない", "寺社の決まりで、譲ったり" in pg and len(q("SELECT 1 FROM offers")) == n)
    pg = P1.post(o1, w1)[2]; ow = lambda i: json.loads(urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{sp}/owner/{i}", headers={"Authorization": f"Bearer {TOKEN}"})).read()); check("譲る: 正しい署名を送っても、財布へ移さない", "寺社の決まりで、譲ったり" in pg and ow(1)["custody"] and not q("SELECT 1 FROM owners WHERE wallet<>'' AND product_id=(SELECT id FROM products WHERE token_id=1)"))
    pg = Browser().get(link)[2]; check("譲る: 先に作ったリンクも使えない", "使えません" in pg and q("SELECT used_at LIKE '取り消し%' FROM offers")[0][0] == 1); c = sqlite3.connect(dbf); c.execute("UPDATE offers SET used_at=NULL"); c.commit(); c.close(); Z = Browser(); pg = Z.get(link)[2]; check("譲る: リンクの取り消しが漏れても、受け取る側で断る", "寺社の決まりで譲れません" in pg); pg = Z.post(link, {"csrf": csrf(Z.get(b1)[2]), "label": "x"})[2]; check("譲る: 送信しても持ち主が変わらない", "寺社の決まりで譲れません" in pg and not q("SELECT 1 FROM owners WHERE active=0"))
    pg = P3.get(o3)[2]; check("譲る: 財布にある分は、止められないと正しく書く", "すでにあなたの財布にあります" in pg and "このシステムでは止められません" in pg and "預かっています" not in pg); check("譲る: ほかの寺社の御朱印には効かない", "譲るリンクを作る" in P5.get(o5)[2] and "譲るリンクを作りました" in post(P5, o5, act="offer")[2])
    c = sqlite3.connect(dbf); c.execute("UPDATE products SET kind='artwork' WHERE token_id=1"); c.commit(); c.close(); check("譲る: ほかの種類の証明書には効かない", "譲るリンクを作る" in P1.get(o1)[2]); c = sqlite3.connect(dbf); c.execute("UPDATE products SET kind='goshuin' WHERE token_id=1"); c.commit(); c.close()
    check("譲る: 止めても NFT の説明は変わらない", [Browser().get(base + f"?p=meta&id={i}")[2] for i in range(1, 5)] == m0); c = sqlite3.connect(dbf); c.execute("UPDATE offers SET used_at='x' WHERE used_at IS NULL AND product_id=(SELECT id FROM products WHERE token_id=2)"); c.commit(); c.close(); post(adm, A, act="hold", hold="0"); check("譲る: 戻すと、また譲れる・取り消したリンクは戻らない", "使えません" in Browser().get(link)[2] and "譲るリンクを作りました" in post(P1, o1, act="offer")[2]); w1 = to_wallet(P1, o1); check("譲る: 戻すと、財布へ移せる", "あなたの財布へ送りました" in P1.post(o1, w1)[2] and not ow(1)["custody"])

    # ---------- 5. 言葉 ----------
    W = {"en": ("Receive this goshuin", "You have received", "Goshuin collected", "Make it an NFT"), "zh": ("领取御朱印", "已领取御朱印", "已收集的御朱印", "制作成 NFT"), "ko": ("고슈인 받기", "고슈인을 받았습니다", "모은 고슈인", "NFT로 만들기")}
    names = r"見本院|絵柄う|見本市|ひとこと|試験株式会社|日本語|Kurage|製品パスポート"; clean = lambda p: re.sub(names, "", body(re.sub(r"<img[^>]*>", "", p)))
    pg = Browser().get(qr(C))[2]; check("言葉: はじめは日本語・4つから選べる", '<html lang="ja">' in pg and all(x in pg for x in ("English", "简体中文", "한국어")) and "御朱印を受け取る" in pg)
    for l, w in W.items():
        L = Browser(); u = qr(C); pg = L.get(u)[2]; hrefs = {k: html.unescape(re.search(r'<a lang="[^"]*"[^>]*href="([^"]*lang=' + k + ')"', pg)[1]) for k in ("en", "zh", "ko", "ja")}; u2 = urllib.parse.urljoin(u, hrefs[l]); pg = L.get(u2)[2]; tag = {"en": "en", "zh": "zh-Hans", "ko": "ko"}[l]; check(f"{l}: 受け取りの画面", f'<html lang="{tag}">' in pg and w[0] in pg); check(f"{l}: 受け取りの画面に日本語の文が残っていない", not JA.search(clean(pg)), JA.findall(clean(pg)))
        _, bk, pg = L.post(u2, {"csrf": csrf(pg), "design": re.search(r'name="design" value="(\d+)"', pg)[1]}); check(f"{l}: 選んだ言葉のまま帳面へ", w[1] in pg and w[2] in pg and w[3] in pg and f'<html lang="{tag}">' in pg); check(f"{l}: 帳面に日本語の文が残っていない", not JA.search(clean(pg)), JA.findall(clean(pg))); e = L.post(bk, {"csrf": csrf(pg), "act": "nft", "got": "9999"})[2] + L.post(bk, {"csrf": "x", "act": "keep"})[2] + L.get(base + "?p=gb&t=zz")[2] + L.get(base + "?p=gs&d=1&w=1&m=0")[2]; check(f"{l}: 断りの文にも日本語が残っていない", not JA.search(clean(e)), JA.findall(clean(e))); pg = nft(L, bk.split("&got")[0])[2]; check(f"{l}: NFT にできる", "NFT #" in pg); mt = json.loads(Browser().get(base + "?p=meta&id=" + str(q("SELECT MAX(token_id) FROM products")[0][0]))[2]); check(f"{l}: NFT の説明は日本語の画面と同じ形", {"trait_type": "絵柄の時期", "value": "いつでも"} in mt["attributes"])
        K = Browser(); pg = K.get(bk.split("&got")[0] + "&lang=" + l)[2]; check(f"{l}: 別のスマホで開く画面も", not JA.search(clean(pg)) and "act\" value=\"keep" in pg); check(f"{l}: 管理と照会の画面は日本語のまま", '<html lang="ja">' in L.get(base)[2] and "照会する" in L.get(base)[2]); pg = L.get(urllib.parse.urljoin(u, hrefs["ja"]))[2]; check(f"{l}: 日本語に戻せる", "御朱印" in pg and '<html lang="ja">' in pg)
    pg = Browser().get(qr(C) + "&lang=xx%22%3E")[2]; check("言葉: 知らない値は日本語になる", '<html lang="ja">' in pg and 'xx"' not in pg)
    if os.environ.get("KP_SHOTS"): shots(os.environ["KP_SHOTS"], qr(C), b4, A, o1, adm, base)

    # ---------- 6. デモ ----------
    D = site("demo", demo=True); dp = free_port(); start(["php", "-S", f"127.0.0.1:{dp}", "-t", D]); b = f"http://127.0.0.1:{dp}/kpassport.php"; wait_http(b); E = Browser(); pg = E.get(b + "?p=temples")[2]; check("デモ: 設定の見本の寺社が1つ", pg.count("見本の社") == 1 and E.get(b + "?p=temples")[2].count("見本の社") == 1); u = b + "?p=temples&id=3"; pg = E.get(u)[2]; check("デモ: 設定が見える・変えられない", "NFT にしない" in pg and "止めています（" in pg and all("変えられません" in E.post(u, {"csrf": csrf(E.get(b + "?p=admin")[2]), "act": a, "name": "x", "hold": "0"})[2] for a in ("edit", "hold")))
    x = json.loads(E.get(DESK(pg) + "&j=1")[2])["u"]; pg = E.get(x)[2]; bk = E.post(x, {"csrf": csrf(pg), "design": re.findall(r'name="design" value="(\d+)"', pg)[0]})[1].split("&got")[0]; pg = re.sub(r'<div class="demo">.*?</div>', "", E.get(bk)[2]); check("デモ: NFT にしない絵柄だけの帳面に説明が出ない", "暗号資産" not in pg and 'value="nft"' not in pg); pg = E.get(x)[2]; E.post(x, {"csrf": csrf(pg), "design": re.search(r'name="design" value="(\d+)"', pg)[1]}); r = nft(E, bk); check("デモ: 譲れない見本を NFT にすると、譲る欄が出ない", "寺社の決まりで" in r[2] and "譲るリンクを作る" not in r[2], T(r[2])[:400])


def shots(out, gs, gb, temple, owner, adm, base):
    from playwright.sync_api import sync_playwright
    os.makedirs(out, exist_ok=True)
    with sync_playwright() as p:
        br = p.chromium.launch(); wide = []
        for l in ("ja", "en", "zh", "ko"):
            c = br.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=2); g = c.new_page()
            for n, u in (("gs", gs), ("gb", gb)): g.goto(u + "&lang=" + l); wide.append(g.evaluate("document.documentElement.scrollWidth")); g.screenshot(path=f"{out}/{n}-{l}.png", full_page=True)
        c = br.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=2); g = c.new_page(); g.goto(base + "?p=admin"); g.fill("#pass", ADMIN); g.click("form button"); g.goto(temple); wide.append(g.evaluate("document.documentElement.scrollWidth")); g.screenshot(path=f"{out}/temple.png", full_page=True)
        check("390px: 横にはみ出さない", max(wide) <= 390, wide); br.close()


if __name__ == "__main__": main()
