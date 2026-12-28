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
 *   証明書の種類     : 製品・作品証明書・限定品・修了証・表彰状・来場の記念証（1.1.0 から。前の版のデータは「製品」としてそのまま使える）
 *   来歴             : ?p=item&id=… 展示・修復などを、だれがいつ書いたか付きで残す（照会のページに出る）
 *   持ち主への案内   : ?p=notices … いまの持ち主のページにだけ出す
 *   スタンプラリー   : ?p=rally（管理）・?p=st&k=<場所の鍵>（場所の QR）・?p=card&t=<スタンプ帳の鍵>
 *   御朱印           : ?p=temples（管理）・?p=gdesk&k=…（受付の画面）・?p=gs&…（受付の QR）・?p=gb&t=…（帳面） … kpassport_goshuin.php（1.2.0 から）
 *   日時の記録       : ?p=stamps（管理）・?p=ts&k=…（1件ずつの証明書）・?p=lots（産地）・?p=lot&k=…（店頭の QR）・?p=works（作品） … kpassport_kiroku.php（1.2.0 から）
 *   機械1台ごと       : ?p=m&k=<銘板の記号>（銘板の QR）・?p=mdoc（取扱説明書などの PDF）・?p=mk（メーカーの画面・会社ごとのログイン） … kpassport_machine.php・kpassport_maker.php（1.4.0 から）
 *
 * NFT の発行・移動・持ち主の照会は、秘密鍵を持つ「発行の窓口」（signer/signer.mjs）に頼む。
 * このファイル（レンタルサーバー）には秘密鍵を置かない。
 *
 * 置くもの: kpassport.php / kpassport_kiroku.php / kpassport_goshuin.php / kpassport_goshuin_lang.php / kpassport_machine.php / kpassport_maker.php / kpassport_config.php / lib/ / verify/ / kpassport-mascot.png
 * データ : kpassport_data/（SQLite。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・curl
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
const KP_VERSION = '1.4.0';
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
kp_def('KP_OWNER_NOTES', false);                    // 持ち主も来歴を書けるようにする（照会のページに「持ち主の記入」と出る。不適切な文は管理画面で取り消しの印を付ける）
kp_def('KP_PUBLIC_RPC', '');                        // チェーンを読む公開の口（空なら、チェーンの番号に合う既定のものを使う）。日時の記録の時刻を読むだけに使う
kp_def('KP_CRON_KEY', '');                          // 定期の実行（?p=cron&k=…）の合言葉。空なら、その口は閉じている
kp_def('KP_AI_BASE', '');                           // 伝票の写真を読む AI の送り先（OpenAI 互換。例 https://example.com/v1）。空なら AI では読まない
kp_def('KP_AI_KEY', '');                            // その合言葉（要らなければ空）
kp_def('KP_AI_MODEL', 'gemma4:12b-it-qat');         // 画像を読めるモデル
kp_def('KP_AI_PER_DAY', 100);                       // 1日に AI で読む枚数の上限
kp_def('KP_AI_PER_PERSON', 30);                     // 1つの接続元が1日に AI で読む枚数の上限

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
    $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA secure_delete=ON');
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
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 2) kp_migrate_2($db);
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 3) kp_migrate_3($db);
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 4) kp_migrate_4($db);
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 5) kp_migrate_5($db);
    if (KP_DEMO) kp_demo_seed($db);
    return $db;
}
/** 1.0 のデータに 1.1 の列と表を足す（元の行は書き換えない。前の版のファイルに戻しても、そのまま動く）。 */
function kp_migrate_2(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $have = array_column($db->query('PRAGMA table_info(products)')->fetchAll(), 'name');
        foreach (array('kind' => "TEXT NOT NULL DEFAULT 'product'", 'attrs' => "TEXT NOT NULL DEFAULT ''", 'person' => "TEXT NOT NULL DEFAULT ''", 'person_show' => 'INTEGER NOT NULL DEFAULT 0', 'image' => "TEXT NOT NULL DEFAULT ''", 'revoked_at' => 'TEXT', 'revoke_reason' => "TEXT NOT NULL DEFAULT ''") as $c => $t)
            if (!in_array($c, $have, true)) $db->exec("ALTER TABLE products ADD COLUMN $c $t");
        $db->exec("CREATE TABLE IF NOT EXISTS provenance (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products(id), happened_on TEXT NOT NULL, kind TEXT NOT NULL, body TEXT NOT NULL, written_by TEXT NOT NULL, author TEXT NOT NULL, owner_id INTEGER, created_at TEXT NOT NULL, voided_at TEXT)");
        $db->exec("CREATE TABLE IF NOT EXISTS notices (id INTEGER PRIMARY KEY, title TEXT NOT NULL, body TEXT NOT NULL, url TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT '', lot TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', alcohol INTEGER NOT NULL DEFAULT 0, starts_on TEXT NOT NULL, ends_on TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, stopped_at TEXT)");
        $db->exec("CREATE TABLE IF NOT EXISTS rallies (id INTEGER PRIMARY KEY, title TEXT NOT NULL, starts_on TEXT NOT NULL, ends_on TEXT NOT NULL, need INTEGER NOT NULL, gap_min INTEGER NOT NULL DEFAULT 0, nft_limit INTEGER NOT NULL DEFAULT 0, reward TEXT NOT NULL DEFAULT '', pin_hash TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, stopped_at TEXT)");
        $db->exec("CREATE TABLE IF NOT EXISTS rally_spots (id INTEGER PRIMARY KEY, rally_id INTEGER NOT NULL REFERENCES rallies(id), name TEXT NOT NULL, guide TEXT NOT NULL DEFAULT '', key TEXT NOT NULL UNIQUE)");
        $db->exec("CREATE TABLE IF NOT EXISTS rally_cards (id INTEGER PRIMARY KEY, rally_id INTEGER NOT NULL REFERENCES rallies(id), token TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL, done_at TEXT, product_id INTEGER, redeemed_at TEXT, pin_fail INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS rally_stamps (card_id INTEGER NOT NULL REFERENCES rally_cards(id), spot_id INTEGER NOT NULL REFERENCES rally_spots(id), at TEXT NOT NULL, PRIMARY KEY (card_id, spot_id))");
        $db->exec('CREATE INDEX IF NOT EXISTS prov_p ON provenance(product_id)');
        $db->exec('PRAGMA user_version = 2');
        $db->exec('COMMIT');
    } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
}
/** 1.1 のデータに 1.2 の表を足す（前からある表には触らない）。 */
function kp_migrate_3(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
    try { foreach (array_merge(kp_kiroku_schema(), kp_goshuin_schema()) as $q) $db->exec($q); $db->exec('PRAGMA user_version = 3'); $db->exec('COMMIT'); } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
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
/** デモで検索に載せる、機能ごとの入口（本番の置き方では、どれも管理画面なので載せない）。 */
const KP_DEMO_PAGES = array(
    'temples' => array('デジタル御朱印のシステム（デモ）｜Kurage 製品パスポート', '寺社の月替わりのデジタル御朱印を、受付の画面の QR から受け取るシステムのデモ。会員登録もアプリもいりません。QR は時間で切り替わり、集めた御朱印は帳面に並びます。'),
    'lots' => array('魚の産地証明・トレーサビリティのシステム（デモ）｜Kurage 製品パスポート', '魚の漁獲・水揚げ・加工・出荷を、書いた会社と日時つきで残し、店頭の QR で見せるシステムのデモ。伝票の写真は AI が読んで下書きを作り、人が確かめてから登録します。'),
    'stamps' => array('書類・画像の日時の証明書（デモ）｜Kurage 製品パスポート', '書類や画像の指紋（SHA-256）を1つにまとめてブロックチェーンに残し、「この日時にあった」証明書を出すシステムのデモ。ファイルは送りません。証明書は、このシステムが無くても確かめられます。'),
    'works' => array('作品の登録と似た画像探し（デモ）｜Kurage 製品パスポート', 'イラスト・デザインなどの作品を登録して日時の証明書を作り、似ている画像を登録した作品の中から探すシステムのデモ。'),
    'mk' => array('銘板の QR から取扱説明書を出す製品パスポート（デモ）｜Kurage 製品パスポート', '機械1台ごとに違う銘板の QR から、型番・製造番号・取扱説明書（版つき PDF）・修理の記録を開くシステムのデモ。納入先のメーカーごとに分かれ、機械のページは日本語と英語。NFT を出さなくても使えます。'),
    'rally' => array('QR スタンプラリーのシステム（デモ）｜Kurage 製品パスポート', '場所ごとの QR を読んで集めるスタンプラリーのデモ。会員登録もアプリもいりません。集めた人に来場の記念証（NFT）を渡せます。'),
);
function kp_head(string $title, string $desc = '', bool $index = false): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    $canon = '';
    if (KP_DEMO && http_response_code() === 200 && count($_GET) === 1 && is_string($_GET['p'] ?? null) && isset(KP_DEMO_PAGES[$_GET['p']])) { [$title, $desc] = KP_DEMO_PAGES[$_GET['p']]; $index = true; $canon = '<link rel="canonical" href="' . h(kp_abs($_GET['p'])) . '">'; }
    if (!$index) header('X-Robots-Tag: noindex');
    $c = h(KP_BRAND_COLOR);
    echo '<!doctype html><html lang="' . KP_G_LANG_TAG[kp_lang()] . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . $canon . ($index ? '' : '<meta name="robots" content="noindex">') . ($desc !== '' ? '<meta name="description" content="' . h($desc) . '">' : '')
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
       . 'input[type=text],input[type=email],input[type=password],input[type=number],input[type=date],input[type=month],input[type=file],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:10px 12px;background:#fff;color:var(--ink)}textarea{min-height:90px}'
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
       . (kp_lang() === 'zh' ? 'body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei","Noto Sans SC","Noto Sans CJK SC",sans-serif}' : (kp_lang() === 'ko' ? 'body{font-family:-apple-system,BlinkMacSystemFont,"Apple SD Gothic Neo","Malgun Gothic","Noto Sans KR","Noto Sans CJK KR",sans-serif}' : ''))
       . '</style></head><body>';
}
function kp_top(string $on = ''): void
{
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kp_u()) . '"><img src="kpassport-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage 製品パスポート<small>' . h(KP_ORG_NAME) . '</small></span></a><nav class="tabs">';
    if (kp_lang() === 'ja') foreach (array('' => '照会する', 'admin' => KP_DEMO ? '出荷（デモ）' : '管理') + (KP_DEMO || kp_m_num('SELECT COUNT(*) FROM makers') ? array('mk' => 'メーカーの方') : array()) as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kp_u($p)) . '">' . h($t) . '</a>';
    echo '</nav></div></header><div class="wrap">';
    if (KP_DEMO && kp_lang() !== 'ja' && !in_array($_GET['p'] ?? '', array('m', 'mdoc'), true)) echo '<div class="demo">' . h(kp_t('demo_bar')) . '</div>';
    elseif (KP_DEMO && in_array($_GET['p'] ?? '', array('m', 'mdoc', 'mk'), true)) echo '<div class="demo">' . h(kp_mt('demo')) . '</div>';
    elseif (KP_DEMO) echo '<div class="demo">これはデモです。NFT は' . h(kp_chain_name()) . 'に本当に発行します' . ((int)KP_CHAIN_ID === 137 ? '（手数料は当社持ち・見本の製品なので実在の製品の証明ではありません）' : '（お金はかかりません）') . '。</div>';
}
function kp_foot(): void
{
    echo '</div><footer>Kurage 製品パスポート ' . KP_VERSION . '　' . h(kp_t('qr_mark'));
    if (KP_DEMO) echo '<p style="margin:6px 0">' . (kp_lang() === 'ja' ? 'これはデモです。' : '') . '<a href="./#ref=kpassport-demo-foot">' . h(kp_t('about')) . '</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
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
function kp_verify_url(array $p): string { return kp_is_machine($p) ? kp_m_url($p) : kp_abs('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial']))); }
/* NFT の説明（だれでも読める）に載せる照会の URL。照合の記号を入れない（入れると、説明を順に読むだけで QR と同じ照会の URL を集められる） */
function kp_public_verify_url(array $p): string { return kp_abs('v', array('s' => $p['serial'])); }
function kp_claim_url(array $p): string { return kp_abs('claim', array('s' => $p['serial'], 'k' => $p['claim_key'])); }
function kp_event_label(string $k): string
{
    return array('issued' => '発行', 'claimed' => '持ち主の登録', 'handed' => '譲渡', 'to_wallet' => '財布へ移動', 'offer' => '譲るリンクを作成', 'warn' => '注意', 'revoked' => '証明書の取り消し', 'restored' => '取り消しを戻した', 'person_erased' => '氏名の消去', 'photo' => '写真の登録', 'registered' => '登録', 'shipdocs' => '出荷のときの書類')[$k] ?? $k;
}

/* ================= 証明書の種類 ================= */
/** 種類ごとの呼び方と項目。cols の 'lot' だけは products.lot、ほかは attrs（JSON）に入る。
 *  person = 氏名の入る証明書（氏名はチェーンにも NFT の説明にも書かない・譲れない・財布へ移せない）。 */
