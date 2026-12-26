<?php
/**
 * Kurage 製品パスポート（kpassport）
 *
 * 製品1個ごとに1つの NFT を発行し、その製品の「持ち主」と「本物の登録」を証明する。
 *   外の QR（照会）  : ?p=v&s=<製造番号>&c=<照合の記号>  … 誰でも、本物の登録があるか・持ち主がいるかを見られる。読み取りの記録が残る
 *   中の QR（受け取り）: ?p=claim&s=<製造番号>&k=<受け取りの鍵> … 買った人が持ち主として登録する（箱の中・封の下に入れる）
 *   持ち主のページ   : ?p=o&t=<持ち主の鍵> … 譲る（引き継ぎのリンクを作る）・自分の財布へ NFT を移す
 *   管理             : ?p=admin … 製品の登録（1件・CSV）・NFT の発行・ラベルの印刷
 *   NFT の説明       : ?p=meta&id=<NFT の番号>（契約の tokenURI はここを指す）
 *
 * NFT の発行・移動・持ち主の照会は、秘密鍵を持つ「発行の窓口」（signer/signer.mjs）に頼む。
 * このファイル（レンタルサーバー）には秘密鍵を置かない。
 *
 * 置くもの: kpassport.php / kpassport_config.php / lib/ / kpassport-mascot.png
 * データ : kpassport_data/（SQLite。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・curl
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
if (is_file(__DIR__ . '/kpassport_config.php')) require __DIR__ . '/kpassport_config.php';
function kp_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kp_def('KP_ORG_NAME', 'サンプル株式会社');          // 画面の上に出す、製品を出す会社の名前
kp_def('KP_ADMIN_PASS', '');                        // 管理画面の合言葉（空のままでは管理画面に入れない）
kp_def('KP_SECRET', '');                            // 照合の記号を作る秘密の文字列（32文字以上・変えると印刷済みの QR からの照会が「手入力」扱いになる）
kp_def('KP_DATA_DIR', __DIR__ . '/kpassport_data');
kp_def('KP_SIGNER_URL', '');                        // 発行の窓口（例 https://example.com/kpassport-signer）
kp_def('KP_SIGNER_TOKEN', '');                      // 発行の窓口の合言葉
kp_def('KP_CHAIN_ID', 80002);                       // 80002 = Polygon Amoy（試験用）/ 137 = Polygon
kp_def('KP_CONTRACT', '');                          // NFT の契約の住所
kp_def('KP_EXPLORER', 'https://amoy.polygonscan.com'); // ブロックチェーンの記録を見るサイト（Polygon 本番は https://polygonscan.com）
kp_def('KP_DEMO', false);                           // デモ（だれでも見本の製品を出荷できる。発行の数に上限）
kp_def('KP_DEMO_DAILY', 3);                         // デモで1つの接続元が1日に出荷できる数
kp_def('KP_DEMO_DAILY_TOTAL', 20);                  // デモで全体が1日に出荷できる数（ガス代の上限）
kp_def('KP_WARN_PLACES', 3);                        // 30日のうちに、この数以上の別々の場所で照会されたら注意を出す
kp_def('KP_BRAND_COLOR', '#0a7fa0');
kp_def('KP_PRODUCT_LABEL', '製品');                 // 画面での呼び方（例「バッグ」「化粧品」「機器」）
kp_def('KP_NFT_NAME', 'Kurage 製品パスポート');         // NFT の説明（tokenURI）の名前の頭

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kp_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kp_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kpassport.php'), '?'); }
function kp_origin(): string { return (kp_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'); }
function kp_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kp_self() . ($q ? '?' . http_build_query($q) : ''); }
function kp_abs(string $p = '', array $q = array()): string { return kp_origin() . kp_u($p, $q); }
function kp_cookie_path(): string { return rtrim(str_replace('\\', '/', dirname(kp_self())), '/') . '/'; }
function kp_now(): string { return date('Y-m-d H:i:s'); }
function kp_norm(string $s): string { return trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $s)); }
function kp_rand(int $bytes = 16): string { return bin2hex(random_bytes($bytes)); }
/** 照合の記号（外の QR に入れる）。QR から開いた照会と、番号を手で入れた照会を見分ける（手入力のときは注意を添える）。
 *  KP_SECRET が短い・空のときは記号を作らない（公開のソースから記号を作られないように）。 */
function kp_secret_ok(): bool { return strlen((string)KP_SECRET) >= 32; }
function kp_check(string $serial): string { return kp_secret_ok() ? substr(hash_hmac('sha256', 'v|' . $serial, (string)KP_SECRET), 0, 10) : 'unset'; }
/** 接続元の場所のおおよそ（IPv4 は上3つ、IPv6 は上4つ）。個人を特定しないよう、そのままの IP は残さない。 */
function kp_net(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (strpos($ip, ':') !== false) return implode(':', array_slice(explode(':', $ip), 0, 4)) . '::/64';
    $p = explode('.', $ip); return count($p) === 4 ? "{$p[0]}.{$p[1]}.{$p[2]}.0/24" : 'unknown';
}
function kp_short_addr(string $a): string { return strlen($a) > 12 ? substr($a, 0, 6) . '…' . substr($a, -4) : $a; }

