<?php
/**
 * Kurage 製品パスポート 1.3 — デジタル御朱印（kpassport.php から読み込む。直接は開かない）
 *
 *   ?p=temples            … 管理：寺社・絵柄（月替わり）・受付の画面の URL・日ごとの数
 *   ?p=gdesk&k=<受付の鍵> … 社務所の端末に出す画面。QR は決めた秒数ごとに切り替わる
 *   ?p=gs&d=…&w=…&m=…     … 受付の QR。開いた人が「受け取る」を押すと、帳面に入る
 *   ?p=gb&t=<帳面の鍵>    … 集めた御朱印の帳面（会員登録なし・ブラウザごと）。1つずつ NFT にできる
 *
 * 受付の QR は「時刻の区切り」と「照合の記号（HMAC）」だけでできていて、区切りを1つ過ぎると使えない。
 * 写真で配られるのを減らすためのもので、その場でだれかに送ることまでは防げない。
 * NFT の上限が 0 の絵柄は、受け取る人の画面に NFT の言葉を出さない（kp_g_nft_on の1か所で決める）。
 * 寺社ごとに、御朱印を譲るリンクと財布への移動を止められる（kp_g_held の1か所で決め、画面でもサーバー側でも断る）。
 * 受け取る画面と帳面の言葉は kpassport_goshuin_lang.php。
 * 代金を受け取るしくみは入れていない（納め方は、それぞれの寺社の窓口のやり方で行う）。
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
if (!defined('KP_VERSION')) { http_response_code(404); exit; }
require __DIR__ . '/kpassport_goshuin_lang.php';
const KP_G_HOLD = 600;               // QR を開いてから「受け取る」を押すまで待つ秒数

function kp_goshuin_schema(): array
{
    return array(
        "CREATE TABLE IF NOT EXISTS temples (id INTEGER PRIMARY KEY, name TEXT NOT NULL, area TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', rotate INTEGER NOT NULL DEFAULT 60, desk TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL, stopped_at TEXT)",
        "CREATE TABLE IF NOT EXISTS goshuin_designs (id INTEGER PRIMARY KEY, temple_id INTEGER NOT NULL REFERENCES temples(id), title TEXT NOT NULL, starts_on TEXT NOT NULL DEFAULT '', ends_on TEXT NOT NULL DEFAULT '', image TEXT NOT NULL, nft_limit INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, stopped_at TEXT)",
        "CREATE TABLE IF NOT EXISTS goshuin_books (id INTEGER PRIMARY KEY, token TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL)",
        "CREATE TABLE IF NOT EXISTS goshuin_got (id INTEGER PRIMARY KEY, book_id INTEGER NOT NULL REFERENCES goshuin_books(id), design_id INTEGER NOT NULL REFERENCES goshuin_designs(id), at TEXT NOT NULL, product_id INTEGER, UNIQUE (book_id, design_id))",
    );
}
/** 1.2 のデータに 1.3 の列を足す（はじめは 0 = これまでどおり譲れる・財布へ移せる）。元の行の値は変えない。 */
function kp_migrate_4(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
    try { if (!in_array('no_transfer', array_column($db->query('PRAGMA table_info(temples)')->fetchAll(), 'name'), true)) $db->exec('ALTER TABLE temples ADD COLUMN no_transfer INTEGER NOT NULL DEFAULT 0'); $db->exec('PRAGMA user_version = 4'); $db->exec('COMMIT'); } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
}
/** この御朱印に NFT の話を出してよいか。上限が 0 の絵柄は出さない（発行ずみの1つがあるときだけは出す）。 */
function kp_g_nft_on(array $g, ?array $p = null): bool { return (int)$g['nft_limit'] > 0 || ($p && $p['token_id'] !== null); }
/** この証明書が、譲るリンクと財布への移動を止めている寺社の御朱印か。いまの設定を毎回読む（発行ずみの分にも効く）。 */
function kp_g_held(array $p): bool
{
    if (($p['kind'] ?? '') !== 'goshuin') return false;
    $s = kp_db()->prepare('SELECT t.no_transfer FROM goshuin_got g JOIN goshuin_designs d ON d.id = g.design_id JOIN temples t ON t.id = d.temple_id WHERE g.product_id = ?'); $s->execute(array($p['id'])); return (int)$s->fetchColumn() === 1;
}
/** 寺社ごとの、NFT にした御朱印の数。 */
function kp_g_nft_count(int $tid): int { $s = kp_db()->prepare('SELECT COUNT(*) FROM goshuin_got g JOIN goshuin_designs d ON d.id = g.design_id JOIN products p ON p.id = g.product_id WHERE d.temple_id = ? AND p.token_id IS NOT NULL'); $s->execute(array($tid)); return (int)$s->fetchColumn(); }
function kp_temple(int $id): ?array { $s = kp_db()->prepare('SELECT * FROM temples WHERE id = ?'); $s->execute(array($id)); return $s->fetch() ?: null; }
function kp_design(int $id): ?array { $s = kp_db()->prepare('SELECT * FROM goshuin_designs WHERE id = ?'); $s->execute(array($id)); return $s->fetch() ?: null; }
/** いま受け取れる絵柄（期間の中・止めていない）。 */
function kp_designs_now(int $tid): array { $s = kp_db()->prepare("SELECT * FROM goshuin_designs WHERE temple_id = ? AND stopped_at IS NULL AND (starts_on = '' OR starts_on <= ?) AND (ends_on = '' OR ends_on >= ?) ORDER BY id"); $s->execute(array($tid, date('Y-m-d'), date('Y-m-d'))); return $s->fetchAll(); }
function kp_design_term(array $d): string
{
    if ($d['starts_on'] === '' && $d['ends_on'] === '') return 'いつでも'; $s = (string)$d['starts_on']; $e = (string)$d['ends_on'];
    if ($s !== '' && substr($s, 8) === '01' && $e === date('Y-m-t', (int)strtotime($s))) return (int)substr($s, 0, 4) . '年' . (int)substr($s, 5, 2) . '月'; return $s . ' 〜 ' . $e;
}