function kp_kinds(): array
{
    return array(
        'product' => array('label' => KP_PRODUCT_LABEL, 'title' => KP_PRODUCT_LABEL . 'の証明書', 'no' => '製造番号', 'name' => '名前', 'issuer' => '出荷した会社', 'found' => '本物の登録があります', 'person' => false, 'warn' => true, 'cols' => array('lot' => 'ロット'),
            'sample' => 'KP-2026-000001,ハンドバッグ M,2026-12A'),
        'artwork' => array('label' => '作品', 'title' => '作品証明書', 'no' => '証明書番号', 'name' => '作品名', 'issuer' => '発行元', 'found' => '作品証明書の登録があります', 'person' => false, 'warn' => false,
            'cols' => array('artist' => '作家名', 'year' => '制作年', 'medium' => '技法・素材', 'size' => '寸法', 'edition' => 'エディション'), 'sample' => 'ART-2026-0001,朝の港,見本 花子,2026,キャンバスに油彩,53.0×45.5cm,1/1'),
        'limited' => array('label' => '限定品', 'title' => '限定品の証明書', 'no' => '証明書番号', 'name' => '商品名', 'issuer' => '発行元', 'found' => '本物の登録があります', 'person' => false, 'warn' => true,
            'cols' => array('maker' => '造り手', 'number' => '限定番号', 'released' => '発売日', 'lot' => 'ロット'), 'sample' => 'LTD-2026-0001,見本の純米大吟醸 720ml,見本酒造,12/300,2026-12-01,2026-A'),
        'completion' => array('label' => '修了証', 'title' => '修了証', 'no' => '証明書番号', 'name' => '講座名', 'issuer' => '発行元', 'found' => '修了証の発行の記録があります', 'person' => true, 'warn' => false,
            'cols' => array('organizer' => '主催者', 'date' => '修了日'), 'sample' => 'CMP-2026-0001,見本の安全講習,見本 花子,見本協会,2026-12-01'),
        'award' => array('label' => '表彰状', 'title' => '表彰状', 'no' => '証明書番号', 'name' => '大会・行事の名前', 'issuer' => '発行元', 'found' => '表彰の記録があります', 'person' => true, 'warn' => false,
            'cols' => array('prize' => '賞', 'organizer' => '主催者', 'date' => '授与日'), 'sample' => 'AWD-2026-0001,第1回 見本大会,見本 花子,優勝,見本連盟,2026-12-01'),
        'souvenir' => array('label' => '記念証', 'title' => '来場の記念証', 'no' => '記念証の番号', 'name' => '名前', 'issuer' => '発行元', 'found' => '記念証の発行の記録があります', 'person' => false, 'warn' => false,
            'cols' => array('event' => '催し', 'date' => '集め終わった日'), 'sample' => ''),
        'goshuin' => array('label' => '御朱印', 'title' => 'デジタル御朱印', 'no' => '御朱印の番号', 'name' => '絵柄の名前', 'issuer' => '発行の窓口', 'found' => '御朱印の授与の記録があります', 'person' => false, 'warn' => false,
            'cols' => array('temple' => '寺社', 'month' => '絵柄の時期', 'date' => '受け取った日'), 'sample' => ''),
        'machine' => array('label' => '機械', 'title' => '機械の証明書', 'no' => '登録の番号', 'name' => '機械の名前', 'issuer' => '登録の窓口', 'found' => '機械の登録があります', 'person' => false, 'warn' => false,
            'cols' => array('maker' => 'メーカー', 'model' => '型番', 'no' => '製造番号', 'year' => '製造年'), 'sample' => ''),
    );
}
/** 画面のしくみが自動で作る種類（管理画面の登録では選べない・受け取りの QR が無い）。 */
function kp_auto_kind(string $k): bool { return $k === 'souvenir' || $k === 'goshuin'; }
/** 管理画面の「証明書」から登録できる種類（機械は、メーカーの画面から登録する）。 */
function kp_form_kind(string $k): bool { return isset(kp_kinds()[$k]) && !kp_auto_kind($k) && $k !== 'machine'; }
function kp_kind(array $p): array { $k = kp_kinds(); return $k[$p['kind'] ?? 'product'] ?? $k['product']; }
function kp_noun(array $p): string { return kp_kind($p)['label']; }
function kp_is_person(array $p): bool { return (bool)kp_kind($p)['person']; }
function kp_revoked(array $p): bool { return !empty($p['revoked_at']); }
/** 種類ごとの項目を、表に出す順に返す（空の項目は出さない）。 */
function kp_attrs(array $p): array
{
    $a = json_decode((string)($p['attrs'] ?? ''), true); $a = is_array($a) ? $a : array(); $out = array();
    foreach (kp_kind($p)['cols'] as $k => $label) { $v = $k === 'lot' ? (string)$p['lot'] : (string)($a[$k] ?? ''); if ($v !== '') $out[$label] = $v; }
    return $out;
}
/** CSV の1行 → 登録の形。並びは 番号,名前,(氏名),項目…,メモ */
function kp_row_from_csv(string $kind, array $c): array
{
    $k = kp_kinds()[$kind]; $i = 2; $c = array_map(fn($v) => kp_norm((string)$v), $c);
    $r = array('serial' => $c[0] ?? '', 'name' => $c[1] ?? '', 'person' => '', 'lot' => '', 'attrs' => array(), 'note' => '');
    if ($k['person']) $r['person'] = $c[$i++] ?? '';
    foreach ($k['cols'] as $key => $_) { $v = $c[$i++] ?? ''; if ($key === 'lot') $r['lot'] = $v; elseif ($v !== '') $r['attrs'][$key] = mb_substr($v, 0, 120); }
    $r['note'] = $c[$i] ?? '';
    return $r;
}
function kp_csv_columns(string $kind): string
{
    $k = kp_kinds()[$kind]; return implode(',', array_merge(array($k['no'], $k['name']), $k['person'] ? array('氏名') : array(), array_values($k['cols']), array('メモ')));
}
/** 氏名の公開の範囲。決めるのは受け取った本人だけ（発行元は広げられない）。0 = 出さない（はじめ）/ 1 = 証明書の QR を読んだ人だけ / 2 = 番号で照会した人にも */
function kp_show_levels(): array { return array(0 => 'だれにも出さない', 1 => '証明書の QR を読んだ人にだけ出す', 2 => '番号を入れて照会した人にも出す'); }
function kp_person_text(array $p, bool $coded): string
{
    if ((string)$p['person'] === '') return '<span class="mut">氏名の登録はありません（消されたか、入れずに発行したもの）</span>';
    $lv = (int)$p['person_show'];
    if (!kp_revoked($p) && ($lv === 2 || ($lv === 1 && $coded))) return '<b>' . h($p['person']) . '</b> さん <span class="mut">（本人が公開を選んでいます）</span>';
    return '<span class="tag">氏名は公開していません</span>';
}
function kp_revoke_reasons(): array { return array('記載の誤り（正しい証明書を出し直した）', '発行の取り消し', '紛失・盗難の届け出', 'その他'); }
/** いまの持ち主が、この端末で開いているか（登録のときの Cookie）。 */
function kp_my_owner(array $p, ?array $owner): bool { return $owner && isset($_COOKIE['kp_o_' . $p['id']]) && hash_equals((string)$owner['token'], (string)$_COOKIE['kp_o_' . $p['id']]); }

/* ================= 写真（作品・限定品・製品） ================= */
/** 読み込んだ写真は作り直して保存する（位置情報などの付帯の記録は残らない）。返り値はファイル名か null */
function kp_save_image(string $tmp): ?string
{
    if (!function_exists('imagecreatefromstring') || filesize($tmp) > 12 * 1024 * 1024) return null;
    $i = @getimagesize($tmp); if (!$i || !in_array($i[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP), true) || $i[0] * $i[1] > 40000000) return null;
    @ini_set('memory_limit', '384M');
    $im = @imagecreatefromstring((string)file_get_contents($tmp)); if (!$im) return null;
    if ($i[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int)((@exif_read_data($tmp) ?: array())['Orientation'] ?? 1); $deg = array(3 => 180, 6 => -90, 8 => 90)[$o] ?? 0;
        if ($deg) $im = imagerotate($im, $deg, 0);
    }
    $w = imagesx($im); $hh = imagesy($im); $s = min(1, 1400 / max($w, $hh)); $nw = max(1, (int)round($w * $s)); $nh = max(1, (int)round($hh * $s));
    $o = imagecreatetruecolor($nw, $nh); imagefill($o, 0, 0, (int)imagecolorallocate($o, 255, 255, 255)); imagecopyresampled($o, $im, 0, 0, 0, 0, $nw, $nh, $w, $hh);
    $d = KP_DATA_DIR . '/images'; if (!is_dir($d)) mkdir($d, 0700, true);
    $f = kp_rand(16) . '.jpg'; return imagejpeg($o, $d . '/' . $f, 86) ? $f : null;
}
function kp_image_url(array $p, bool $abs = false): string
{
    $f = (string)($p['image'] ?? ''); if ($f === '') return '';
    if (preg_match('/^sample-[a-z0-9-]+\.jpg$/', $f)) return ($abs ? rtrim(dirname(kp_abs()), '/') . '/' : '') . 'samples/' . $f;
    return $abs ? kp_abs('img', array('f' => $f)) : kp_u('img', array('f' => $f));
}
function kp_page_img(): void
{
    $f = (string)($_GET['f'] ?? ''); $path = KP_DATA_DIR . '/images/' . $f;
    if (!preg_match('/^[a-f0-9]{32}\.jpg$/', $f) || !is_file($path)) { http_response_code(404); header('Content-Type: text/plain'); echo 'not found'; return; }
    header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: public, max-age=3600'); header('Content-Length: ' . filesize($path)); readfile($path);
}
function kp_image_html(array $p): string { $u = kp_image_url($p); return $u !== '' ? '<p style="text-align:center;margin:0 0 12px"><img src="' . h($u) . '" alt="' . h($p['name']) . '" style="max-height:340px;border-radius:12px;border:1px solid var(--line)"></p>' : ''; }

