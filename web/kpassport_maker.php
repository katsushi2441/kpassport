<?php
/**
 * Kurage 製品パスポート 1.4 — 納入先のメーカーの画面（?p=mk。kpassport_machine.php から読み込む。直接は開かない）
 *
 * 運営する会社（銘板・ラベルの会社）は管理の合言葉で入り、メーカーを足し、NFT を発行する。
 * メーカーは会社の記号と合言葉で入り、自分の型番・書類・機械・記録だけを扱う。
 * どの画面も、行を読むときに kp_m_own / kp_m_where を通す。
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
if (!defined('KP_VERSION')) { http_response_code(404); exit; }
const KP_M_LINES = 1000;     // 1回に登録できる機械の数
const KP_M_NOT_LEGAL = 'QR の先のページは、銘板の表示や法令で決められた表示の代わりにはなりません。どの表示が要るかは、メーカーが所管の官庁や認証の機関に確かめて決めてください。';

function kp_mku(string $v = '', array $q = array()): string { return kp_u('mk', ($v !== '' ? array('v' => $v) : array()) + $q); }
function kp_m_text(string $k, int $n): string { return mb_substr(trim((string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', str_replace("\r\n", "\n", is_string($_POST[$k] ?? null) ? $_POST[$k] : ''))), 0, $n); }
function kp_m_line(string $k, int $n): string { return mb_substr(kp_norm(is_string($_POST[$k] ?? null) ? $_POST[$k] : ''), 0, $n); }
function kp_m_csvq(string $s): string { return '"' . str_replace('"', '""', (preg_match('/^[=+\-@\t]/', $s) ? "'" : '') . $s) . '"'; }
function kp_m_csv(array $rows): string { return "\xEF\xBB\xBF" . implode('', array_map(fn($r) => implode(',', array_map(fn($x) => kp_m_csvq((string)$x), $r)) . "\r\n", $rows)); }

/* ================= 入る ================= */
function kp_m_login(): void
{
    $err = ''; $net = kp_net(); $db = kp_db();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = strtoupper(kp_m_line('code', 20)); $t = time() - 900; $db->prepare('DELETE FROM maker_fails WHERE at < ?')->execute(array(time() - 86400));
        if (!kp_csrf_ok()) $err = '画面を開き直してから、もう一度お試しください。';
        elseif (kp_m_num('SELECT COUNT(*) FROM maker_fails WHERE who = ? AND at > ?', array('n|' . $net, $t)) >= 30 || kp_m_num('SELECT COUNT(*) FROM maker_fails WHERE who = ? AND at > ?', array('c|' . $code . '|' . $net, $t)) >= 8) $err = '間違いが続いたため、しばらく入れません。15分ほどたってからお試しください。';
        else {
            $m = kp_m_one('SELECT * FROM makers WHERE code = ?', array($code)); $ok = password_verify((string)($_POST['pass'] ?? ''), $m && $m['hash'] !== '' ? $m['hash'] : '$2y$10$oROej1EXmuChOIL1EkDiluxGjcZQSMrO11kT2da6Plx0Ld.xzMtPW');
            if ($m && $m['hash'] !== '' && (int)$m['active'] === 1 && $ok) { session_regenerate_id(true); $_SESSION['kp_mk'] = array('id' => (int)$m['id'], 'fp' => kp_m_fp($m)); header('Location: ' . kp_mku()); exit; }
            foreach (array('n|' . $net, 'c|' . $code . '|' . $net) as $w) $db->prepare('INSERT INTO maker_fails (who, at) VALUES (?,?)')->execute(array($w, time())); usleep(400000); $err = '会社の記号か合言葉が違います。';
        }
    }
    kp_head('メーカーの画面｜Kurage 製品パスポート'); kp_top('mk');
    echo '<div class="card"><h1>メーカーの画面</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<p class="mut">会社の記号と合言葉は、' . h(KP_ORG_NAME) . ' からお渡しします。</p><form method="post">' . kp_csrf() . '<label class="f" for="mc">会社の記号</label><input type="text" id="mc" name="code" maxlength="12" autocapitalize="characters" autocomplete="username" required><label class="f" for="mp">合言葉</label><input type="password" id="mp" name="pass" autocomplete="current-password" required><div class="row"><button class="btn">入る</button></div></form></div>'; kp_foot();
}
function kp_m_nav(string $on): void
{
    $s = kp_m_scope(); if ($s === 0) kp_admin_nav('mk');
    if (KP_DEMO) { echo '<div class="card noprint" style="padding:10px 14px"><b>デモの切り替え</b> <span class="mut">見る人を替えると、見える会社が変わります。</span><p style="margin:6px 0 0;display:flex;flex-wrap:wrap;gap:6px">'; foreach (array_merge(array(array('id' => 0, 'name' => '運営する会社（銘板の会社）')), kp_m_all("SELECT id, name FROM makers WHERE demo_by = 'seed' ORDER BY id")) as $m) echo '<a class="btn sm ' . ($s === (int)$m['id'] ? '' : 'gray') . '" href="' . h(kp_mku('role', array('as' => $m['id']))) . '">' . h($m['name']) . '</a> '; echo '</p></div>'; }
    echo '<nav class="tabs noprint" style="margin:12px 0 0">'; foreach (array('' => $s === 0 ? 'メーカーと機械' : '型番と機械', 'plates' => '銘板の QR') + ($s > 0 ? array('maker' => '会社の設定') : array()) as $v => $t) echo '<a class="' . ($v === $on ? 'on' : '') . '" href="' . h(kp_mku($v, $v === 'maker' ? array('id' => $s) : array())) . '">' . $t . '</a>'; if ($s > 0 && !KP_DEMO) echo '<a href="' . h(kp_u('logout')) . '">終わる（' . h(kp_m_actor()) . '）</a>'; echo '</nav>';
}
function kp_m_page(string $title, string $on, string $msg, string $err): void { kp_head($title . '｜Kurage 製品パスポート'); kp_top(kp_m_scope() === 0 ? 'admin' : 'mk'); kp_m_nav($on); echo ($msg ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err ? '<div class="err">' . h($err) . '</div>' : ''); }
function kp_m_404(): void { http_response_code(404); kp_m_page('メーカーの画面', '-', '', '見つかりません。'); kp_foot(); }

function kp_page_mk(): void
{
    if (kp_m_scope() < 0) { kp_m_login(); return; }
    $v = is_string($_GET['v'] ?? null) ? $_GET['v'] : ''; $post = $_SERVER['REQUEST_METHOD'] === 'POST'; $err = $post && !kp_csrf_ok() ? '画面を開き直してから、もう一度お試しください。' : '';
    if ($v === 'role' && KP_DEMO) { $_SESSION['kp_mk_demo'] = (int)($_GET['as'] ?? 0); header('Location: ' . kp_mku()); exit; }
    if ($v === 'maker') kp_m_view_maker($post, $err); elseif ($v === 'model') kp_m_view_model($post, $err); elseif ($v === 'machine') kp_m_view_machine($post, $err); elseif ($v === 'hand') kp_m_view_hand(); elseif ($v === 'plates') kp_m_view_plates(); elseif ($v === 'export') kp_m_export(); else kp_m_view_home($post, $err);
}