/* ================= 受付の QR（時間で切り替わる） ================= */
function kp_g_window(array $t): int { return (int)$t['rotate'] > 0 ? intdiv(time(), (int)$t['rotate']) : 0; }
function kp_g_mac(array $t, int $w): string { return substr(hash_hmac('sha256', 'g|' . $t['id'] . '|' . $t['desk'] . '|' . $t['rotate'] . '|' . $w, (string)KP_SECRET), 0, 20); }
function kp_g_url(array $t): string { $w = kp_g_window($t); return kp_abs('gs', array('d' => $t['id'], 'w' => $w, 'm' => kp_g_mac($t, $w))); }
/** 切り替わる直前に読んだ人が困らないように、1つ前の区切りまでは使える。 */
function kp_g_ok(array $t, string $w, string $m): bool
{
    if (!kp_secret_ok() || !preg_match('/^\d{1,12}$/', $w)) return false; $n = kp_g_window($t); $w = (int)$w;
    return ($w === $n || ((int)$t['rotate'] > 0 && $w === $n - 1)) && hash_equals(kp_g_mac($t, $w), $m);
}
/** 社務所の端末に出す画面。管理の合言葉は要らない（受付の鍵が入った URL を開く）。 */
function kp_page_gdesk(): void
{
    $k = (string)($_GET['k'] ?? ''); $s = kp_db()->prepare('SELECT * FROM temples WHERE desk = ?'); $s->execute(array(preg_match('/^[a-f0-9]{32}$/', $k) ? $k : '-')); $t = $s->fetch();
    if (!$t) { http_response_code(404); kp_head('受付の画面｜Kurage 製品パスポート'); kp_top(''); echo '<div class="err">この受付の画面は使えません。</div>'; kp_foot(); return; }
    $ds = kp_designs_now((int)$t['id']); $why = !kp_secret_ok() ? '照合の記号の元（KP_SECRET）が短いか空です。設定を直してください。' : ($t['stopped_at'] !== null ? 'いま止めています。' : (!$ds ? 'いまの時期の絵柄がありません。' : ''));
    $left = (int)$t['rotate'] > 0 ? (int)$t['rotate'] - time() % (int)$t['rotate'] : 0;
    if (isset($_GET['j'])) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($why === '' ? array('u' => kp_g_url($t), 'left' => $left) : array('why' => $why), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); return; }
    kp_head($t['name'] . 'の受付の画面'); kp_top('');
    echo '<div class="card" style="text-align:center"><p class="mut">スマートフォンのカメラで読んでください</p><h1 style="font-size:26px">' . h($t['name']) . '　デジタル御朱印</h1>';
    if ($why !== '') echo '<div class="warn-msg">' . h($why) . '</div>';
    else echo '<div id="gq" style="max-width:330px;margin:0 auto"></div><p class="mut" id="gl"></p>';
    echo '</div><p class="mut">この画面は受付の人だけが開くものです。URL をほかの人に渡さないでください。' . ((int)$t['rotate'] > 0 ? 'QR は ' . (int)$t['rotate'] . ' 秒ごとに切り替わり、古い QR は使えなくなります。' : 'この寺社の QR は切り替わりません（写して配られることを防げません）。') . '</p>';
    if ($why === '') echo '<script src="lib/qrcode.min.js"></script><script>(function(){var U=location.href+"&j=1",q=document.getElementById("gq"),l=document.getElementById("gl"),left=0,last="";function draw(u){if(u===last)return;last=u;var x=qrcode(0,"M");x.addData(u);x.make();q.innerHTML=x.createSvgTag({cellSize:6,margin:2});var s=q.querySelector("svg");s.style.width="100%";s.style.height="auto";q.dataset.qr=u}'
        . 'async function get(){try{var j=await(await fetch(U,{cache:"no-store"})).json();if(!j.u){q.innerHTML="";last="";l.textContent=j.why||"";left=20;return}draw(j.u);left=j.left}catch(e){q.innerHTML="";last="";l.textContent="つながりません。電波を確かめてください。";left=5}}'
        . 'get();setInterval(function(){' . ((int)$t['rotate'] > 0 ? 'left--;if(left<=0){left=3;get()}else if(last)l.textContent="あと "+left+" 秒で切り替わります"' : '') . '},1000);document.addEventListener("visibilitychange",function(){if(!document.hidden)get()})})();</script>';
    kp_foot();
}
function kp_book(string $t): ?array { if (!preg_match('/^[a-f0-9]{40}$/', $t)) return null; $s = kp_db()->prepare('SELECT * FROM goshuin_books WHERE token = ?'); $s->execute(array($t)); return $s->fetch() ?: null; }
function kp_book_cookie(string $t): void { $_COOKIE['kp_gb'] = $t; setcookie('kp_gb', $t, array('expires' => time() + 86400 * 365 * 5, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); }
/** 受付の QR を開いた画面。開いただけでは受け取らない（ボタンで受け取る）。 */
function kp_page_goshuin(): void
{
    $t = kp_temple((int)($_GET['d'] ?? 0)); $hk = 'kp_g_' . ($t['id'] ?? 0); $err = '';
    if ($t && kp_g_ok($t, (string)($_GET['w'] ?? ''), (string)($_GET['m'] ?? ''))) $_SESSION[$hk] = time() + KP_G_HOLD;
    if (!$t || $t['stopped_at'] !== null || (int)($_SESSION[$hk] ?? 0) < time()) {
        http_response_code($t ? 410 : 404); kp_head(kp_t('h_get')); kp_top(''); echo kp_lang_nav() . '<div class="res warn"><b>' . h(kp_t('bad_qr')) . '</b></div><div class="card"><p>' . h(kp_t($t && $t['stopped_at'] !== null ? 'stopped' : 'old_qr')) . '</p>' . (kp_book((string)($_COOKIE['kp_gb'] ?? '')) ? '<p><a href="' . h(kp_u('gb', array('t' => $_COOKIE['kp_gb']))) . '">' . h(kp_t('open_book')) . '</a></p>' : '') . '</div>'; kp_foot(); return;
    }
    $ds = kp_designs_now((int)$t['id']); $book = kp_book((string)($_COOKIE['kp_gb'] ?? ''));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $d = null; foreach ($ds as $x) if ((int)$x['id'] === (int)($_POST['design'] ?? 0)) $d = $x;
        if (!kp_csrf_ok()) $err = kp_t('reload');
        elseif (!$d) $err = kp_t('not_now');
        else {
            [$tok, $new] = kp_tx(function (PDO $db) use ($book, $d) {
                if (!$book) { $tk = kp_rand(20); $db->prepare('INSERT INTO goshuin_books (token, created_at) VALUES (?,?)')->execute(array($tk, kp_now())); $book = kp_book($tk); }
                $s = $db->prepare('INSERT OR IGNORE INTO goshuin_got (book_id, design_id, at) VALUES (?,?,?)'); $s->execute(array($book['id'], $d['id'], kp_now())); return array((string)$book['token'], $s->rowCount());
            });
            kp_book_cookie($tok); header('Location: ' . kp_u('gb', array('t' => $tok, 'got' => $new ? 1 : 0))); exit;
        }
    }
    $has = array(); if ($book) { $s = kp_db()->prepare('SELECT design_id FROM goshuin_got WHERE book_id = ?'); $s->execute(array($book['id'])); $has = array_map('intval', array_column($s->fetchAll(), 'design_id')); }
    kp_head(kp_t('h_temple', array('name' => $t['name']))); kp_top(''); echo kp_lang_nav() . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<div class="card" style="text-align:center"><p class="mut">' . h($t['area']) . '</p><h1 style="font-size:24px">' . h($t['name']) . '</h1>' . ($t['note'] !== '' ? '<p>' . h($t['note']) . '</p>' : '') . '</div>';
    if (!$ds) echo '<div class="warn-msg">' . h(kp_t('no_design')) . '</div>';
    foreach ($ds as $d) echo '<div class="card" style="text-align:center"><img src="' . h(kp_image_url($d)) . '" alt="' . h($d['title']) . '" style="max-height:380px;border-radius:8px"><h2 style="margin-top:10px">' . h($d['title']) . '</h2><p class="mut">' . h(kp_g_term($d)) . '</p>' . (in_array((int)$d['id'], $has, true) ? '<p class="ok-msg">' . h(kp_t('have')) . '</p>' : '<form method="post">' . kp_csrf() . '<input type="hidden" name="design" value="' . (int)$d['id'] . '"><button class="btn big">' . h(kp_t('get')) . '</button></form>') . '</div>';
    echo '<p class="mut">' . h(kp_t('get_note', array('name' => $t['name']))) . '</p>'; if ($book) echo '<p><a href="' . h(kp_u('gb', array('t' => $book['token']))) . '">' . h(kp_t('open_book')) . '</a></p>'; kp_foot();
}
/** 集めた御朱印の帳面。 */
function kp_page_gbook(): void
{
    $b = kp_book((string)($_GET['t'] ?? '')); $msg = ''; $err = '';
    if (!$b) { http_response_code(404); kp_head(kp_t('h_book')); kp_top(''); echo kp_lang_nav() . '<div class="err">' . h(kp_t('no_book')) . '</div>'; kp_foot(); return; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!kp_csrf_ok()) $err = kp_t('reload');
        elseif (($_POST['act'] ?? '') === 'nft') { [$own, $err] = kp_goshuin_nft($b, (int)($_POST['got'] ?? 0)); if ($own) { header('Location: ' . kp_u('o', array('t' => $own, 'new' => 1))); exit; } }
        elseif (($_POST['act'] ?? '') === 'keep') { kp_book_cookie((string)$b['token']); $msg = kp_t('kept'); }
    }
    if (isset($_GET['got']) && $msg === '' && $err === '') $msg = kp_t((int)$_GET['got'] ? 'got' : 'have');
    $s = kp_db()->prepare('SELECT g.id AS gid, g.at, g.product_id, d.*, t.name AS temple FROM goshuin_got g JOIN goshuin_designs d ON d.id = g.design_id JOIN temples t ON t.id = d.temple_id WHERE g.book_id = ? ORDER BY g.id DESC'); $s->execute(array($b['id'])); $rows = $s->fetchAll();
    kp_head(kp_t('h_book')); kp_top(''); echo kp_lang_nav() . ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo '<div class="card"><h1>' . h(kp_t('book')) . '</h1><p>' . h(kp_t('count')) . ': <b>' . count($rows) . '</b></p></div><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px">'; $nft = false;
    foreach ($rows as $g) {
        $p = $g['product_id'] ? kp_product_id((int)$g['product_id']) : null; $o = $p ? kp_owner_of((int)$p['id']) : null; $on = kp_g_nft_on($g, $p); $nft = $nft || $on;
        echo '<div class="card" style="margin:0;padding:10px;text-align:center"><img src="' . h(kp_image_url($g)) . '" alt="' . h($g['title']) . '" style="border-radius:6px"><b style="display:block;margin-top:6px">' . h($g['temple']) . '</b><small style="display:block">' . h($g['title']) . '</small><small class="mut" style="display:block">' . h(substr((string)$g['at'], 0, 10)) . '</small>';
        if ($p && $p['token_id'] !== null) echo '<small class="tag ok">NFT #' . (int)$p['token_id'] . '</small>' . ($o && kp_my_owner($p, $o) ? '<br><a href="' . h(kp_u('o', array('t' => $o['token']))) . '">' . h(kp_t('cert')) . '</a>' : '<br><a href="' . h(kp_verify_url($p)) . '">' . h(kp_t('verify')) . '</a>');
        elseif ($on) echo '<form method="post" style="margin-top:6px" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=this.dataset.wait" data-wait="' . h(kp_t('issuing')) . '">' . kp_csrf() . '<input type="hidden" name="act" value="nft"><input type="hidden" name="got" value="' . (int)$g['gid'] . '"><button class="btn sm ghost">' . h(kp_t('to_nft')) . '</button></form>';
        echo '</div>';
    }
    echo '</div>' . ($rows ? '' : '<p class="mut">' . h(kp_t('empty')) . '</p>') . ($nft ? '<p class="mut" style="margin-top:12px">' . h(kp_t('nft_note', array('org' => KP_ORG_NAME))) . '</p>' : '') . '<p class="mut" style="margin-top:12px">' . h(kp_t('url_note')) . '</p>';
    if ((string)($_COOKIE['kp_gb'] ?? '') !== (string)$b['token']) echo '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="keep"><button class="btn sm gray">' . h(kp_t('keep')) . '</button></form>';
    kp_foot();
}
/** 受け取った御朱印1つを NFT にする。1つの御朱印に1つ・絵柄ごとの上限まで。返り値: array(持ち主の鍵, エラー) */
function kp_goshuin_nft(array $b, int $gid): array
{
    if (KP_DEMO && ($e = kp_demo_over()) !== '') return array('', kp_t('e_demo', array('why' => $e)));
    [$pid, $e] = kp_tx(function (PDO $db) use ($b, $gid) {
        $s = $db->prepare('SELECT g.*, d.title, d.image, d.nft_limit, d.starts_on, d.ends_on, d.stopped_at AS dstop, t.name AS temple, t.stopped_at AS tstop FROM goshuin_got g JOIN goshuin_designs d ON d.id = g.design_id JOIN temples t ON t.id = d.temple_id WHERE g.id = ? AND g.book_id = ?'); $s->execute(array($gid, $b['id'])); $g = $s->fetch();
        if (!$g) return array(0, kp_t('e_mine')); if ($g['product_id']) return array((int)$g['product_id'], ''); if (!kp_g_nft_on($g)) return array(0, kp_t('e_off')); if ($g['tstop'] !== null) return array(0, kp_t('e_stop'));
        $s = $db->prepare('SELECT COUNT(*) FROM goshuin_got WHERE design_id = ? AND product_id IS NOT NULL'); $s->execute(array($g['design_id'])); if ((int)$s->fetchColumn() >= (int)$g['nft_limit']) return array(0, kp_t('e_full'));
        $pid = (int)kp_add_product('GOSHUIN-' . date('ymd') . '-' . strtoupper(kp_rand(6)), $g['title'], '', '', KP_DEMO ? kp_demo_id() : '', 'goshuin', array('temple' => $g['temple'], 'month' => kp_design_term($g), 'date' => substr((string)$g['at'], 0, 10)), '', (string)$g['image']);
        $db->prepare('INSERT INTO owners (product_id, token, label, email, created_at) VALUES (?,?,?,?,?)')->execute(array($pid, kp_rand(20), '', '', kp_now())); $db->prepare('UPDATE goshuin_got SET product_id = ? WHERE id = ?')->execute(array($pid, $gid)); return array($pid, '');
    });
    if (!$pid) return array('', $e); $p = kp_product_id($pid);
    if ($p['token_id'] === null) { $r = kp_issue($p); if (!$r['ok']) return array('', kp_t('e_issue', array('why' => $r['error']))); kp_event($pid, 'claimed', '御朱印を受け取った人が登録'); if (KP_DEMO) kp_demo_count(); }
    $o = kp_owner_of($pid); if (!$o) return array('', kp_t('e_gone')); kp_owner_cookie($pid, (string)$o['token']); return array((string)$o['token'], '');
}

