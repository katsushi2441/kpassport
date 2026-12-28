<?php
/**
 * Kurage 製品パスポート 1.4 — 機械1台ごとのページ（kpassport.php から読み込む。直接は開かない）
 *
 *   ?p=m&k=<銘板の記号>        … 銘板の QR から開くページ（だれでも見られる・日本語と英語）
 *   ?p=mdoc&k=…&d=<書類の番号> … 取扱説明書・部品表などの PDF（画面で開く・保存する）
 *   ?p=mk                      … 納入先のメーカーの画面（会社ごとのログイン）。運営する会社は管理の合言葉で入り、全部の会社を見る
 *
 * メーカーごとの分け方は kp_m_scope・kp_m_own・kp_m_where の3つで決める。メーカーの人は、よその会社の番号を打っても「見つかりません」になる。
 * 機械は products の1行（kind = machine）で、番号は「会社の記号/製造番号」。NFT は、出すと決めた機械にだけ発行する（はじめは出さない）。
 * 書類は型番ごとに置き、同じ書類の新しい版を足していく。前の版は消さずに残し、出荷のときの版を機械ごとに覚える。
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
if (!defined('KP_VERSION')) { http_response_code(404); exit; }
kp_def('KP_MACHINE_BASE', '');       // 銘板の QR に入れる短い URL の頭（例 https://example.jp/m/ ）。空なら kpassport.php?p=m&k= を使う。短いほど QR が小さくなる
kp_def('KP_DOC_MAX_MB', 30);         // 書類（PDF）1つの大きさの上限
const KP_M_ABC = '23456789abcdefghjkmnpqrstuvwxyz';   // 銘板の記号に使う文字（0 と o、1 と l のような紛れやすい字を除く）

function kp_machine_schema(): array
{
    return array(
        "CREATE TABLE IF NOT EXISTS makers (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, name_en TEXT NOT NULL DEFAULT '', contact TEXT NOT NULL DEFAULT '', contact_en TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', years INTEGER NOT NULL DEFAULT 10, hist_public INTEGER NOT NULL DEFAULT 0, nft INTEGER NOT NULL DEFAULT 0, hash TEXT NOT NULL DEFAULT '', stamp TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, demo_by TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE IF NOT EXISTS machine_models (id INTEGER PRIMARY KEY, maker_id INTEGER NOT NULL REFERENCES makers(id), model TEXT NOT NULL, name TEXT NOT NULL, name_en TEXT NOT NULL DEFAULT '', spec TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, UNIQUE (maker_id, model))",
        "CREATE TABLE IF NOT EXISTS machine_docs (id INTEGER PRIMARY KEY, maker_id INTEGER NOT NULL REFERENCES makers(id), model_id INTEGER NOT NULL REFERENCES machine_models(id), kind TEXT NOT NULL, title TEXT NOT NULL, lang TEXT NOT NULL, version TEXT NOT NULL, file TEXT NOT NULL, sha TEXT NOT NULL, size INTEGER NOT NULL, owner_only INTEGER NOT NULL DEFAULT 0, stamp_id INTEGER REFERENCES stamps(id), created_at TEXT NOT NULL, stopped_at TEXT, stop_note TEXT NOT NULL DEFAULT '')",
        'CREATE INDEX IF NOT EXISTS mdoc_m ON machine_docs(model_id)',
        "CREATE TABLE IF NOT EXISTS machine_ship (product_id INTEGER NOT NULL REFERENCES products(id), doc_id INTEGER NOT NULL REFERENCES machine_docs(id), PRIMARY KEY (product_id, doc_id))",
        "CREATE TABLE IF NOT EXISTS maker_fails (who TEXT NOT NULL, at INTEGER NOT NULL)",
    );
}
/** 1.3 のデータに 1.4 の列と表を足す。前からある行の値は変えない。 */
function kp_migrate_5(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $have = array_column($db->query('PRAGMA table_info(products)')->fetchAll(), 'name');
        foreach (array('maker_id' => 'INTEGER NOT NULL DEFAULT 0', 'model_id' => 'INTEGER NOT NULL DEFAULT 0', 'mkey' => "TEXT NOT NULL DEFAULT ''", 'no_nft' => 'INTEGER NOT NULL DEFAULT 0', 'shipped_on' => "TEXT NOT NULL DEFAULT ''") as $c => $t) if (!in_array($c, $have, true)) $db->exec("ALTER TABLE products ADD COLUMN $c $t");
        foreach (kp_machine_schema() as $q) $db->exec($q);
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS products_mkey ON products(mkey) WHERE mkey <> ''");
        $db->exec('CREATE INDEX IF NOT EXISTS products_maker ON products(maker_id, model_id)');
        $db->exec('PRAGMA user_version = 5'); $db->exec('COMMIT');
    } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
}
function kp_is_machine(array $p): bool { return ($p['kind'] ?? '') === 'machine'; }
/** NFT を出さないと決めてある機械か（発行ずみなら、出したものとして扱う）。 */
function kp_no_nft(array $p): bool { return (int)($p['no_nft'] ?? 0) === 1 && $p['token_id'] === null; }
function kp_m_one(string $q, array $a = array()): ?array { $s = kp_db()->prepare($q); $s->execute($a); return $s->fetch() ?: null; }
function kp_m_all(string $q, array $a = array()): array { $s = kp_db()->prepare($q); $s->execute($a); return $s->fetchAll(); }
function kp_m_num(string $q, array $a = array()): int { $s = kp_db()->prepare($q); $s->execute($a); return (int)$s->fetchColumn(); }
function kp_m_maker(int $id): ?array { return kp_m_one('SELECT * FROM makers WHERE id = ?', array($id)); }
function kp_m_model(int $id): ?array { return kp_m_one('SELECT * FROM machine_models WHERE id = ?', array($id)); }
function kp_m_by_key(string $k): ?array { return preg_match('/^[' . KP_M_ABC . ']{12}$/', $k) ? kp_m_one('SELECT * FROM products WHERE mkey = ?', array($k)) : null; }
function kp_m_new_key(): string { do { $k = ''; for ($i = 0; $i < 12; $i++) $k .= KP_M_ABC[random_int(0, strlen(KP_M_ABC) - 1)]; } while (kp_m_by_key($k)); return $k; }
/** 銘板の QR に入れる URL */
function kp_m_url(array $p): string { return (string)KP_MACHINE_BASE !== '' ? KP_MACHINE_BASE . $p['mkey'] : kp_abs('m', array('k' => $p['mkey'])); }
/** 会社の記号を外した、その会社の製造番号 */
function kp_m_serial(array $p): string { $i = strpos((string)$p['serial'], '/'); return $i === false ? (string)$p['serial'] : substr((string)$p['serial'], $i + 1); }
/** 書類の公開を続ける予定の日（出荷の日から、会社が決めた年数）。 */
function kp_m_until(array $p, array $mk): string { $d = $p['shipped_on'] !== '' ? $p['shipped_on'] : substr((string)$p['created_at'], 0, 10); return date('Y-m-d', (int)strtotime($d . ' +' . (int)$mk['years'] . ' years')); }

