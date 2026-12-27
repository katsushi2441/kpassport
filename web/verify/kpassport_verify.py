#!/usr/bin/env python3
"""日時の証明書を、発行元のサーバーを使わずに確かめる（Python 3.8 以上・追加の部品なし）。

  python3 kpassport_verify.py 証明書.json [元のファイル] [--rpc https://…] [--offline]

確かめる順番
  1. 指紋   … 元のファイル（または証明書の content の文）の SHA-256 が、証明書の値と同じか
  2. まとめ … 指紋と salt から葉を作り、path の順に計算して、root になるか
  3. チェーン … root から作った番号の keccak256 が、取引 tx の中で契約に記録されているか。そのブロックの日時を出す
--offline は 1 と 2 だけ。--rpc を付けると、好きなチェーンの口（Polygon の公開の RPC など）で読む。
証明するのは「その内容が、その日時までにあったこと」。内容が本当か、だれが作ったかは証明しない。
MIT License / (c) 株式会社エクスブリッジ
"""
import datetime, hashlib, json, re, sys, urllib.request

RPCS = {137: ["https://polygon-bor-rpc.publicnode.com", "https://polygon.drpc.org"], 80002: ["https://polygon-amoy-bor-rpc.publicnode.com"]}
sha = lambda b: hashlib.sha256(b).hexdigest()
HEX = re.compile(r"^[0-9a-f]{64}$")