/* ================= 来歴（展示・修復など） ================= */
function kp_prov_kinds(array $p = array()): array { return kp_is_machine($p) ? array('据え付け', '点検', '修理', '部品の交換', '改造', '移設', 'その他') : array('展示', '修復・手入れ', '鑑定・確認', '掲載', '受賞', '保管・点検', 'その他'); }
function kp_demo_prov(array $p = array()): array
{
    if (kp_is_machine($p)) return array(array('据え付け', date('Y-m-d'), '据え付けと試運転に立ち会った（見本）'), array('点検', date('Y-m-d'), '1年の点検。油を替え、異音が無いことを確かめた（見本）'), array('部品の交換', date('Y-m-d'), 'ベルトを新しいものに交換した（見本）'));
    return array(array('展示', '2026-10-05', '見本の画廊「くらげの間」の企画展に出品'), array('修復・手入れ', '2026-11-12', '額を取り替え、表面のほこりを取った（見本）'), array('保管・点検', '2026-12-01', '保管の状態を確かめ、傷みが無いことを記録（見本）'));
}
/** 出来事の日。年だけ・年月だけでもよい。未来の日は受け付けない。 */
function kp_prov_date(string $s): ?string
{
    if (!preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $s, $m) || (int)$m[1] < 1000) return null;
    if (isset($m[2]) && !checkdate((int)$m[2], (int)($m[3] ?? 1), (int)$m[1])) return null;
    return strcmp($s, substr(date('Y-m-d'), 0, strlen($s))) <= 0 ? $s : null;
}
/** 来歴を1行足す。書いたあとは直せない（誤りは取り消しの印を付け、元の文も残す）。返り値はエラー文か '' */
function kp_prov_add(array $p, string $by, string $author, ?int $ownerId): string
{
    if (KP_DEMO) { $d = kp_demo_prov($p)[(int)($_POST['preset'] ?? -1)] ?? null; if (!$d) return 'デモでは、用意した文から選んでください。'; [$kind, $on, $body] = $d; }
    else { $kind = (string)($_POST['pkind'] ?? ''); $on = kp_norm((string)($_POST['on'] ?? '')); $body = kp_norm((string)($_POST['body'] ?? '')); }
    if (!in_array($kind, kp_prov_kinds($p), true)) return '種類を選んでください。';
    if (kp_prov_date($on) === null) return '日付は 2026・2026-12・2026-12-01 のどれかの形で、今日までの日を入れてください。';
    if ($body === '' || $author === '') return '書いた人と内容を入れてください。';
    $s = kp_db()->prepare('SELECT COUNT(*) FROM provenance WHERE product_id = ?' . ($ownerId ? ' AND owner_id = ' . $ownerId : '')); $s->execute(array($p['id']));
    if ((int)$s->fetchColumn() >= ($ownerId ? 20 : 200)) return 'この証明書に書ける来歴の数の上限です。';
    kp_db()->prepare('INSERT INTO provenance (product_id, happened_on, kind, body, written_by, author, owner_id, created_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute(array($p['id'], $on, $kind, mb_substr($body, 0, 300), $by, mb_substr($author, 0, 40), $ownerId, kp_now()));
    return '';
}
function kp_prov_html(array $p, bool $admin = false): string
{
    $s = kp_db()->prepare('SELECT * FROM provenance WHERE product_id = ? ORDER BY happened_on, id'); $s->execute(array($p['id'])); $rows = $s->fetchAll();
    if (!$rows) return $admin ? '<p class="mut">まだありません。</p>' : '';
    $o = '<ol class="tl">';
    foreach ($rows as $r) {
        $void = $r['voided_at'] !== null;
        $o .= '<li' . ($void ? ' style="opacity:.65"' : '') . '><b>' . h($r['happened_on']) . '　' . h($r['kind']) . '</b> ' . ($void ? '<s>' . h($r['body']) . '</s> <span class="tag ng">取り消し</span>' : h($r['body']))
            . ' ' . ($r['written_by'] === 'owner' ? '<span class="tag warn">持ち主の記入</span>' : ($r['written_by'] === 'maker' ? '<span class="tag ok">メーカーの記入</span>' : '<span class="tag ok">発行元の記入</span>'))
            . '<small>書いた人: ' . h($r['author']) . '　書いた日時: ' . h(substr((string)$r['created_at'], 0, 16)) . ($r['written_by'] === 'owner' ? '（発行元は内容を確かめていません）' : '') . ($void ? '　取り消した日時: ' . h(substr((string)$r['voided_at'], 0, 16)) : '') . '</small>'
            . ($admin && !$void ? '<form method="post" style="margin-top:4px">' . kp_csrf() . '<input type="hidden" name="act" value="prov_void"><input type="hidden" name="pv" value="' . (int)$r['id'] . '"><button class="btn sm gray">取り消しの印を付ける</button></form>' : '') . '</li>';
    }
    return $o . '</ol>';
}
function kp_prov_form(bool $issuer, array $p = array()): string
{
    $f = '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="prov">';
    if ($issuer) $f .= '<label class="f" for="pa">書いた人（担当者の名前や部署・照会のページに出ます）</label><input type="text" id="pa" name="author" maxlength="40"' . (KP_DEMO ? ' value="見本の担当者" readonly' : ' required') . '>';
    if (KP_DEMO) {
        $f .= '<label class="f" for="pp">内容（デモでは用意した文から選びます）</label><select id="pp" name="preset">';
        foreach (kp_demo_prov($p) as $i => $d) $f .= '<option value="' . $i . '">' . h($d[1] . ' ' . $d[0] . '：' . $d[2]) . '</option>';
        $f .= '</select>';
    } else {
        $f .= '<label class="f" for="pk">種類</label><select id="pk" name="pkind">'; foreach (kp_prov_kinds($p) as $k) $f .= '<option>' . h($k) . '</option>';
        $f .= '</select><label class="f" for="po">出来事の日（2026・2026-12・2026-12-01 のどれか）</label><input type="text" id="po" name="on" maxlength="10" value="' . date('Y-m-d') . '"><label class="f" for="pb">内容（人の名前や住所を書かない）</label><textarea id="pb" name="body" maxlength="300" required></textarea>';
    }
    return $f . '<div class="row"><button class="btn ghost">来歴に足す</button></div><p class="mut" style="margin-top:6px">足した行は直せません。誤りには取り消しの印を付け、元の文も残します。</p></form>';
}

/* ================= 買った人だけに出す、発行元からの案内 ================= */
/** いま、この証明書の持ち主に出す案内。 */
function kp_notices_for(array $p): array
{
    $s = kp_db()->prepare("SELECT * FROM notices WHERE stopped_at IS NULL AND starts_on <= ? AND (ends_on = '' OR ends_on >= ?) AND (kind = '' OR kind = ?) AND (lot = '' OR lot = ?) AND (name = '' OR name = ?) ORDER BY id DESC LIMIT 20");
    $s->execute(array(date('Y-m-d'), date('Y-m-d'), $p['kind'], $p['lot'], $p['name'])); return $s->fetchAll();
}
function kp_notices_html(array $p): string
{
    $rows = kp_notices_for($p); if (!$rows) return '';
    $o = '<div class="card" id="notices"><h2>' . h(KP_ORG_NAME) . ' からの案内（' . (kp_is_person($p) ? '受け取った方' : '持ち主') . 'だけに出ます）</h2>';
    foreach ($rows as $n) $o .= '<div style="border-top:1px solid var(--line);padding:10px 0"><b>' . h($n['title']) . '</b> <small class="mut">' . h($n['starts_on']) . '</small><p style="white-space:pre-wrap;margin:4px 0">' . h($n['body']) . '</p>'
        . ((int)$n['alcohol'] ? '<p class="warn-msg">お酒の案内です。20歳未満の方の飲酒は法律で禁止されています。</p>' : '') . ($n['url'] !== '' ? '<a class="btn sm ghost" target="_blank" rel="noopener" href="' . h($n['url']) . '">くわしく見る</a>' : '') . '</div>';
    return $o . '</div>';
}
function kp_page_notices(): void
{
    $db = kp_db(); $msg = ''; $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (KP_DEMO) $err = 'デモでは、案内を書き込めません（見本の案内が入っています）。';
        elseif (($_POST['act'] ?? '') === 'stop') { $db->prepare('UPDATE notices SET stopped_at = ? WHERE id = ? AND stopped_at IS NULL')->execute(array(kp_now(), (int)($_POST['id'] ?? 0))); $msg = '案内を止めました。'; }
        else {
            $g = fn($k, $n) => mb_substr(trim((string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', str_replace("\r\n", "\n", (string)($_POST[$k] ?? '')))), 0, $n);
            $t = $g('title', 80); $b = $g('body', 1000); $u = $g('url', 300); $k = $g('kind', 20); $s = $g('starts', 10) ?: date('Y-m-d'); $e = $g('ends', 10);
            if ($t === '' || $b === '') $err = '題名と本文を入れてください。';
            elseif ($u !== '' && (!preg_match('#^https://#', $u) || !filter_var($u, FILTER_VALIDATE_URL))) $err = 'リンクは https:// で始まる URL にしてください。';
            elseif ($k !== '' && !isset(kp_kinds()[$k])) $err = '出す相手の種類が違います。';
            elseif (!kp_day($s) || ($e !== '' && (!kp_day($e) || $e < $s))) $err = '日付を確かめてください。';
            else { $db->prepare('INSERT INTO notices (title, body, url, kind, lot, name, alcohol, starts_on, ends_on, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute(array($t, $b, $u, $k, $g('lot', 40), $g('name', 80), empty($_POST['alcohol']) ? 0 : 1, $s, $e, kp_now())); $msg = '案内を出しました。当てはまる持ち主のページに出ます。'; }
        }
    }
    kp_head('持ち主への案内｜Kurage 製品パスポート'); kp_top('admin'); kp_admin_nav('notices');
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo '<div class="card"><h1>持ち主だけに案内を出す</h1><p class="mut">いまの持ち主のページにだけ出します。照会のページ（だれでも見られるページ）には出ません。譲ったあとの前の持ち主にも出ません。メールやスマホの通知は送りません。持ち主が自分のページを開いたとき（同じスマホで外の QR を読み直したときも、案内へのリンクが出ます）に見られます。</p>';
    if (!KP_DEMO) {
        echo '<form method="post">' . kp_csrf() . '<label class="f" for="nt">題名</label><input type="text" id="nt" name="title" maxlength="80" required><label class="f" for="nb">本文</label><textarea id="nb" name="body" maxlength="1000" required></textarea><label class="f" for="nu">リンク（任意・https）</label><input type="text" id="nu" name="url" maxlength="300">'
           . '<label class="f" for="nk">出す相手の証明書の種類</label><select id="nk" name="kind"><option value="">すべて</option>'; foreach (kp_kinds() as $k => $v) echo '<option value="' . $k . '">' . h($v['label']) . '</option>';
        echo '</select><label class="f" for="nn">名前で絞る（任意・登録した名前と同じもの）</label><input type="text" id="nn" name="name" maxlength="80"><label class="f" for="nl">ロットで絞る（任意）</label><input type="text" id="nl" name="lot" maxlength="40"><label class="f" for="ns">出し始める日・終わる日（終わりは空でもよい）</label><div style="display:flex;gap:8px"><input type="date" id="ns" name="starts" value="' . date('Y-m-d') . '"><input type="date" name="ends" aria-label="終わる日"></div>'
           . '<label style="display:block;margin-top:10px"><input type="checkbox" name="alcohol" value="1"> お酒の案内（20歳未満の飲酒の禁止の文を付ける）</label><div class="row"><button class="btn">案内を出す</button></div></form>';
    }
    echo '</div><div class="card"><h2>出した案内</h2>';
    $rows = $db->query('SELECT * FROM notices ORDER BY id DESC LIMIT 100')->fetchAll(); if (!$rows) echo '<p class="mut">まだありません。</p>';
    foreach ($rows as $n) {
        $s = $db->prepare("SELECT COUNT(*) FROM owners o JOIN products p ON p.id = o.product_id WHERE o.active = 1 AND (? = '' OR p.kind = ?) AND (? = '' OR p.lot = ?) AND (? = '' OR p.name = ?)"); $s->execute(array($n['kind'], $n['kind'], $n['lot'], $n['lot'], $n['name'], $n['name']));
        echo '<div style="border-top:1px solid var(--line);padding:8px 0"><b>' . h($n['title']) . '</b> ' . ($n['stopped_at'] ? '<span class="tag">止めた</span>' : '') . '<small class="mut" style="display:block">' . h($n['starts_on'] . ' 〜 ' . $n['ends_on']) . '　相手: ' . h(($n['kind'] !== '' ? kp_kinds()[$n['kind']]['label'] : 'すべて') . ($n['name'] !== '' ? '・' . $n['name'] : '') . ($n['lot'] !== '' ? '・ロット ' . $n['lot'] : '')) . '（いまの持ち主 ' . (int)$s->fetchColumn() . ' 人）</small>'
           . (!$n['stopped_at'] && !KP_DEMO ? '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="stop"><input type="hidden" name="id" value="' . (int)$n['id'] . '"><button class="btn sm gray">止める</button></form>' : '') . '</div>';
    }
    echo '</div>'; kp_foot();
}
function kp_day(string $s): bool { return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); }
function kp_admin_nav(string $on): void
{
    echo '<nav class="tabs noprint" style="margin:12px 0 0">';
    foreach (array('admin' => '証明書', 'notices' => '持ち主への案内', 'rally' => 'スタンプラリー', 'temples' => '御朱印', 'stamps' => '日時の記録', 'lots' => '産地の記録', 'works' => '作品の登録', 'mk' => '機械・メーカー') as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kp_u($p)) . '">' . h($t) . '</a>';
    echo '</nav>';
}

/* ================= 1件の画面（発行元）：来歴・写真・取り消し ================= */
function kp_admin_item(int $id): ?array { $p = kp_product_id($id); return $p && (!KP_DEMO || ($p['demo_by'] !== '' && hash_equals((string)$p['demo_by'], kp_demo_id()))) ? $p : null; }
function kp_page_item(): void
{
    $p = kp_admin_item((int)($_GET['id'] ?? 0)); $msg = ''; $err = '';
    if (!$p) { http_response_code(404); kp_head('証明書｜Kurage 製品パスポート'); kp_top('admin'); echo '<div class="err">見つかりません。</div>'; kp_foot(); return; }
    if (kp_is_machine($p)) { header('Location: ' . kp_mku('machine', array('id' => $p['id']))); exit; }
    $db = kp_db(); $id = (int)$p['id'];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif ($act === 'prov') { $err = kp_prov_add($p, 'issuer', KP_DEMO ? '見本の担当者' : kp_norm((string)($_POST['author'] ?? '')), null); $msg = $err === '' ? '来歴に足しました。' : ''; }
        elseif ($act === 'prov_void') { $db->prepare('UPDATE provenance SET voided_at = ? WHERE id = ? AND product_id = ? AND voided_at IS NULL')->execute(array(kp_now(), (int)($_POST['pv'] ?? 0), $id)); $msg = '取り消しの印を付けました。'; }
        elseif ($act === 'revoke' && !kp_revoked($p)) {
            $r = kp_revoke_reasons()[(int)($_POST['reason'] ?? -1)] ?? null;
            if ($r === null) $err = '理由を選んでください。';
            else {
                $db->prepare('UPDATE products SET revoked_at = ?, revoke_reason = ? WHERE id = ? AND revoked_at IS NULL')->execute(array(kp_now(), $r, $id));
                $db->prepare('UPDATE offers SET used_at = ? WHERE product_id = ? AND used_at IS NULL')->execute(array('取り消し（証明書の取り消し） ' . kp_now(), $id));
                kp_event($id, 'revoked', $r); $msg = '証明書を取り消しました。照会のページと NFT の説明に出ます。';
            }
        } elseif ($act === 'restore' && kp_revoked($p)) { $db->prepare("UPDATE products SET revoked_at = NULL, revoke_reason = '' WHERE id = ?")->execute(array($id)); kp_event($id, 'restored', '取り消しを戻した'); $msg = '取り消しを戻しました。戻したことも記録に残ります。'; }
        elseif ($act === 'erase' && kp_is_person($p)) { $db->prepare("UPDATE products SET person = '', person_show = 0 WHERE id = ?")->execute(array($id)); $db->exec('PRAGMA wal_checkpoint(TRUNCATE)'); kp_event($id, 'person_erased', '氏名を消した'); $msg = '氏名を消しました。元には戻せません。'; }
        elseif ($act === 'photo' && !KP_DEMO && !kp_is_person($p)) {
            $f = !empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name']) ? kp_save_image($_FILES['photo']['tmp_name']) : null;
            if (!$f) $err = '写真を読めませんでした（JPEG・PNG・WebP、12MB・4,000万画素まで）。';
            else { if (preg_match('/^[a-f0-9]{32}\.jpg$/', (string)$p['image'])) @unlink(KP_DATA_DIR . '/images/' . $p['image']); $db->prepare('UPDATE products SET image = ? WHERE id = ?')->execute(array($f, $id)); if ($p['token_id'] !== null) kp_event($id, 'photo', '写真を登録'); $msg = '写真を登録しました。'; }
        } elseif ($act === 'delete' && !KP_DEMO && $p['token_id'] === null && !kp_owner_of($id)) {
            if (preg_match('/^[a-f0-9]{32}\.jpg$/', (string)$p['image'])) @unlink(KP_DATA_DIR . '/images/' . $p['image']);
            foreach (array('provenance', 'events', 'offers', 'owners') as $t) $db->prepare("DELETE FROM $t WHERE product_id = ?")->execute(array($id));
            $db->prepare('UPDATE scans SET product_id = NULL WHERE product_id = ?')->execute(array($id)); $db->prepare('DELETE FROM products WHERE id = ? AND token_id IS NULL')->execute(array($id));
            header('Location: ' . kp_u('admin', array('deleted' => 1))); exit;
        }
        $p = kp_product_id($id);
    }
    $k = kp_kind($p);
    kp_head('証明書｜Kurage 製品パスポート'); kp_top('admin'); kp_admin_nav('admin');
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if (kp_revoked($p)) echo '<div class="res no"><b>取り消し済み</b><div class="c">' . h($p['revoke_reason']) . '（' . h(substr((string)$p['revoked_at'], 0, 10)) . '）</div></div>';
    echo '<div class="card">' . kp_image_html($p) . '<h1>' . h($p['name'] !== '' ? $p['name'] : $p['serial']) . '</h1><dl class="kv"><dt>種類</dt><dd>' . h($k['title']) . '</dd><dt>' . h($k['no']) . '</dt><dd>' . h($p['serial']) . '</dd>';
    if ($k['person']) echo '<dt>氏名</dt><dd>' . ($p['person'] !== '' ? h($p['person']) . ' さん' : '<span class="mut">なし</span>') . '</dd><dt>氏名の公開</dt><dd>' . h(kp_show_levels()[(int)$p['person_show']]) . ' <span class="mut">（決めるのは受け取った本人です）</span></dd>';
    foreach (kp_attrs($p) as $l => $v) echo '<dt>' . h($l) . '</dt><dd>' . h($v) . '</dd>';
    echo ($p['note'] !== '' ? '<dt>メモ（社内）</dt><dd>' . h($p['note']) . '</dd>' : '') . '<dt>証明書の NFT</dt><dd>' . kp_nft_link($p) . '</dd></dl><p style="margin-top:12px"><a class="btn sm ghost" href="' . h(kp_u('labels', array('id' => $id))) . '">QR を出す</a> <a class="btn sm ghost" href="' . h(kp_u('cert', array('id' => $id))) . '">証明書を印刷する</a></p></div>';
    if (!$k['person']) echo '<div class="card"><h2>来歴</h2><p class="mut">展示・修復・鑑定などを、いつの出来事か・だれが書いたか・いつ書いたかを付けて残します。照会のページに出ます。来歴はこのシステムの中の記録で、ブロックチェーンには書きません。</p>' . kp_prov_html($p, true) . '<div style="border-top:1px solid var(--line);margin-top:10px;padding-top:4px">' . kp_prov_form(true) . '</div></div>';
    if (!$k['person'] && !KP_DEMO) echo '<div class="card"><h2>写真</h2><p class="mut">照会のページと NFT の説明に出ます。撮影した場所などの付帯の記録は、保存のときに落とします。作品の写真を載せてよいかは、作家など著作権を持つ人に確かめてください。</p><form method="post" enctype="multipart/form-data">' . kp_csrf() . '<input type="hidden" name="act" value="photo"><input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required><div class="row"><button class="btn ghost">写真を登録する</button></div></form></div>';
    if ($k['person'] && $p['person'] !== '') echo '<div class="card"><h2>氏名を消す</h2><p class="mut">本人から求められたときなどに、氏名だけを消します。ブロックチェーンと NFT の説明には氏名を書いていないので、ここで消せば画面から無くなります。配った紙の証明書と、控え（バックアップ）は別に扱ってください。</p><form method="post" onsubmit="return confirm(\'氏名を消します。元に戻せません。\')">' . kp_csrf() . '<input type="hidden" name="act" value="erase"><button class="btn sm gray">氏名を消す</button></form></div>';
    echo '<div class="card"><h2>証明書の取り消し</h2>';
    if (kp_revoked($p)) echo '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="restore"><button class="btn sm gray">取り消しを戻す（戻したことも記録に残ります）</button></form>';
    elseif ($p['token_id'] === null && !KP_DEMO) echo '<p class="mut">まだ NFT を発行していません。登録の誤りは、消して登録し直せます。</p><form method="post" onsubmit="return confirm(\'この登録を消します。\')">' . kp_csrf() . '<input type="hidden" name="act" value="delete"><button class="btn sm gray">この登録を消す</button></form>';
    else {
        echo '<p class="mut">取り消すと、照会のページに「取り消されています」と理由が出て、受け取り・譲渡・財布への移動ができなくなります。NFT そのものはブロックチェーンに残り、すでに持ち主の財布にあるものは回収できません。</p><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="revoke"><label class="f" for="rr">理由（照会のページに出ます）</label><select id="rr" name="reason">';
        foreach (kp_revoke_reasons() as $i => $r) echo '<option value="' . $i . '">' . h($r) . '</option>';
        echo '</select><div class="row"><button class="btn sm gray">この証明書を取り消す</button></div></form>';
    }
    echo '</div>'; kp_foot();
}
/** 印刷する証明書（A4 横）。発行元は ?p=cert&id=、受け取った人・持ち主は ?p=cert&t=<持ち主の鍵>。 */
function kp_page_cert(): void
{
    $p = null;
    if (isset($_GET['t'])) { $o = kp_owner_by_token((string)$_GET['t']); if ($o && (int)$o['active']) $p = kp_product_id((int)$o['product_id']); }
    elseif (kp_is_admin()) $p = kp_admin_item((int)($_GET['id'] ?? 0));
    if (!$p || kp_revoked($p) || kp_no_nft($p)) { http_response_code(404); kp_head('証明書｜Kurage 製品パスポート'); kp_top(''); echo '<div class="err">この証明書は出せません（見つからないか、取り消されています）。</div>'; kp_foot(); return; }
    $k = kp_kind($p); $a = kp_attrs($p); $text = ''; $who = $p['person'] !== '' ? '上記の方が「' : 'この証明書を受け取った方が「';
    if ($p['kind'] === 'completion') $text = $who . $p['name'] . '」を修了したことを証します。';
    elseif ($p['kind'] === 'award') $text = $who . $p['name'] . '」において' . (isset($a['賞']) ? '「' . $a['賞'] . '」を受賞' : '優れた成績を収め') . 'されたことを証します。';
    kp_head($k['title'] . '｜Kurage 製品パスポート'); kp_top('');
    echo '<style>@page{size:A4 landscape;margin:10mm}.cert{background:#fff;border:3px double var(--bd);padding:34px 40px;margin:12px 0;text-align:center}.cert h1{font-size:34px;letter-spacing:.3em;margin:0 0 18px;font-family:"Hiragino Mincho ProN","Noto Serif JP",serif}.cert .who{font-size:28px;border-bottom:1px solid var(--ink);display:inline-block;padding:0 30px 4px;margin:0 0 16px}.cert .bt{display:grid;grid-template-columns:minmax(0,1fr) 130px;gap:18px;align-items:end;text-align:left;margin-top:20px}@media(max-width:520px){.cert{padding:22px 16px}.cert h1{font-size:25px;letter-spacing:.1em}.cert .bt{grid-template-columns:minmax(0,1fr)}}</style>'
       . '<p class="noprint"><button class="btn sm" onclick="print()">印刷する</button> <span class="mut">A4・横。QR は照会のページを開きます。</span></p><div class="cert"><h1>' . h($k['title']) . '</h1>';
    if ($k['person']) echo ($p['person'] !== '' ? '<div class="who">' . h($p['person']) . ' 殿</div>' : '') . '<p style="font-size:18px">' . h($text) . '</p>';
    else echo kp_image_html($p) . '<p style="font-size:22px;font-weight:800">' . h($p['name'] !== '' ? $p['name'] : $p['serial']) . '</p>';
    echo '<div class="bt"><dl class="kv">'; foreach ($a as $l => $v) if (!($k['person'] && $l === '賞')) echo '<dt>' . h($l) . '</dt><dd>' . h($v) . '</dd>';
    echo '<dt>' . h($k['issuer']) . '</dt><dd>' . h(KP_ORG_NAME) . '</dd><dt>' . h($k['no']) . '</dt><dd>' . h($p['serial']) . '</dd>' . ($p['token_id'] !== null ? '<dt>NFT の番号</dt><dd>#' . (int)$p['token_id'] . '</dd>' : '') . '</dl><div data-qr="' . h(kp_verify_url($p)) . '" class="cq"></div></div></div><style>.cq svg{width:130px;height:130px}</style>' . kp_qr_script();
    kp_foot();
}

/* ================= スタンプラリー（ログインなし・場所ごとの QR） ================= */
function kp_rally(int $id): ?array { $s = kp_db()->prepare('SELECT * FROM rallies WHERE id = ?'); $s->execute(array($id)); return $s->fetch() ?: null; }
function kp_rally_spots(int $id): array { $s = kp_db()->prepare('SELECT * FROM rally_spots WHERE rally_id = ? ORDER BY id'); $s->execute(array($id)); return $s->fetchAll(); }
/** 押せる状態なら ''、押せないなら理由 */
function kp_rally_closed(array $r): string
{
    if ($r['stopped_at'] !== null) return 'このスタンプラリーは、いま止めています。';
    if (date('Y-m-d') < $r['starts_on']) return 'このスタンプラリーは ' . $r['starts_on'] . ' から始まります。';
    if (date('Y-m-d') > $r['ends_on']) return 'このスタンプラリーは ' . $r['ends_on'] . ' で終わりました。';
    return '';
}
function kp_card_by_token(string $t): ?array { if (!preg_match('/^[a-f0-9]{40}$/', $t)) return null; $s = kp_db()->prepare('SELECT * FROM rally_cards WHERE token = ?'); $s->execute(array($t)); return $s->fetch() ?: null; }
function kp_card_cookie(int $rid, string $t): void { setcookie('kp_r_' . $rid, $t, array('expires' => time() + 86400 * 180, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); }
/** 場所の QR（?p=st&k=…）。開いただけでは押さない（リンクの下見で押されないように、ボタンで押す）。 */
function kp_page_stamp(): void
{
    $k = (string)($_GET['k'] ?? ''); $db = kp_db();
    $s = $db->prepare('SELECT * FROM rally_spots WHERE key = ?'); $s->execute(array(preg_match('/^[a-f0-9]{24}$/', $k) ? $k : '-')); $sp = $s->fetch();
    if (!$sp) { http_response_code(404); kp_head('スタンプ｜Kurage 製品パスポート'); kp_top(''); echo '<div class="res no"><b>このスタンプの QR は使えません</b></div>'; kp_foot(); return; }
    $r = kp_rally((int)$sp['rally_id']); $closed = kp_rally_closed($r); $err = '';
    $card = kp_card_by_token((string)($_COOKIE['kp_r_' . $r['id']] ?? '')); if ($card && (int)$card['rally_id'] !== (int)$r['id']) $card = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $closed === '') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        else {
            $db->exec('BEGIN IMMEDIATE');
            try {
                if (!$card) { $t = kp_rand(20); $db->prepare('INSERT INTO rally_cards (rally_id, token, created_at) VALUES (?,?,?)')->execute(array($r['id'], $t, kp_now())); $card = kp_card_by_token($t); }
                $x = $db->prepare('SELECT MAX(at) FROM rally_stamps WHERE card_id = ?'); $x->execute(array($card['id'])); $last = (string)$x->fetchColumn();
                $x = $db->prepare('SELECT 1 FROM rally_stamps WHERE card_id = ? AND spot_id = ?'); $x->execute(array($card['id'], $sp['id'])); $has = (bool)$x->fetchColumn();
                if (!$has && (int)$r['gap_min'] > 0 && $last !== '' && strtotime($last) + 60 * (int)$r['gap_min'] > time()) $err = '次の場所のスタンプは、前のスタンプから ' . (int)$r['gap_min'] . ' 分あとに押せます。';
                elseif (!$has) {
                    $db->prepare('INSERT INTO rally_stamps (card_id, spot_id, at) VALUES (?,?,?)')->execute(array($card['id'], $sp['id'], kp_now()));
                    $x = $db->prepare('SELECT COUNT(*) FROM rally_stamps WHERE card_id = ?'); $x->execute(array($card['id']));
                    if ((int)$x->fetchColumn() >= (int)$r['need']) $db->prepare('UPDATE rally_cards SET done_at = ? WHERE id = ? AND done_at IS NULL')->execute(array(kp_now(), $card['id']));
                }
                $db->exec('COMMIT');
            } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
            kp_card_cookie((int)$r['id'], (string)$card['token']);
            if ($err === '') { header('Location: ' . kp_u('card', array('t' => $card['token'], 'got' => $has ? 0 : 1))); exit; }
        }
    }
    kp_head($sp['name'] . 'のスタンプ｜' . $r['title']); kp_top('');
    echo '<div class="card" style="text-align:center"><p class="mut">' . h($r['title']) . '</p><h1>' . h($sp['name']) . '</h1>' . ($sp['guide'] !== '' ? '<p>' . h($sp['guide']) . '</p>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if ($closed !== '') echo '<div class="warn-msg">' . h($closed) . '</div>';
    else echo '<form method="post">' . kp_csrf() . '<button class="btn big">スタンプを押す</button></form><p class="mut" style="margin-top:10px">会員登録もアプリもいりません。集めたスタンプは、このスマホのブラウザに結び付きます。同じスマホの同じブラウザで続けてください。</p>';
    if ($card) echo '<p><a href="' . h(kp_u('card', array('t' => $card['token']))) . '">いまのスタンプ帳を見る</a></p>';
    echo '</div>'; kp_foot();
}
/** スタンプ帳（?p=card&t=…）。集め終わったら、記念 NFT を受け取る・景品の引き換えの印を付ける。 */
function kp_page_card(): void
{
    $card = kp_card_by_token((string)($_GET['t'] ?? '')); $db = kp_db(); $msg = ''; $err = '';
    if (!$card) { http_response_code(404); kp_head('スタンプ帳｜Kurage 製品パスポート'); kp_top(''); echo '<div class="err">このスタンプ帳は見つかりません。</div>'; kp_foot(); return; }
    $r = kp_rally((int)$card['rally_id']); $self = kp_u('card', array('t' => $card['token']));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif ($card['done_at'] === null) $err = 'まだスタンプが集まっていません。';
        elseif ($act === 'nft') { $err = kp_rally_nft($r, $card); if ($err === '') { $card = kp_card_by_token((string)$card['token']); $o = kp_owner_of((int)$card['product_id']); header('Location: ' . ($o ? kp_u('o', array('t' => $o['token'], 'new' => 1)) : $self)); exit; } }
        elseif ($act === 'redeem' && $r['pin_hash'] !== '' && $card['redeemed_at'] === null) {
            // 数え上げを先に確定させる（同時に送って回数の上限を越えられないように）
            $u = $db->prepare('UPDATE rally_cards SET pin_fail = pin_fail + 1 WHERE id = ? AND pin_fail < 10'); $u->execute(array($card['id']));
            if ($u->rowCount() !== 1) $err = '合言葉の間違いが続いたため、このスタンプ帳では引き換えられません。主催者にお声がけください。';
            elseif (!password_verify((string)($_POST['pin'] ?? ''), (string)$r['pin_hash'])) $err = '係の合言葉が違います。';
            else { $db->prepare('UPDATE rally_cards SET redeemed_at = ?, pin_fail = 0 WHERE id = ? AND redeemed_at IS NULL')->execute(array(kp_now(), $card['id'])); $msg = '引き換え済みにしました。'; }
        }
        $card = kp_card_by_token((string)$card['token']);
    }
    $s = $db->prepare('SELECT spot_id, at FROM rally_stamps WHERE card_id = ?'); $s->execute(array($card['id'])); $got = array(); foreach ($s->fetchAll() as $x) $got[(int)$x['spot_id']] = $x['at'];
    $spots = kp_rally_spots((int)$r['id']); $done = $card['done_at'] !== null;
    if (isset($_GET['got']) && $msg === '' && $err === '') $msg = (int)$_GET['got'] ? 'スタンプを押しました。' : 'この場所のスタンプは、もう押してあります。';
    kp_head('スタンプ帳｜' . $r['title']); kp_top('');
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo '<div class="card"><p class="mut">スタンプ帳</p><h1>' . h($r['title']) . '</h1><p><b>' . count($got) . '</b> / ' . (int)$r['need'] . ' か所' . ($done ? ' <span class="tag ok">集まりました</span>' : '') . '</p><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px">';
    foreach ($spots as $sp) { $on = isset($got[(int)$sp['id']]); echo '<div style="border:2px ' . ($on ? 'solid var(--ok)' : 'dashed var(--line)') . ';border-radius:14px;padding:12px 6px;text-align:center;min-width:0"><div style="font-size:26px;line-height:1.3;color:' . ($on ? 'var(--ok)' : '#b9c7d2') . '">' . ($on ? '済' : '・') . '</div><b style="font-size:13.5px">' . h($sp['name']) . '</b>' . ($on ? '<small class="mut" style="display:block">' . h(substr((string)$got[(int)$sp['id']], 5, 11)) . '</small>' : '') . '</div>'; }
    echo '</div></div>';
    if ($done) {
        if ((int)$r['nft_limit'] > 0) {
            $o = $card['product_id'] ? kp_owner_of((int)$card['product_id']) : null; $pr = $card['product_id'] ? kp_product_id((int)$card['product_id']) : null;
            echo '<div class="card"><h2>来場の記念証（NFT）</h2>';
            if ($pr && $pr['token_id'] !== null) echo '<p>受け取り済みです。NFT #' . (int)$pr['token_id'] . '</p>' . ($o && kp_my_owner($pr, $o) ? '<p><a class="btn" href="' . h(kp_u('o', array('t' => $o['token']))) . '">記念証のページを開く</a></p>' : '');
            else echo '<p class="mut">集めた記念に、ブロックチェーン上の記念証を1つ受け取れます。暗号資産の財布はいりません（' . h(KP_ORG_NAME) . ' が預かります）。売り買いや値上がりのためのものではありません。氏名は聞きません。</p><form method="post" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'発行しています…（20秒ほど）\'">' . kp_csrf() . '<input type="hidden" name="act" value="nft"><button class="btn big">記念証を受け取る</button></form>';
            echo '</div>';
        }
        if ($r['pin_hash'] !== '') {
            echo '<div class="card"><h2>景品の引き換え</h2>' . ($r['reward'] !== '' ? '<p>' . h($r['reward']) . '</p>' : '');
            if ($card['redeemed_at'] !== null) echo '<div class="ok-msg">引き換え済み（' . h(substr((string)$card['redeemed_at'], 0, 16)) . '）</div>';
            else echo '<p class="mut">係の人にこの画面を見せてください。係の人が合言葉を入れると、引き換え済みになります。</p><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="redeem"><input type="password" name="pin" autocomplete="off" aria-label="係の合言葉" placeholder="係の合言葉"><div class="row"><button class="btn ghost">引き換え済みにする</button></div></form>';
            echo '</div>';
        }
    } else echo '<div class="card"><p>まだの場所の QR を読んで、スタンプを集めてください。' . h($r['ends_on']) . ' まで。</p></div>';
    echo '<p class="mut">このページの URL は、あなたのスタンプ帳です。ほかの人に送ると、その人も開けます。</p>'; kp_foot();
}
/** 記念証を1つ作って発行する。1つのスタンプ帳に1つ・ラリー全体の上限まで。返り値はエラー文か '' */
function kp_rally_nft(array $r, array $card): string
{
    if ((int)$r['nft_limit'] < 1) return 'このスタンプラリーに記念証はありません。';
    if ($r['stopped_at'] !== null) return 'このスタンプラリーは、いま止めています。';
    $db = kp_db();
    if (KP_DEMO && !$card['product_id'] && ($e = kp_demo_over()) !== '') return $e;
    $db->exec('BEGIN IMMEDIATE');
    try {
        $c = kp_card_by_token((string)$card['token']);
        if (!$c['product_id']) {
            $s = $db->prepare('SELECT COUNT(*) FROM rally_cards WHERE rally_id = ? AND product_id IS NOT NULL'); $s->execute(array($r['id']));
            if ((int)$s->fetchColumn() >= (int)$r['nft_limit']) { $db->exec('ROLLBACK'); return '記念証は、用意した数の配布が終わりました。'; }
            $pid = kp_add_product('RALLY-' . $r['id'] . '-' . date('ymd') . '-' . strtoupper(kp_rand(5)), $r['title'] . ' 来場記念', '', '', KP_DEMO ? kp_demo_id() : '', 'souvenir', array('event' => $r['title'], 'date' => substr((string)$c['done_at'], 0, 10)));
            $t = kp_rand(20);
            $db->prepare('INSERT INTO owners (product_id, token, label, email, created_at) VALUES (?,?,?,?,?)')->execute(array($pid, $t, '', '', kp_now()));
            $db->prepare('UPDATE rally_cards SET product_id = ? WHERE id = ?')->execute(array($pid, $c['id'])); $c['product_id'] = $pid;
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
    $p = kp_product_id((int)$c['product_id']);
    if ($p['token_id'] === null) {
        $x = kp_issue($p); if (!$x['ok']) return '記念証を発行できませんでした（' . $x['error'] . '）。時間をおいて、もう一度押してください。';
        kp_event((int)$p['id'], 'claimed', 'スタンプを集めた人が受け取り'); if (KP_DEMO) kp_demo_count();
    }
    $o = kp_owner_of((int)$p['id']); if ($o) kp_owner_cookie((int)$p['id'], (string)$o['token']);
    return '';
}
function kp_page_rally(): void
{
    $db = kp_db(); $msg = ''; $err = ''; $id = (int)($_GET['id'] ?? 0); $r = $id ? kp_rally($id) : null;
    if ($r && isset($_GET['csv'])) {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="rally-' . $id . '.csv"'); echo "\xEF\xBB\xBF" . "日付,場所,押された数\r\n";
        $s = $db->prepare('SELECT substr(t.at,1,10) d, s.name, COUNT(*) n FROM rally_stamps t JOIN rally_spots s ON s.id = t.spot_id WHERE s.rally_id = ? GROUP BY d, s.id ORDER BY d, s.id'); $s->execute(array($id));
        foreach ($s->fetchAll() as $x) echo $x['d'] . ',"' . str_replace('"', '""', (preg_match('/^[=+\-@]/', $x['name']) ? "'" : '') . $x['name']) . '",' . $x['n'] . "\r\n";
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (KP_DEMO) $err = 'デモでは、スタンプラリーを作ったり止めたりできません（見本のスタンプラリーで試せます）。';
        elseif ($act === 'stop' && $r) { $db->prepare('UPDATE rallies SET stopped_at = CASE WHEN stopped_at IS NULL THEN ? ELSE NULL END WHERE id = ?')->execute(array(kp_now(), $id)); $r = kp_rally($id); $msg = $r['stopped_at'] ? 'スタンプラリーを止めました。' : 'スタンプラリーを再開しました。'; }
        elseif ($act === 'new') {
            $t = mb_substr(kp_norm((string)($_POST['title'] ?? '')), 0, 60); $s = (string)($_POST['starts'] ?? ''); $e = (string)($_POST['ends'] ?? ''); $need = (int)($_POST['need'] ?? 0); $lim = max(0, min(100000, (int)($_POST['nft_limit'] ?? 0))); $pin = (string)($_POST['pin'] ?? ''); $spots = array();
            foreach (preg_split('/\R/u', (string)($_POST['spots'] ?? '')) as $ln) { $c = array_map('kp_norm', explode('|', str_replace('｜', '|', $ln), 2)); if ($c[0] !== '') $spots[] = array(mb_substr($c[0], 0, 40), mb_substr($c[1] ?? '', 0, 120)); }
            if ($t === '') $err = '名前を入れてください。';
            elseif (!kp_day($s) || !kp_day($e) || $e < $s) $err = '始まりと終わりの日を確かめてください。';
            elseif (count($spots) < 1 || count($spots) > 100) $err = '場所を1〜100か所入れてください。';
            elseif ($need < 1 || $need > count($spots)) $err = '集める数は、1から場所の数までにしてください。';
            elseif ($pin !== '' && strlen($pin) < 6) $err = '係の合言葉は6文字以上にしてください。';
            else {
                $db->beginTransaction();
                $db->prepare('INSERT INTO rallies (title, starts_on, ends_on, need, gap_min, nft_limit, reward, pin_hash, created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute(array($t, $s, $e, $need, max(0, min(1440, (int)($_POST['gap'] ?? 0))), $lim, mb_substr(kp_norm((string)($_POST['reward'] ?? '')), 0, 200), $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : '', kp_now()));
                $id = (int)$db->lastInsertId(); foreach ($spots as $x) $db->prepare('INSERT INTO rally_spots (rally_id, name, guide, key) VALUES (?,?,?,?)')->execute(array($id, $x[0], $x[1], kp_rand(12)));
                $db->commit(); header('Location: ' . kp_u('rally', array('id' => $id))); exit;
            }
        }
    }
    kp_head('スタンプラリー｜Kurage 製品パスポート'); kp_top('admin'); kp_admin_nav('rally');
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if ($r) {
        $n = function (string $w) use ($db, $id) { $s = $db->prepare('SELECT COUNT(*) FROM rally_cards WHERE rally_id = ?' . $w); $s->execute(array($id)); return (int)$s->fetchColumn(); };
        echo '<div class="card noprint"><h1>' . h($r['title']) . '</h1><dl class="kv"><dt>期間</dt><dd>' . h($r['starts_on'] . ' 〜 ' . $r['ends_on']) . ($r['stopped_at'] ? ' <span class="tag ng">止めています</span>' : '') . '</dd><dt>集める数</dt><dd>' . (int)$r['need'] . ' か所</dd><dt>始めたスタンプ帳</dt><dd>' . $n('') . ' 冊</dd><dt>集め終わった</dt><dd>' . $n(' AND done_at IS NOT NULL') . ' 冊</dd><dt>記念証</dt><dd>' . $n(' AND product_id IS NOT NULL') . ' / ' . (int)$r['nft_limit'] . '</dd><dt>景品の引き換え</dt><dd>' . $n(' AND redeemed_at IS NOT NULL') . ' 件</dd></dl>'
           . '<p class="mut" style="margin-top:8px">スタンプ帳の数は、スマホのブラウザごとに数えます。人の数とは限りません。</p><p><button class="btn sm" onclick="print()">QR を印刷する</button> <a class="btn sm ghost" href="' . h(kp_u('rally', array('id' => $id, 'csv' => 1))) . '">日ごと・場所ごとの数（CSV）</a></p>'
           . (!KP_DEMO ? '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="stop"><button class="btn sm gray">' . ($r['stopped_at'] ? '再開する' : '止める') . '</button></form>' : '') . '</div><div class="qrs">';
        foreach (kp_rally_spots($id) as $sp) { $s = $db->prepare('SELECT COUNT(*) FROM rally_stamps WHERE spot_id = ?'); $s->execute(array($sp['id'])); $u = kp_abs('st', array('k' => $sp['key'])); echo '<div><b>' . h($r['title']) . '</b><div data-qr="' . h($u) . '"></div><b style="font-size:17px">' . h($sp['name']) . '</b><small>' . h($sp['guide']) . '</small><small class="noprint">押された数 ' . (int)$s->fetchColumn() . '　<a href="' . h($u) . '">この場所を開く</a></small></div>'; }
        echo '</div>' . kp_qr_script() . '<p class="mut noprint" style="margin-top:12px">QR は写真に撮れば、その場に行かなくても押せます。行ったことの確かめが要る催しでは、係の人が QR を見せる場所を作る、次のスタンプまでの時間を空ける、といったやり方を合わせてください。</p>';
        kp_foot(); return;
    }
    if (!KP_DEMO) echo '<div class="card"><h1>スタンプラリーを作る</h1><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="new"><label class="f" for="rt">名前</label><input type="text" id="rt" name="title" maxlength="60" required><label class="f">期間</label><div style="display:flex;gap:8px"><input type="date" name="starts" aria-label="始まりの日" value="' . date('Y-m-d') . '" required><input type="date" name="ends" aria-label="終わりの日" required></div>'
        . '<label class="f" for="rs">場所（1行に1か所。<code>名前|案内</code>）</label><textarea id="rs" name="spots" required placeholder="駅前の広場|時計台の横&#10;商店街の入口|案内所の窓"></textarea><label class="f" for="rn">集める数</label><input type="number" id="rn" name="need" min="1" max="100" value="3"><label class="f" for="rg">次のスタンプまで空ける分（0 = 空けない）</label><input type="number" id="rg" name="gap" min="0" max="1440" value="0">'
        . '<label class="f" for="rl">記念証（NFT）の数の上限（0 = 出さない）</label><input type="number" id="rl" name="nft_limit" min="0" max="100000" value="0"><p class="mut">1つごとに発行の手数料がかかります。発行の窓口の1日の上限（KP_MAX_ISSUE_PER_DAY）も確かめてください。</p><label class="f" for="rw">景品の案内（任意）</label><input type="text" id="rw" name="reward" maxlength="200"><label class="f" for="rp">係の合言葉（景品を引き換えるとき・6文字以上・使わないなら空）</label><input type="password" id="rp" name="pin" autocomplete="new-password"><div class="row"><button class="btn">作る</button></div></form></div>';
    echo '<div class="card"><h2>スタンプラリー</h2>'; $rows = $db->query('SELECT * FROM rallies ORDER BY id DESC LIMIT 100')->fetchAll(); if (!$rows) echo '<p class="mut">まだありません。</p>';
    foreach ($rows as $x) echo '<p><a class="btn ghost" href="' . h(kp_u('rally', array('id' => $x['id']))) . '">' . h($x['title']) . '</a> <span class="mut">' . h($x['starts_on'] . ' 〜 ' . $x['ends_on']) . ($x['stopped_at'] ? '・止めています' : '') . '</span></p>';
    echo '</div>'; kp_foot();
}

/* ================= デモの数の上限と見本 ================= */
function kp_demo_over(): string
{
    $db = kp_db(); $day = date('Y-m-d'); $s = $db->prepare('SELECT n FROM demo_issues WHERE net = ? AND day = ?'); $s->execute(array(kp_net(), $day));
    if ((int)$s->fetchColumn() >= KP_DEMO_DAILY) return 'デモで出荷できるのは、1日に ' . KP_DEMO_DAILY . ' 個までです。出荷済みの見本で試してください。';
    if ((int)$db->query('SELECT COALESCE(SUM(n),0) FROM demo_issues WHERE day = ' . $db->quote($day))->fetchColumn() >= KP_DEMO_DAILY_TOTAL) return '今日のデモの出荷は上限に達しました。明日またお試しください。';
    return '';
}
function kp_demo_count(): void { kp_db()->prepare('INSERT INTO demo_issues (net, day, n) VALUES (?,?,1) ON CONFLICT(net, day) DO UPDATE SET n = n + 1')->execute(array(kp_net(), date('Y-m-d'))); }
/** デモの見本（どれも架空）。名前, 氏名, 項目, 写真 */
function kp_demo_sample(string $kind): array
{
    $y = date('Y'); $d = date('Y-m-d');
    switch ($kind) {
        case 'artwork': return array('朝の港（見本の作品）', '', array('artist' => '見本 花子', 'year' => $y, 'medium' => 'キャンバスに油彩', 'size' => '53.0×45.5cm', 'edition' => '1/1'), 'sample-art.jpg');
        case 'limited': return array('見本の純米大吟醸 720ml', '', array('maker' => '見本酒造', 'number' => random_int(1, 300) . '/300', 'released' => $d), 'sample-sake.jpg');
        case 'completion': return array('見本の安全講習', '見本 太郎', array('organizer' => '見本協会', 'date' => $d), '');
        case 'award': return array('第1回 見本大会', '見本 花子', array('prize' => '優勝', 'organizer' => '見本連盟', 'date' => $d), '');
    }
    $n = array('見本のハンドバッグ', '見本の腕時計', '見本の美容液', '見本のスニーカー', '見本の産業用ポンプ'); return array($n[random_int(0, count($n) - 1)], '', array(), '');
}
function kp_demo_seed(PDO $db): void
{
    if ((int)$db->query('SELECT COUNT(*) FROM rallies')->fetchColumn() === 0) {
        $db->prepare('INSERT INTO rallies (title, starts_on, ends_on, need, gap_min, nft_limit, reward, pin_hash, created_at) VALUES (?,?,?,?,0,2000,?,?,?)')->execute(array('くらげ商店街 見本スタンプラリー', '2026-12-27', '2030-12-31', 3, '見本の景品（実際の景品はありません）。係の合言葉は kurage です。', password_hash('kurage', PASSWORD_DEFAULT), kp_now()));
        $id = (int)$db->lastInsertId(); foreach (array(array('駅前の広場', '時計台の横（見本）'), array('商店街の入口', '案内所の窓（見本）'), array('川べりの公園', '東屋の柱（見本）')) as $x) $db->prepare('INSERT INTO rally_spots (rally_id, name, guide, key) VALUES (?,?,?,?)')->execute(array($id, $x[0], $x[1], kp_rand(12)));
    }
    if ((int)$db->query('SELECT COUNT(*) FROM notices')->fetchColumn() === 0) {
        foreach (array(array('次の個展のご案内（見本）', "作品をお持ちの方を、初日の前日の内覧にご招待します（見本の案内です）。", 'artwork', 0), array('来年の新酒の先行のご案内（見本）', "この限定酒をお持ちの方に、来年の新酒のお知らせを先にお届けします（見本の案内です）。", 'limited', 1), array('次の催しのご案内（見本）', "スタンプを集めてくださった方に、次の催しをお知らせします（見本の案内です）。", 'souvenir', 0)) as $x)
            $db->prepare('INSERT INTO notices (title, body, url, kind, lot, name, alcohol, starts_on, ends_on, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute(array($x[0], $x[1], '', $x[2], '', '', $x[3], date('Y-m-d'), '', kp_now()));
    }
    kp_kiroku_seed($db); kp_goshuin_seed($db); kp_machine_seed($db);
}

require __DIR__ . '/kpassport_kiroku.php';
require __DIR__ . '/kpassport_goshuin.php';
require __DIR__ . '/kpassport_machine.php';
/* ================= 入口 ================= */
if (PHP_SAPI === 'cli') { exit(kp_cli($argv)); }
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
    case 'item': kp_is_admin() ? kp_page_item() : kp_page_login(); break;
    case 'notices': kp_is_admin() ? kp_page_notices() : kp_page_login(); break;
    case 'rally': kp_is_admin() ? kp_page_rally() : kp_page_login(); break;
    case 'cert': kp_page_cert(); break;
    case 'img': kp_page_img(); break;
    case 'st': kp_page_stamp(); break;
    case 'card': kp_page_card(); break;
    case 'stamps': kp_is_admin() ? kp_page_stamps() : kp_page_login(); break;
    case 'ts': kp_page_ts(); break;
    case 'lots': kp_actor('lot') ? kp_page_lots() : kp_page_login(); break;
    case 'lot': kp_page_lot(); break;
    case 'slip': kp_page_slip_img(); break;
    case 'works': kp_actor('work') ? kp_page_works() : kp_page_login(); break;
    case 'w': kp_page_writer(); break;
    case 'cron': kp_page_cron(); break;
    case 'temples': kp_is_admin() ? kp_page_temples() : kp_page_login(); break;
    case 'gdesk': kp_page_gdesk(); break;
    case 'gs': kp_page_goshuin(); break;
    case 'gb': kp_page_gbook(); break;
    case 'm': kp_page_machine(); break;
    case 'mdoc': kp_page_mdoc(); break;
    case 'mk': kp_page_mk(); break;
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
       . '<form method="get" class="row"><input type="hidden" name="p" value="v"><label class="f" for="s">製造番号で照会する（QR が読めないとき）</label><input type="text" id="s" name="s" autocomplete="off" placeholder="例: KP-2026-000001"><span class="mut">証明書番号（作品・限定品・修了証・表彰状・記念証）でも照会できます。</span><button class="btn">照会する</button></form></div>';
    if (KP_DEMO) {
        echo kp_share();
        echo '<div class="card"><h2>証明書の種類</h2><p>製品のほかに、<b>作品証明書</b>（作家名・技法・来歴つき）、<b>限定品</b>（限定番号つき）、<b>修了証・表彰状</b>（氏名を出すかは本人が決める）の見本を発行できます。場所ごとの QR でスタンプを集める<b>スタンプラリー</b>と、集めた人への記念証も試せます。</p><p><a class="btn sm ghost" href="' . h(kp_u('admin')) . '">見本の証明書を発行する</a> <a class="btn sm ghost" href="' . h(kp_u('rally')) . '">見本のスタンプラリー</a></p></div>' . kp_demo_new_cards() . '<div class="card"><h2>デモの流れ</h2><ol style="margin:0;padding-left:1.3em"><li>「出荷（デモ）」で見本の' . h(KP_PRODUCT_LABEL) . 'を出荷すると、NFT を1つ' . h(kp_chain_name()) . 'に発行します。</li><li>外の QR（照会）をスマホで読むと、本物の登録が見られます。</li><li>中の QR（受け取り）を読むと、あなたが持ち主として登録されます。</li><li>持ち主のページで「譲る」を押すと、次の持ち主へ引き継ぐリンクができます。MetaMask などの財布があれば、NFT を自分の財布へ移せます。</li></ol>'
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
    if (kp_is_machine($p)) { kp_m_verify($p); return; }
    $st = kp_scan_stats((int)$p['id']); $k = kp_kind($p); $lb = $k['label'];
    $owner = kp_owner_of((int)$p['id']);
    $chain = kp_chain_owner($p);
    $warn = $k['warn'] && $st['places'] >= KP_WARN_PLACES;
    if ($warn) {
        $s = kp_db()->prepare("SELECT COUNT(*) FROM events WHERE product_id = ? AND kind = 'warn' AND at >= ?"); $s->execute(array($p['id'], date('Y-m-d H:i:s', time() - 86400)));
        if (!(int)$s->fetchColumn()) kp_event((int)$p['id'], 'warn', '30日のうちに ' . $st['places'] . ' か所から照会');
    }
    $cls = $warn ? 'warn' : 'yes';
    if (kp_revoked($p)) echo '<div class="res no"><b>この証明書は取り消されています</b><div class="c">' . h($p['serial']) . '</div></div><div class="err">' . h(substr((string)$p['revoked_at'], 0, 10)) . ' に ' . h(KP_ORG_NAME) . ' が取り消しました。理由: ' . h($p['revoke_reason']) . '</div>';
    else echo '<div class="res ' . $cls . '"><b>' . ($warn ? '本物の登録あり（注意）' : h($k['found'])) . '</b><div class="c">' . h($p['serial']) . '</div></div>';
    if (kp_my_owner($p, $owner)) echo '<div class="ok-msg">この' . h($lb) . 'の' . ($k['person'] ? '受け取った人' : '持ち主') . 'として登録したスマホで開いています。<a href="' . h(kp_u('o', array('t' => $owner['token']))) . '">自分のページを開く</a>' . (($nn = count(kp_notices_for($p))) ? '（' . h(KP_ORG_NAME) . ' からの案内が ' . $nn . ' 件）' : '') . '</div>';
    if ($warn) echo '<div class="warn-msg">この番号は、この30日のうちに <b>' . $st['places'] . ' か所</b>の別々の場所から照会されています。QR コードが写されて、偽物に使われているおそれがあります。お手元の' . h($lb) . 'の持ち主の記録と合っているか確かめてください。</div>';
    if (!$coded) echo '<div class="warn-msg">番号を手で入れて照会しました。QR から開いたときだけ付く照合の記号がないため、箱やタグの QR を読んで照会し直すと確実です。</div>';
    echo '<div class="card">' . kp_image_html($p) . '<dl class="kv"><dt>' . h($p['kind'] === 'product' ? $lb : $k['name']) . '</dt><dd>' . h($p['name'] !== '' ? $p['name'] : '（名前の登録なし）') . '</dd>'
       . ($k['person'] ? '<dt>氏名</dt><dd>' . kp_person_text($p, $coded) . '</dd>' : '');
    foreach (kp_attrs($p) as $l => $v) echo '<dt>' . h($l) . '</dt><dd>' . h($v) . '</dd>';
    echo '<dt>' . h($k['issuer']) . '</dt><dd>' . h(KP_ORG_NAME) . '</dd><dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd><dt>' . ($k['person'] ? '受け取り' : '持ち主') . '</dt><dd>' . kp_owner_text($p, $owner, $chain) . '</dd>'
       . '<dt>照会の回数</dt><dd>30日で ' . $st['n'] . ' 回（' . $st['places'] . ' か所から）</dd></dl></div>';
    if (($pv = kp_prov_html($p)) !== '') echo '<div class="card"><h2>来歴</h2>' . $pv . '<p class="mut">来歴は ' . h(KP_ORG_NAME) . ' のシステムに書かれた記録です。書かれた内容が事実かどうかを、ブロックチェーンが確かめるものではありません。</p></div>';
    kp_timeline($p);
    if ($p['kind'] === 'product') echo '<div class="card"><h2>' . h($lb) . 'を買った方へ</h2><p class="mut">持ち主として登録するには、箱の中（封の下）にある「受け取り」の QR を読んでください。外の QR では登録できません。</p></div>';
    elseif (!kp_auto_kind((string)$p['kind'])) echo '<div class="card"><h2>' . h($lb) . 'を受け取った方へ</h2><p class="mut">登録するには、証明書と別に渡された「受け取り」の QR を読んでください。この照会の QR では登録できません。</p></div>';
    if (!kp_is_person($p) && $p['kind'] !== 'product') echo '<p class="mut">この証明書が示すのは、' . h(KP_ORG_NAME) . ' が発行したという記録と、いまの持ち主の登録です。QR の貼り替えや、中身・本人の確かめは、実物と合わせて行ってください。</p>';
    kp_foot();
}
function kp_owner_text(array $p, ?array $owner, ?array $chain): string
{
    if (kp_is_person($p)) return $owner ? '<span class="tag ok">本人が受け取り済み</span> <span class="mut">（' . h(substr((string)$owner['created_at'], 0, 10)) . '）</span>' : '<span class="tag">まだ受け取りの登録はありません</span>';
    if ($chain && !$chain['custody']) return '<span class="tag ok">持ち主の財布にあります</span> <code>' . h(kp_short_addr($chain['owner'])) . '</code>';
    if ($owner) return '<span class="tag ok">持ち主が登録済み</span> ' . h($owner['label'] !== '' ? mb_substr($owner['label'], 0, 1) . '＊＊ さん' : '') . '<span class="mut">（' . h(substr((string)$owner['created_at'], 0, 10)) . ' から・NFT は ' . h(KP_ORG_NAME) . ' が預かり）</span>';
    return $p['token_id'] === null && !kp_no_nft($p) ? '<span class="tag">証明書の発行前</span>' : '<span class="tag">まだ持ち主の登録はありません</span>';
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
    if (kp_revoked($p)) { echo '<div class="res no"><b>この証明書は取り消されています</b><div class="c">' . h($p['serial']) . '</div></div><div class="card"><p>受け取りの登録はできません。' . h(KP_ORG_NAME) . ' にお問い合わせください。</p></div>'; kp_foot(); return; }
    $lb = kp_noun($p); $person = kp_is_person($p);
    $owner = kp_owner_of((int)$p['id']); $chain = kp_chain_owner($p);
    if ($owner || ($chain && !$chain['custody'])) {
        $mine = $owner && isset($_COOKIE['kp_o_' . $p['id']]) && hash_equals((string)$owner['token'], (string)$_COOKIE['kp_o_' . $p['id']]);
        if ($mine) { header('Location: ' . kp_u('o', array('t' => $owner['token']))); exit; }
        if ($person) { echo '<div class="res warn"><b>すでに受け取り済みです</b><div class="c">' . h($p['serial']) . '</div></div><div class="card"><p>この' . h($lb) . 'は、すでに受け取りの登録があります。心当たりがないときは、' . h(KP_ORG_NAME) . ' にお問い合わせください。</p></div>'; kp_foot(); return; }
        echo '<div class="res warn"><b>すでに持ち主がいます</b><div class="c">' . h($p['serial']) . '</div></div>'
           . '<div class="card"><p>この' . h($lb) . 'には、すでに持ち主の登録があります。中古でお求めになった場合は、前の持ち主から「譲るリンク」を受け取ってください。</p><p class="mut">新品でお求めになったのにこの表示が出た場合は、受け取りの QR が写されて使われたおそれがあります。お買い求めのお店か ' . h(KP_ORG_NAME) . ' にお問い合わせください。</p></div>';
        kp_foot(); return;
    }
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        else {
            $label = trim(mb_substr(kp_norm((string)($_POST['label'] ?? '')), 0, 30));
            $email = trim(mb_substr(kp_norm((string)($_POST['email'] ?? '')), 0, 120));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'メールアドレスの形が違います。';
            elseif ($p['token_id'] === null && !kp_no_nft($p) && !($r = kp_issue($p))['ok']) $err = '証明書の発行ができませんでした（' . $r['error'] . '）。時間をおいてお試しください。';
            else {
                $t = kp_rand(20);
                try {
                    kp_db()->prepare('INSERT INTO owners (product_id, token, label, email, created_at) VALUES (?,?,?,?,?)')->execute(array($p['id'], $t, $person ? '' : $label, $email, kp_now()));
                    if ($person) kp_db()->prepare('UPDATE products SET person_show = ? WHERE id = ?')->execute(array(kp_show_in(), $p['id']));
                } catch (PDOException $e) { header('Location: ' . kp_u('claim', array('s' => $serial, 'k' => $k))); exit; }
                kp_event((int)$p['id'], 'claimed', $person ? '受け取った人が登録' : '最初の持ち主が登録');
                kp_owner_cookie((int)$p['id'], $t);
                header('Location: ' . kp_u('o', array('t' => $t, 'new' => 1))); exit;
            }
        }
    }
    echo '<div class="res yes"><b>' . h(kp_kind($p)['found']) . '</b><div class="c">' . h($p['serial']) . '</div></div>' . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if ($person) {
        echo '<div class="card"><h1>' . h($lb) . 'を受け取る</h1><p>「' . h($p['name']) . '」の' . h($lb) . 'を、受け取った人として登録します。</p><form method="post">' . kp_csrf() . kp_show_form(0)
           . '<label class="f" for="email">メールアドレス（任意・自分のページの URL をなくしたときの連絡用）</label><input type="email" id="email" name="email" maxlength="120" autocomplete="email"><div class="row"><button class="btn big">受け取る</button></div></form></div>';
        kp_foot(); return;
    }
    echo '<div class="card"><h1>持ち主として登録する</h1><p>' . h($p['name']) . ' の持ち主として、あなたを登録します。' . (kp_no_nft($p) ? '登録すると、機械のページに「持ち主の登録があります」と出て、持ち主だけの書類と記録を開けます。中古で売るときは、持ち主のページから次の会社へ引き継げます。</p>' : '登録すると、この' . h($lb) . 'の証明書（NFT）の持ち主になり、照会のページに「持ち主が登録済み」と出ます。</p>'
       . '<p class="mut">NFT は、あなたが財布（MetaMask など）を作るまで ' . h(KP_ORG_NAME) . ' が預かります。財布がなくても、持ち主のページから譲ることができます。</p>')
       . '<form method="post">' . kp_csrf() . '<label class="f" for="label">' . (kp_is_machine($p) ? '会社か担当の方の名前（機械のページには出ません）' : 'お名前（ニックネームで可・照会のページには頭の1文字だけ出ます）') . '</label><input type="text" id="label" name="label" maxlength="30">'
       . '<label class="f" for="email">メールアドレス（任意・持ち主のページの URL をなくしたときの連絡用）</label><input type="email" id="email" name="email" maxlength="120" autocomplete="email">'
       . '<div class="row"><button class="btn big">持ち主として登録する</button></div></form></div>';
    kp_foot();
}

function kp_owner_cookie(int $pid, string $t): void { setcookie('kp_o_' . $pid, $t, array('expires' => time() + 86400 * 365 * 5, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); }
/** 氏名の公開の範囲を選ぶ欄（はじめは「だれにも出さない」）。 */
function kp_show_form(int $now): string
{
    $o = '<fieldset style="border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin:10px 0"><legend style="font-weight:800;font-size:14px">照会のページに氏名を出すか（あとで変えられます）</legend>';
    foreach (kp_show_levels() as $i => $t) $o .= '<label style="display:block;margin:5px 0"><input type="radio" name="show" value="' . $i . '"' . ($i === $now ? ' checked' : '') . '> ' . h($t) . '</label>';
    return $o . '<p class="mut" style="margin:6px 0 0">18歳未満の方は、保護者の方と決めてください。どれを選んでも、氏名はブロックチェーンと NFT の説明には書きません。</p></fieldset>';
}
function kp_show_in(): int { $v = (string)($_POST['show'] ?? '0'); return in_array($v, array('1', '2'), true) ? (int)$v : 0; }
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
    if (!(int)$o['active']) { echo '<div class="res warn"><b>この' . h(kp_noun($p)) . 'は譲渡済みです</b></div><div class="card"><p>' . h(substr((string)$o['ended_at'], 0, 10)) . ' に次の持ち主へ譲りました。このリンクではもう操作できません。</p><p><a href="' . h(kp_u('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial'])))) . '">照会のページを見る</a></p></div>'; kp_foot(); return; }
    $msg = ''; $err = ''; $person = kp_is_person($p); $rev = kp_revoked($p); $held = kp_g_held($p);
    $chain = kp_chain_owner($p, true);
    // 財布へ移したあと、財布どうしで別の住所へ送られていたら、この持ち主の登録はもう NFT を持っていない
    $moved = $chain && !$chain['custody'] && (string)$o['wallet'] !== '' && strtolower((string)$chain['owner']) !== strtolower((string)$o['wallet']);
    if ($moved) {
        echo '<div class="res warn"><b>NFT は別の財布へ移っています</b></div><div class="card"><p>あなたが受け取った財布 <code>' . h(kp_short_addr((string)$o['wallet'])) . '</code> から、NFT が別の財布 <code>' . h(kp_short_addr((string)$chain['owner'])) . '</code> へ送られています。財布どうしで譲った場合は、新しい持ち主の財布が証明になります。</p><p><a href="' . h(kp_u('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial'])))) . '">照会のページを見る</a></p></div>';
        kp_foot(); return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif ($person && ($_POST['act'] ?? '') === 'show') {
            kp_db()->prepare('UPDATE products SET person_show = ? WHERE id = ?')->execute(array(kp_show_in(), $p['id'])); $p = kp_product_id((int)$p['id']); $msg = '氏名の公開の範囲を変えました：' . kp_show_levels()[(int)$p['person_show']];
        } elseif (($_POST['act'] ?? '') === 'prov' && !$person && !$rev && KP_OWNER_NOTES) {
            $err = kp_prov_add($p, 'owner', ((string)$o['label'] !== '' ? mb_substr((string)$o['label'], 0, 1) . '＊＊ さん' : '持ち主') . '（持ち主）', (int)$o['id']); if ($err === '') $msg = kp_is_machine($p) ? '記録に足しました。「持ち主の記入」として残ります。' : '来歴に足しました。照会のページに「持ち主の記入」として出ます。';
        } elseif ($rev || ($person && in_array($_POST['act'] ?? '', array('offer', 'wallet'), true))) {
            $err = $rev ? 'この証明書は取り消されているため、操作できません。' : '氏名の入る証明書は、譲ったり財布へ移したりできません。';
        } elseif ($held && in_array($_POST['act'] ?? '', array('offer', 'wallet'), true)) {
            $err = 'この御朱印は、寺社の決まりで、譲ったり財布へ移したりできません。';
        } elseif (($_POST['act'] ?? '') === 'offer') {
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
                elseif (kp_g_held($p)) $err = 'この御朱印は、寺社の決まりで、譲ったり財布へ移したりできません。';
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
    if (!empty($_GET['new']) && $err === '') $msg = $msg ?: ($person ? '受け取りました。このページの URL は、あなただけのページです。ブックマークしておいてください。' : '持ち主として登録しました。このページの URL は、あなただけの持ち主のページです。ブックマークしておいてください。');
    if ($rev) echo '<div class="res no"><b>この証明書は取り消されています</b><div class="c">' . h($p['revoke_reason']) . '（' . h(substr((string)$p['revoked_at'], 0, 10)) . '）</div></div>';
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo kp_notices_html($p) . '<div class="card">' . kp_image_html($p) . '<h1>' . h($p['name'] !== '' ? $p['name'] : $p['serial']) . ($person ? ' の' . h(kp_noun($p)) : ' の持ち主のページ') . '</h1><dl class="kv"><dt>' . h(kp_kind($p)['no']) . '</dt><dd>' . h($p['serial']) . '</dd>';
    foreach (kp_attrs($p) as $l => $v) echo '<dt>' . h($l) . '</dt><dd>' . h($v) . '</dd>';
    $nn = kp_no_nft($p); $mc = kp_is_machine($p);
    echo ($nn ? '' : '<dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd>')
       . '<dt>' . ($person ? '受け取った人' : '持ち主') . '</dt><dd>' . h($person ? ($p['person'] !== '' ? $p['person'] . ' さん' : 'あなた') : ($o['label'] !== '' ? $o['label'] . ' さん' : 'あなた')) . '（' . h(substr((string)$o['created_at'], 0, 10)) . ' から）</dd>' . ($nn ? '' : '<dt>NFT の場所</dt><dd>'
       . ($chain && !$chain['custody'] ? 'あなたの財布 <code>' . h(kp_short_addr($chain['owner'])) . '</code>' : h(KP_ORG_NAME) . ' が預かり中') . '</dd>') . '</dl>'
       . '<p style="margin-top:10px"><a href="' . h($mc ? kp_u('m', array('k' => $p['mkey'])) : kp_u('v', array('s' => $p['serial'], 'c' => kp_check((string)$p['serial'])))) . '">' . ($mc ? '機械のページ' : '照会のページ') . '（だれでも見られるページ）を見る</a>' . (!$rev && !$nn && $p['kind'] !== 'product' ? '　<a href="' . h(kp_u('cert', array('t' => $t))) . '">証明書を印刷する</a>' : '') . '</p></div>';
    if ($person) {
        echo '<div class="card"><h2>氏名の公開</h2><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="show">' . kp_show_form((int)$p['person_show']) . '<button class="btn ghost">この範囲にする</button></form></div>'
           . '<div class="card"><p class="mut">この' . h(kp_noun($p)) . 'はあなたの記録なので、ほかの人に譲ったり、自分の財布へ移したりはできません。NFT は ' . h(KP_ORG_NAME) . ' が預かります。氏名を消してほしいときは、' . h(KP_ORG_NAME) . ' に連絡してください。</p></div>';
        kp_timeline($p); kp_foot(); return;
    }
    if ($mc) echo '<div class="card"><h2>取扱説明書・書類</h2>' . kp_m_docs_html($p, $t) . '</div>';
    if ($rev) { kp_timeline($p); kp_foot(); return; }
    $pv = kp_prov_html($p);
    $canWrite = KP_OWNER_NOTES && !kp_auto_kind((string)$p['kind']);
    if ($pv !== '' || $canWrite) echo '<div class="card"><h2>' . ($mc ? '修理・点検などの記録' : '来歴') . '</h2>' . ($pv !== '' ? $pv : '<p class="mut">まだありません。</p>') . ($canWrite ? '<div style="border-top:1px solid var(--line);margin-top:10px;padding-top:4px">' . kp_prov_form(false, $p) . '</div>' : '') . '</div>';
    if ($held) {
        echo '<div class="card"><h2>譲ること・財布へ移すこと</h2><p class="mut">' . ($chain && !$chain['custody'] ? 'NFT は、すでにあなたの財布にあります。この御朱印は、寺社の決まりで、このシステムから譲ることはできません。財布の中の NFT の動きは、このシステムでは止められません。' : 'この御朱印は、寺社の決まりで、譲るリンクを作ったり、自分の財布へ移したりできません。NFT は ' . h(KP_ORG_NAME) . ' が預かっています。') . '</p></div>';
        kp_timeline($p); kp_foot(); return;
    }
    // 譲る
    $code = (string)($_SESSION['kp_offer_' . $o['id']] ?? '');
    if ($code !== '') { $s = kp_db()->prepare('SELECT used_at FROM offers WHERE code = ?'); $s->execute(array($code)); if ($s->fetchColumn() !== null) $code = ''; }
    echo '<div class="card"><h2>' . ($mc ? '次の会社へ引き継ぐ（中古で売る・譲る）' : '譲る（中古で売る・あげる）') . '</h2>';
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
    if (kp_revoked($p) || kp_is_person($p)) { echo '<div class="err">この譲るリンクは使えません（証明書が取り消されているか、譲れない種類です）。</div>'; kp_foot(); return; }
    if (kp_g_held($p)) { echo '<div class="err">この譲るリンクは使えません。この御朱印は、寺社の決まりで譲れません。</div>'; kp_foot(); return; }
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
                    kp_event((int)$p['id'], 'handed', '前の持ち主から次の持ち主へ' . ($p['token_id'] !== null ? '（NFT は ' . KP_ORG_NAME . ' が預かり）' : ''));
                    kp_owner_cookie((int)$p['id'], $t);
                    header('Location: ' . kp_u('o', array('t' => $t, 'new' => 1))); exit;
                }
            }
        }
    }
    echo ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<div class="card"><h1>' . h($p['name'] !== '' ? $p['name'] : $p['serial']) . ' を受け取る</h1><dl class="kv"><dt>' . h(kp_kind($p)['no']) . '</dt><dd>' . h($p['serial']) . '</dd>' . (kp_no_nft($p) ? '' : '<dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd>') . '</dl>'
       . '<p style="margin-top:8px">「受け取る」を押すと、あなたが新しい持ち主になり、前の持ち主の登録は終わります。</p><form method="post">' . kp_csrf()
       . '<label class="f" for="label">' . (kp_is_machine($p) ? '会社か担当の方の名前（機械のページには出ません）' : 'お名前（ニックネームで可）') . '</label><input type="text" id="label" name="label" maxlength="30"><label class="f" for="email">メールアドレス（任意）</label><input type="email" id="email" name="email" maxlength="120">'
       . '<div class="row"><button class="btn big">受け取る</button></div></form></div>';
    kp_foot();
}