/* ================= はじめの画面：メーカー・型番・機械 ================= */
/** 登録の1行（型番,製造番号,製造年,出荷日,仕様,メモ）を確かめて足す。返り値は '' か、登録できない理由 */
function kp_m_add_row(array $mk, array $c): string
{
    $c = array_map(fn($x) => kp_norm((string)$x), array_pad($c, 6, '')); [$model, $no, $year, $on, $spec, $memo] = $c;
    $md = kp_m_one('SELECT * FROM machine_models WHERE maker_id = ? AND model = ?', array($mk['id'], $model)); if (!$md) return '型番「' . $model . '」がありません（先に型番を足してください）';
    if ($no === '' || mb_strlen($no) > 60) return '製造番号が空か、60文字を超えています'; if ($year !== '' && !preg_match('/^\d{4}(-(0[1-9]|1[0-2]))?$/', $year)) return '製造年は 2026 か 2026-12 の形で入れてください'; if ($on !== '' && !kp_day($on)) return '出荷日は 2026-12-01 の形で入れてください';
    if (kp_product($mk['code'] . '/' . $no)) return '製造番号「' . $no . '」は登録済みです';
    kp_m_add($mk, $md, $no, $year, $on, implode("\n", array_map(fn($x) => str_replace(array('＝', '='), '|', $x), preg_split('/[;；]/u', $spec))), $memo, ''); return '';
}
function kp_m_add(array $mk, array $md, string $no, string $year, string $on, string $spec, string $memo, string $demo): int
{
    return kp_tx(function (PDO $db) use ($mk, $md, $no, $year, $on, $spec, $memo, $demo) {
        $id = kp_add_product($mk['code'] . '/' . $no, $md['name'] . ' ' . $md['model'], '', $memo, $demo, 'machine', array('maker' => $mk['name'], 'model' => $md['model'], 'no' => $no, 'year' => $year, 'spec' => trim($spec)));
        $db->prepare('UPDATE products SET maker_id = ?, model_id = ?, mkey = ?, no_nft = ?, shipped_on = ? WHERE id = ?')->execute(array($mk['id'], $md['id'], kp_m_new_key(), (int)$mk['nft'] ? 0 : 1, $on, $id)); kp_m_ship_set((int)$id, (int)$md['id']); kp_event((int)$id, 'registered', '機械を登録'); return (int)$id;
    });
}
function kp_m_view_home(bool $post, string $err): void
{
    $db = kp_db(); $s = kp_m_scope(); $msg = ''; $mk = kp_m_own('makers', $s > 0 ? $s : (int)($_GET['maker'] ?? 0)); $self = kp_mku('', $mk && $s === 0 ? array('maker' => $mk['id']) : array());
    if ($post && $err === '') {
        $act = (string)($_POST['act'] ?? '');
        if (KP_DEMO && $act === 'demo_add') {
            $md = kp_m_own('machine_models', (int)($_POST['model'] ?? 0));
            if (!$md) $err = '型番を選んでください。'; elseif (kp_m_num("SELECT COUNT(*) FROM products WHERE kind = 'machine' AND demo_by = ? AND created_at >= ?", array(kp_demo_id(), date('Y-m-d'))) >= 5) $err = 'デモで足せるのは、1日に 5 台までです。'; elseif (kp_m_num("SELECT COUNT(*) FROM products WHERE kind = 'machine' AND demo_by <> 'seed' AND created_at >= ?", array(date('Y-m-d'))) >= 200) $err = '今日のデモは上限に達しました。明日またお試しください。';
            else { $id = kp_m_add(kp_m_maker((int)$md['maker_id']), $md, 'D' . date('ymd') . '-' . strtoupper(kp_rand(3)), date('Y'), date('Y-m-d'), '', '', kp_demo_id()); header('Location: ' . kp_mku('machine', array('id' => $id, 'new' => 1))); exit; }
        } elseif (KP_DEMO) $err = 'デモでは、メーカーや型番を足せません（見本の型番で、機械を1台足して試せます）。';
        elseif ($act === 'maker' && $s === 0) {
            $code = strtoupper(kp_m_line('code', 20)); $n = kp_m_line('name', 60);
            if (!preg_match('/^[A-Z0-9]{2,12}$/', $code)) $err = '会社の記号は、英字と数字の2〜12文字にしてください。'; elseif ($n === '') $err = '会社の名前を入れてください。'; elseif (kp_m_one('SELECT 1 FROM makers WHERE code = ?', array($code))) $err = 'その記号は、もう使っています。';
            else { $db->prepare('INSERT INTO makers (code, name, stamp, created_at) VALUES (?,?,?,?)')->execute(array($code, $n, kp_rand(8), kp_now())); header('Location: ' . kp_mku('maker', array('id' => (int)$db->lastInsertId(), 'new' => 1))); exit; }
        } elseif ($act === 'model' && $mk) {
            $m = kp_m_line('model', 60); $n = kp_m_line('name', 60);
            if ($m === '' || $n === '') $err = '型番と名前を入れてください。'; elseif (strpos($m, ',') !== false) $err = '型番にカンマは使えません。'; elseif (kp_m_one('SELECT 1 FROM machine_models WHERE maker_id = ? AND model = ?', array($mk['id'], $m))) $err = 'その型番は登録済みです。';
            else { $db->prepare('INSERT INTO machine_models (maker_id, model, name, name_en, spec, created_at) VALUES (?,?,?,?,?,?)')->execute(array($mk['id'], $m, $n, kp_m_line('name_en', 80), kp_m_text('spec', 3000), kp_now())); header('Location: ' . kp_mku('model', array('id' => (int)$db->lastInsertId()))); exit; }
        } elseif ($act === 'add' && $mk) {
            $raw = (string)($_POST['csv'] ?? ''); if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) { $f = (string)file_get_contents($_FILES['file']['tmp_name']); if (!mb_check_encoding($f, 'UTF-8')) $f = mb_convert_encoding($f, 'UTF-8', 'SJIS-win'); $raw .= "\n" . preg_replace('/^\xEF\xBB\xBF/', '', $f); }
            $ls = array_values(array_filter(preg_split('/\r\n|\r|\n/', $raw), fn($x) => trim($x) !== '')); $n = 0; $bad = array();
            if (!$ls) $err = '登録する機械を入れてください。'; elseif (count($ls) > KP_M_LINES) $err = '1回に ' . KP_M_LINES . ' 台までです。分けて入れてください。';
            else { kp_tx(function () use ($ls, $mk, &$n, &$bad) { foreach ($ls as $i => $l) { $c = str_getcsv($l); if (trim((string)$c[0]) === '型番') continue; $e = kp_m_add_row($mk, $c); $e === '' ? $n++ : $bad[] = ($i + 1) . '行目: ' . $e; } });
                $msg = $n . ' 台を登録しました。' . ($n ? '続けて「銘板の QR」で、QR の図面を書き出せます。' : ''); if ($bad) $err = count($bad) . ' 行は登録していません。' . implode('／', array_slice($bad, 0, 10)) . (count($bad) > 10 ? '／ほか' : ''); }
        } else $err = '見つかりません。';
    }
    kp_m_page('機械のページ', '', $msg, $err);
    if ($s === 0 && !$mk) {
        echo '<div class="card"><h1>機械1台ごとのページ</h1><p>銘板の QR を読むと、その機械の身元（型番・製造番号）と取扱説明書が開くページを、メーカーごとに運営します。メーカーは自分のログインで入り、自分の会社の分だけを見ます。</p><p class="mut">' . KP_M_NOT_LEGAL . '</p></div><div class="card"><h2>メーカー</h2>';
        $rows = kp_m_all("SELECT m.*, (SELECT COUNT(*) FROM machine_models x WHERE x.maker_id = m.id) nm, (SELECT COUNT(*) FROM products p WHERE p.maker_id = m.id" . kp_m_demo_where() . ") np FROM makers m" . (KP_DEMO ? " WHERE demo_by = 'seed'" : '') . ' ORDER BY m.id LIMIT 500'); if (!$rows) echo '<p class="mut">まだありません。</p>';
        foreach ($rows as $r) echo '<p style="border-top:1px solid var(--line);padding-top:8px"><b>' . h($r['name']) . '</b> <code>' . h($r['code']) . '</code>' . ((int)$r['active'] ? '' : ' <span class="tag ng">止めています</span>') . '<br><span class="mut">型番 ' . (int)$r['nm'] . '・機械 ' . (int)$r['np'] . ' 台</span><br><a class="btn sm ghost" href="' . h(kp_mku('', array('maker' => $r['id']))) . '">型番と機械</a> <a class="btn sm ghost" href="' . h(kp_mku('maker', array('id' => $r['id']))) . '">会社の設定</a></p>'; echo '</div>';
        if (!KP_DEMO) echo '<div class="card"><h2>メーカーを足す</h2><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="maker"><label class="f" for="c1">会社の記号（英字と数字・2〜12文字。あとから変えられません）</label><input type="text" id="c1" name="code" maxlength="12" required><label class="f" for="c2">会社の名前</label><input type="text" id="c2" name="name" maxlength="60" required><div class="row"><button class="btn">足す</button></div></form></div>';
        kp_foot(); return;
    }
    $models = kp_m_all('SELECT * FROM machine_models WHERE maker_id = ? ORDER BY model LIMIT 1000', array($mk['id']));
    echo '<div class="card"><h1>' . h($mk['name']) . '</h1><h2>型番</h2>' . ($models ? '' : '<p class="mut">まだありません。はじめに型番を足してください。</p>'); foreach ($models as $m) echo '<p style="border-top:1px solid var(--line);padding-top:8px"><b>' . h($m['model']) . '</b>　' . h($m['name']) . ' <span class="mut">書類 ' . count(kp_m_doc_groups((int)$m['id'])) . ' 種類</span><br><a class="btn sm ghost" href="' . h(kp_mku('model', array('id' => $m['id']))) . '">仕様と書類</a></p>'; echo '</div>';
    if (KP_DEMO) { echo '<div class="card"><h2>見本の機械を1台足す</h2><p>押すと、製造番号の違う機械が1台でき、銘板の QR が出ます。NFT は発行しません。</p><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="demo_add"><label class="f" for="dm">型番</label><select id="dm" name="model">'; foreach ($models as $m) echo '<option value="' . (int)$m['id'] . '">' . h($m['model'] . ' ' . $m['name']) . '</option>'; echo '</select><div class="row"><button class="btn">足す</button></div></form></div>'; }
    else {
        if ($models) echo '<div class="card"><h2>機械を登録する</h2><p class="mut">1行に1台。並び：<code>型番,製造番号,製造年,出荷日,仕様,メモ</code>（製造年より後は空でもよい）。仕様は、その機械だけ型番と違うときに <code>電圧=400V;質量=860kg</code> の形で入れます。メモは会社の画面だけに出ます。</p><form method="post" enctype="multipart/form-data">' . kp_csrf() . '<input type="hidden" name="act" value="add"><textarea name="csv" placeholder="' . h($models[0]['model']) . ',0001,2026-12,2026-12-20"></textarea><label class="f" for="mf">CSV ファイル（UTF-8・Shift_JIS）</label><input type="file" id="mf" name="file" accept=".csv,.txt,text/csv"><div class="row"><button class="btn">登録する</button></div></form></div>';
        echo '<div class="card"><h2>型番を足す</h2><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="model"><label class="f" for="m1">型番</label><input type="text" id="m1" name="model" maxlength="60" required><label class="f" for="m2">名前</label><input type="text" id="m2" name="name" maxlength="60" required><label class="f" for="m3">英語の名前（任意）</label><input type="text" id="m3" name="name_en" maxlength="80">' . kp_m_spec_field('') . '<div class="row"><button class="btn ghost">足す</button></div></form></div>';
    }
    $q = mb_substr(kp_norm(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''), 0, 60); $w = '%' . strtr($q, array('!' => '!!', '%' => '!%', '_' => '!_')) . '%'; $rows = kp_m_all("SELECT * FROM products WHERE kind = 'machine' AND maker_id = ?" . kp_m_demo_where() . " AND (serial LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!') ORDER BY id DESC LIMIT 200", array($mk['id'], $w, $w));
    echo '<div class="card"><h2>機械（新しい順・200台まで）</h2><form method="get" style="display:flex;gap:8px;margin-bottom:10px"><input type="hidden" name="p" value="mk">' . ($s === 0 ? '<input type="hidden" name="maker" value="' . (int)$mk['id'] . '">' : '') . '<input type="text" name="q" value="' . h($q) . '" placeholder="製造番号・型番で探す" aria-label="探す"><button class="btn sm">探す</button></form>';
    if (!$rows) echo '<p class="mut">ありません。</p>'; else { echo '<div class="scroll-x"><table style="min-width:520px"><tr><th>製造番号</th><th>型番</th><th>出荷日</th><th>持ち主</th><th></th></tr>'; foreach ($rows as $r) { $a = json_decode((string)$r['attrs'], true); echo '<tr><td>' . h(kp_m_serial($r)) . (kp_revoked($r) ? ' <span class="tag ng">取り消し</span>' : '') . '</td><td>' . h($a['model'] ?? '') . '</td><td>' . h($r['shipped_on']) . '</td><td>' . (kp_owner_of((int)$r['id']) ? '<span class="tag ok">あり</span>' : '<span class="mut">なし</span>') . '</td><td><a href="' . h(kp_mku('machine', array('id' => $r['id']))) . '">開く</a></td></tr>'; } echo '</table></div>'; }
    echo '</div>'; if (!KP_DEMO) echo '<div class="card"><h2>データの引き渡し</h2><p class="mut">この会社の機械・型番・書類（前の版も）・記録の一式を、1つの ZIP にします。運営をやめるとき・別の会社へ移すときに渡せます。中のページは、このシステムが無くてもブラウザで開けます。持ち主の名前とメールアドレスは入りません。</p><p><a class="btn sm ghost" href="' . h(kp_mku('export', array('maker' => $mk['id']))) . '">一式を保存する（ZIP）</a></p></div>'; kp_foot();
}
function kp_m_spec_field(string $v): string { return '<label class="f" for="ms">仕様（1行に1つ。<code>項目|値|英語の項目|英語の値</code>。英語は任意）</label><textarea id="ms" name="spec" maxlength="3000" placeholder="電圧|三相 200V|Voltage|3-phase 200 V&#10;質量|850kg|Mass|850 kg">' . h($v) . '</textarea>'; }