/* ================= だれが見ているか（運営する会社 / メーカー） ================= */
function kp_m_fp(array $m): string { return hash('sha256', implode("\0", array(__DIR__, realpath(KP_DATA_DIR) ?: KP_DATA_DIR, $m['id'], $m['hash'], $m['stamp']))); }
/** 0 = 運営する会社（全部）/ 1以上 = そのメーカーだけ / -1 = 入っていない（何も見えない） */
function kp_m_scope(): int
{
    if (KP_DEMO) { $i = (int)($_SESSION['kp_mk_demo'] ?? 0); return $i > 0 && kp_m_num("SELECT COUNT(*) FROM makers WHERE id = ? AND demo_by = 'seed'", array($i)) ? $i : 0; }
    if (kp_is_admin()) return 0;
    $s = $_SESSION['kp_mk'] ?? null; if (!is_array($s)) return -1;
    $m = kp_m_maker((int)($s['id'] ?? 0)); return $m && (int)$m['active'] === 1 && $m['hash'] !== '' && hash_equals(kp_m_fp($m), (string)($s['fp'] ?? '')) ? (int)$m['id'] : -1;
}
/** SQL に足す、見てよい範囲。 */
function kp_m_where(string $col = 'maker_id'): string { $s = kp_m_scope(); return $s === 0 ? '1=1' : $col . ' = ' . $s; }
/** 見てよい行だけを返す（ほかの会社の番号を打たれても出さない）。$t = makers / machine_models / machine_docs / products */
function kp_m_own(string $t, int $id): ?array
{
    if (!in_array($t, array('makers', 'machine_models', 'machine_docs', 'products'), true)) return null;
    $r = kp_m_one("SELECT * FROM $t WHERE id = ?" . ($t === 'products' ? " AND kind = 'machine'" : ''), array($id)); $s = kp_m_scope();
    if (!$r || $s < 0 || ($s > 0 && (int)$r[$t === 'makers' ? 'id' : 'maker_id'] !== $s)) return null;
    if (KP_DEMO && $t === 'products' && !in_array($r['demo_by'], array('seed', kp_demo_id()), true)) return null;
    return $r;
}
/** いま開いているのが、機械の画面（機械の受け取り・持ち主・引き継ぎも）か。デモの帯の文を選ぶのに使う。 */
function kp_m_ctx(): bool
{
    $g = fn(string $k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : ''; $p = $g('p'); if (in_array($p, array('m', 'mdoc', 'mk'), true)) return true;
    $r = $p === 'claim' || $p === 'v' ? kp_product(kp_norm($g('s'))) : ($p === 'o' ? kp_m_one('SELECT p.* FROM products p JOIN owners o ON o.product_id = p.id WHERE o.token = ?', array($g('t'))) : ($p === 'take' ? kp_m_one('SELECT p.* FROM products p JOIN offers f ON f.product_id = p.id WHERE f.code = ?', array($g('x'))) : null));
    return $r !== null && kp_is_machine($r) && kp_no_nft($r);
}
/** デモでは、見本と自分が足した分だけ。 */
function kp_m_demo_where(): string { return KP_DEMO ? " AND demo_by IN ('seed', " . kp_db()->quote(kp_demo_id()) . ')' : ''; }
function kp_m_actor(): string { $s = kp_m_scope(); return $s === 0 ? KP_ORG_NAME : (string)(kp_m_maker($s)['name'] ?? ''); }

/* ================= 言葉（銘板の QR のページだけ・日本語と英語） ================= */
function kp_m_lang(): string
{
    static $l = null; if ($l !== null) return $l;
    if (!in_array($_GET['p'] ?? '', array('m', 'mdoc'), true)) return $l = 'ja';   // 持ち主とメーカーの画面は日本語
    $q = $_GET['lang'] ?? ''; if ($q === 'ja' || $q === 'en') { setcookie('kp_mlang', $q, array('expires' => time() + 86400 * 365, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); return $l = $q; }
    $c = $_COOKIE['kp_mlang'] ?? ''; if ($c === 'ja' || $c === 'en') return $l = $c;
    $a = strtolower((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')); return $l = $a === '' || preg_match('/(^|,)\s*ja\b/', $a) ? 'ja' : 'en';   // ブラウザの言葉に日本語が無い人には、はじめから英語
}
function kp_mt(string $k, array $v = array()): string
{
    static $t = null; $t = $t ?? array(
        'title' => array('機械のページ', 'Machine page'), 'none' => array('この銘板の QR は登録がありません', 'This nameplate QR code is not registered'),
        'none2' => array('QR の読み間違いでなければ、機械の銘板にあるメーカーへお問い合わせください。', 'If the code was read correctly, please contact the manufacturer shown on the nameplate.'),
        'ok' => array('登録のある機械です', 'This machine is registered'), 'revoked' => array('この登録は取り消されています', 'This registration has been withdrawn'),
        'maker' => array('メーカー', 'Manufacturer'), 'model' => array('型番', 'Model'), 'serial' => array('製造番号', 'Serial number'), 'year' => array('製造年', 'Year of manufacture'), 'shipped' => array('出荷した日', 'Date of shipment'),
        'owner' => array('持ち主', 'Owner'), 'owner_yes' => array('登録があります', 'Registered'), 'owner_no' => array('まだ登録がありません', 'Not registered yet'),
        'cert' => array('証明書', 'Certificate'), 'spec' => array('仕様', 'Specifications'), 'docs' => array('取扱説明書・書類', 'Manuals and documents'),
        'docs0' => array('公開している書類はありません。', 'No documents have been published.'), 'latest' => array('最新の版', 'Latest version'), 'atship' => array('この機械の出荷のときの版', 'Version supplied with this machine'), 'both' => array('最新の版（出荷のときと同じ）', 'Latest version (same as supplied with this machine)'),
        'older' => array('そのほかの前の版', 'Other earlier versions'), 'open' => array('開く・印刷する', 'Open / print'), 'save' => array('保存する', 'Save'), 'ver' => array('版', 'Version'), 'since' => array('公開した日', 'Published'),
        'onlyowner' => array('持ち主だけが開けます', 'For the registered owner only'), 'onlyowner2' => array('この書類は、持ち主として登録した人のページから開けます。', 'This document can be opened from the page of the registered owner.'),
        'until' => array('この機械の書類は、{d} まで公開する予定です（{m}）。', 'The documents for this machine are planned to stay available until {d} ({m}).'),
        'paper' => array('紙の取扱説明書がほしいとき・書類について聞きたいとき', 'If you need a paper copy or have a question about the documents'), 'nocontact' => array('機械の銘板にあるメーカーの連絡先へお問い合わせください。', 'Please use the contact details of the manufacturer shown on the nameplate.'),
        'hist' => array('修理・点検などの記録', 'Service records'), 'histnote' => array('記録の内容は、入力した会社の言葉のまま出しています。', 'Records are shown in the language in which they were entered.'),
        'mine' => array('この機械の持ち主として登録したスマホです。', 'This device is registered as belonging to the owner.'), 'mypage' => array('自分のページを開く（日本語）', 'Open my page (in Japanese)'),
        'note' => array('この画面は、機械の銘板に刻まれた表示や、法令で決められた表示の代わりではありません。機械を使う前に、取扱説明書の安全の項目を読んでください。', 'This page does not replace the markings on the nameplate or any marking required by law. Read the safety section of the manual before using the machine.'),
        'langs' => array('書類の言葉', 'Language'), 'site' => array('メーカーのページ', 'Manufacturer website'), 'demo' => array('これはデモです。会社・機械・書類はすべて架空の見本です。', 'This is a demo. The companies, machines and documents are all fictional samples.'),
        'nft' => array('ブロックチェーンに証明書（NFT）があります', 'A certificate (NFT) exists on a blockchain'), 'x404' => array('この書類は開けません', 'This document cannot be opened'),
    );
    $r = array(); foreach ($v as $a => $b) $r['{' . $a . '}'] = (string)$b; return strtr($t[$k][kp_m_lang() === 'en' ? 1 : 0], $r);
}
function kp_m_doc_kinds(): array { return array('manual' => array('取扱説明書', 'Instruction manual'), 'safety' => array('安全の情報', 'Safety information'), 'parts' => array('部品表', 'Parts list'), 'drawing' => array('図面・外形図', 'Drawings'), 'service' => array('点検・手入れの手引き', 'Maintenance guide'), 'declaration' => array('宣言書・証明の書類', 'Declarations and certificates'), 'other' => array('そのほか', 'Other')); }
function kp_m_doc_langs(): array { return array('ja' => '日本語', 'en' => 'English', 'zh' => '中文', 'ko' => '한국어', 'de' => 'Deutsch', 'fr' => 'Français', 'it' => 'Italiano', 'es' => 'Español', 'th' => 'ไทย', 'vi' => 'Tiếng Việt', 'id' => 'Bahasa Indonesia', 'xx' => 'Multi / Other'); }
/** 仕様の行（項目|値|英語の項目|英語の値）を、いまの言葉の [項目, 値] にする。英語が空なら日本語のまま出す。 */
function kp_m_spec(string $txt, string $lang = 'ja'): array
{
    $o = array(); foreach (preg_split('/\R/u', $txt) as $ln) { $c = array_map('kp_norm', explode('|', str_replace('｜', '|', $ln))); if (($c[0] ?? '') === '' || ($c[1] ?? '') === '') continue; $o[] = $lang === 'en' ? array(($c[2] ?? '') ?: $c[0], ($c[3] ?? '') ?: $c[1], $c[0]) : array($c[0], $c[1], $c[0]); } return $o;
}
/** 型番の仕様に、その機械だけの仕様を重ねる（同じ項目は機械のほうを使う）。 */
function kp_m_specs(array $p, array $md, string $lang): array
{
    $a = json_decode((string)$p['attrs'], true) ?: array(); $r = array(); foreach (array_merge(kp_m_spec((string)$md['spec'], $lang), kp_m_spec((string)($a['spec'] ?? ''), $lang)) as $x) $r[$x[2]] = array(isset($r[$x[2]]) && $lang === 'en' && $x[0] === $x[2] ? $r[$x[2]][0] : $x[0], $x[1]); return array_values($r);
}

/* ================= 書類（PDF・版つき） ================= */
function kp_m_doc_path(array $d): string { return preg_match('/^sample-[a-z0-9-]+\.pdf$/', (string)$d['file']) ? __DIR__ . '/samples/' . $d['file'] : KP_DATA_DIR . '/docs/' . $d['file']; }
/** 型番の書類を、同じ書類（種類・名前・言葉）ごとにまとめる。新しい版が先。止めたものは除く。 */
function kp_m_doc_groups(int $model, bool $all = false): array
{
    $g = array(); foreach (kp_m_all('SELECT d.*, s.key AS skey FROM machine_docs d LEFT JOIN stamps s ON s.id = d.stamp_id WHERE d.model_id = ?' . ($all ? '' : ' AND d.stopped_at IS NULL') . ' ORDER BY d.id DESC', array($model)) as $d) $g[$d['kind'] . "\0" . $d['title'] . "\0" . $d['lang']][] = $d;
    $o = array_flip(array_keys(kp_m_doc_kinds())); $l = kp_m_lang(); $r = fn($x) => array($o[$x['kind']] ?? 9, $x['lang'] === $l ? 0 : 1, $x['title'], $x['lang']); uasort($g, fn($a, $b) => $r($a[0]) <=> $r($b[0])); return array_values($g);   // 同じ種類の中では、いまの画面の言葉の書類を先に
}
function kp_m_ship_ids(int $pid): array { return array_map('intval', array_column(kp_m_all('SELECT doc_id FROM machine_ship WHERE product_id = ?', array($pid)), 'doc_id')); }
/** いまの最新の版を、この機械の「出荷のときの版」として覚える。 */
function kp_m_ship_set(int $pid, int $model): void
{
    kp_db()->prepare('DELETE FROM machine_ship WHERE product_id = ?')->execute(array($pid)); $s = kp_db()->prepare('INSERT OR IGNORE INTO machine_ship (product_id, doc_id) VALUES (?,?)'); foreach (kp_m_doc_groups($model) as $g) $s->execute(array($pid, $g[0]['id']));
}
/** 持ち主だけの書類を開いてよい人か（持ち主の端末・持ち主の鍵・その会社の人・運営する会社）。 */
function kp_m_may(array $p): bool
{
    $s = kp_m_scope(); if (!KP_DEMO && ($s === 0 || $s === (int)$p['maker_id'])) return true;
    $o = kp_owner_of((int)$p['id']); return $o && (kp_my_owner($p, $o) || (is_string($_GET['t'] ?? null) && hash_equals((string)$o['token'], (string)$_GET['t'])));
}
function kp_page_mdoc(): void
{
    $p = kp_m_by_key((string)($_GET['k'] ?? '')); $id = (int)($_GET['d'] ?? 0);
    // 機械の記号が無いときは、その会社の人（と運営する会社）だけが、番号で開ける
    $d = $p ? kp_m_one('SELECT * FROM machine_docs WHERE id = ? AND model_id = ? AND maker_id = ? AND stopped_at IS NULL', array($id, $p['model_id'], $p['maker_id'])) : (isset($_GET['k']) ? null : kp_m_own('machine_docs', $id));
    $path = $d ? kp_m_doc_path($d) : '';
    if (!$d || !is_file($path) || ($p && kp_revoked($p) && !kp_m_may($p)) || ($p && (int)$d['owner_only'] && !kp_m_may($p))) { http_response_code($d && $p && (int)$d['owner_only'] ? 403 : 404); kp_head(kp_mt('x404') . '｜Kurage 製品パスポート'); kp_top(''); echo '<div class="err">' . h(kp_mt($d && $p && (int)$d['owner_only'] ? 'onlyowner2' : 'x404')) . '</div>'; kp_foot(); return; }
    $fn = preg_replace('/[^A-Za-z0-9._-]+/', '_', (kp_m_model((int)$d['model_id'])['model'] ?? 'doc') . '_' . $d['kind'] . '_' . $d['lang'] . '_v' . $d['version']); $jp = $d['title'] . '_' . $d['version'];
    session_write_close(); while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex'); header('Cache-Control: private, max-age=300'); header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $fn . '.pdf"; filename*=UTF-8\'\'' . rawurlencode($jp . '.pdf')); readfile($path); exit;
}
function kp_m_size(int $b): string { return $b >= 1048576 ? round($b / 1048576, 1) . 'MB' : max(1, (int)round($b / 1024)) . 'KB'; }
/** 機械のページに出す書類の一覧。$t = 持ち主の鍵（持ち主のページから開くとき） */
function kp_m_docs_html(array $p, string $t = ''): string
{
    $ship = kp_m_ship_ids((int)$p['id']); $may = $t !== '' || kp_m_may($p); $en = kp_m_lang() === 'en' ? 1 : 0; $o = '';
    $u = fn(array $d, bool $dl) => h(kp_u('mdoc', array('k' => $p['mkey'], 'd' => $d['id']) + ($t !== '' ? array('t' => $t) : array()) + ($dl ? array('dl' => 1) : array())));
    $line = fn(array $d, string $lb) => '<div style="margin:6px 0"><small class="mut">' . h($lb) . '</small><br><b>' . h(kp_mt('ver')) . ' ' . h($d['version']) . '</b> <small class="mut">' . h(kp_mt('since')) . ' ' . h(substr((string)$d['created_at'], 0, 10)) . '・PDF ' . kp_m_size((int)$d['size']) . '</small><br>' . ((int)$d['owner_only'] && !$may ? '' : '<a class="btn sm" target="_blank" rel="noopener" href="' . $u($d, false) . '">' . h(kp_mt('open')) . '</a> <a class="btn sm ghost" href="' . $u($d, true) . '">' . h(kp_mt('save')) . '</a>') . '</div>';
    foreach (kp_m_doc_groups((int)$p['model_id']) as $g) {
        $n = $g[0]; $s = null; foreach ($g as $d) if (in_array((int)$d['id'], $ship, true)) $s = $d; $same = $s && (int)$s['id'] === (int)$n['id'];
        $o .= '<div style="border-top:1px solid var(--line);padding:10px 0"><span class="tag" style="background:var(--bd)">' . h(kp_m_doc_kinds()[$n['kind']][$en] ?? $n['kind']) . '</span> <b>' . h($n['title']) . '</b> <small class="mut">' . h(kp_mt('langs')) . ': ' . h(kp_m_doc_langs()[$n['lang']] ?? $n['lang']) . '</small>' . ((int)$n['owner_only'] ? '<br><small class="mut">' . h(kp_mt('onlyowner')) . ($may ? '' : (kp_m_lang() === 'en' ? '. ' : '。') . h(kp_mt('onlyowner2'))) . '</small>' : '') . $line($n, kp_mt($same ? 'both' : 'latest'));
        if ($s && !$same) $o .= $line($s, kp_mt('atship'));
        $old = array_filter($g, fn($d) => (int)$d['id'] !== (int)$n['id'] && (!$s || (int)$d['id'] !== (int)$s['id']));
        if ($old) { $o .= '<details><summary>' . h(kp_mt('older')) . '（' . count($old) . '）</summary>'; foreach ($old as $d) $o .= $line($d, ''); $o .= '</details>'; } $o .= '</div>';
    }
    return $o !== '' ? $o : '<p class="mut">' . h(kp_mt('docs0')) . '</p>';
}

/* ================= 銘板の QR のページ（だれでも） ================= */
function kp_page_machine(): void
{
    $p = kp_m_by_key((string)($_GET['k'] ?? '')); $en = kp_m_lang() === 'en';
    if (!$p) { kp_log_scan(null, 'machine', 'unknown'); http_response_code(404); kp_head(kp_mt('title') . '｜Kurage'); kp_top(''); echo '<div class="res no"><b>' . h(kp_mt('none')) . '</b></div><div class="card"><p>' . h(kp_mt('none2')) . '</p></div>'; kp_foot(); return; }
    kp_log_scan($p, (string)$p['serial'], 'qr'); $mk = kp_m_maker((int)$p['maker_id']); $md = kp_m_model((int)$p['model_id']); $a = json_decode((string)$p['attrs'], true) ?: array(); $o = kp_owner_of((int)$p['id']);
    $nm = $en && $md['name_en'] !== '' ? $md['name_en'] : $md['name']; $mn = $en && $mk['name_en'] !== '' ? $mk['name_en'] : $mk['name'];
    kp_head($nm . ' ' . $md['model'] . '｜' . $mn); kp_top('');
    echo '<nav class="tabs noprint" aria-label="Language" style="margin:12px 0 0">'; foreach (array('ja' => '日本語', 'en' => 'English') as $l => $n) echo '<a lang="' . $l . '"' . ($l === kp_m_lang() ? ' class="on" aria-current="true"' : '') . ' href="' . h(kp_u('m', array('k' => $p['mkey'], 'lang' => $l))) . '">' . $n . '</a>'; echo '</nav>';
    echo '<div class="res ' . (kp_revoked($p) ? 'no' : 'yes') . '"><b>' . h(kp_mt(kp_revoked($p) ? 'revoked' : 'ok')) . '</b><div class="c">' . h($md['model'] . ' / ' . kp_m_serial($p)) . '</div></div>';
    if (kp_revoked($p)) echo '<div class="err">' . h(substr((string)$p['revoked_at'], 0, 10) . ($en ? '' : ' 理由: ' . $p['revoke_reason'])) . '</div>';
    if (kp_my_owner($p, $o)) echo '<div class="ok-msg">' . h(kp_mt('mine')) . ' <a href="' . h(kp_u('o', array('t' => $o['token']))) . '">' . h(kp_mt('mypage')) . '</a></div>';
    echo '<div class="card"><h1>' . h($nm) . '</h1><dl class="kv"><dt>' . h(kp_mt('maker')) . '</dt><dd>' . h($mn) . ($mk['url'] !== '' ? '　<a href="' . h($mk['url']) . '" target="_blank" rel="noopener">' . h(kp_mt('site')) . '</a>' : '') . '</dd><dt>' . h(kp_mt('model')) . '</dt><dd>' . h($md['model']) . '</dd><dt>' . h(kp_mt('serial')) . '</dt><dd>' . h(kp_m_serial($p)) . '</dd>'
       . (($a['year'] ?? '') !== '' ? '<dt>' . h(kp_mt('year')) . '</dt><dd>' . h($a['year']) . '</dd>' : '') . ($p['shipped_on'] !== '' ? '<dt>' . h(kp_mt('shipped')) . '</dt><dd>' . h($p['shipped_on']) . '</dd>' : '') . '<dt>' . h(kp_mt('owner')) . '</dt><dd>' . h(kp_mt($o ? 'owner_yes' : 'owner_no')) . '</dd>'
       . ($p['token_id'] !== null ? '<dt>' . h(kp_mt('cert')) . '</dt><dd>' . h(kp_mt('nft')) . '（<a target="_blank" rel="noopener" href="' . h(KP_EXPLORER . '/nft/' . KP_CONTRACT . '/' . (int)$p['token_id']) . '">#' . (int)$p['token_id'] . '</a>）</dd>' : '') . '</dl></div>';
    if (!kp_revoked($p)) echo '<div class="card"><h2>' . h(kp_mt('docs')) . '</h2>' . kp_m_docs_html($p) . '<p class="mut" style="border-top:1px solid var(--line);padding-top:8px">' . h(kp_mt('until', array('d' => kp_m_until($p, $mk), 'm' => $mn))) . '</p></div>';
    if ($sp = kp_m_specs($p, $md, kp_m_lang())) { echo '<div class="card"><h2>' . h(kp_mt('spec')) . '</h2><dl class="kv">'; foreach ($sp as $x) echo '<dt>' . h($x[0]) . '</dt><dd>' . h($x[1]) . '</dd>'; echo '</dl></div>'; }
    if ((int)$mk['hist_public'] && ($pv = kp_prov_html($p)) !== '') echo '<div class="card"><h2>' . h(kp_mt('hist')) . '</h2>' . $pv . '<p class="mut">' . h(kp_mt('histnote')) . '</p></div>';
    $ct = $en && $mk['contact_en'] !== '' ? $mk['contact_en'] : $mk['contact'];
    echo '<div class="card"><h2>' . h(kp_mt('paper')) . '</h2><p style="white-space:pre-wrap">' . h($ct !== '' ? $mn . "\n" . $ct : kp_mt('nocontact')) . '</p></div><p class="mut">' . h(kp_mt('note')) . '</p>'; kp_foot();
}
/** 製造番号で照会した人に出す画面。銘板の QR の記号は教えない（番号を順に打って、ほかの機械のページを集められないように）。 */
function kp_m_verify(array $p): void
{
    $mk = kp_m_maker((int)$p['maker_id']);
    echo '<div class="res ' . (kp_revoked($p) ? 'no' : 'yes') . '"><b>' . (kp_revoked($p) ? 'この登録は取り消されています' : '機械の登録があります') . '</b><div class="c">' . h($p['serial']) . '</div></div><div class="card"><dl class="kv"><dt>名前</dt><dd>' . h($p['name']) . '</dd><dt>メーカー</dt><dd>' . h($mk['name']) . '</dd>' . ($p['token_id'] !== null ? '<dt>証明書</dt><dd>' . kp_nft_link($p) . '</dd>' : '') . '</dl><p style="margin-top:10px">取扱説明書や記録は、機械の銘板の QR を読むと開きます。銘板が読めないときは、メーカーへお問い合わせください。</p>' . ($mk['contact'] !== '' ? '<p style="white-space:pre-wrap">' . h($mk['contact']) . '</p>' : '') . '</div>'; kp_foot();
}

require __DIR__ . '/kpassport_maker.php';