def keccak256(data):
    """Keccak-256（SHA3-256 とは詰め物が違う。イーサリアム系のチェーンで使う）"""
    M = (1 << 64) - 1; rot = lambda x, n: ((x << n) | (x >> (64 - n))) & M if n else x
    s = [[0] * 5 for _ in range(5)]; rate = 136; p = bytearray(data) + b"\x01"; p += b"\0" * (-len(p) % rate); p[-1] |= 0x80
    for o in range(0, len(p), rate):
        for i in range(rate // 8): s[i % 5][i // 5] ^= int.from_bytes(p[o + 8 * i:o + 8 * i + 8], "little")
        lfsr = 1
        for _ in range(24):
            c = [s[x][0] ^ s[x][1] ^ s[x][2] ^ s[x][3] ^ s[x][4] for x in range(5)]; d = [c[(x + 4) % 5] ^ rot(c[(x + 1) % 5], 1) for x in range(5)]
            s = [[s[x][y] ^ d[x] for y in range(5)] for x in range(5)]
            x, y, cur = 1, 0, s[1][0]
            for t in range(24): x, y = y, (2 * x + 3 * y) % 5; cur, s[x][y] = s[x][y], rot(cur, (t + 1) * (t + 2) // 2 % 64)
            s = [[s[x][y] ^ (~s[(x + 1) % 5][y] & M & s[(x + 2) % 5][y]) for y in range(5)] for x in range(5)]
            for j in range(7):
                if lfsr & 1: s[0][0] ^= 1 << ((1 << j) - 1)
                lfsr = (lfsr << 1) ^ (0x171 if lfsr & 0x80 else 0)
    return b"".join(s[i % 5][i // 5].to_bytes(8, "little") for i in range(4))


def rpc(url, method, params):
    r = urllib.request.Request(url, data=json.dumps({"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).encode(), headers={"Content-Type": "application/json", "User-Agent": "kpassport-verify/1"})
    j = json.loads(urllib.request.urlopen(r, timeout=25).read()); return j.get("result")


class NG(Exception): pass


def verify(cert, file=None, rpcs=None, offline=False, say=print):
    """合っていれば、ブロックの日時（UTC の秒。offline のときは None）を返す。合わなければ NG を投げる"""
    if cert.get("format") != "kurage-timestamp-1": raise NG("この証明書の形は読めません")
    want, salt, root = str(cert["sha256"]), str(cert["salt"]), str(cert["root"])
    if not (HEX.match(want) and HEX.match(root) and re.match(r"^[0-9a-f]{32}$", salt)): raise NG("証明書の値の形が違います")
    if "content" in cert:
        if sha(cert["content"].encode()) != want: raise NG("証明書の文（content）の指紋が合いません。文が書き換えられています")
        say("1. 指紋: 証明書の文と合いました")
        if file is not None:
            try: f = json.loads(cert["content"]).get("file_sha256")
            except ValueError: f = None
            if f is None: say("   この証明書は文だけの記録です。ファイルは比べていません")
            elif sha(file) != f: raise NG("元のファイルの指紋が合いません")
            else: say("   元のファイルの指紋も合いました")
    elif file is None: raise NG("この証明書には、元のファイルが要ります")
    elif sha(file) != want: raise NG("元のファイルの指紋が合いません。別のファイルか、保存し直して変わったファイルです")
    else: say("1. 指紋: 元のファイルと合いました")
    h = sha(b"\x00" + bytes.fromhex(salt) + bytes.fromhex(want))
    for p in cert["path"]:
        if not HEX.match(str(p["hash"])) or p["side"] not in ("left", "right"): raise NG("道筋の形が違います")
        a, b = (p["hash"], h) if p["side"] == "left" else (h, p["hash"]); h = sha(b"\x01" + bytes.fromhex(a) + bytes.fromhex(b))
    if h != root: raise NG("まとめた値（root）になりません")
    say("2. まとめ: 道筋をたどると、まとめた値になりました（" + str(len(cert["path"])) + " 段）")
    if offline: say("3. チェーン: --offline のため確かめていません"); return None
    serial = "0x" + keccak256(b"KP-ANCHOR-1:" + root.encode()).hex(); topic = "0x" + keccak256(b"PassportIssued(uint256,bytes32,address)").hex(); last = None
    for u in rpcs or RPCS.get(int(cert["chain_id"]), []):
        try:
            cid = rpc(u, "eth_chainId", []); r = rpc(u, "eth_getTransactionReceipt", [cert["tx"]]); b = rpc(u, "eth_getBlockByNumber", [r["blockNumber"], False]) if r else None
        except Exception as e: last = e; continue
        if int(cid, 16) != int(cert["chain_id"]): last = "別のチェーンの口です"; continue
        if not r or not b: last = "取引が見つかりません"; continue
        if r["status"] != "0x1": raise NG("その取引は失敗しています")
        if r["blockHash"] != b["hash"]: raise NG("取引とブロックが合いません")
        if not any(l["address"].lower() == cert["contract"].lower() and l["topics"][0] == topic and l["topics"][2] == serial for l in r["logs"]): raise NG("その取引に、このまとめた値の記録がありません")
        t = int(b["timestamp"], 16); jst = datetime.datetime.fromtimestamp(t, datetime.timezone(datetime.timedelta(hours=9)))
        say("3. チェーン: 取引の中に、まとめた値の記録がありました（" + u + "）"); say("   契約の住所 " + cert["contract"] + "　※発行元が公表している住所と同じか、見比べてください")
        say("\nこの内容は、" + jst.strftime("%Y年%m月%d日 %H:%M:%S") + "（日本時間）までにありました。"); return t
    raise NG("チェーンを読めませんでした（" + str(last) + "）。--rpc で別の口を指定してください")


if __name__ == "__main__":
    a = sys.argv[1:]; rp = None
    if "--rpc" in a: i = a.index("--rpc"); rp = [a[i + 1]]; del a[i:i + 2]
    off = "--offline" in a; a = [x for x in a if x != "--offline"]
    if not a: print(__doc__); sys.exit(2)
    try: verify(json.load(open(a[0], encoding="utf-8")), open(a[1], "rb").read() if len(a) > 1 else None, rp, off)
    except (NG, KeyError, TypeError, ValueError) as e: print("\n合いません: " + str(e)); sys.exit(1)
