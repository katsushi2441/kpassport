"""同じホストの /a/ と /b/ に Kurage 製品パスポートを置き、a の管理画面のセッションを b に持ち込んでも入れないこと・
a の合言葉を変えると入り直しになることを確かめる。
使い方: /usr/bin/python3 test_session.py <リポジトリのパス> <port>"""
import sys, re, shutil, subprocess, time, tempfile, urllib.request, urllib.parse
from pathlib import Path
repo, port = Path(sys.argv[1]), sys.argv[2]
root = Path(tempfile.mkdtemp(prefix='sess_kpassport_', dir=Path(__file__).parent))
for d, pw in (('a', 'pass-a-long-1234567890'), ('b', 'pass-b-long-0987654321')):
    shutil.copytree(repo / 'web', root / d)
    ex = (root / d / 'kpassport_config.php.example').read_text()
    ex = re.sub(r"define\('KP_ADMIN_PASS',\s*'[^']*'\)", f"define('KP_ADMIN_PASS', '{pw}')", ex)
    ex = re.sub(r"define\('KP_SECRET',\s*'[^']*'\)", "define('KP_SECRET', 'x" + d * 40 + "')", ex)
    (root / d / 'kpassport_config.php').write_text(ex)
srv = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(root)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1)
class NoRedir(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None
op = urllib.request.build_opener(NoRedir)
def req(path, cookies, data=None):
    r = urllib.request.Request(f'http://127.0.0.1:{port}/{path}', urllib.parse.urlencode(data).encode() if data else None)
    if cookies: r.add_header('Cookie', '; '.join(f'{k}={v}' for k, v in cookies.items()))
    try: resp = op.open(r)
    except urllib.error.HTTPError as e: resp = e
    for h in resp.headers.get_all('Set-Cookie') or []:
        k, v = h.split(';')[0].split('=', 1); cookies[k] = v
    return resp.read().decode('utf-8', 'replace')
islogin = lambda s: 'name="pass"' in s
try:
    ca = {}
    s = req('a/kpassport.php?p=admin', ca); m = re.search(r'name="csrf" value="([^"]+)"', s)
    req('a/kpassport.php?p=admin', ca, {'pass': 'pass-a-long-1234567890', 'csrf': m.group(1)})
    r1 = not islogin(req('a/kpassport.php?p=admin', ca))
    # a のセッションの番号を、b の名前のクッキーとして持ち込む
    sname, sid = next((k, v) for k, v in ca.items() if k.startswith('kpassport'))
    cb = {}; req('b/kpassport.php?p=admin', cb)
    bname = next(k for k in cb if k.startswith('kpassport'))
    r2 = islogin(req('b/kpassport.php?p=admin', {bname: sid}))
    cfg = root / 'a' / 'kpassport_config.php'; cfg.write_text(cfg.read_text().replace('pass-a-long-1234567890', 'pass-a-changed-5555555555'))
    time.sleep(3)
    r3 = islogin(req('a/kpassport.php?p=admin', ca))
    print(f'kpassport: a に入れた={r1}  a のセッションを b に持ち込むと合言葉の画面={r2}  a の合言葉を変えたら入り直し={r3}')
finally:
    srv.terminate(); srv.wait(); shutil.rmtree(root)