function kp_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    if (!is_dir(KP_DATA_DIR)) mkdir(KP_DATA_DIR, 0700, true);
    if (!is_file(KP_DATA_DIR . '/.htaccess')) @file_put_contents(KP_DATA_DIR . '/.htaccess', "Require all denied\n");
    $db = new PDO('sqlite:' . KP_DATA_DIR . '/kpassport.sqlite', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON');
    $db->exec('CREATE TABLE IF NOT EXISTS products (
        id INTEGER PRIMARY KEY, serial TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT "", lot TEXT NOT NULL DEFAULT "", note TEXT NOT NULL DEFAULT "",
        claim_key TEXT NOT NULL, token_id INTEGER, issue_tx TEXT, issued_at TEXT, chain_owner TEXT, chain_checked_at TEXT,
        demo_by TEXT NOT NULL DEFAULT "", created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS owners (
        id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products(id), token TEXT NOT NULL UNIQUE, label TEXT NOT NULL DEFAULT "",
        email TEXT NOT NULL DEFAULT "", wallet TEXT NOT NULL DEFAULT "", active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, ended_at TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS offers (code TEXT PRIMARY KEY, product_id INTEGER NOT NULL, owner_id INTEGER NOT NULL, created_at TEXT NOT NULL, used_at TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, at TEXT NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL DEFAULT "", tx TEXT NOT NULL DEFAULT "")');
    $db->exec('CREATE TABLE IF NOT EXISTS scans (id INTEGER PRIMARY KEY, product_id INTEGER, serial TEXT NOT NULL, at TEXT NOT NULL, net TEXT NOT NULL, result TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS demo_issues (net TEXT NOT NULL, day TEXT NOT NULL, n INTEGER NOT NULL, PRIMARY KEY (net, day))');
    $db->exec('CREATE INDEX IF NOT EXISTS scans_p ON scans(product_id, at)');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS owners_active ON owners(product_id) WHERE active = 1');
    return $db;
}
function kp_product(string $serial): ?array { $s = kp_db()->prepare('SELECT * FROM products WHERE serial = ?'); $s->execute(array($serial)); return $s->fetch() ?: null; }
function kp_product_id(int $id): ?array { $s = kp_db()->prepare('SELECT * FROM products WHERE id = ?'); $s->execute(array($id)); return $s->fetch() ?: null; }
function kp_owner_of(int $pid): ?array { $s = kp_db()->prepare('SELECT * FROM owners WHERE product_id = ? AND active = 1'); $s->execute(array($pid)); return $s->fetch() ?: null; }
function kp_event(int $pid, string $kind, string $detail = '', string $tx = ''): void
{
    kp_db()->prepare('INSERT INTO events (product_id, at, kind, detail, tx) VALUES (?,?,?,?,?)')->execute(array($pid, kp_now(), $kind, $detail, $tx));
}

/* ================= 発行の窓口（signer） ================= */
function kp_signer(string $method, string $path, ?array $body = null): array
{
    if (KP_SIGNER_URL === '' || KP_SIGNER_TOKEN === '') return array('_code' => 0, 'error' => '発行の窓口が設定されていない');
    $ch = curl_init(rtrim(KP_SIGNER_URL, '/') . $path);
    $hd = array('Authorization: Bearer ' . KP_SIGNER_TOKEN, 'Accept: application/json');
    if ($body !== null) { $hd[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    curl_setopt_array($ch, array(CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hd, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 10));
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return (is_array($j) ? $j : array('error' => '発行の窓口から答えが無い')) + array('_code' => $code);
}
/** NFT を発行する（預かりの財布へ）。発行済みなら何もしない。 */
function kp_issue(array $p): array
{
    if ($p['token_id'] !== null) return array('ok' => true, 'token_id' => (int)$p['token_id']);
    $r = kp_signer('POST', '/issue', array('serial' => $p['serial']));
    if (($r['_code'] ?? 0) !== 200 || !isset($r['tokenId'])) return array('ok' => false, 'error' => (string)($r['error'] ?? '発行できなかった') . (isset($r['detail']) ? '：' . $r['detail'] : ''));
    kp_db()->prepare('UPDATE products SET token_id = ?, issue_tx = ?, issued_at = ?, chain_owner = ?, chain_checked_at = ? WHERE id = ?')
        ->execute(array((int)$r['tokenId'], (string)($r['txHash'] ?? ''), kp_now(), (string)$r['to'], kp_now(), $p['id']));
    kp_event((int)$p['id'], 'issued', 'NFT #' . $r['tokenId'] . ' を発行（' . KP_ORG_NAME . ' が預かり）', (string)($r['txHash'] ?? ''));
    return array('ok' => true, 'token_id' => (int)$r['tokenId']);
}
/** チェーン上のいまの持ち主（1分は覚えておく）。返り値: array('owner'=>住所,'custody'=>bool) か null */
function kp_chain_owner(array $p, bool $fresh = false): ?array
{
    if ($p['token_id'] === null) return null;
    if (!$fresh && $p['chain_owner'] && $p['chain_checked_at'] && strtotime((string)$p['chain_checked_at']) > time() - 60) {
        return array('owner' => (string)$p['chain_owner'], 'custody' => kp_owner_wallet_is_custody((string)$p['chain_owner'], $p));
    }
    $r = kp_signer('GET', '/owner/' . (int)$p['token_id']);
    if (($r['_code'] ?? 0) !== 200) return $p['chain_owner'] ? array('owner' => (string)$p['chain_owner'], 'custody' => kp_owner_wallet_is_custody((string)$p['chain_owner'], $p), 'stale' => true) : null;
    kp_db()->prepare('UPDATE products SET chain_owner = ?, chain_checked_at = ? WHERE id = ?')->execute(array((string)$r['owner'], kp_now(), $p['id']));
    kp_remember_custody(!empty($r['custody']) ? (string)$r['owner'] : '');
    return array('owner' => (string)$r['owner'], 'custody' => !empty($r['custody']));
}
/** 預かりの財布の住所を覚えておく（発行のときの持ち主と同じ）。 */
function kp_remember_custody(string $addr): void { if ($addr !== '') @file_put_contents(KP_DATA_DIR . '/custody.txt', strtolower($addr)); }
function kp_owner_wallet_is_custody(string $addr, array $p): bool
{
    $c = is_file(KP_DATA_DIR . '/custody.txt') ? trim((string)file_get_contents(KP_DATA_DIR . '/custody.txt')) : '';
    if ($c === '') { $s = kp_db()->prepare("SELECT chain_owner FROM products WHERE token_id IS NOT NULL ORDER BY id LIMIT 1"); $s->execute(); $c = strtolower((string)$s->fetchColumn()); }
    return $c !== '' && strtolower($addr) === $c;
}

/* ================= 照会の記録（コピーの見張り） ================= */
function kp_log_scan(?array $p, string $serial, string $result): void
{
    kp_db()->prepare('INSERT INTO scans (product_id, serial, at, net, result) VALUES (?,?,?,?,?)')->execute(array($p['id'] ?? null, mb_substr($serial, 0, 128), kp_now(), kp_net(), $result));
}
/** 30日の照会の数と、別々の場所の数。 */
function kp_scan_stats(int $pid): array
{
    $s = kp_db()->prepare("SELECT COUNT(*) n, COUNT(DISTINCT net) places, MAX(at) last FROM scans WHERE product_id = ? AND at >= ?");
    $s->execute(array($pid, date('Y-m-d H:i:s', time() - 86400 * 30)));
    $r = $s->fetch(); return array('n' => (int)$r['n'], 'places' => (int)$r['places'], 'last' => (string)($r['last'] ?? ''));
}

/* ================= 画面の共通部品 ================= */
function kp_head(string $title, string $desc = '', bool $index = false): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    if (!$index) header('X-Robots-Tag: noindex');
    $c = h(KP_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . ($index ? '' : '<meta name="robots" content="noindex">') . ($desc !== '' ? '<meta name="description" content="' . h($desc) . '">' : '')
       . '<meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#075f78;--ink:#12202f;--mut:#5d6b7a;--line:#dbe5e9;--paper:#f4f8f9;--ng:#c62828;--warn:#b26a00;--ok:#0a8f5b}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%;height:auto}.wrap{max-width:860px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:17px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:20px;margin:2px 0 8px;line-height:1.4}h2{font-size:16.5px;margin:0 0 8px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:14px;padding:13px 20px;font-size:16px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.big{width:100%;font-size:18px;padding:16px 12px}.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #b9c7d2}.btn.sm{font-size:13.5px;padding:7px 13px;border-radius:10px;white-space:nowrap;flex:0 0 auto}'
       . '.res{text-align:center;border-radius:18px;padding:20px 12px;color:#fff;margin:12px 0}.res b{display:block;font-size:30px;line-height:1.3}.res .c{font-size:15px;font-weight:700;word-break:break-all;opacity:.95}.res.yes{background:var(--ok)}.res.no{background:var(--ng)}.res.warn{background:var(--warn)}'
       . '.kv{display:grid;grid-template-columns:8.5em minmax(0,1fr);gap:4px 10px;font-size:14.5px}.kv dt{color:var(--mut)}.kv dd{margin:0;word-break:break-all}'
       . 'input[type=text],input[type=email],input[type=password],textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:10px 12px;background:#fff;color:var(--ink)}textarea{min-height:90px}'
       . 'label.f{display:block;font-size:13.5px;font-weight:800;margin:10px 0 4px}.row{display:grid;gap:10px;margin-top:12px}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:8px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#f1f6f7;white-space:nowrap}'
       . '.tag{display:inline-block;border-radius:99px;padding:1px 10px;font-size:12px;font-weight:800;color:#fff;white-space:nowrap;background:var(--mut)}.tag.ok{background:var(--ok)}.tag.warn{background:var(--warn)}.tag.ng{background:var(--ng)}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f6ee;border:1px solid #9ed3b6;color:#0a5c3b;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.warn-msg{background:#fff4e0;border:1px solid #f0c27a;color:#7a4a00;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.qrs{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}.qrs>div{background:#fff;border:1.5px solid #333;border-radius:12px;padding:12px;text-align:center;min-width:0}.qrs .inner{border-style:dashed}.qrs svg{width:100%;max-width:190px;height:auto}.qrs b{display:block;font-size:13.5px}.qrs small{display:block;font-size:11.5px;color:var(--mut);word-break:break-all}'
       . 'ol.tl{list-style:none;margin:0;padding:0}ol.tl li{border-left:3px solid var(--line);padding:2px 0 10px 12px;position:relative;font-size:14px}ol.tl li:before{content:"";position:absolute;left:-7px;top:8px;width:11px;height:11px;border-radius:50%;background:var(--b)}ol.tl small{display:block;color:var(--mut);font-size:12px}'
       . '[hidden]{display:none!important}code{background:#eef3f5;border-radius:6px;padding:1px 5px;font-size:.92em;word-break:break-all}'
       . 'footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:520px){nav.tabs{margin-left:0;width:100%}.kv{grid-template-columns:minmax(0,1fr)}.kv dt{font-size:12.5px;margin-top:4px}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff}.card{border:0;padding:0}.qrs>div{break-inside:avoid}}'
       . '</style></head><body>';
}
function kp_top(string $on = ''): void
{
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kp_u()) . '"><img src="kpassport-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage 製品パスポート<small>' . h(KP_ORG_NAME) . '</small></span></a><nav class="tabs">';
    foreach (array('' => '照会する', 'admin' => KP_DEMO ? '出荷（デモ）' : '管理') as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kp_u($p)) . '">' . h($t) . '</a>';
    echo '</nav></div></header><div class="wrap">';
    if (KP_DEMO) echo '<div class="demo">これはデモです。NFT は' . h(kp_chain_name()) . 'に本当に発行します' . ((int)KP_CHAIN_ID === 137 ? '（手数料は当社持ち・見本の製品なので実在の製品の証明ではありません）' : '（お金はかかりません）') . '。</div>';
}
function kp_foot(): void
{
    echo '</div><footer>Kurage 製品パスポート';
    if (KP_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kpassport-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kp_share(): string
{
    $u = rtrim(dirname(kp_abs()), '/') . '/'; $t = '【Kurage 製品パスポート】製品1個ごとに NFT を発行して、持ち主と本物の登録を証明するシステムのデモ。箱の QR を読むと、本物の登録・持ち主・譲った記録がわかります。';
    return '<p class="noprint" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 12px"><a class="btn sm" style="background:#12202f" target="_blank" rel="noopener" href="https://x.com/intent/post?' . h(http_build_query(array('text' => $t, 'url' => $u . '#ref=x-share-kpassport'))) . '">𝕏 Xで共有</a>'
         . '<button class="btn sm gray" type="button" id="kp-cp" data-copy="' . h($t . "\n" . $u . '#ref=copy-kpassport') . '">紹介文とURLをコピー</button><span id="kp-cpok" class="mut" hidden>コピーしました</span></p>'
         . '<script>document.getElementById("kp-cp").onclick=function(){var t=this.dataset.copy,ok=document.getElementById("kp-cpok");function d(){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(d)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();d()}};</script>';
}
function kp_csrf(): string { if (empty($_SESSION['kp_csrf'])) $_SESSION['kp_csrf'] = kp_rand(); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kp_csrf']) . '">'; }
function kp_csrf_ok(): bool { return isset($_SESSION['kp_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kp_csrf'], (string)$_POST['csrf']); }
// ログインの印は、置いたフォルダと合言葉から作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function kp_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)KP_ADMIN_PASS); }
function kp_is_admin(): bool { return KP_DEMO || (KP_ADMIN_PASS !== '' && isset($_SESSION['kp_admin']) && hash_equals(kp_fp(), (string)$_SESSION['kp_admin'])); }
function kp_chain_name(): string { return array(137 => 'Polygon', 80002 => 'Polygon の試験用のチェーン（Amoy）', 31337 => '手元の試験用のチェーン')[(int)KP_CHAIN_ID] ?? 'ブロックチェーン'; }
function kp_tx_link(string $tx): string { return $tx !== '' ? '<a href="' . h(KP_EXPLORER . '/tx/' . $tx) . '" target="_blank" rel="noopener">記録</a>' : ''; }
function kp_nft_link(array $p): string
{
    if ($p['token_id'] === null) return '<span class="mut">まだ発行していません</span>';
    $u = KP_CONTRACT !== '' ? KP_EXPLORER . '/nft/' . KP_CONTRACT . '/' . (int)$p['token_id'] : '';
    return 'NFT #' . (int)$p['token_id'] . ($u ? '（<a href="' . h($u) . '" target="_blank" rel="noopener">ブロックチェーンで見る</a>）' : '');
}
function kp_qr_script(): string
{
    return '<script src="lib/qrcode.min.js"></script><script>document.querySelectorAll("[data-qr]").forEach(function(el){var q=qrcode(0,"M");q.addData(el.dataset.qr);q.make();el.innerHTML=q.createSvgTag({cellSize:4,margin:2})});</script>';
}
function kp_verify_url(array $p): string { return kp_abs('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial']))); }
/* NFT の説明（だれでも読める）に載せる照会の URL。照合の記号を入れない（入れると、説明を順に読むだけで QR と同じ照会の URL を集められる） */
function kp_public_verify_url(array $p): string { return kp_abs('v', array('s' => $p['serial'])); }
function kp_claim_url(array $p): string { return kp_abs('claim', array('s' => $p['serial'], 'k' => $p['claim_key'])); }
function kp_event_label(string $k): string
{
    return array('issued' => '発行', 'claimed' => '持ち主の登録', 'handed' => '譲渡', 'to_wallet' => '財布へ移動', 'offer' => '譲るリンクを作成', 'warn' => '注意')[$k] ?? $k;
}

/* ================= 入口 ================= */
ob_start();
session_name('kpassport_' . substr(hash('sha256', __DIR__), 0, 12)); session_set_cookie_params(array('path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); session_start();
$p = (string)($_GET['p'] ?? '');
switch ($p) {
    case 'v': kp_page_verify(); break;
    case 'claim': kp_page_claim(); break;
    case 'o': kp_page_owner(); break;
    case 'take': kp_page_take(); break;
    case 'meta': kp_page_meta(); break;
    case 'admin': kp_is_admin() ? kp_page_admin() : kp_page_login(); break;
    case 'labels': kp_is_admin() ? kp_page_labels() : kp_page_login(); break;
    case 'logout': $_SESSION = array(); header('Location: ' . kp_u()); break;
    default: kp_page_home();
}

/* ================= 画面 ================= */
function kp_page_home(): void
{
    kp_head('Kurage 製品パスポート｜製品1個ごとの NFT で持ち主と本物の登録を証明', '製品1個ごとに NFT を発行し、箱の QR から本物の登録・持ち主・譲渡の記録を確かめられるシステム。財布の無いお客様は会社が預かり、中古の譲渡も記録します。', (bool)KP_DEMO); kp_top('');
    echo '<div class="card"><h1>' . h(KP_PRODUCT_LABEL) . 'の QR を読んで、本物の登録と持ち主を確かめます</h1>'
       . '<p>箱やタグの QR コードをスマホのカメラで読むと、この画面の照会のページが開きます。本物として登録された' . h(KP_PRODUCT_LABEL) . 'か、持ち主がいるか、これまでの譲渡の記録を見られます。</p>'
       . '<p class="mut">' . h(KP_PRODUCT_LABEL) . 'ごとに1つの NFT（ブロックチェーン上の証明書）があります。発行と財布への移動はブロックチェーンに残り、書き換えられません。NFT を会社が預かっているあいだの持ち主の登録と譲渡は、会社のシステムに記録します。QR だけを写した偽物は、照会の記録と持ち主の記録が合わないので見分けやすくなります。</p>'
       . '<form method="get" class="row"><input type="hidden" name="p" value="v"><label class="f" for="s">製造番号で照会する（QR が読めないとき）</label><input type="text" id="s" name="s" autocomplete="off" placeholder="例: KP-2026-000001"><button class="btn">照会する</button></form></div>';
    if (KP_DEMO) {
        echo kp_share();
        echo '<div class="card"><h2>デモの流れ</h2><ol style="margin:0;padding-left:1.3em"><li>「出荷（デモ）」で見本の' . h(KP_PRODUCT_LABEL) . 'を出荷すると、NFT を1つ' . h(kp_chain_name()) . 'に発行します。</li><li>外の QR（照会）をスマホで読むと、本物の登録が見られます。</li><li>中の QR（受け取り）を読むと、あなたが持ち主として登録されます。</li><li>持ち主のページで「譲る」を押すと、次の持ち主へ引き継ぐリンクができます。MetaMask などの財布があれば、NFT を自分の財布へ移せます。</li></ol>'
           . '<p style="margin-top:10px"><a class="btn" href="' . h(kp_u('admin')) . '">見本の' . h(KP_PRODUCT_LABEL) . 'を出荷する</a></p></div>';
    }
    kp_foot();
}

function kp_page_verify(): void
{
    $serial = kp_norm((string)($_GET['s'] ?? ''));
    $c = (string)($_GET['c'] ?? '');
    $p = $serial !== '' ? kp_product($serial) : null;
    $coded = $p && kp_secret_ok() && hash_equals(kp_check($serial), $c);
    kp_log_scan($p, $serial, !$p ? 'unknown' : ($coded ? 'qr' : 'typed'));
    kp_head('照会｜Kurage 製品パスポート'); kp_top('');
    if (!$p) {
        echo '<div class="res no"><b>登録がありません</b><div class="c">' . h($serial) . '</div></div>'
           . '<div class="card"><p>この製造番号は、' . h(KP_ORG_NAME) . ' の本物の登録にありません。番号の読み間違い・打ち間違いでなければ、本物ではないおそれがあります。</p><p class="mut">お買い求めのお店か、' . h(KP_ORG_NAME) . ' にお問い合わせください。</p></div>';
        kp_foot(); return;
    }
    $st = kp_scan_stats((int)$p['id']);
    $owner = kp_owner_of((int)$p['id']);
    $chain = kp_chain_owner($p);
    $warn = $st['places'] >= KP_WARN_PLACES;
    if ($warn) {
        $s = kp_db()->prepare("SELECT COUNT(*) FROM events WHERE product_id = ? AND kind = 'warn' AND at >= ?"); $s->execute(array($p['id'], date('Y-m-d H:i:s', time() - 86400)));
        if (!(int)$s->fetchColumn()) kp_event((int)$p['id'], 'warn', '30日のうちに ' . $st['places'] . ' か所から照会');
    }
    $cls = $warn ? 'warn' : 'yes';
    echo '<div class="res ' . $cls . '"><b>' . ($warn ? '本物の登録あり（注意）' : '本物の登録があります') . '</b><div class="c">' . h($p['serial']) . '</div></div>';
    if ($warn) echo '<div class="warn-msg">この番号は、この30日のうちに <b>' . $st['places'] . ' か所</b>の別々の場所から照会されています。QR コードが写されて、偽物に使われているおそれがあります。お手元の' . h(KP_PRODUCT_LABEL) . 'の持ち主の記録と合っているか確かめてください。</div>';
    if (!$coded) echo '<div class="warn-msg">番号を手で入れて照会しました。QR から開いたときだけ付く照合の記号がないため、箱やタグの QR を読んで照会し直すと確実です。</div>';
    echo '<div class="card"><dl class="kv"><dt>' . h(KP_PRODUCT_LABEL) . '</dt><dd>' . h($p['name'] !== '' ? $p['name'] : '（名前の登録なし）') . '</dd>'
       . ($p['lot'] !== '' ? '<dt>ロット</dt><dd>' . h($p['lot']) . '</dd>' : '')
       . '<dt>出荷した会社</dt><dd>' . h(KP_ORG_NAME) . '</dd><dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd><dt>持ち主</dt><dd>' . kp_owner_text($p, $owner, $chain) . '</dd>'
       . '<dt>照会の回数</dt><dd>30日で ' . $st['n'] . ' 回（' . $st['places'] . ' か所から）</dd></dl></div>';
    kp_timeline($p);
    echo '<div class="card"><h2>' . h(KP_PRODUCT_LABEL) . 'を買った方へ</h2><p class="mut">持ち主として登録するには、箱の中（封の下）にある「受け取り」の QR を読んでください。外の QR では登録できません。</p></div>';
    kp_foot();
}
function kp_owner_text(array $p, ?array $owner, ?array $chain): string
{
    if ($chain && !$chain['custody']) return '<span class="tag ok">持ち主の財布にあります</span> <code>' . h(kp_short_addr($chain['owner'])) . '</code>';
    if ($owner) return '<span class="tag ok">持ち主が登録済み</span> ' . h($owner['label'] !== '' ? mb_substr($owner['label'], 0, 1) . '＊＊ さん' : '') . '<span class="mut">（' . h(substr((string)$owner['created_at'], 0, 10)) . ' から・NFT は ' . h(KP_ORG_NAME) . ' が預かり）</span>';
    return $p['token_id'] === null ? '<span class="tag">証明書の発行前</span>' : '<span class="tag">まだ持ち主の登録はありません</span>';
}
function kp_timeline(array $p): void
{
    $s = kp_db()->prepare('SELECT * FROM events WHERE product_id = ? ORDER BY id'); $s->execute(array($p['id']));
    $rows = $s->fetchAll();
    if (!$rows) return;
    echo '<div class="card"><h2>これまでの記録</h2><ol class="tl">';
    foreach ($rows as $r) echo '<li><b>' . h(kp_event_label((string)$r['kind'])) . '</b> ' . h((string)$r['detail']) . ' ' . kp_tx_link((string)$r['tx']) . '<small>' . h(substr((string)$r['at'], 0, 16)) . '</small></li>';
    echo '</ol></div>';
}

function kp_page_claim(): void
{
    $serial = kp_norm((string)($_GET['s'] ?? '')); $k = (string)($_GET['k'] ?? '');
    $p = $serial !== '' ? kp_product($serial) : null;
    kp_head('持ち主の登録｜Kurage 製品パスポート'); kp_top('');
    if (!$p || !hash_equals((string)$p['claim_key'], $k)) {
        echo '<div class="res no"><b>この受け取りの QR は使えません</b></div><div class="card"><p>受け取りの QR の内容が登録と合いません。QR が写されたものか、別の製品のものかもしれません。</p></div>'; kp_foot(); return;
    }
    $owner = kp_owner_of((int)$p['id']); $chain = kp_chain_owner($p);
    if ($owner || ($chain && !$chain['custody'])) {
        $mine = $owner && isset($_COOKIE['kp_o_' . $p['id']]) && hash_equals((string)$owner['token'], (string)$_COOKIE['kp_o_' . $p['id']]);
        if ($mine) { header('Location: ' . kp_u('o', array('t' => $owner['token']))); exit; }
        echo '<div class="res warn"><b>すでに持ち主がいます</b><div class="c">' . h($p['serial']) . '</div></div>'
           . '<div class="card"><p>この' . h(KP_PRODUCT_LABEL) . 'には、すでに持ち主の登録があります。中古でお求めになった場合は、前の持ち主から「譲るリンク」を受け取ってください。</p><p class="mut">新品でお求めになったのにこの表示が出た場合は、受け取りの QR が写されて使われたおそれがあります。お買い求めのお店か ' . h(KP_ORG_NAME) . ' にお問い合わせください。</p></div>';
        kp_foot(); return;
    }
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        else {
            $label = trim(mb_substr(kp_norm((string)($_POST['label'] ?? '')), 0, 30));
            $email = trim(mb_substr(kp_norm((string)($_POST['email'] ?? '')), 0, 120));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'メールアドレスの形が違います。';
            elseif ($p['token_id'] === null && !($r = kp_issue($p))['ok']) $err = '証明書の発行ができませんでした（' . $r['error'] . '）。時間をおいてお試しください。';
            else {
                $t = kp_rand(20);
                try {
                    kp_db()->prepare('INSERT INTO owners (product_id, token, label, email, created_at) VALUES (?,?,?,?,?)')->execute(array($p['id'], $t, $label, $email, kp_now()));
                } catch (PDOException $e) { header('Location: ' . kp_u('claim', array('s' => $serial, 'k' => $k))); exit; }
                kp_event((int)$p['id'], 'claimed', '最初の持ち主が登録');
                setcookie('kp_o_' . $p['id'], $t, array('expires' => time() + 86400 * 365 * 5, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax'));
                header('Location: ' . kp_u('o', array('t' => $t, 'new' => 1))); exit;
            }
        }
    }
    echo '<div class="res yes"><b>本物の登録があります</b><div class="c">' . h($p['serial']) . '</div></div>'
       . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<div class="card"><h1>持ち主として登録する</h1><p>' . h($p['name']) . ' の持ち主として、あなたを登録します。登録すると、この' . h(KP_PRODUCT_LABEL) . 'の証明書（NFT）の持ち主になり、照会のページに「持ち主が登録済み」と出ます。</p>'
       . '<p class="mut">NFT は、あなたが財布（MetaMask など）を作るまで ' . h(KP_ORG_NAME) . ' が預かります。財布がなくても、持ち主のページから譲ることができます。</p>'
       . '<form method="post">' . kp_csrf() . '<label class="f" for="label">お名前（ニックネームで可・照会のページには頭の1文字だけ出ます）</label><input type="text" id="label" name="label" maxlength="30">'
       . '<label class="f" for="email">メールアドレス（任意・持ち主のページの URL をなくしたときの連絡用）</label><input type="email" id="email" name="email" maxlength="120" autocomplete="email">'
       . '<div class="row"><button class="btn big">持ち主として登録する</button></div></form></div>';
    kp_foot();
}

function kp_owner_by_token(string $t): ?array
{
    if (!preg_match('/^[a-f0-9]{40}$/', $t)) return null;
    $s = kp_db()->prepare('SELECT * FROM owners WHERE token = ?'); $s->execute(array($t)); return $s->fetch() ?: null;
}
function kp_page_owner(): void
{
    $t = (string)($_GET['t'] ?? ''); $o = kp_owner_by_token($t);
    kp_head('持ち主のページ｜Kurage 製品パスポート'); kp_top('');
    if (!$o) { echo '<div class="err">このリンクは使えません。</div>'; kp_foot(); return; }
    $p = kp_product_id((int)$o['product_id']);
    if (!(int)$o['active']) { echo '<div class="res warn"><b>この' . h(KP_PRODUCT_LABEL) . 'は譲渡済みです</b></div><div class="card"><p>' . h(substr((string)$o['ended_at'], 0, 10)) . ' に次の持ち主へ譲りました。このリンクではもう操作できません。</p><p><a href="' . h(kp_u('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial'])))) . '">照会のページを見る</a></p></div>'; kp_foot(); return; }
    $msg = ''; $err = '';
    $chain = kp_chain_owner($p, true);
    // 財布へ移したあと、財布どうしで別の住所へ送られていたら、この持ち主の登録はもう NFT を持っていない
    $moved = $chain && !$chain['custody'] && (string)$o['wallet'] !== '' && strtolower((string)$chain['owner']) !== strtolower((string)$o['wallet']);
    if ($moved) {
        echo '<div class="res warn"><b>NFT は別の財布へ移っています</b></div><div class="card"><p>あなたが受け取った財布 <code>' . h(kp_short_addr((string)$o['wallet'])) . '</code> から、NFT が別の財布 <code>' . h(kp_short_addr((string)$chain['owner'])) . '</code> へ送られています。財布どうしで譲った場合は、新しい持ち主の財布が証明になります。</p><p><a href="' . h(kp_u('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial'])))) . '">照会のページを見る</a></p></div>';
        kp_foot(); return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (($_POST['act'] ?? '') === 'offer') {
            if ($chain && !$chain['custody']) $err = 'NFT はあなたの財布にあります。譲るときは、財布から相手の財布へ NFT を送ってください。';
            else {
                kp_db()->prepare('UPDATE offers SET used_at = ? WHERE owner_id = ? AND used_at IS NULL')->execute(array('取り消し ' . kp_now(), $o['id']));
                $code = kp_rand(16);
                kp_db()->prepare('INSERT INTO offers (code, product_id, owner_id, created_at) VALUES (?,?,?,?)')->execute(array($code, $p['id'], $o['id'], kp_now()));
                kp_event((int)$p['id'], 'offer', '持ち主が譲るリンクを作成');
                $_SESSION['kp_offer_' . $o['id']] = $code;
                $msg = '譲るリンクを作りました。下のリンク（または QR）を次の持ち主に渡してください。1回だけ使えます。';
            }
        } elseif (($_POST['act'] ?? '') === 'wallet') {
            $addr = trim((string)($_POST['address'] ?? '')); $sig = trim((string)($_POST['signature'] ?? '')); $nonce = (string)($_SESSION['kp_nonce_' . $o['id']] ?? '');
            $message = kp_wallet_message($p, $addr, $nonce);
            if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $addr) || $nonce === '') $err = '財布の住所が読めませんでした。';
            elseif (!$chain || !$chain['custody']) $err = 'NFT は預かり中ではありません。';
            else {
                $v = kp_signer('POST', '/verify', array('address' => $addr, 'message' => $message, 'signature' => $sig));
                if (empty($v['ok'])) $err = '財布の署名を確かめられませんでした。もう一度「財布をつなぐ」からお試しください。';
                else {
                    $r = kp_signer('POST', '/transfer', array('tokenId' => (string)$p['token_id'], 'to' => $addr, 'message' => $message, 'signature' => $sig));
                    if (($r['_code'] ?? 0) !== 200) $err = 'NFT を送れませんでした（' . ($r['error'] ?? '') . '）。';
                    else {
                        unset($_SESSION['kp_nonce_' . $o['id']]);
                        kp_db()->prepare('UPDATE owners SET wallet = ? WHERE id = ?')->execute(array($addr, $o['id']));
                        kp_db()->prepare('UPDATE offers SET used_at = ? WHERE owner_id = ? AND used_at IS NULL')->execute(array('取り消し（財布へ移した） ' . kp_now(), $o['id']));
                        kp_db()->prepare('UPDATE products SET chain_owner = ?, chain_checked_at = ? WHERE id = ?')->execute(array($addr, kp_now(), $p['id']));
                        kp_event((int)$p['id'], 'to_wallet', '持ち主の財布 ' . kp_short_addr($addr) . ' へ', (string)$r['txHash']);
                        $msg = 'NFT をあなたの財布へ送りました。これからは財布で持ち主であることを示せます。'; $chain = array('owner' => $addr, 'custody' => false);
                    }
                }
            }
        }
    }
    if (!empty($_GET['new'])) $msg = $msg ?: '持ち主として登録しました。このページの URL は、あなただけの持ち主のページです。ブックマークしておいてください。';
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo '<div class="card"><h1>' . h($p['name'] !== '' ? $p['name'] : $p['serial']) . ' の持ち主のページ</h1><dl class="kv"><dt>製造番号</dt><dd>' . h($p['serial']) . '</dd><dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd>'
       . '<dt>持ち主</dt><dd>' . h($o['label'] !== '' ? $o['label'] . ' さん' : 'あなた') . '（' . h(substr((string)$o['created_at'], 0, 10)) . ' から）</dd><dt>NFT の場所</dt><dd>'
       . ($chain && !$chain['custody'] ? 'あなたの財布 <code>' . h(kp_short_addr($chain['owner'])) . '</code>' : h(KP_ORG_NAME) . ' が預かり中') . '</dd></dl>'
       . '<p style="margin-top:10px"><a href="' . h(kp_u('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial'])))) . '">照会のページ（だれでも見られるページ）を見る</a></p></div>';
    // 譲る
    $code = (string)($_SESSION['kp_offer_' . $o['id']] ?? '');
    if ($code !== '') { $s = kp_db()->prepare('SELECT used_at FROM offers WHERE code = ?'); $s->execute(array($code)); if ($s->fetchColumn() !== null) $code = ''; }
    echo '<div class="card"><h2>譲る（中古で売る・あげる）</h2>';
    if ($chain && !$chain['custody']) echo '<p class="mut">NFT はあなたの財布にあります。譲るときは、財布から相手の財布へ NFT を送ってください。送ると、照会のページの持ち主も自動で変わります。</p>';
    elseif ($code !== '') { $u = kp_abs('take', array('x' => $code)); echo '<p>このリンクを次の持ち主に渡してください。開いて「受け取る」を押すと、持ち主が変わります。</p><p><code>' . h($u) . '</code></p><div data-qr="' . h($u) . '" style="width:170px"></div>' . kp_qr_script(); }
    else echo '<p class="mut">譲るリンクを作り、次の持ち主に渡します。相手が受け取ると、あなたの持ち主の登録は終わり、このページは使えなくなります。</p><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="offer"><button class="btn ghost">譲るリンクを作る</button></form>';
    echo '</div>';
    // 財布へ
    if ($chain && $chain['custody']) {
        $nonce = $_SESSION['kp_nonce_' . $o['id']] ?? ($_SESSION['kp_nonce_' . $o['id']] = kp_rand(8));
        echo '<div class="card"><h2>自分の財布へ NFT を移す（任意）</h2><p class="mut">MetaMask などの財布をお持ちなら、NFT をあなたの財布へ移せます。移すと、' . h(KP_ORG_NAME) . ' を通さずに、財布だけで持ち主であることを示したり、相手の財布へ送って譲ったりできます。送る手数料は ' . h(KP_ORG_NAME) . ' が持ちます。</p>'
           . '<form method="post" id="wf">' . kp_csrf() . '<input type="hidden" name="act" value="wallet"><input type="hidden" name="address" id="w-addr"><input type="hidden" name="signature" id="w-sig"><button class="btn ghost" type="button" id="w-go">財布をつないで移す</button></form><p class="mut" id="w-msg" hidden></p></div>'
           . '<script>(function(){var b=document.getElementById("w-go"),m=document.getElementById("w-msg");b.onclick=async function(){m.hidden=false;if(!window.ethereum){m.textContent="財布（MetaMask など）が見つかりません。財布のアプリの中のブラウザでこのページを開いてください。";return}'
           . 'try{var a=(await window.ethereum.request({method:"eth_requestAccounts"}))[0];var msg=' . json_encode(kp_wallet_message($p, '__ADDR__', (string)$nonce)) . '.replace("__ADDR__",a);'
           . 'var s=await window.ethereum.request({method:"personal_sign",params:[msg,a]});document.getElementById("w-addr").value=a;document.getElementById("w-sig").value=s;m.textContent="NFT を送っています…（30秒ほどかかります）";document.getElementById("wf").submit()}catch(e){m.textContent="署名をやめたか、うまくいきませんでした。"}}})();</script>';
    }
    kp_timeline($p);
    kp_foot();
}
function kp_wallet_message(array $p, string $addr, string $nonce): string
{
    return "Kurage 製品パスポート\n製造番号 " . $p['serial'] . " の NFT #" . (int)$p['token_id'] . " を、この財布で受け取ります。\n財布: " . $addr . "\n確認の番号: " . $nonce;
}