/* ================= 会社の設定 ================= */
function kp_m_view_maker(bool $post, string $err): void
{
    $m = kp_m_own('makers', (int)($_GET['id'] ?? 0)); $s = kp_m_scope(); $msg = isset($_GET['new']) ? 'メーカーを足しました。連絡先を入れて、合言葉を作ってください。' : ''; $db = kp_db(); $pw = ''; if (!$m) { kp_m_404(); return; }
    if ($post && $err === '') {
        $act = (string)($_POST['act'] ?? ''); $msg = '';
        if (KP_DEMO) $err = 'デモでは、会社の設定を変えられません。';
        elseif ($act === 'edit') {
            $n = kp_m_line('name', 60); $u = kp_m_line('url', 200); $y = (int)($_POST['years'] ?? 0);
            if ($n === '') $err = '会社の名前を入れてください。'; elseif ($u !== '' && (!preg_match('#^https?://#', $u) || !filter_var($u, FILTER_VALIDATE_URL))) $err = '会社のページは https:// で始まる URL にしてください。'; elseif ($y < 1 || $y > 60) $err = '公開を続ける年数は 1〜60 にしてください。';
            else { $db->prepare('UPDATE makers SET name = ?, name_en = ?, contact = ?, contact_en = ?, url = ?, years = ?, hist_public = ? WHERE id = ?')->execute(array($n, kp_m_line('name_en', 80), kp_m_text('contact', 300), kp_m_text('contact_en', 300), $u, $y, empty($_POST['hist']) ? 0 : 1, $m['id'])); if ($s === 0) $db->prepare('UPDATE makers SET nft = ? WHERE id = ?')->execute(array(empty($_POST['nft']) ? 0 : 1, $m['id'])); $msg = '会社の設定を直しました。'; }
        } elseif ($act === 'pass' && $s === 0) { $pw = substr(strtr(base64_encode(random_bytes(18)), '+/', 'xy'), 0, 16); $db->prepare('UPDATE makers SET hash = ?, stamp = ? WHERE id = ?')->execute(array(password_hash($pw, PASSWORD_DEFAULT), kp_rand(8), $m['id'])); }
        elseif ($act === 'mypass' && $s > 0) {
            $a = (string)($_POST['now'] ?? ''); $b = (string)($_POST['next'] ?? '');
            if (!password_verify($a, (string)$m['hash'])) { usleep(600000); $err = 'いまの合言葉が違います。'; } elseif (mb_strlen($b) < 12 || strlen($b) > 70) $err = '新しい合言葉は12文字以上（70文字まで）にしてください。'; else { $db->prepare('UPDATE makers SET hash = ?, stamp = ? WHERE id = ?')->execute(array(password_hash($b, PASSWORD_DEFAULT), kp_rand(8), $m['id'])); $_SESSION['kp_mk'] = array('id' => (int)$m['id'], 'fp' => kp_m_fp(kp_m_maker((int)$m['id']))); $msg = '合言葉を変えました。ほかの端末は、入り直しになります。'; }
        } elseif ($act === 'active' && $s === 0) { $db->prepare('UPDATE makers SET active = 1 - active, stamp = ? WHERE id = ?')->execute(array(kp_rand(8), $m['id'])); $msg = (int)$m['active'] ? 'この会社のログインを止めました。銘板の QR のページと書類は、そのまま開きます。' : 'ログインをまた使えるようにしました。'; } else $err = '見つかりません。'; $m = kp_m_maker((int)$m['id']);
    }
    kp_m_page('会社の設定', 'maker', $msg, $err); $i = fn(string $k, string $l, string $t = 'text') => '<label class="f" for="f-' . $k . '">' . $l . '</label><input type="' . $t . '" id="f-' . $k . '" name="' . $k . '" value="' . h($m[$k]) . '">'; $ta = fn(string $k, string $l) => '<label class="f" for="f-' . $k . '">' . $l . '</label><textarea id="f-' . $k . '" name="' . $k . '" maxlength="300">' . h($m[$k]) . '</textarea>';
    if ($pw !== '') echo '<div class="ok-msg">合言葉を作りました。この画面を閉じると、もう見られません。メーカーの担当の方へ、メールとは別の方法で渡してください。<br>会社の記号 <code>' . h($m['code']) . '</code>　合言葉 <code id="newpass">' . h($pw) . '</code></div>';
    echo '<div class="card"><h1>' . h($m['name']) . ' <code>' . h($m['code']) . '</code></h1><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="edit">' . $i('name', '会社の名前') . $i('name_en', '英語の会社の名前（任意）') . $ta('contact', '問い合わせ先（機械のページに出ます。紙の説明書の頼み先も）') . $ta('contact_en', '英語の問い合わせ先（任意）') . $i('url', '会社のページ（任意）') . $i('years', '書類の公開を続ける年数（出荷の日から）', 'number')
       . '<p class="mut">EU の機械規則（2023/1230）は、取扱説明書をデジタルで渡すとき、機械の想定する寿命の間、かつ市場に出してから少なくとも10年、ネットで見られるようにすることを求めています（第10条7項）。何年にするかは、メーカーが決めてください。</p><label style="display:block;margin-top:10px"><input type="checkbox" name="hist" value="1"' . ((int)$m['hist_public'] ? ' checked' : '') . '> 修理・点検などの記録を、銘板の QR を読んだ人みんなに見せる（外すと、持ち主と会社だけ）</label>' . ($s === 0 ? '<label style="display:block;margin-top:10px"><input type="checkbox" name="nft" value="1"' . ((int)$m['nft'] ? ' checked' : '') . '> これから登録する機械には、NFT（ブロックチェーンの証明書）を発行する。外すと、発行しない</label>' : '') . '<div class="row"><button class="btn">直す</button></div></form></div>';
    if ($s === 0) echo '<div class="card"><h2>ログイン</h2><p>' . ($m['hash'] === '' ? 'まだ合言葉がありません。' : '合言葉があります。') . ((int)$m['active'] ? '' : ' <span class="tag ng">止めています</span>') . '</p><p class="mut">入るところ: <code>' . h(kp_abs('mk')) . '</code><br>合言葉を作り直すと、前のものは使えなくなります。</p><form method="post" style="display:inline">' . kp_csrf() . '<input type="hidden" name="act" value="pass"><button class="btn sm ghost">合言葉を作る</button></form> <form method="post" style="display:inline">' . kp_csrf() . '<input type="hidden" name="act" value="active"><button class="btn sm gray">' . ((int)$m['active'] ? 'ログインを止める' : 'ログインを使えるようにする') . '</button></form></div>';
    elseif (!KP_DEMO) echo '<div class="card"><h2>合言葉を変える</h2><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="mypass"><label class="f" for="p1">いまの合言葉</label><input type="password" id="p1" name="now" autocomplete="current-password" required><label class="f" for="p2">新しい合言葉（12文字以上）</label><input type="password" id="p2" name="next" minlength="12" autocomplete="new-password" required><div class="row"><button class="btn ghost">変える</button></div></form></div>'; kp_foot();
}

