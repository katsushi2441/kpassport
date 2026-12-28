<?php
// デモのトップ：Kurage 製品パスポート の説明。画面は kpassport.php
$url = 'https://proto.exbridge.jp/kpassport/';
$title = '製品パスポート（NFT の真贋・持ち主の証明）システム｜Kurage 製品パスポート';
$desc = '製品1個ごとに NFT を発行し、箱の QR から本物の登録・持ち主・譲渡の記録を確かめられるシステムのデモです。財布の無いお客様は会社が NFT を預かり、メールとリンクで持ち主を登録。作品証明書、修了証、スタンプラリー、デジタル御朱印、魚の産地の記録、書類や作品の日時の証明にも使えます。';
$share = '【Kurage 製品パスポート】製品1個ごとに NFT を発行して、持ち主と本物の登録を証明するシステムのデモ。箱の QR を読むと、本物の登録・持ち主・譲った記録がわかります。';
$faq = array(
    array('お客様は暗号資産の財布（MetaMask など）を持っていなくても使えますか？', '使えます。NFT は出荷した会社が預かり、お客様は箱の中の QR を読んでお名前（ニックネーム可）を入れるだけで持ち主になります。財布をお持ちの方は、持ち主のページから自分の財布へ NFT を移せます。'),
    array('NFT の発行に費用はかかりますか？', 'Polygon という手数料の安いブロックチェーンを使います。手数料（ガス代）は混み具合で変わりますが、Polygon では1個あたり1円未満です（2026年12月の当社の実測で約0.4円。混み具合で変わります）。デモで発行する分の手数料は当社が持ちます。'),
    array('QR を写して偽物に貼られたら見抜けますか？', '照会のたびに、接続元のおおよその場所（IP アドレスの上位だけ）を記録し、30日のうちに決めた数以上の別々の場所から照会された番号には「注意」を出します。また、持ち主の登録は1人だけなので、写しで登録しようとすると「すでに持ち主がいます」と出ます。ラベルそのものの偽造を物理的に防ぐものではありません。'),
    array('中古で売ったときはどうなりますか？', '持ち主のページで「譲る」を押すと、1回だけ使える引き継ぎのリンクができます。次の持ち主がそのリンクを開いて受け取ると、持ち主が変わり、照会のページに「譲渡」の記録が残ります。前の持ち主のページは使えなくなります。'),
    array('NFT を売買して値上がりで儲けられますか？', 'このシステムの NFT は、製品の持ち主の証明です。値上がりを目的とした販売や、二次流通の仲介はしません。'),
    array('修了証や表彰状の氏名は、だれでも見られますか？', 'はじめは出ません。照会のページに氏名を出すかどうかは、受け取った本人が「出さない」「証明書の QR を読んだ人にだけ出す」「番号で照会した人にも出す」から選び、あとで変えられます。どれを選んでも、氏名はブロックチェーンと NFT の説明には書きません。'),
    array('スタンプラリーに会員登録やアプリは要りますか？', '要りません。場所の QR をスマホのカメラで読み、「スタンプを押す」を押すだけです。集めたスタンプは、そのスマホのブラウザに結び付きます。'),
    array('日時の証明書は、このシステムが無くなっても確かめられますか？', '確かめられます。証明書のファイルと元のファイル、確かめるプログラム（HTML 1枚か Python 1本）を手元に残しておけば、指紋を計算し直し、ブロックチェーンの公開の記録と照らし合わせられます。示せるのは「そのブロックの日時までに、この内容があった」ことで、だれが作ったか、内容が正しいかは分かりません。認定を受けたタイムスタンプや、意匠・商標の出願の代わりにはなりません。'),
    array('魚の産地が本当かどうかは分かりますか？', '最初に書かれた内容が本当かどうかは、ブロックチェーンでは分かりません。残るのは、どの会社が、いつ、何と書いたかと、あとから変えていないことです。だれが伝票と魚を見て書くかを決めて使います。食品表示法などで決められた表示の代わりにはなりません。'),
    array('伝票は AI が自動で登録しますか？', '登録しません。AI が作るのは下書きだけで、人が写真と見比べて、確かめた印を付けてから登録します。AI は読み間違えることがあります。'),
    array('デジタル御朱印の QR を写真で送れば、お参りしなくても受け取れますか？', '受付の画面の QR は決めた秒数で切り替わり、古い QR は使えなくなります。ただし、読んだ直後に送れば受け取れることがあり、完全には防げません。御朱印の代金を受け取るしくみは入っていません。'),
    array('デジタル御朱印は、海外からの参拝の方も受け取れますか？', '受け取りの画面と帳面は、日本語・英語・中国語（簡体字）・韓国語から選べます。寺社の名前・ひとこと・絵柄の名前は、入れた文のまま出ます。NFT にしたあとの証明書のページは日本語です。'),
    array('御朱印を NFT にしない、または人に譲れないようにできますか？', 'できます。NFT の上限を 0 にした絵柄では、受け取る人の画面に NFT の説明が出ません。譲るリンクと財布への移動は、寺社ごとに止められます。ただし、すでに受け取った人の財布へ移った NFT は止められません。'),
    array('秘密鍵はどこに置かれますか？', '画面（PHP）を置くサーバーには秘密鍵を置きません。NFT の発行・移動は、別のサーバーで動く「発行の窓口」が行い、画面からは合言葉つきの HTTPS で頼みます。'),
    array('どんな製品に向いていますか？', 'ブランド品・時計・化粧品・限定品・産業機器の部品など、偽物が出回りやすいもの、中古で取引されるもの、保証や点検の記録を持ち主ごとに残したいものに向いています。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 製品パスポート', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kpassport-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 製品パスポート', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kpassport-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kpassport-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#0a7fa0;--bd:#075f78;--ink:#12202f;--mut:#5d6b7a;--line:#dbe5e9;--paper:#f4f8f9}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e1f2f8;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #b9c7d2}
.pshare .btn.xb{background:#12202f;color:#fff;border-color:#12202f}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(18,32,47,.04);min-width:0}
.card h3{margin:0 0 6px;font-size:17px}.card p{margin:0;font-size:15px;color:#33454f}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e1f2f8;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
ul.res{margin:6px 0 0;padding-left:20px;font-size:15px;color:#33454f}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#33454f}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 製品パスポート</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">偽物対策・中古の持ち主の記録に</span>
    <h1>製品1個ごとに NFT。箱の QR で、本物の登録と持ち主がわかる。</h1>
    <p class="lead">出荷する製品1つ1つに、ブロックチェーン上の証明書（NFT）を発行します。買った人は箱の中の QR を読むだけで持ち主になり、だれでも箱の外の QR から本物の登録・持ち主・譲渡の記録を確かめられます。お客様に暗号資産の財布はいりません。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kpassport'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kpassport') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kpassport.php?p=admin">見本の製品を出荷してみる</a><a class="btn ghost" href="kpassport.php">照会の画面を開く</a></div>
    <p class="hint">デモの会社は「くらげ工房」です。「見本の製品を出荷してみる」を押すと、Polygon に本物の NFT を1つ発行し、箱に付ける2つの QR を出します。パソコンに QR を出し、スマホで読んで試せます。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>しくみ：箱に2つの QR</h2><div class="grid2">
  <div class="card"><span class="tag">箱の外</span><h3>照会の QR（だれでも読める）</h3><p>読むと照会のページが開き、本物の登録があるか、NFT の番号とブロックチェーンの記録、持ち主の有無、譲渡の記録、30日の照会の回数が出ます。お店でも、中古を買う前でも確かめられます。</p></div>
  <div class="card"><span class="tag">箱の中・封の下</span><h3>受け取りの QR（買った人だけ）</h3><p>推測できない鍵が入っています。読んでお名前を入れると、その人が持ち主になります。持ち主になれるのは最初の1人だけで、2人目には「すでに持ち主がいます」と出ます。</p></div>
</div></section>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">買った人</span><h3>財布なしで持ち主に</h3><p>NFT は出荷した会社が預かり、持ち主はお名前とリンクで登録します。暗号資産やアプリの知識はいりません。</p></div>
  <div class="card"><span class="tag">買った人</span><h3>中古で譲るとき</h3><p>持ち主のページの「譲る」で、1回だけ使える引き継ぎのリンクができます。相手が受け取ると持ち主が変わり、譲渡の記録が残ります。</p></div>
  <div class="card"><span class="tag">買った人</span><h3>自分の財布へ移せる</h3><p>MetaMask などをお持ちの方は、署名するだけで NFT を自分の財布へ移せます。手数料は会社が持ちます。</p></div>
  <div class="card"><span class="tag">出荷する会社</span><h3>CSV で登録・まとめて発行</h3><p>製造番号・名前・ロットを CSV で取り込み、ボタンで NFT を20件ずつ発行。箱に付ける QR を印刷できます。</p></div>
  <div class="card"><span class="tag">偽物対策</span><h3>QR の写しに気づく</h3><p>照会のたびに接続元のおおよその場所を記録し、多くの場所から照会された番号に「注意」を出します。番号だけを当てずっぽうで入れた照会も区別します。</p></div>
  <div class="card"><span class="tag">安全</span><h3>秘密鍵は画面のサーバーに置かない</h3><p>NFT を発行する鍵は、別のサーバーの「発行の窓口」だけが持ちます。画面のサーバーには秘密鍵が無く、窓口は発行の送り先を会社の預かりの財布に固定し、財布へ移すときは受け取る財布の署名を窓口でも確かめます。発行と移動には1日の上限があります。</p></div>
</div></section>

<section><h2>証明書の種類</h2><div class="grid3">
  <div class="card"><span class="tag">画廊・作家</span><h3>作品証明書と来歴</h3><p>作家名・制作年・技法・寸法・エディションと写真。展示や修復の記録を、いつ・だれが書いたか付きで足していけます。足した行は直せず、誤りには取り消しの印を付けます。</p></div>
  <div class="card"><span class="tag">限定品</span><h3>限定番号つきの証明書</h3><p>「12/300」のような限定番号・造り手・発売日を載せます。持ち主になった人だけのページに、発行元からの案内を出せます。</p></div>
  <div class="card"><span class="tag">教室・大会</span><h3>修了証・表彰状</h3><p>照会のページに氏名を出すかは、受け取った本人が選びます（はじめは出しません）。氏名はブロックチェーンに書きません。誤って出した証明書は理由つきで取り消せます。</p></div>
  <div class="card"><span class="tag">イベント</span><h3>QR スタンプラリー</h3><p>場所ごとの QR を読んでスタンプを集めます。会員登録もアプリもいりません。日ごと・場所ごとの数を CSV で出せます。</p></div>
  <div class="card"><span class="tag">イベント</span><h3>来場の記念証（NFT）</h3><p>集め終わった人に、記念証を1つ発行します。用意する数を決められます。景品の引き換えの印も付けられます。</p></div>
  <div class="card"><span class="tag">共通</span><h3>A4 の証明書を印刷</h3><p>照会の QR が入った証明書を印刷できます。紙の証明書と、画面での確かめを組み合わせて使えます。</p></div>
</div><p class="btns" style="margin-top:14px"><a class="btn" href="kpassport.php?p=admin">見本の証明書を発行する</a><a class="btn ghost" href="kpassport.php?p=rally&amp;id=1">見本のスタンプラリーを試す</a></p></section>

<section><h2>御朱印・産地・日時の記録・作品</h2><div class="grid2">
  <div class="card"><span class="tag">寺社・印刷会社</span><h3>デジタル御朱印</h3><p>月替わりの絵柄を、受付の画面の QR から受け取ります。会員登録もアプリもいりません。QR は1分ごとに切り替わります。集めた御朱印は帳面に並び、希望する人は NFT にできます。受け取る画面は英語・中国語・韓国語も選べます。</p></div>
  <div class="card"><span class="tag">漁協・水産卸</span><h3>魚の産地の記録</h3><p>漁獲から加工・出荷までを、書いた会社と日時つきで残します。伝票の写真は AI が読んで下書きを作り、人が確かめてから登録します。店頭の QR でだれでも見られます。</p></div>
  <div class="card"><span class="tag">書類・設計・写真</span><h3>日時の記録</h3><p>ファイルは送らず、指紋だけを記録します。たまった分を1つにまとめてチェーンに残すので、手数料は件数で増えません。1件ごとの証明書は、このシステムが無くても確かめられます。</p></div>
  <div class="card"><span class="tag">作家・デザイン会社</span><h3>作品の登録</h3><p>画像と作品の名前、作者の日時の証明書を作ります。似ている画像を、登録した作品の中から探せます。数字は似ている度合いで、盗用かどうかを決めるものではありません。</p></div>
</div><p class="btns" style="margin-top:14px"><a class="btn" href="kpassport.php?p=temples">御朱印を試す</a><a class="btn ghost" href="kpassport.php?p=lots">産地の記録</a><a class="btn ghost" href="kpassport.php?p=stamps">日時の記録</a><a class="btn ghost" href="kpassport.php?p=works">作品の登録</a></p></section>

<section><h2>機械の銘板の QR から、取扱説明書</h2><div class="grid3">
  <div class="card"><span class="tag">機械を使う人</span><h3>読めば、その機械の説明書</h3><p>銘板の QR を読むと、型番・製造番号・仕様と、取扱説明書の PDF が開きます。「最新の版」と「この機械の出荷のときの版」を分けて出します。日本語と英語です。</p></div>
  <div class="card"><span class="tag">メーカー</span><h3>会社ごとのログイン</h3><p>型番・書類・機械・修理の記録を、自分の会社の分だけ扱えます。部品表のように、持ち主だけが開ける書類も置けます。NFT は出さなくても使えます。</p></div>
  <div class="card"><span class="tag">銘板・ラベルの会社</span><h3>QR の図面をまとめて</h3><p>1台ずつ違う QR を、実寸の SVG・DXF と番号の一覧で書き出します。1マスの大きさや、白黒の入れ替えを選べます。小さく彫ったときに読めるかは、実際の板で試してから使います。</p></div>
</div><p class="hint">QR の先のページは、銘板の表示や、法令で決められた表示の代わりにはなりません。</p><p class="btns" style="margin-top:14px"><a class="btn" href="kpassport.php?p=mk">見本の機械とメーカーの画面を開く</a></p></section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>製品を登録して発行</h3><p>製造番号を CSV で取り込み、NFT を発行します。NFT は会社の預かりの財布に入ります。</p></div>
  <div class="card"><h3>2つの QR を付けて出荷</h3><p>照会の QR を箱の外に、受け取りの QR を箱の中・封の下に入れて出荷します。</p></div>
  <div class="card"><h3>買った人が受け取る</h3><p>封を開けた人が受け取りの QR を読むと持ち主になります。以後、照会のページに持ち主と記録が出ます。</p></div>
</div></section>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>ラベルそのものの偽造は防げません</h3><p>QR を印刷したラベルは写せます。写しは「照会の場所が多い」「持ち主の記録が合わない」ことで見つけます。物理的な偽造防止（IC タグ・ホログラムなど）と組み合わせると強くなります。</p></div>
  <div class="card rule"><h3>値上がりのための売買はしません</h3><p>NFT は持ち主の証明です。投資の対象として売ったり、二次流通の仲介をしたりはしません。財布へ移した NFT は持ち主のもので、会社は取り戻せません。</p></div>
  <div class="card rule"><h3>証明するのは、発行元の記録までです</h3><p>来歴に書かれた内容が事実か、実物と QR が正しい組かは、ブロックチェーンでは確かめられません。実物・発行元の説明と合わせて使います。</p></div>
  <div class="card rule"><h3>スタンプの QR は写せます</h3><p>写真に撮った QR からでも押せます。行ったことの確かめが要る催しでは、係の人が QR を見せる場所を作るなどのやり方を合わせます。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社の製品で使いたい方へ</h2>
<p>PHP が動くサーバーと、発行の窓口を動かすサーバーがあれば動くシステムです。ソースコードは MIT ライセンスで公開しています（<a href="https://github.com/katsushi2441/kpassport">GitHub</a>）。設定の見本と置き方の手順書をまとめた導入一式は <a href="https://kappstore.exbridge.jp/app.php?id=a8d933a8f532fe88#ref=kpassport-demo">kappstore</a> でお求めいただけます。ラベルの設計、既存の製造番号の取り込み、本番の Polygon への切り替え、設置までご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><a class="btn" href="https://exbridge.jp/contact.php?ref=kpassport-demo&amp;subject=<?= rawurlencode('「Kurage 製品パスポート」の導入について') ?>#form">導入について相談する</a></p></div></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。QRコードは株式会社デンソーウェーブの登録商標です。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>