function kp_page_take(): void
{
    $code = (string)($_GET['x'] ?? '');
    $s = kp_db()->prepare('SELECT * FROM offers WHERE code = ?'); $s->execute(array(preg_match('/^[a-f0-9]{32}$/', $code) ? $code : '-'));
    $of = $s->fetch();
    kp_head('受け取る｜Kurage 製品パスポート'); kp_top('');
    if (!$of || $of['used_at'] !== null) { echo '<div class="err">この譲るリンクは使えません（使用済みか、取り消されています）。</div>'; kp_foot(); return; }
    $p = kp_product_id((int)$of['product_id']); $old = kp_owner_of((int)$p['id']);
    if (!$old || (int)$old['id'] !== (int)$of['owner_id']) { echo '<div class="err">この譲るリンクは使えません（持ち主が変わっています）。</div>'; kp_foot(); return; }
    $chain = kp_chain_owner($p, true);
    if ($chain && !$chain['custody']) { echo '<div class="err">この譲るリンクは使えません。NFT はすでに持ち主の財布にあります。財布から財布へ送って譲ってください。</div>'; kp_foot(); return; }
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        else {
            $label = trim(mb_substr(kp_norm((string)($_POST['label'] ?? '')), 0, 30)); $email = trim(mb_substr(kp_norm((string)($_POST['email'] ?? '')), 0, 120));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'メールアドレスの形が違います。';
            else {
                $db = kp_db(); $db->beginTransaction();
                $u = $db->prepare('UPDATE offers SET used_at = ? WHERE code = ? AND used_at IS NULL'); $u->execute(array(kp_now(), $code));
                if ($u->rowCount() !== 1) { $db->rollBack(); $err = 'この譲るリンクは使えません。'; }
                else {
                    $db->prepare('UPDATE owners SET active = 0, ended_at = ? WHERE id = ?')->execute(array(kp_now(), $old['id']));
                    $t = kp_rand(20);
                    $db->prepare('INSERT INTO owners (product_id, token, label, email, created_at) VALUES (?,?,?,?,?)')->execute(array($p['id'], $t, $label, $email, kp_now()));
                    $db->commit();
                    kp_event((int)$p['id'], 'handed', '前の持ち主から次の持ち主へ（NFT は ' . KP_ORG_NAME . ' が預かり）');
                    setcookie('kp_o_' . $p['id'], $t, array('expires' => time() + 86400 * 365 * 5, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax'));
                    header('Location: ' . kp_u('o', array('t' => $t, 'new' => 1))); exit;
                }
            }
        }
    }
    echo ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<div class="card"><h1>' . h($p['name'] !== '' ? $p['name'] : $p['serial']) . ' を受け取る</h1><dl class="kv"><dt>製造番号</dt><dd>' . h($p['serial']) . '</dd><dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd></dl>'
       . '<p style="margin-top:8px">「受け取る」を押すと、あなたが新しい持ち主になり、前の持ち主の登録は終わります。</p><form method="post">' . kp_csrf()
       . '<label class="f" for="label">お名前（ニックネームで可）</label><input type="text" id="label" name="label" maxlength="30"><label class="f" for="email">メールアドレス（任意）</label><input type="email" id="email" name="email" maxlength="120">'
       . '<div class="row"><button class="btn big">受け取る</button></div></form></div>';
    kp_foot();
}

function kp_page_meta(): void
{
    $id = (int)($_GET['id'] ?? 0);
    $s = kp_db()->prepare('SELECT * FROM products WHERE token_id = ?'); $s->execute(array($id)); $p = $s->fetch();
    header('Content-Type: application/json; charset=utf-8'); header('Access-Control-Allow-Origin: *'); header('Cache-Control: public, max-age=300');
    if (!$p) { http_response_code(404); echo json_encode(array('error' => 'not found')); return; }
    $img = rtrim(dirname(kp_abs()), '/') . '/kpassport-mascot.png';
    echo json_encode(array(
        'name' => KP_NFT_NAME . ' #' . $id . ($p['name'] !== '' ? '｜' . $p['name'] : ''),
        'description' => KP_ORG_NAME . ' が出荷した' . KP_PRODUCT_LABEL . 'の証明書です。この NFT を持っている人が、この' . KP_PRODUCT_LABEL . 'の持ち主です。照会: ' . kp_public_verify_url($p),
        'image' => $img,
        'external_url' => kp_public_verify_url($p),
        'attributes' => array_values(array_filter(array(
            array('trait_type' => '出荷した会社', 'value' => KP_ORG_NAME),
            $p['name'] !== '' ? array('trait_type' => KP_PRODUCT_LABEL, 'value' => $p['name']) : null,
            $p['lot'] !== '' ? array('trait_type' => 'ロット', 'value' => $p['lot']) : null,
            array('trait_type' => '出荷日', 'value' => substr((string)$p['issued_at'], 0, 10)),
        ))),
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function kp_page_login(): void
{
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (KP_ADMIN_PASS !== '' && kp_csrf_ok() && hash_equals(KP_ADMIN_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kp_admin'] = kp_fp(); header('Location: ' . kp_u('admin')); exit; }
        usleep(600000); $err = '合言葉が違います。';
    }
    kp_head('管理｜Kurage 製品パスポート'); kp_top('admin');
    echo '<div class="card"><h1>管理画面</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . (KP_ADMIN_PASS === '' ? '<p class="err">合言葉（KP_ADMIN_PASS）が設定されていないため、管理画面に入れません。</p>' : '')
       . '<form method="post">' . kp_csrf() . '<label class="f" for="pass">合言葉</label><input type="password" id="pass" name="pass" autocomplete="current-password"><div class="row"><button class="btn">入る</button></div></form></div>';
    kp_foot();
}

function kp_add_product(string $serial, string $name, string $lot, string $note, string $demoBy = ''): ?int
{
    $serial = kp_norm($serial);
    if ($serial === '' || mb_strlen($serial) > 128 || kp_product($serial)) return null;
    kp_db()->prepare('INSERT INTO products (serial, name, lot, note, claim_key, demo_by, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute(array($serial, mb_substr($name, 0, 80), mb_substr($lot, 0, 40), mb_substr($note, 0, 200), kp_rand(12), $demoBy, kp_now()));
    return (int)kp_db()->lastInsertId();
}
function kp_demo_id(): string
{
    $c = (string)($_COOKIE['kp_d'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $c)) { $c = kp_rand(8); setcookie('kp_d', $c, array('expires' => time() + 86400 * 30, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); $_COOKIE['kp_d'] = $c; }
    return $c;
}

function kp_page_admin(): void
{
    $db = kp_db(); $msg = ''; $err = '';
    $demo = KP_DEMO ? kp_demo_id() : '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (KP_DEMO && $act === 'demo') {
            $day = date('Y-m-d'); $s = $db->prepare('SELECT n FROM demo_issues WHERE net = ? AND day = ?'); $s->execute(array(kp_net(), $day));
            if ((int)$s->fetchColumn() >= KP_DEMO_DAILY) $err = 'デモで出荷できるのは、1日に ' . KP_DEMO_DAILY . ' 個までです。出荷済みの見本で試してください。';
            elseif ((int)$db->query("SELECT COALESCE(SUM(n),0) FROM demo_issues WHERE day = " . $db->quote($day))->fetchColumn() >= KP_DEMO_DAILY_TOTAL) $err = '今日のデモの出荷は上限に達しました。明日またお試しください。';
            else {
                $names = array('見本のハンドバッグ', '見本の腕時計', '見本の美容液', '見本のスニーカー', '見本の産業用ポンプ');
                $serial = 'KP-DEMO-' . date('ymd') . '-' . strtoupper(substr(kp_rand(4), 0, 6));
                $pid = kp_add_product($serial, $names[random_int(0, count($names) - 1)], 'デモ', '', $demo);
                $r = kp_issue(kp_product_id((int)$pid));
                if (!$r['ok']) { $db->prepare('DELETE FROM products WHERE id = ?')->execute(array($pid)); $err = 'NFT を発行できませんでした（' . $r['error'] . '）。時間をおいてお試しください。'; }
                else { $db->prepare('INSERT INTO demo_issues (net, day, n) VALUES (?,?,1) ON CONFLICT(net, day) DO UPDATE SET n = n + 1')->execute(array(kp_net(), $day)); header('Location: ' . kp_u('labels', array('id' => $pid))); exit; }
            }
        } elseif (!KP_DEMO && $act === 'add') {
            $n = 0; $skip = 0;
            $lines = preg_split('/\r\n|\r|\n/', (string)($_POST['csv'] ?? ''));
            if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
                $raw = (string)file_get_contents($_FILES['file']['tmp_name']);
                if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'SJIS-win');
                $lines = array_merge($lines, preg_split('/\r\n|\r|\n/', preg_replace('/^\xEF\xBB\xBF/', '', $raw)));
            }
            foreach ($lines as $ln) {
                if (trim($ln) === '') continue;
                $c = str_getcsv($ln); if (count($c) === 1 && strpos($ln, "\t") !== false) $c = explode("\t", $ln);
                if (in_array(trim((string)$c[0]), array('製造番号', 'serial'), true)) continue;
                kp_add_product((string)$c[0], trim((string)($c[1] ?? '')), trim((string)($c[2] ?? '')), trim((string)($c[3] ?? ''))) ? $n++ : $skip++;
            }
            $msg = $n . ' 件を登録しました。' . ($skip ? '（' . $skip . ' 件は、登録済み・番号が空・番号が128文字を超える、のどれかのため飛ばしました）' : '') . '続けて「NFT を発行する」を押してください。';
        } elseif (!KP_DEMO && $act === 'issue') {
            $done = 0; $fail = '';
            foreach ($db->query('SELECT * FROM products WHERE token_id IS NULL ORDER BY id LIMIT 20')->fetchAll() as $row) {
                $r = kp_issue($row); if ($r['ok']) $done++; else { $fail = $r['error']; break; }
            }
            $left = (int)$db->query('SELECT COUNT(*) FROM products WHERE token_id IS NULL')->fetchColumn();
            if ($fail !== '') $err = $done . ' 件を発行したところで止まりました（' . $fail . '）。';
            else $msg = $done . ' 件の NFT を発行しました。' . ($left ? '残り ' . $left . ' 件。もう一度押すと続きを発行します（1回に20件まで）。' : '');
        }
    }
    kp_head('管理｜Kurage 製品パスポート'); kp_top('admin');
    if (!kp_secret_ok()) echo '<div class="err">照合の記号の元（KP_SECRET）が32文字より短いか空です。このままでは QR から開いた照会も「手入力」扱いになります。設定に32文字以上のでたらめな文字列を書いてから QR を印刷してください。</div>';
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if (KP_DEMO) {
        echo '<div class="card"><h1>見本の' . h(KP_PRODUCT_LABEL) . 'を出荷する</h1><p>押すと、見本の' . h(KP_PRODUCT_LABEL) . 'を1つ登録して、その証明書の NFT を' . h(kp_chain_name()) . 'に発行します（20秒ほどかかります）。発行のあと、箱に付ける2つの QR（外の照会・中の受け取り）が出ます。</p>'
           . '<form method="post" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'NFT を発行しています…\'">' . kp_csrf() . '<input type="hidden" name="act" value="demo"><button class="btn big">見本を出荷する（NFT を発行）</button></form></div>';
        $s = $db->prepare('SELECT * FROM products WHERE demo_by = ? ORDER BY id DESC LIMIT 20'); $s->execute(array($demo)); $rows = $s->fetchAll();
    } else {
        $left = (int)$db->query('SELECT COUNT(*) FROM products WHERE token_id IS NULL')->fetchColumn();
        echo '<div class="card"><h1>製品を登録する</h1><p class="mut">1行に1つ、<code>製造番号,名前,ロット,メモ</code> の形で入れるか、同じ形の CSV（UTF-8・Shift_JIS）を選んでください。登録済みの番号は飛ばします。</p>'
           . '<form method="post" enctype="multipart/form-data">' . kp_csrf() . '<input type="hidden" name="act" value="add"><textarea name="csv" placeholder="KP-2026-000001,ハンドバッグ M,2026-12A"></textarea><label class="f" for="file">CSV ファイル</label><input type="file" id="file" name="file" accept=".csv,.txt,text/csv"><div class="row"><button class="btn">登録する</button></div></form></div>'
           . '<div class="card"><h2>NFT を発行する</h2><p>発行していない製品：<b>' . $left . '</b> 件</p><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="issue"><button class="btn ghost"' . ($left ? '' : ' disabled') . '>NFT を発行する（20件ずつ）</button></form>'
           . '<p class="mut" style="margin-top:8px">NFT は ' . h(KP_ORG_NAME) . ' の預かりの財布へ発行し、持ち主が財布を作ったときに移します。</p></div>';
        $rows = $db->query('SELECT * FROM products ORDER BY id DESC LIMIT 100')->fetchAll();
    }
    echo '<div class="card"><h2>' . (KP_DEMO ? 'あなたが出荷した見本' : '最近の製品') . '</h2>';
    if (!$rows) echo '<p class="mut">まだありません。</p>';
    else {
        echo '<div class="scroll-x"><table><tr><th>製造番号</th><th>名前</th><th>NFT</th><th>持ち主</th><th></th></tr>';
        foreach ($rows as $r) { $o = kp_owner_of((int)$r['id']); echo '<tr><td style="word-break:break-all">' . h($r['serial']) . '</td><td>' . h($r['name']) . '</td><td>' . ($r['token_id'] !== null ? '#' . (int)$r['token_id'] : '<span class="mut">未発行</span>') . '</td><td>' . ($o ? '<span class="tag ok">登録済み</span>' : '<span class="mut">なし</span>') . '</td><td><a href="' . h(kp_u('labels', array('id' => $r['id']))) . '">QR</a></td></tr>'; }
        echo '</table></div>';
    }
    if (!KP_DEMO) echo '<p style="margin:10px 0 0"><a href="' . h(kp_u('labels')) . '">QR をまとめて印刷する（発行済み・最新100件）</a>　<a href="' . h(kp_u('logout')) . '">管理を終わる</a></p>';
    echo '</div>';
    kp_foot();
}

function kp_page_labels(): void
{
    $db = kp_db();
    if (isset($_GET['id'])) {
        $s = $db->prepare('SELECT * FROM products WHERE id = ?' . (KP_DEMO ? ' AND demo_by = ?' : '')); $s->execute(KP_DEMO ? array((int)$_GET['id'], kp_demo_id()) : array((int)$_GET['id'])); $rows = $s->fetchAll();
    } else $rows = KP_DEMO ? array() : $db->query('SELECT * FROM products WHERE token_id IS NOT NULL ORDER BY id DESC LIMIT 100')->fetchAll();
    kp_head('QR｜Kurage 製品パスポート'); kp_top('admin');
    if (!$rows) { echo '<div class="err">見つかりません。</div>'; kp_foot(); return; }
    if (count($rows) === 1) {
        $p = $rows[0];
        echo '<div class="ok-msg noprint">出荷しました。証明書の NFT：' . kp_nft_link($p) . ' ' . kp_tx_link((string)$p['issue_tx']) . '</div>'
           . '<div class="card noprint"><h1>箱に付ける2つの QR</h1><p class="mut">外の QR（照会）は箱の外に、中の QR（受け取り）は箱の中・封の下に入れます。スマホで読んで試してください（パソコンの画面に出したまま読めます）。</p></div>';
    } else echo '<p class="noprint"><button class="btn sm" onclick="print()">印刷する</button></p>';
    echo '<div class="qrs">';
    foreach ($rows as $p) {
        echo '<div><div data-qr="' . h(kp_verify_url($p)) . '"></div><b>照会（箱の外）</b><small>' . h($p['serial']) . '</small></div>'
           . '<div class="inner"><div data-qr="' . h(kp_claim_url($p)) . '"></div><b>受け取り（箱の中・封の下）</b><small>' . h($p['serial']) . '</small></div>';
    }
    echo '</div>' . kp_qr_script();
    if (count($rows) === 1) echo '<p class="noprint" style="margin-top:12px"><a class="btn sm ghost" href="' . h(kp_u('v', array('s' => $rows[0]['serial'], 'c' => kp_check((string)$rows[0]['serial'])))) . '">照会のページを開く</a> <a class="btn sm ghost" href="' . h(kp_claim_url($rows[0])) . '">受け取りのページを開く</a></p>';
    kp_foot();
}