/* ================= 型番：仕様と書類 ================= */
function kp_m_view_model(bool $post, string $err): void
{
    $md = kp_m_own('machine_models', (int)($_GET['id'] ?? 0)); $db = kp_db(); $msg = ''; if (!$md) { kp_m_404(); return; } $mk = kp_m_maker((int)$md['maker_id']); $max = (int)KP_DOC_MAX_MB;
    if ($post && $err === '') {
        $act = (string)($_POST['act'] ?? '');
        if (KP_DEMO) $err = 'デモでは、仕様や書類を変えられません。';
        elseif ($act === 'edit') { $n = kp_m_line('name', 60); if ($n === '') $err = '名前を入れてください。'; else { $db->prepare('UPDATE machine_models SET name = ?, name_en = ?, spec = ? WHERE id = ?')->execute(array($n, kp_m_line('name_en', 80), kp_m_text('spec', 3000), $md['id'])); $db->prepare("UPDATE products SET name = ? WHERE model_id = ? AND kind = 'machine' AND token_id IS NULL")->execute(array($n . ' ' . $md['model'], $md['id'])); $msg = '直しました。この型番の機械のページに、すぐ出ます。'; } }
        elseif ($act === 'doc') {
            $k = (string)($_POST['kind'] ?? ''); $l = (string)($_POST['lang'] ?? ''); $t = kp_m_line('title', 80); $v = kp_m_line('version', 20); $f = $_FILES['pdf'] ?? null; $tmp = is_array($f) && is_string($f['tmp_name'] ?? null) ? $f['tmp_name'] : '';
            if (!isset(kp_m_doc_kinds()[$k]) || !isset(kp_m_doc_langs()[$l]) || $t === '' || $v === '') $err = '種類・言葉・書類の名前・版を入れてください。';
            elseif ($tmp === '' || !is_uploaded_file($tmp)) $err = 'PDF を受け取れませんでした（' . $max . 'MB まで。サーバーの設定の上限が小さいこともあります）。';
            elseif (filesize($tmp) > $max * 1048576) $err = 'PDF は ' . $max . 'MB までにしてください。'; elseif (!str_starts_with((string)file_get_contents($tmp, false, null, 0, 5), '%PDF-') || !str_contains((string)file_get_contents($tmp, false, null, max(0, filesize($tmp) - 2048)), '%%EOF')) $err = 'PDF ではないか、途中で切れています。';
            elseif (kp_m_one('SELECT 1 FROM machine_docs WHERE model_id = ? AND kind = ? AND title = ? AND lang = ? AND version = ? AND stopped_at IS NULL', array($md['id'], $k, $t, $l, $v))) $err = '同じ書類の同じ版が、もうあります。版の番号を変えてください（配った版の中身は差し替えられません）。';
            else {
                $d = KP_DATA_DIR . '/docs'; if (!is_dir($d)) mkdir($d, 0700, true); $fn = kp_rand(16) . '.pdf'; $sha = hash_file('sha256', $tmp); $size = filesize($tmp);
                if (!move_uploaded_file($tmp, $d . '/' . $fn)) $err = 'PDF を保存できませんでした。'; else { kp_tx(function (PDO $db) use ($mk, $md, $k, $t, $l, $v, $fn, $sha, $size) { $st = kp_stamp_add('file', $md['model'] . ' ' . $t . ' ' . $v, '', $sha, $mk['name']); $db->prepare('INSERT INTO machine_docs (maker_id, model_id, kind, title, lang, version, file, sha, size, owner_only, stamp_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array($mk['id'], $md['id'], $k, $t, $l, $v, $fn, $sha, $size, empty($_POST['only']) ? 0 : 1, $st, kp_now())); }); $msg = '書類を公開しました。この型番の機械のページに、すぐ出ます。前の版も残ります。'; }
            }
        } elseif ($act === 'stop') { $d = kp_m_own('machine_docs', (int)($_POST['doc'] ?? 0)); $w = kp_m_line('why', 100); if (!$d || (int)$d['model_id'] !== (int)$md['id']) $err = '見つかりません。'; elseif ($w === '') $err = '止める理由を入れてください。'; else { $db->prepare('UPDATE machine_docs SET stopped_at = ?, stop_note = ? WHERE id = ? AND stopped_at IS NULL')->execute(array(kp_now(), $w, $d['id'])); $msg = 'この版の公開を止めました。機械のページからは開けなくなります。'; } } else $err = '見つかりません。'; $md = kp_m_model((int)$md['id']);
    }
    kp_m_page($md['model'], '', $msg, $err); echo '<p class="noprint"><a href="' . h(kp_mku('', array('maker' => $mk['id']))) . '">← ' . h($mk['name']) . '</a></p><div class="card"><h1>' . h($md['model'] . '　' . $md['name']) . '</h1>';
    if (KP_DEMO) { echo '<dl class="kv">'; foreach (kp_m_spec((string)$md['spec']) as $x) echo '<dt>' . h($x[0]) . '</dt><dd>' . h($x[1]) . '</dd>'; echo '</dl>'; } else echo '<form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="edit"><label class="f" for="n1">名前</label><input type="text" id="n1" name="name" maxlength="60" value="' . h($md['name']) . '" required><label class="f" for="n2">英語の名前（任意）</label><input type="text" id="n2" name="name_en" maxlength="80" value="' . h($md['name_en']) . '">' . kp_m_spec_field((string)$md['spec']) . '<div class="row"><button class="btn ghost">直す</button></div></form>'; echo '</div>';
    echo '<div class="card"><h2>書類（PDF）</h2><p class="mut">新しい版を足すと、機械のページの「最新の版」が替わります。前の版は消さずに残します。機械ごとに、出荷のときの版も覚えています。</p>'; $gs = kp_m_doc_groups((int)$md['id'], true); if (!$gs) echo '<p class="mut">まだありません。</p>';
    foreach ($gs as $g) { echo '<div style="border-top:1px solid var(--line);padding:8px 0"><b>' . h($g[0]['title']) . '</b> <span class="mut">' . h(kp_m_doc_kinds()[$g[0]['kind']][0] . '・' . kp_m_doc_langs()[$g[0]['lang']]) . ((int)$g[0]['owner_only'] ? '・持ち主だけ' : '') . '</span>'; foreach ($g as $d) echo '<div style="margin:6px 0 6px 10px">版 <b>' . h($d['version']) . '</b> <small class="mut">' . h(substr((string)$d['created_at'], 0, 16)) . '・' . kp_m_size((int)$d['size']) . '</small> ' . ($d['stopped_at'] ? '<span class="tag ng">止めた</span> <small class="mut">' . h($d['stop_note']) . '</small>' : '<a href="' . h(kp_u('mdoc', array('d' => $d['id']))) . '" target="_blank">開く</a>' . ($d['skey'] ? '　<a href="' . h(kp_u('ts', array('k' => $d['skey']))) . '">日時の証明書</a>' : '') . (KP_DEMO ? '' : '<details><summary class="mut">この版の公開を止める</summary><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="stop"><input type="hidden" name="doc" value="' . (int)$d['id'] . '"><input type="text" name="why" maxlength="100" placeholder="理由（会社の画面だけに出ます）" required><button class="btn sm gray" style="margin-top:6px">止める</button></form></details>')) . '</div>'; echo '</div>'; }
    if (!KP_DEMO) { echo '<form method="post" enctype="multipart/form-data" style="border-top:2px solid var(--line);margin-top:10px">' . kp_csrf() . '<input type="hidden" name="act" value="doc"><h2 style="margin-top:12px">書類を足す・新しい版を出す</h2><label class="f" for="d1">種類</label><select id="d1" name="kind">'; foreach (kp_m_doc_kinds() as $k => $x) echo '<option value="' . $k . '">' . h($x[0]) . '</option>'; echo '</select><label class="f" for="d2">書類の言葉</label><select id="d2" name="lang">'; foreach (kp_m_doc_langs() as $k => $x) echo '<option value="' . $k . '">' . h($x) . '</option>';
        echo '</select><label class="f" for="d3">書類の名前（新しい版を出すときは、前と同じ名前にする）</label><input type="text" id="d3" name="title" maxlength="80" list="dl3" required><datalist id="dl3">'; foreach (array_unique(array_map(fn($g) => $g[0]['title'], $gs)) as $x) echo '<option value="' . h($x) . '">'; echo '</datalist><label class="f" for="d4">版（1.0・2026-12 など）</label><input type="text" id="d4" name="version" maxlength="20" required><label class="f" for="d5">PDF（' . $max . 'MB まで）</label><input type="file" id="d5" name="pdf" accept="application/pdf,.pdf" required><label style="display:block;margin-top:10px"><input type="checkbox" name="only" value="1"> 持ち主として登録した人だけが開ける（部品表など）</label><div class="row"><button class="btn">公開する</button></div><p class="mut">書類の指紋（SHA-256）は「日時の記録」に入り、次にまとめるときにチェーンへ残ります。PDF そのものはチェーンに書きません。</p></form>'; } echo '</div>'; kp_foot();
}

/* ================= 機械1台 ================= */
function kp_m_view_machine(bool $post, string $err): void
{
    $p = kp_m_own('products', (int)($_GET['id'] ?? 0)); $db = kp_db(); $s = kp_m_scope(); $msg = isset($_GET['new']) ? '機械を1台足しました。下の銘板の QR を、スマホで読んで試してください。' : ''; if (!$p) { kp_m_404(); return; } $id = (int)$p['id']; $mk = kp_m_maker((int)$p['maker_id']); $md = kp_m_model((int)$p['model_id']); $seed = KP_DEMO && $p['demo_by'] === 'seed';
    if ($post && $err === '') {
        $act = (string)($_POST['act'] ?? ''); $msg = '';
        if ($seed) $err = '見本の機械は変えられません。「見本の機械を1台足す」で作った機械で試してください。';
        elseif ($act === 'prov') { $err = kp_prov_add($p, $s === 0 ? 'issuer' : 'maker', KP_DEMO ? '見本の担当者' : kp_m_line('author', 40), null); if ($err === '') $msg = '記録に足しました。'; }
        elseif ($act === 'prov_void') { $db->prepare('UPDATE provenance SET voided_at = ? WHERE id = ? AND product_id = ? AND voided_at IS NULL')->execute(array(kp_now(), (int)($_POST['pv'] ?? 0), $id)); $msg = '取り消しの印を付けました。'; }
        elseif ($act === 'ship') { $on = (string)($_POST['on'] ?? ''); if ($on !== '' && !kp_day($on)) $err = '出荷日を確かめてください。'; else { $db->prepare('UPDATE products SET shipped_on = ? WHERE id = ?')->execute(array($on, $id)); if (!empty($_POST['docs'])) { kp_m_ship_set($id, (int)$p['model_id']); kp_event($id, 'shipdocs', 'いまの版を、出荷のときの版にした'); } $msg = '出荷の記録を直しました。'; } }
        elseif ($act === 'revoke' && !kp_revoked($p)) { $w = kp_revoke_reasons()[(int)($_POST['reason'] ?? -1)] ?? null; if ($w === null) $err = '理由を選んでください。'; else { $db->prepare('UPDATE products SET revoked_at = ?, revoke_reason = ? WHERE id = ? AND revoked_at IS NULL')->execute(array(kp_now(), $w, $id)); $db->prepare('UPDATE offers SET used_at = ? WHERE product_id = ? AND used_at IS NULL')->execute(array('取り消し（証明書の取り消し） ' . kp_now(), $id)); kp_event($id, 'revoked', $w); $msg = '登録を取り消しました。機械のページに出ます。書類は、だれでも見られる状態ではなくなります。'; } }
        elseif ($act === 'restore' && kp_revoked($p)) { $db->prepare("UPDATE products SET revoked_at = NULL, revoke_reason = '' WHERE id = ?")->execute(array($id)); kp_event($id, 'restored', '取り消しを戻した'); $msg = '取り消しを戻しました。'; }
        elseif ($act === 'nft' && $s === 0 && $p['token_id'] === null && !kp_revoked($p)) {
            if (KP_DEMO && ($e = kp_demo_over()) !== '') $err = $e; else { $r = kp_issue($p); if (!$r['ok']) $err = 'NFT を発行できませんでした（' . $r['error'] . '）。時間をおいてお試しください。'; else { $db->prepare('UPDATE products SET no_nft = 0 WHERE id = ?')->execute(array($id)); if (KP_DEMO) kp_demo_count(); $msg = 'この機械の NFT を発行しました。銘板の QR・持ち主の登録は、そのままです。'; } }
        } elseif ($act === 'delete' && $p['token_id'] === null && !kp_m_num('SELECT COUNT(*) FROM owners WHERE product_id = ?', array($id))) { kp_m_delete($id); header('Location: ' . kp_mku('', array('maker' => $mk['id']))); exit; } else $err = 'その操作はできません。'; $p = kp_product_id($id);
    }
    $o = kp_owner_of($id); $a = json_decode((string)$p['attrs'], true) ?: array(); kp_m_page(kp_m_serial($p), '', $msg, $err); echo '<p class="noprint"><a href="' . h(kp_mku('', array('maker' => $mk['id']))) . '">← ' . h($mk['name']) . '</a></p>';
    if (kp_revoked($p)) echo '<div class="res no"><b>取り消し済み</b><div class="c">' . h($p['revoke_reason']) . '（' . h(substr((string)$p['revoked_at'], 0, 10)) . '）</div></div>'; $k = kp_scan_stats($id);
    echo '<div class="card"><h1>' . h($md['name']) . '</h1><dl class="kv"><dt>メーカー</dt><dd>' . h($mk['name']) . '</dd><dt>型番</dt><dd>' . h($md['model']) . '</dd><dt>製造番号</dt><dd>' . h(kp_m_serial($p)) . '</dd><dt>製造年</dt><dd>' . h($a['year'] ?? '') . '</dd><dt>持ち主</dt><dd>' . ($o ? '登録があります（' . h(substr((string)$o['created_at'], 0, 10)) . '）' : 'まだ登録がありません') . '</dd><dt>NFT</dt><dd>' . ($p['token_id'] !== null ? kp_nft_link($p) : ((int)$p['no_nft'] ? '発行しない設定です' : '発行を待っています（運営する会社が発行します）')) . '</dd><dt>30日の読み取り</dt><dd>' . $k['n'] . ' 回（' . $k['places'] . ' か所から）</dd>' . ($p['note'] !== '' ? '<dt>メモ</dt><dd>' . h($p['note']) . '</dd>' : '') . '</dl><p style="margin-top:10px"><a class="btn sm" href="' . h(kp_u('m', array('k' => $p['mkey']))) . '">機械のページを開く</a> <a class="btn sm ghost" href="' . h(kp_mku('hand', array('id' => $id))) . '">引き渡しの紙（受け取りの QR）</a> <a class="btn sm ghost" href="' . h(kp_mku('plates', array('ids' => $id))) . '">銘板の QR の図面</a></p></div>';
    echo '<div class="qrs"><div><div data-qr="' . h(kp_m_url($p)) . '"></div><b>銘板の QR（だれでも読める）</b><small>' . h($md['model'] . ' / ' . kp_m_serial($p)) . '</small></div></div>' . kp_qr_script();
    if (!$seed) echo '<div class="card"><h2>出荷</h2><form method="post">' . kp_csrf() . '<input type="hidden" name="act" value="ship"><label class="f" for="so">出荷した日</label><input type="date" id="so" name="on" value="' . h($p['shipped_on']) . '"><label style="display:block;margin-top:10px"><input type="checkbox" name="docs" value="1"> 書類の「出荷のときの版」を、いまの最新の版にする</label><div class="row"><button class="btn ghost">直す</button></div></form></div>';
    echo '<div class="card"><h2>修理・点検などの記録</h2><p class="mut">' . ((int)$mk['hist_public'] ? '銘板の QR を読んだ人みんなに見えます。' : '持ち主と会社だけに見えます（会社の設定で変えられます）。') . '足した行は直せず、誤りには取り消しの印を付けます。</p>' . kp_prov_html($p, !$seed) . ($seed ? '' : '<div style="border-top:1px solid var(--line);margin-top:10px;padding-top:4px">' . kp_prov_form(true, $p) . '</div>') . '</div>'; kp_timeline($p);
    if (!$seed) {
        if ($s === 0 && $p['token_id'] === null && !kp_revoked($p)) echo '<div class="card"><h2>この機械の NFT を発行する（任意）</h2><p class="mut">発行しなくても、機械のページ・書類・持ち主の登録・譲る記録は使えます。NFT を出すと、登録があったことがブロックチェーンに残り、持ち主は自分の財布へ移せます。発行は取り消せません。手数料は運営する会社が払います。</p><form method="post" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'発行しています…（20秒ほど）\'">' . kp_csrf() . '<input type="hidden" name="act" value="nft"><button class="btn sm ghost">NFT を発行する</button></form></div>';
        echo '<div class="card"><h2>取り消し</h2><form method="post">' . kp_csrf(); if (kp_revoked($p)) echo '<input type="hidden" name="act" value="restore"><button class="btn sm gray">取り消しを戻す</button>'; else { echo '<input type="hidden" name="act" value="revoke"><label class="f" for="rr">理由（機械のページに出ます）</label><select id="rr" name="reason">'; foreach (kp_revoke_reasons() as $i => $r) echo '<option value="' . $i . '">' . h($r) . '</option>'; echo '</select><div class="row"><button class="btn sm gray">この登録を取り消す</button></div>'; } echo '</form>';
        if ($p['token_id'] === null && !kp_m_num('SELECT COUNT(*) FROM owners WHERE product_id = ?', array($id))) echo '<form method="post" style="margin-top:10px" onsubmit="return confirm(\'この登録を消します。銘板を付けたあとは消さないでください。\')">' . kp_csrf() . '<input type="hidden" name="act" value="delete"><button class="btn sm gray">この登録を消す（入れ間違いのとき）</button></form>'; echo '</div>';
    }
    kp_foot();
}
function kp_m_delete(int $id): void { kp_tx(function (PDO $db) use ($id) { foreach (array('machine_ship', 'provenance', 'events', 'offers', 'owners') as $t) $db->prepare("DELETE FROM $t WHERE product_id = ?")->execute(array($id)); $db->prepare('UPDATE scans SET product_id = NULL WHERE product_id = ?')->execute(array($id)); $db->prepare("DELETE FROM products WHERE id = ? AND token_id IS NULL AND kind = 'machine'")->execute(array($id)); }); }
/** 引き渡しの紙（A4）。受け取りの QR は、銘板とは別に、買った会社へ直接渡す。 */
function kp_m_view_hand(): void
{
    $p = kp_m_own('products', (int)($_GET['id'] ?? 0)); if (!$p || kp_revoked($p)) { kp_m_404(); return; } $mk = kp_m_maker((int)$p['maker_id']); $md = kp_m_model((int)$p['model_id']);
    kp_m_page('引き渡しの紙', '', '', ''); echo '<p class="noprint"><button class="btn sm" onclick="print()">印刷する</button> <span class="mut">この紙は、機械を買った会社へ直接渡してください。受け取りの QR を読んだ人が、持ち主として登録できます（最初の1人だけ）。銘板には刻まないでください。</span></p><div class="card"><h1>機械の引き渡し書</h1><dl class="kv"><dt>機械</dt><dd>' . h($md['name']) . '</dd><dt>メーカー</dt><dd>' . h($mk['name']) . '</dd><dt>型番</dt><dd>' . h($md['model']) . '</dd><dt>製造番号</dt><dd>' . h(kp_m_serial($p)) . '</dd><dt>出荷した日</dt><dd>' . h($p['shipped_on']) . '</dd></dl></div><div class="qrs"><div><div data-qr="' . h(kp_m_url($p)) . '"></div><b>機械のページ（銘板と同じ QR）</b><small>取扱説明書・仕様が開きます</small></div><div class="inner"><div data-qr="' . h(kp_claim_url($p)) . '"></div><b>受け取りの QR（持ち主の登録）</b><small>機械を使う会社の担当の方が読んでください</small></div></div><div class="card"><p>機械を中古で売るときは、持ち主のページの「譲る」で、次の会社へ引き継げます。</p><p class="mut">' . h($mk['contact']) . '</p></div>' . kp_qr_script(); kp_foot();
}

/* ================= 銘板の QR の図面 ================= */
function kp_m_view_plates(): void
{
    $s = kp_m_scope(); $a = array(); $w = "kind = 'machine' AND revoked_at IS NULL AND " . kp_m_where() . kp_m_demo_where(); $mid = (int)($_GET['maker'] ?? 0); $mo = (int)($_GET['model'] ?? 0); $ids = array_slice(array_filter(array_map('intval', explode(',', is_string($_GET['ids'] ?? null) ? $_GET['ids'] : ''))), 0, 500); $from = is_string($_GET['from'] ?? null) && kp_day($_GET['from']) ? $_GET['from'] : '';
    if ($ids) $w .= ' AND id IN (' . implode(',', $ids) . ')'; if ($mid > 0) { $w .= ' AND maker_id = ?'; $a[] = $mid; } if ($mo > 0) { $w .= ' AND model_id = ?'; $a[] = $mo; } if ($from !== '') { $w .= ' AND created_at >= ?'; $a[] = $from; }
    $rows = array_reverse(kp_m_all("SELECT * FROM products WHERE $w ORDER BY id DESC LIMIT 500", $a)); $d = array();
    foreach ($rows as $r) { $x = json_decode((string)$r['attrs'], true) ?: array(); $d[] = array('u' => kp_m_url($r), 'c' => explode('/', (string)$r['serial'])[0], 'm' => (string)($x['model'] ?? ''), 's' => kp_m_serial($r), 'y' => (string)($x['year'] ?? ''), 'f' => trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', ($x['model'] ?? '') . '_' . kp_m_serial($r)), '_') . '_' . substr((string)$r['mkey'], 0, 4)); }
    kp_m_page('銘板の QR の図面', 'plates', '', ''); echo '<div class="card"><h1>銘板の QR の図面を書き出す</h1><p>1台ずつ違う QR を、実寸の図面（SVG・DXF）と番号の一覧（CSV）にして、まとめて保存します。彫刻機や印刷の版に入れて使います。</p><form method="get"><input type="hidden" name="p" value="mk"><input type="hidden" name="v" value="plates">';
    if ($s === 0) { echo '<label class="f" for="pm">メーカー</label><select id="pm" name="maker"><option value="0">すべて</option>'; foreach (kp_m_all('SELECT id, name FROM makers' . (KP_DEMO ? " WHERE demo_by = 'seed'" : '') . ' ORDER BY id') as $m) echo '<option value="' . (int)$m['id'] . '"' . ((int)$m['id'] === $mid ? ' selected' : '') . '>' . h($m['name']) . '</option>'; echo '</select>'; }
    echo '<label class="f" for="po">型番</label><select id="po" name="model"><option value="0">すべて</option>'; foreach (kp_m_all('SELECT id, model FROM machine_models WHERE ' . kp_m_where() . ' ORDER BY model LIMIT 1000') as $m) echo '<option value="' . (int)$m['id'] . '"' . ((int)$m['id'] === $mo ? ' selected' : '') . '>' . h($m['model']) . '</option>'; echo '</select><label class="f" for="pf">この日から後に登録した機械</label><input type="date" id="pf" name="from" value="' . h($from) . '"><div class="row"><button class="btn sm ghost">選び直す</button></div></form></div>';
    if (!$d) { echo '<div class="card"><p class="mut">当てはまる機械がありません。</p></div>'; kp_foot(); return; }
    echo '<div class="card"><p>書き出す機械: <b>' . count($d) . '</b> 台（1回に500台まで）</p><label class="f" for="pc">QR の1マスの大きさ（mm）</label><input type="number" id="pc" min="0.2" max="3" step="0.05" value="0.5"><label class="f" for="pe">汚れ・傷への強さ</label><select id="pe"><option value="M">標準（M・約15%）</option><option value="Q">強い（Q・約25%）</option><option value="H">いちばん強い（H・約30%）</option></select><label style="display:block;margin-top:10px"><input type="checkbox" id="pn"> 白と黒を入れ替える（黒い地に白く彫るとき）</label><p style="margin-top:10px"><b id="ps"></b></p><p class="mut">まわりの余白（4マス）も、この大きさに入っています。1マスを小さくするほど、彫りの粗さ・金属の光り・汚れで読めなくなります。必ず、実際の板に実際の方法で彫り、使う場所の明るさで、何種類かのスマホで読んでから量産してください。' . ((string)KP_MACHINE_BASE === '' ? 'QR に入る URL が短いほど、同じ大きさの板で1マスを大きくできます（設定の KP_MACHINE_BASE）。' : '') . '</p><div class="row"><button class="btn" id="pz">まとめて保存する（ZIP）</button></div><p id="pd" class="mut" hidden></p></div><div class="qrs" id="pv"></div><p class="mut">' . KP_M_NOT_LEGAL . '</p>';
    echo '<script src="lib/qrcode.min.js"></script><script src="lib/plate.js"></script><script>kpPlate(' . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ')</script>'; kp_foot();
}

/* ================= データの引き渡し（ZIP・圧縮なし。PHP の拡張はいらない） ================= */
/** $items = [名前 => 中身の文字列 か array('file' => パス)] を順に送る */
function kp_m_zip(string $name, array $items): void
{
    while (ob_get_level()) ob_end_clean(); header('Content-Type: application/zip'); header('X-Robots-Tag: noindex'); header('Content-Disposition: attachment; filename="' . $name . '"'); $cd = ''; $off = 0; $n = 0; $t = getdate(); $dt = pack('vv', $t['hours'] << 11 | $t['minutes'] << 5 | $t['seconds'] >> 1, ($t['year'] - 1980) << 9 | $t['mon'] << 5 | $t['mday']);
    foreach ($items as $k => $v) { $f = is_array($v) ? $v['file'] : null; $sz = $f ? filesize($f) : strlen($v); $crc = $f ? strrev((string)hex2bin(hash_file('crc32b', $f))) : pack('V', crc32($v)); $h = pack('vvv', 20, 0x800, 0) . $dt . $crc . pack('VVvv', $sz, $sz, strlen($k), 0); $l = "PK\x03\x04" . $h . $k; echo $l; if ($f) readfile($f); else echo $v; flush(); $cd .= "PK\x01\x02" . pack('v', 20) . $h . pack('vvvVV', 0, 0, 0, 0, $off) . $k; $off += strlen($l) + $sz; $n++; }
    echo $cd . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($cd), $off, 0);
}
function kp_m_export(): void
{
    $m = kp_m_own('makers', kp_m_scope() > 0 ? kp_m_scope() : (int)($_GET['maker'] ?? 0)); if (!$m || KP_DEMO) { kp_m_404(); return; } @set_time_limit(0); $it = array(); $ex = array();
    $md = array(); foreach (kp_m_all('SELECT * FROM machine_models WHERE maker_id = ? ORDER BY id', array($m['id'])) as $x) $md[$x['id']] = $x;
    $it['型番.csv'] = kp_m_csv(array_merge(array(array('型番', '名前', '英語の名前', '仕様')), array_map(fn($x) => array($x['model'], $x['name'], $x['name_en'], $x['spec']), array_values($md))));
    $dr = array(array('ファイル', '型番', '種類', '書類の名前', '言葉', '版', '公開した日時', '指紋（SHA-256）', '持ち主だけ', '止めた日時', '止めた理由')); $dn = array();
    foreach (kp_m_all('SELECT * FROM machine_docs WHERE maker_id = ? ORDER BY id', array($m['id'])) as $d) { $f = kp_m_doc_path($d); $dn[$d['id']] = 'shorui/' . $d['id'] . '.pdf'; $ok = is_file($f); $dr[] = array($ok ? $dn[$d['id']] : '（ファイルがありません）', $md[$d['model_id']]['model'], kp_m_doc_kinds()[$d['kind']][0], $d['title'], kp_m_doc_langs()[$d['lang']], $d['version'], $d['created_at'], $d['sha'], (int)$d['owner_only'] ? 'はい' : '', (string)$d['stopped_at'], $d['stop_note']); if ($ok) $ex[$dn[$d['id']]] = array('file' => $f); }
    $it['書類.csv'] = kp_m_csv($dr); $pr = array(array('製造番号', '型番', '製造年', '出荷日', 'この機械の仕様', 'メモ', '銘板の QR の URL', '銘板の記号', '出荷のときの書類', '持ち主の登録', 'NFT の番号', '取り消し', '登録した日時')); $hr = array(array('製造番号', '型番', '出来事の日', '種類', '内容', '書いた人', '書いた側', '書いた日時', '取り消した日時'));
    foreach (kp_m_all("SELECT * FROM products WHERE maker_id = ? AND kind = 'machine' ORDER BY id", array($m['id'])) as $p) {
        $a = json_decode((string)$p['attrs'], true) ?: array(); $sh = array_filter(kp_m_ship_ids((int)$p['id']), fn($i) => isset($dn[$i])); $mo = $md[$p['model_id']];
        $pr[] = array(kp_m_serial($p), $mo['model'], $a['year'] ?? '', $p['shipped_on'], $a['spec'] ?? '', $p['note'], kp_m_url($p), $p['mkey'], implode(' ', array_map(fn($i) => $dn[$i], $sh)), kp_owner_of((int)$p['id']) ? 'あり' : '', (string)$p['token_id'], (string)$p['revoked_at'], $p['created_at']);
        foreach (kp_m_all('SELECT * FROM provenance WHERE product_id = ? ORDER BY id', array($p['id'])) as $r) $hr[] = array(kp_m_serial($p), $mo['model'], $r['happened_on'], $r['kind'], $r['body'], $r['author'], array('owner' => '持ち主', 'maker' => 'メーカー')[$r['written_by']] ?? '運営する会社', $r['created_at'], (string)$r['voided_at']);
        if (kp_revoked($p)) continue; $li = ''; foreach (kp_m_doc_groups((int)$p['model_id']) as $g) foreach ($g as $i => $d) if (!(int)$d['owner_only'] && isset($ex[$dn[$d['id']]])) $li .= '<li><a href="../' . $dn[$d['id']] . '">' . h($d['title'] . '　' . $d['version']) . '</a>（' . h(kp_m_doc_langs()[$d['lang']]) . ($i === 0 ? '・最新 / latest' : '') . (in_array((int)$d['id'], $sh, true) ? '・出荷のときの版 / as supplied' : '') . '）</li>';
        $sp = ''; foreach (kp_m_specs($p, $mo, 'ja') as $x) $sp .= '<tr><th>' . h($x[0]) . '</th><td>' . h($x[1]) . '</td></tr>'; $it['m/' . $p['mkey'] . '.html'] = '<!doctype html><html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($mo['model'] . ' / ' . kp_m_serial($p)) . '</title><style>body{font-family:sans-serif;max-width:720px;margin:auto;padding:16px;line-height:1.7}table{border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px 10px;text-align:left}</style><h1>' . h($p['name']) . '</h1><p>' . h($m['name']) . '<br>型番 / Model: ' . h($mo['model']) . '<br>製造番号 / Serial number: ' . h(kp_m_serial($p)) . '</p><h2>書類 / Documents</h2><ul>' . $li . '</ul><h2>仕様 / Specifications</h2><table>' . $sp . '</table><p style="white-space:pre-wrap">' . h($m['contact'] . "\n" . $m['contact_en']) . '</p></html>';
    }
    $it['機械.csv'] = kp_m_csv($pr); $it['記録.csv'] = kp_m_csv($hr);
    $it['はじめに読む.txt'] = $m['name'] . ' の機械のページのデータ一式（' . kp_now() . " に書き出し）\r\n\r\nm/ の中は、機械ごとのページです。ブラウザで開くと、shorui/ の PDF が開けます。\r\n銘板の QR には「機械.csv」の URL が入っています。QR をこれからも使えるようにするには、同じ住所（ドメイン）でこのページを出すか、前の住所から新しい住所へ案内を出し続ける必要があります。\r\n持ち主の名前とメールアドレスは、個人の情報なので入れていません。持ち主だけが開ける書類は shorui/ に入っていますが、m/ のページからはリンクしていません。公開のサーバーにそのまま置くと、だれでも開けるようになるので外してください。\r\n";
    kp_m_zip('kikai-' . strtolower((string)$m['code']) . '-' . date('Ymd') . '.zip', $it + $ex); exit;
}

/* ================= デモの見本（どれも架空） ================= */
function kp_machine_seed(PDO $db): void
{
    $f = KP_DATA_DIR . '/demo_sweep_m.txt';
    if (!is_file($f) || filemtime($f) < time() - 3600) { @touch($f); foreach (kp_m_all("SELECT id FROM products WHERE kind = 'machine' AND token_id IS NULL AND demo_by NOT IN ('', 'seed') AND created_at < ? LIMIT 100", array(date('Y-m-d H:i:s', time() - 86400 * KP_DEMO_KEEP_DAYS))) as $r) kp_m_delete((int)$r['id']); }
    if (kp_m_num("SELECT COUNT(*) FROM makers WHERE demo_by = 'seed'")) return;
    kp_tx(function (PDO $db) {
        if (kp_m_num("SELECT COUNT(*) FROM makers WHERE demo_by = 'seed'")) return; $day = fn(int $n) => date('Y-m-d', time() - 86400 * $n);
        foreach (array(
            array('KRG', 'くらげ精機（見本）', 'Kurage Seiki (sample)', "お客様窓口（架空の見本です）\n紙の取扱説明書がほしいときも、こちらへ。", "Customer desk (fictional sample)\nPlease contact us here if you need a paper manual.", 1, array(array('KS-200', '小型の旋盤', 'Compact lathe', "電圧|三相 200V|Voltage|3-phase 200 V\n主軸の回転数|60〜2,400 回転/分|Spindle speed|60-2,400 rpm\n質量|850kg|Mass|850 kg", array(array('manual', '取扱説明書', 'ja', '1.0', 'sample-m-ja10.pdf', 0, 40), array('manual', 'Instruction manual', 'en', '1.0', 'sample-m-en10.pdf', 0, 40), array('parts', '部品表', 'ja', '1.0', 'sample-m-parts.pdf', 1, 40), array('manual', '取扱説明書', 'ja', '1.1', 'sample-m-ja11.pdf', 0, 5)), array(array('0001', '2026-10', 30, ''), array('0002', '2026-12', 2, '電圧|三相 400V|Voltage|3-phase 400 V'))))),
            array('MHN', 'みほん工業（見本）', 'Mihon Kogyo (sample)', 'サービス係（架空の見本です）', 'Service desk (fictional sample)', 0, array(array('P-50', '産業用のポンプ', 'Industrial pump', "電圧|単相 100V|Voltage|Single-phase 100 V\n最大の流量|50 リットル/分|Maximum flow|50 L/min", array(array('manual', '取扱説明書', 'ja', '1.0', 'sample-m-pump.pdf', 0, 20)), array(array('26-1001', '2026', 10, '')))))) as $m) {
            $db->prepare("INSERT INTO makers (code, name, name_en, contact, contact_en, hist_public, stamp, created_at, demo_by) VALUES (?,?,?,?,?,?,?,?,'seed')")->execute(array($m[0], $m[1], $m[2], $m[3], $m[4], $m[5], kp_rand(8), kp_now())); $mk = kp_m_maker((int)$db->lastInsertId());
            foreach ($m[6] as $x) {
                $db->prepare('INSERT INTO machine_models (maker_id, model, name, name_en, spec, created_at) VALUES (?,?,?,?,?,?)')->execute(array($mk['id'], $x[0], $x[1], $x[2], $x[3], kp_now())); $md = kp_m_model((int)$db->lastInsertId()); $ids = array();
                foreach ($x[4] as $d) { $p = __DIR__ . '/samples/' . $d[4]; if (!is_file($p)) continue; $sha = hash_file('sha256', $p); $st = kp_stamp_add('file', $x[0] . ' ' . $d[1] . ' ' . $d[3], '', $sha, $mk['name'], 'seed'); $db->prepare('INSERT INTO machine_docs (maker_id, model_id, kind, title, lang, version, file, sha, size, owner_only, stamp_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array($mk['id'], $md['id'], $d[0], $d[1], $d[2], $d[3], $d[4], $sha, filesize($p), $d[5], $st, $day($d[6]) . ' 09:00:00')); $ids[(int)$db->lastInsertId()] = $day($d[6]); }
                foreach ($x[5] as $y) { $id = kp_m_add($mk, $md, $y[0], $y[1], $day($y[2]), $y[3], '', 'seed'); $db->prepare('DELETE FROM machine_ship WHERE product_id = ?')->execute(array($id)); $g = array(); foreach ($ids as $i => $on) if ($on <= $day($y[2])) { $d = kp_m_one('SELECT * FROM machine_docs WHERE id = ?', array($i)); $g[$d['kind'] . $d['lang']] = $i; } foreach ($g as $i) $db->prepare('INSERT INTO machine_ship (product_id, doc_id) VALUES (?,?)')->execute(array($id, $i));
                    if ($y[0] === '0001') foreach (array(array('据え付け', 28, '据え付けと試運転に立ち会い、水平と異音の無いことを確かめた（見本）'), array('部品の交換', 6, '主軸のベルトを交換した（見本）')) as $r) $db->prepare("INSERT INTO provenance (product_id, happened_on, kind, body, written_by, author, created_at) VALUES (?,?,?,?,'maker','見本のサービス係',?)")->execute(array($id, $day($r[1]), $r[0], $r[2], kp_now())); }
            }
        }
    });
}