function kp_page_meta(): void
{
    $id = (int)($_GET['id'] ?? 0);
    $s = kp_db()->prepare('SELECT * FROM products WHERE token_id = ?'); $s->execute(array($id)); $p = $s->fetch();
    header('Content-Type: application/json; charset=utf-8'); header('Access-Control-Allow-Origin: *'); header('Cache-Control: public, max-age=300');
    if (!$p && ($a = kp_batch_meta($id))) { echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); return; }
    if (!$p) { http_response_code(404); echo json_encode(array('error' => 'not found')); return; }
    $img = kp_image_url($p, true) ?: rtrim(dirname(kp_abs()), '/') . '/kpassport-mascot.png';
    // 氏名は、本人が公開を選んでいてもここには書かない（NFT の説明は外のサイトに写しが残るため）
    $k = kp_kind($p); $lb = $k['label']; $attr = array();
    if ($p['kind'] !== 'product') foreach (kp_attrs($p) as $l => $v) $attr[] = array('trait_type' => $l, 'value' => $v);
    $desc = $p['kind'] === 'product' ? KP_ORG_NAME . ' が出荷した' . $lb . 'の証明書です。この NFT を持っている人が、この' . $lb . 'の持ち主です。'
        : KP_ORG_NAME . ' が発行した' . $k['title'] . 'です。' . ($k['person'] ? '受け取った人の氏名はここには書きません。' : '');
    echo json_encode(array(
        'name' => KP_NFT_NAME . ' #' . $id . ($p['name'] !== '' ? '｜' . $p['name'] : ''),
        'description' => (kp_revoked($p) ? '【取り消し済み】' : '') . $desc . '照会: ' . kp_public_verify_url($p),
        'image' => $img,
        'external_url' => kp_public_verify_url($p),
        'attributes' => array_values(array_filter(array_merge(array(
            array('trait_type' => $k['issuer'], 'value' => KP_ORG_NAME),
            $p['name'] !== '' ? array('trait_type' => $p['kind'] === 'product' ? $lb : $k['name'], 'value' => $p['name']) : null,
            $p['kind'] === 'product' && $p['lot'] !== '' ? array('trait_type' => 'ロット', 'value' => $p['lot']) : null), $attr, array(
            array('trait_type' => $p['kind'] === 'product' ? '出荷日' : '発行日', 'value' => substr((string)$p['issued_at'], 0, 10)),
            kp_revoked($p) ? array('trait_type' => '状態', 'value' => '取り消し済み') : null)))),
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

function kp_add_product(string $serial, string $name, string $lot, string $note, string $demoBy = '', string $kind = 'product', array $attrs = array(), string $person = '', string $image = ''): ?int
{
    $serial = kp_norm($serial);
    if ($serial === '' || mb_strlen($serial) > 128 || kp_product($serial)) return null;
    kp_db()->prepare('INSERT INTO products (serial, name, lot, note, claim_key, demo_by, created_at, kind, attrs, person, image) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute(array($serial, mb_substr($name, 0, 80), mb_substr($lot, 0, 40), mb_substr($note, 0, 200), kp_rand(12), $demoBy, kp_now(), $kind, $attrs ? json_encode($attrs, JSON_UNESCAPED_UNICODE) : '', mb_substr($person, 0, 60), $image));
    return (int)kp_db()->lastInsertId();
}
function kp_demo_id(): string
{
    $c = (string)($_COOKIE['kp_d'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $c)) { $c = kp_rand(8); setcookie('kp_d', $c, array('expires' => time() + 86400 * 30, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); $_COOKIE['kp_d'] = $c; }
    return $c;
}

function kp_kind_options(): string { $o = ''; foreach (kp_kinds() as $k => $v) if (kp_form_kind($k)) $o .= '<option value="' . $k . '">' . h($k === 'product' ? $v['label'] : $v['title']) . '</option>'; return $o; }
function kp_page_admin(): void
{
    $db = kp_db(); $msg = ''; $err = '';
    $demo = KP_DEMO ? kp_demo_id() : '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (KP_DEMO && $act === 'demo') {
            $kind = (string)($_POST['kind'] ?? 'product'); if (!kp_form_kind($kind)) $kind = 'product';
            if (($err = kp_demo_over()) === '') {
                [$nm, $person, $attrs, $img] = kp_demo_sample($kind); $pre = array('product' => 'KP', 'artwork' => 'ART', 'limited' => 'LTD', 'completion' => 'CMP', 'award' => 'AWD')[$kind];
                $serial = $pre . '-DEMO-' . date('ymd') . '-' . strtoupper(substr(kp_rand(4), 0, 6));
                $pid = kp_add_product($serial, $nm, 'デモ', '', $demo, $kind, $attrs, $person, $img);
                $r = kp_issue(kp_product_id((int)$pid));
                if (!$r['ok']) { $db->prepare('DELETE FROM products WHERE id = ?')->execute(array($pid)); $err = 'NFT を発行できませんでした（' . $r['error'] . '）。時間をおいてお試しください。'; }
                else { kp_demo_count(); header('Location: ' . kp_u('labels', array('id' => $pid))); exit; }
            }
        } elseif (!KP_DEMO && $act === 'add') {
            $n = 0; $skip = 0; $bad = 0; $kind = (string)($_POST['kind'] ?? 'product'); if (!kp_form_kind($kind)) $kind = 'product';
            $heads = array_merge(array('製造番号', '証明書番号', '番号', 'serial'), array_column(kp_kinds(), 'no'));
            $lines = preg_split('/\r\n|\r|\n/', (string)($_POST['csv'] ?? ''));
            if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
                $raw = (string)file_get_contents($_FILES['file']['tmp_name']);
                if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'SJIS-win');
                $lines = array_merge($lines, preg_split('/\r\n|\r|\n/', preg_replace('/^\xEF\xBB\xBF/', '', $raw)));
            }
            foreach ($lines as $ln) {
                if (trim($ln) === '') continue;
                $c = str_getcsv($ln); if (count($c) === 1 && strpos($ln, "\t") !== false) $c = explode("\t", $ln);
                if (in_array(trim((string)$c[0]), $heads, true)) continue;
                $x = kp_row_from_csv($kind, $c);
                // 番号はブロックチェーンに指紋が残り、名前（講座名など）は NFT の説明に出る。どちらにも氏名を入れさせない
                if ($x['person'] !== '') { $q = preg_replace('/\s+/u', '', $x['person']); if (mb_strlen($q) >= 2 && (mb_strpos((string)preg_replace('/\s+/u', '', $x['serial']), $q) !== false || mb_strpos((string)preg_replace('/\s+/u', '', $x['name'] . implode(' ', $x['attrs'])), $q) !== false)) { $bad++; continue; } }
                kp_add_product($x['serial'], $x['name'], $x['lot'], $x['note'], '', $kind, $x['attrs'], $x['person']) ? $n++ : $skip++;
            }
            $msg = $n . ' 件を登録しました。' . ($skip ? '（' . $skip . ' 件は、登録済み・番号が空・番号が128文字を超える、のどれかのため飛ばしました）' : '') . ($bad ? '（' . $bad . ' 件は、番号・名前・項目に氏名が入っているため登録していません。そこは NFT の説明に出るので、氏名は氏名の欄だけに入れてください）' : '') . '続けて「NFT を発行する」を押してください。';
        } elseif (!KP_DEMO && $act === 'issue') {
            $done = 0; $fail = '';
            foreach ($db->query('SELECT * FROM products WHERE token_id IS NULL AND no_nft = 0 ORDER BY id LIMIT 20')->fetchAll() as $row) {
                $r = kp_issue($row); if ($r['ok']) $done++; else { $fail = $r['error']; break; }
            }
            $left = (int)$db->query('SELECT COUNT(*) FROM products WHERE token_id IS NULL AND no_nft = 0')->fetchColumn();
            if ($fail !== '') $err = $done . ' 件を発行したところで止まりました（' . $fail . '）。';
            else $msg = $done . ' 件の NFT を発行しました。' . ($left ? '残り ' . $left . ' 件。もう一度押すと続きを発行します（1回に20件まで）。' : '');
        }
    }
    if (!empty($_GET['deleted']) && $msg === '' && $err === '') $msg = '登録を消しました。';
    kp_head('管理｜Kurage 製品パスポート'); kp_top('admin'); kp_admin_nav('admin');
    if (!kp_secret_ok()) echo '<div class="err">照合の記号の元（KP_SECRET）が32文字より短いか空です。このままでは QR から開いた照会も「手入力」扱いになります。設定に32文字以上のでたらめな文字列を書いてから QR を印刷してください。</div>';
    echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if (KP_DEMO) {
        echo '<div class="card"><h1>見本を出荷する・証明書を発行する</h1><p>種類を選んで押すと、見本を1つ登録して、その証明書の NFT を' . h(kp_chain_name()) . 'に発行します（20秒ほどかかります）。発行のあと、箱に付ける2つの QR（外の照会・中の受け取り）が出ます。</p>'
           . '<form method="post" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'NFT を発行しています…\'">' . kp_csrf() . '<input type="hidden" name="act" value="demo"><label class="f" for="dk">証明書の種類</label><select id="dk" name="kind">' . kp_kind_options() . '</select><div class="row"></div><button class="btn big">見本を出荷する（NFT を発行）</button></form></div>';
        $s = $db->prepare('SELECT * FROM products WHERE demo_by = ? ORDER BY id DESC LIMIT 20'); $s->execute(array($demo)); $rows = $s->fetchAll();
    } else {
        $left = (int)$db->query('SELECT COUNT(*) FROM products WHERE token_id IS NULL AND no_nft = 0')->fetchColumn();
        echo '<div class="card"><h1>製品を登録する・証明書を作る</h1><p class="mut">種類を選び、1行に1つ、下に出る並びで入れるか、同じ形の CSV（UTF-8・Shift_JIS）を選んでください。登録済みの番号は飛ばします。</p>'
           . '<form method="post" enctype="multipart/form-data">' . kp_csrf() . '<input type="hidden" name="act" value="add"><label class="f" for="ak">証明書の種類</label><select id="ak" name="kind">' . kp_kind_options() . '</select><p style="margin:8px 0 4px">並び：<code id="ak-c">' . h(kp_csv_columns('product')) . '</code></p><textarea name="csv" id="ak-t" placeholder="' . h(kp_kinds()['product']['sample']) . '"></textarea><p class="mut">氏名は、修了証・表彰状の氏名の欄だけに入れてください。ほかの項目は NFT の説明に出ます（メモは管理画面だけ）。</p><label class="f" for="file">CSV ファイル</label><input type="file" id="file" name="file" accept=".csv,.txt,text/csv"><div class="row"><button class="btn">登録する</button></div></form></div><script>(function(){var d=' . json_encode(array_map(fn($k) => array(kp_csv_columns($k), kp_kinds()[$k]['sample']), array_combine(array_keys(kp_kinds()), array_keys(kp_kinds()))), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ',s=document.getElementById("ak");s.onchange=function(){document.getElementById("ak-c").textContent=d[s.value][0];document.getElementById("ak-t").placeholder=d[s.value][1]};s.onchange()})();</script>'
           . '<div class="card"><h2>NFT を発行する</h2><p>発行していない証明書：<b>' . $left . '</b> 件</p><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="issue"><button class="btn ghost"' . ($left ? '' : ' disabled') . '>NFT を発行する（20件ずつ）</button></form>'
           . '<p class="mut" style="margin-top:8px">NFT は ' . h(KP_ORG_NAME) . ' の預かりの財布へ発行し、持ち主が財布を作ったときに移します。</p></div>';
        $q = mb_substr(kp_norm((string)($_GET['q'] ?? '')), 0, 60); $w = '%' . strtr($q, array('!' => '!!', '%' => '!%', '_' => '!_')) . '%';
        $s = $db->prepare("SELECT * FROM products WHERE serial LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!' OR person LIKE ? ESCAPE '!' ORDER BY id DESC LIMIT 100"); $s->execute(array($w, $w, $w)); $rows = $s->fetchAll();
    }
    echo '<div class="card"><h2>' . (KP_DEMO ? 'あなたが出荷した見本' : '最近の登録（100件まで）') . '</h2>';
    if (!KP_DEMO) echo '<form method="get" style="display:flex;gap:8px;margin-bottom:10px"><input type="hidden" name="p" value="admin"><input type="text" name="q" value="' . h($q) . '" placeholder="番号・名前・氏名で探す" aria-label="探す"><button class="btn sm">探す</button></form>';
    if (!$rows) echo '<p class="mut">まだありません。</p>';
    else {
        echo '<div class="scroll-x"><table style="min-width:620px"><tr><th>番号</th><th>種類</th><th>名前</th><th>NFT</th><th>持ち主</th><th></th></tr>';
        foreach ($rows as $r) { $o = kp_owner_of((int)$r['id']); echo '<tr><td style="word-break:break-all">' . h($r['serial']) . '</td><td>' . h(kp_noun($r)) . (kp_revoked($r) ? ' <span class="tag ng">取り消し</span>' : '') . '</td><td>' . h($r['name'] . ($r['person'] !== '' ? '／' . $r['person'] : '')) . '</td><td>' . ($r['token_id'] !== null ? '#' . (int)$r['token_id'] : '<span class="mut">' . (kp_no_nft($r) ? '発行しない' : '未発行') . '</span>') . '</td><td>' . ($o ? '<span class="tag ok">登録済み</span>' : '<span class="mut">なし</span>') . '</td><td style="white-space:nowrap"><a href="' . h(kp_u('labels', array('id' => $r['id']))) . '">QR</a>　<a href="' . h(kp_u('item', array('id' => $r['id']))) . '">' . (kp_is_person($r) ? '開く' : '来歴') . '</a></td></tr>'; }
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
    } else $rows = KP_DEMO ? array() : $db->query("SELECT * FROM products WHERE token_id IS NOT NULL AND kind NOT IN ('souvenir','goshuin','machine') AND revoked_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll();
    kp_head('QR｜Kurage 製品パスポート'); kp_top('admin');
    if (!$rows) { echo '<div class="err">見つかりません。</div>'; kp_foot(); return; }
    if (count($rows) === 1) {
        $p = $rows[0];
        echo '<div class="ok-msg noprint">出荷しました。証明書の NFT：' . kp_nft_link($p) . ' ' . kp_tx_link((string)$p['issue_tx']) . '</div>'
           . '<div class="card noprint"><h1>' . ($p['kind'] === 'product' || $p['kind'] === 'limited' ? '箱に付ける2つの QR</h1><p class="mut">外の QR（照会）は箱の外に、中の QR（受け取り）は箱の中・封の下に入れます。' : '証明書に使う2つの QR</h1><p class="mut">照会の QR は証明書に印刷します（だれが読んでもよいもの）。受け取りの QR は、証明書とは別の封筒などで本人にだけ渡します。') . 'スマホで読んで試してください（パソコンの画面に出したまま読めます）。</p></div>';
    } else echo '<p class="noprint"><button class="btn sm" onclick="print()">印刷する</button></p>';
    echo '<div class="qrs">';
    foreach ($rows as $p) {
        $box = in_array($p['kind'], array('product', 'limited'), true);
        echo '<div><div data-qr="' . h(kp_verify_url($p)) . '"></div><b>照会（' . ($box ? '箱の外' : '証明書に印刷') . '）</b><small>' . h($p['serial']) . '</small></div>'
           . (kp_auto_kind((string)$p['kind']) ? '' : '<div class="inner"><div data-qr="' . h(kp_claim_url($p)) . '"></div><b>受け取り（' . ($box ? '箱の中・封の下' : '本人にだけ渡す') . '）</b><small>' . h($p['serial']) . '</small></div>');
    }
    echo '</div>' . kp_qr_script();
    if (count($rows) === 1) echo '<p class="noprint" style="margin-top:12px"><a class="btn sm ghost" href="' . h(kp_u('v', array('s' => $rows[0]['serial'], 'c' => kp_check((string)$rows[0]['serial'])))) . '">照会のページを開く</a> <a class="btn sm ghost" href="' . h(kp_claim_url($rows[0])) . '">受け取りのページを開く</a> <a class="btn sm ghost" href="' . h(kp_u('item', array('id' => $rows[0]['id']))) . '">' . (kp_is_person($rows[0]) ? '取り消し・氏名の扱い' : '来歴を書く・取り消す') . '</a> <a class="btn sm ghost" href="' . h(kp_u('cert', array('id' => $rows[0]['id']))) . '">証明書を印刷する</a></p>';
    kp_foot();
}