/* ================= 管理 ================= */
function kp_page_temples(): void
{
    $db = kp_db(); $msg = ''; $err = ''; $id = (int)($_GET['id'] ?? 0); $t = $id ? kp_temple($id) : null;
    if ($t && isset($_GET['csv'])) {
        while (ob_get_level()) ob_end_clean(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="goshuin-' . $id . '.csv"'); echo "\xEF\xBB\xBF" . "日付,絵柄,受け取られた数,NFT\r\n";
        $s = $db->prepare('SELECT substr(g.at,1,10) d, x.title, COUNT(*) n, COUNT(g.product_id) f FROM goshuin_got g JOIN goshuin_designs x ON x.id = g.design_id WHERE x.temple_id = ? GROUP BY d, x.id ORDER BY d, x.id'); $s->execute(array($id));
        foreach ($s->fetchAll() as $r) echo $r['d'] . ',"' . str_replace('"', '""', (preg_match('/^[=+\-@]/', $r['title']) ? "'" : '') . $r['title']) . '",' . $r['n'] . ',' . $r['f'] . "\r\n"; exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? ''); $g = fn($k, $n) => mb_substr(kp_norm((string)($_POST[$k] ?? '')), 0, $n);
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (KP_DEMO) $err = 'デモでは、寺社や絵柄を変えられません（見本の寺社で試せます）。';
        elseif ($act === 'new') { if ($g('name', 40) === '') $err = '寺社の名前を入れてください。'; else { $db->prepare('INSERT INTO temples (name, area, note, rotate, desk, created_at) VALUES (?,?,?,?,?,?)')->execute(array($g('name', 40), $g('area', 40), $g('note', 200), 60, kp_rand(16), kp_now())); header('Location: ' . kp_u('temples', array('id' => (int)$db->lastInsertId()))); exit; } }
        elseif ($act === 'edit' && $t) { if ($g('name', 40) === '') $err = '寺社の名前を入れてください。'; else { $db->prepare('UPDATE temples SET name = ?, area = ?, note = ? WHERE id = ?')->execute(array($g('name', 40), $g('area', 40), $g('note', 200), $id)); $msg = '寺社の名前・場所・ひとことを直しました。受付の画面・受け取りの画面・帳面には、いまから新しい内容が出ます。'; } }
        elseif ($act === 'hold' && $t) {
            // 先に作られていた譲るリンクも、同じときに使えなくする
            $on = (string)($_POST['hold'] ?? '') === '1' ? 1 : 0; kp_tx(function (PDO $db) use ($id, $on) { $db->prepare('UPDATE temples SET no_transfer = ? WHERE id = ?')->execute(array($on, $id)); if ($on) $db->prepare('UPDATE offers SET used_at = ? WHERE used_at IS NULL AND product_id IN (SELECT g.product_id FROM goshuin_got g JOIN goshuin_designs d ON d.id = g.design_id WHERE d.temple_id = ? AND g.product_id IS NOT NULL)')->execute(array('取り消し（譲るのを止めた） ' . kp_now(), $id)); });
            $msg = $on ? '譲るリンクと財布への移動を止めました。まだ使われていない譲るリンクも、使えなくしました。' : '譲るリンクと財布への移動を、できるようにしました。';
        }
        elseif ($act === 'stop' && $t) { $db->prepare('UPDATE temples SET stopped_at = CASE WHEN stopped_at IS NULL THEN ? ELSE NULL END WHERE id = ?')->execute(array(kp_now(), $id)); $msg = '変えました。'; }
        elseif ($act === 'desk' && $t) { $db->prepare('UPDATE temples SET desk = ? WHERE id = ?')->execute(array(kp_rand(16), $id)); $msg = '受付の画面の URL を作り直しました。前の URL は使えません。'; }
        elseif ($act === 'rotate' && $t) { $r = (int)($_POST['rotate'] ?? 60); $db->prepare('UPDATE temples SET rotate = ? WHERE id = ?')->execute(array($r === 0 ? 0 : max(20, min(3600, $r)), $id)); $msg = '切り替わる秒数を変えました。'; }
        elseif ($act === 'dstop' && $t) { $db->prepare('UPDATE goshuin_designs SET stopped_at = CASE WHEN stopped_at IS NULL THEN ? ELSE NULL END WHERE id = ? AND temple_id = ?')->execute(array(kp_now(), (int)($_POST['design'] ?? 0), $id)); $msg = '変えました。'; }
        elseif ($act === 'design' && $t) {
            $m = $g('month', 7); $s = $g('starts', 10); $e = $g('ends', 10); if ($m !== '' && kp_day($m . '-01')) { $s = $m . '-01'; $e = date('Y-m-t', (int)strtotime($s)); }
            if ($g('title', 60) === '') $err = '絵柄の名前を入れてください。'; elseif (($s !== '' && !kp_day($s)) || ($e !== '' && !kp_day($e)) || ($s !== '' && $e !== '' && $e < $s) || ($s === '') !== ($e === '')) $err = '時期を確かめてください（始まりと終わりの両方を入れるか、両方を空にします）。';
            else { $f = !empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name']) ? kp_save_image($_FILES['photo']['tmp_name']) : null; if (!$f) $err = '絵柄の画像を読めませんでした（JPEG・PNG・WebP、12MB・4,000万画素まで）。'; else { $db->prepare('INSERT INTO goshuin_designs (temple_id, title, starts_on, ends_on, image, nft_limit, created_at) VALUES (?,?,?,?,?,?,?)')->execute(array($id, $g('title', 60), $s, $e, $f, max(0, min(100000, (int)($_POST['nft_limit'] ?? 0))), kp_now())); $msg = '絵柄を足しました。'; } }
        }
        $t = $id ? kp_temple($id) : null;
    }
    kp_head('御朱印｜Kurage 製品パスポート'); kp_top('admin'); kp_admin_nav('temples'); echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    if ($t) {
        $u = kp_abs('gdesk', array('k' => $t['desk'])); echo '<div class="card"><h1>' . h($t['name']) . ($t['stopped_at'] ? ' <span class="tag ng">止めています</span>' : '') . '</h1><p class="mut">' . h($t['area']) . '</p><h2>受付の画面</h2><p>社務所の端末（タブレットなど）で開いておきます。QR は' . ((int)$t['rotate'] > 0 ? ' ' . (int)$t['rotate'] . ' 秒ごとに切り替わります。' : '切り替わりません。') . '</p><p><code>' . h($u) . '</code></p><p><a class="btn sm" href="' . h($u) . '" target="_blank">受付の画面を開く</a> <a class="btn sm ghost" href="' . h(kp_u('temples', array('id' => $id, 'csv' => 1))) . '">日ごとの数（CSV）</a></p><p class="mut">古い QR は使えなくなるので、写真で配られるのを減らせます。それでも、読んだ直後にだれかへ送れば、その場にいない人が受け取れることがあります。完全に防ぐものではありません。</p>';
        if (!KP_DEMO) echo '<form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">' . kp_csrf() . '<input type="hidden" name="act" value="rotate"><label for="gr">切り替わる秒数（20〜3600・0 = 切り替えない）</label><input type="number" id="gr" name="rotate" min="0" max="3600" value="' . (int)$t['rotate'] . '" style="width:110px"><button class="btn sm ghost">変える</button></form><div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap"><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="stop"><button class="btn sm gray">' . ($t['stopped_at'] ? '受け付けを再開する' : '受け付けを止める') . '</button></form><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="desk"><button class="btn sm gray">受付の画面の URL を作り直す</button></form></div>';
        $nn = kp_g_nft_count($id); echo '</div><div class="card"><h2>寺社の名前とひとこと</h2>';
        if (KP_DEMO) echo '<p>ひとこと: ' . h($t['note']) . '</p>';
        else echo '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="edit"><label class="f" for="en">名前</label><input type="text" id="en" name="name" maxlength="40" required value="' . h($t['name']) . '"><label class="f" for="ea">場所（市町村など）</label><input type="text" id="ea" name="area" maxlength="40" value="' . h($t['area']) . '"><label class="f" for="eo">ひとこと（受け取りの画面に出ます）</label><input type="text" id="eo" name="note" maxlength="200" value="' . h($t['note']) . '"><div class="row"><button class="btn ghost">直す</button></div></form>';
        echo '<p class="mut" style="margin-top:8px">名前を直すと、受付の画面・受け取りの画面・帳面に出る名前が変わります。すでに NFT にした御朱印（この寺社は ' . $nn . ' 個）は、証明書のページ・照会のページ・NFT の説明とも、NFT にしたときの名前のままです。あとから書き換える機能はありません。場所とひとことは、NFT には入っていません。受付の画面の URL と QR は変わりません。</p>'
           . '</div><div class="card"><h2>御朱印の NFT を譲ること</h2><p>いまの設定: <b>' . ((int)$t['no_transfer'] ? '止めています（譲るリンクも、財布への移動もできません）' : 'できます（譲るリンクと、財布への移動）') . '</b></p>'
           . (!KP_DEMO ? '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="hold"><input type="hidden" name="hold" value="' . ((int)$t['no_transfer'] ? 0 : 1) . '"><button class="btn sm ghost">' . ((int)$t['no_transfer'] ? 'できるようにする' : '譲るリンクと財布への移動を止める') . '</button></form>' : '')
           . '<p class="mut" style="margin-top:8px">止めると、この寺社の御朱印は、すでに NFT にした分も含めて、' . h(KP_ORG_NAME) . ' が預かっている間は、このシステムから譲ったり財布へ移したりできません。すでに受け取った人の財布へ移った NFT は、このシステムでは止められません。証明書のページや帳面の URL を、ほかの人に教えることも止められません。ほかの種類の証明書には効きません。</p>';
        echo '</div><div class="card"><h2>絵柄</h2><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px">'; $s = $db->prepare('SELECT * FROM goshuin_designs WHERE temple_id = ? ORDER BY starts_on DESC, id DESC'); $s->execute(array($id)); $now = array_column(kp_designs_now($id), 'id');
        foreach ($s->fetchAll() as $d) { $c = $db->prepare('SELECT COUNT(*) n, COUNT(product_id) f FROM goshuin_got WHERE design_id = ?'); $c->execute(array($d['id'])); $c = $c->fetch(); echo '<div style="border:1px solid var(--line);border-radius:12px;padding:8px;text-align:center;min-width:0"><img src="' . h(kp_image_url($d)) . '" alt="" style="border-radius:6px"><b style="display:block">' . h($d['title']) . '</b><small style="display:block">' . h(kp_design_term($d)) . ' ' . ($d['stopped_at'] ? '<span class="tag ng">止めた</span>' : (in_array($d['id'], $now) ? '<span class="tag ok">いま出ている</span>' : '')) . '</small><small class="mut">受け取り ' . (int)$c['n'] . '・' . ((int)$d['nft_limit'] > 0 ? 'NFT ' . (int)$c['f'] . ' / ' . (int)$d['nft_limit'] : 'NFT にしない') . '</small>' . (!KP_DEMO ? '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="dstop"><input type="hidden" name="design" value="' . (int)$d['id'] . '"><button class="btn sm gray">' . ($d['stopped_at'] ? '出す' : '止める') . '</button></form>' : '') . '</div>'; }
        echo '</div></div>';
        if (!KP_DEMO) echo '<div class="card"><h2>絵柄を足す</h2><p class="mut">月を選ぶと、その月の間だけ出ます。行事の日だけのときは、始まりと終わりの日を入れます。どちらも空なら、いつでも出ます。</p><form method="post" enctype="multipart/form-data">' . kp_csrf() . '<input type="hidden" name="act" value="design"><label class="f" for="gt">絵柄の名前</label><input type="text" id="gt" name="title" maxlength="60" required><label class="f" for="gm">月</label><input type="month" id="gm" name="month"><label class="f">始まりの日・終わりの日</label><div style="display:flex;gap:8px"><input type="date" name="starts" style="min-width:0" aria-label="始まりの日"><input type="date" name="ends" style="min-width:0" aria-label="終わりの日"></div><label class="f" for="gp">画像（寺社が使ってよいと決めたもの）</label><input type="file" id="gp" name="photo" accept="image/jpeg,image/png,image/webp" required><label class="f" for="gn">NFT の数の上限（0 = NFT にしない。受け取る人の画面にも NFT の説明を出しません）</label><input type="number" id="gn" name="nft_limit" min="0" max="100000" value="0"><p class="mut">NFT は1つごとに発行の手数料がかかります。発行の窓口の1日の上限（KP_MAX_ISSUE_PER_DAY）も確かめてください。</p><div class="row"><button class="btn">絵柄を足す</button></div></form></div>';
        kp_foot(); return;
    }
    echo '<div class="card"><h1>デジタル御朱印</h1><p class="mut">寺社ごとに、受付の画面と月替わりの絵柄を持ちます。御朱印の出し方・考え方は寺社ごとに違います。必ず寺社と決めてから始めてください。代金を受け取るしくみは入っていません。</p>'; $rows = $db->query('SELECT * FROM temples ORDER BY id LIMIT 300')->fetchAll(); if (!$rows) echo '<p class="mut">まだありません。</p>';
    foreach ($rows as $r) echo '<p style="border-top:1px solid var(--line);padding-top:8px"><b>' . h($r['name']) . '</b> <span class="mut">' . h($r['area']) . ($r['stopped_at'] ? '・止めています' : '') . '</span><br><a class="btn sm ghost" href="' . h(kp_u('temples', array('id' => $r['id']))) . '">開く</a> <a class="btn sm ghost" href="' . h(kp_u('gdesk', array('k' => $r['desk']))) . '" target="_blank">受付の画面</a></p>';
    echo '</div>'; if (!KP_DEMO) echo '<div class="card"><h2>寺社を足す</h2><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="new"><label class="f" for="tn">名前</label><input type="text" id="tn" name="name" maxlength="40" required><label class="f" for="ta">場所（市町村など）</label><input type="text" id="ta" name="area" maxlength="40"><label class="f" for="to">ひとこと（受け取りの画面に出ます）</label><input type="text" id="to" name="note" maxlength="200"><div class="row"><button class="btn">足す</button></div></form></div>'; kp_foot();
}
/** 見本の寺社（架空）。3つめは 1.3 の設定の見本（NFT にしない絵柄・譲ることを止めた寺社）で、前からあるデモにも1回だけ足す。 */
function kp_goshuin_seed(PDO $db): void
{
    kp_goshuin_seed_12($db); $q = "SELECT COUNT(*) FROM temples WHERE name = '見本の社'"; if ((int)$db->query($q)->fetchColumn() > 0) return;
    kp_tx(function (PDO $db) use ($q) {
        if ((int)$db->query($q)->fetchColumn() > 0) return;
        $db->prepare('INSERT INTO temples (name, area, note, rotate, desk, created_at, no_transfer) VALUES (?,?,?,60,?,?,1)')->execute(array('見本の社', '見本県くらげ市（架空）', 'NFT にしない絵柄と、譲ることを止めた設定の見本です。', kp_rand(16), kp_now())); $id = (int)$db->lastInsertId();
        foreach (array(array('灯りの印（NFT にしない）', 'sample-g2.jpg', 0), array('波の印（NFT は譲れない）', 'sample-g3.jpg', 2000)) as $d) $db->prepare('INSERT INTO goshuin_designs (temple_id, title, image, nft_limit, created_at) VALUES (?,?,?,?,?)')->execute(array($id, $d[0], $d[1], $d[2], kp_now()));
    });
}
function kp_goshuin_seed_12(PDO $db): void
{
    if ((int)$db->query('SELECT COUNT(*) FROM temples')->fetchColumn() > 0) return;
    kp_tx(function (PDO $db) {
        if ((int)$db->query('SELECT COUNT(*) FROM temples')->fetchColumn() > 0) return;
        foreach (array(array('見本寺', '見本県くらげ市（架空）', 'お参りのあとに、受付でお声がけください（見本の案内です）。', array(array('海の月（いつでも）', '', '', 'sample-g1.jpg'), array('冬の灯り', '2026-12-01', '2027-02-28', 'sample-g2.jpg'))), array('見本神社', '見本県くらげ市（架空）', 'ご参拝の記念にどうぞ（見本の案内です）。', array(array('波の印（いつでも）', '', '', 'sample-g3.jpg')))) as $x) {
            $db->prepare('INSERT INTO temples (name, area, note, rotate, desk, created_at) VALUES (?,?,?,60,?,?)')->execute(array($x[0], $x[1], $x[2], kp_rand(16), kp_now())); $id = (int)$db->lastInsertId();
            foreach ($x[3] as $d) $db->prepare('INSERT INTO goshuin_designs (temple_id, title, starts_on, ends_on, image, nft_limit, created_at) VALUES (?,?,?,?,?,2000,?)')->execute(array($id, $d[0], $d[1], $d[2], $d[3], kp_now()));
        }
    });
}
