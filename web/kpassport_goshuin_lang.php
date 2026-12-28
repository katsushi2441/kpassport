<?php
/**
 * Kurage 製品パスポート 1.3 — 御朱印を受け取る画面と帳面の言葉（日本語・英語・中国語（簡体字）・韓国語）
 *
 * kpassport_goshuin.php から読み込む。直接は開かない。
 * 訳すのは ?p=gs（受け取り）と ?p=gb（帳面）だけ。管理・受付の画面・証明書のページ・照会のページは日本語のまま。
 * 寺社の名前・ひとこと・絵柄の名前は、寺社が入れた文のまま出す（自動の翻訳はしない）。
 * 訳を直すときは、この表の文を書き換える。{ } の中は画面が入れる値なので、残しておく。
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
if (!defined('KP_VERSION')) { http_response_code(404); exit; }
const KP_G_LANGS = array('ja' => '日本語', 'en' => 'English', 'zh' => '简体中文', 'ko' => '한국어');
const KP_G_LANG_TAG = array('ja' => 'ja', 'en' => 'en', 'zh' => 'zh-Hans', 'ko' => 'ko');

/** いまの言葉。はじめは日本語で、見る人が選んだときだけ変わる（選んだ言葉はブラウザが覚える）。 */
function kp_lang(): string
{
    static $l = null; if ($l !== null) return $l;
    if (in_array($_GET['p'] ?? '', array('m', 'mdoc'), true)) return $l = kp_m_lang();   // 機械のページは、日本語と英語だけ（1.4）
    if (!in_array($_GET['p'] ?? '', array('gs', 'gb'), true)) return $l = 'ja';
    $q = $_GET['lang'] ?? ''; if (is_string($q) && isset(KP_G_LANGS[$q])) { setcookie('kp_lang', $q, array('expires' => time() + 86400 * 365, 'path' => kp_cookie_path(), 'secure' => kp_https(), 'httponly' => true, 'samesite' => 'Lax')); return $l = $q; }
    $c = $_COOKIE['kp_lang'] ?? ''; return $l = is_string($c) && isset(KP_G_LANGS[$c]) ? $c : 'ja';
}
/** 言葉を選ぶ並び。QR の URL の値はそのまま残す。 */
function kp_lang_nav(): string
{
    $q = array(); foreach (array('d', 'w', 'm', 't') as $k) if (isset($_GET[$k]) && is_string($_GET[$k])) $q[$k] = $_GET[$k];
    $o = '<nav class="tabs noprint" aria-label="Language" style="margin:12px 0 0">'; foreach (KP_G_LANGS as $k => $n) $o .= '<a lang="' . KP_G_LANG_TAG[$k] . '"' . ($k === kp_lang() ? ' class="on" aria-current="true"' : '') . ' href="' . h(kp_u((string)$_GET['p'], $q + array('lang' => $k))) . '">' . $n . '</a>'; return $o . '</nav>';
}
/** 絵柄の時期（画面に出す分だけ。NFT の説明に入れる時期は、いつも kp_design_term の日本語）。 */
function kp_g_term(array $d): string
{
    $l = kp_lang(); $s = (string)$d['starts_on']; $e = (string)$d['ends_on']; if ($l === 'ja') return kp_design_term($d);
    if ($s === '' && $e === '') return kp_t('anytime');
    if ($s !== '' && substr($s, 8) === '01' && $e === date('Y-m-t', (int)strtotime($s))) return $l === 'en' ? date('F Y', (int)strtotime($s)) : ($l === 'zh' ? date('Y年n月', (int)strtotime($s)) : date('Y년 n월', (int)strtotime($s)));
    return $s . ' – ' . $e;
}
function kp_t(string $key, array $v = array()): string
{
    static $t = null; $t = $t ?? kp_t_table(); $i = array_search(kp_lang(), array_keys(KP_G_LANGS), true); $r = array(); foreach ($v as $k => $x) $r['{' . $k . '}'] = (string)$x;
    return strtr($t[$key][$i], $r);
}
/** 言葉の表。並びは 日本語・英語・中国語・韓国語。 */
function kp_t_table(): array
{
    return array(
        'h_get' => array('御朱印を受け取る｜Kurage 製品パスポート', 'Receive a goshuin | Kurage', '领取御朱印｜Kurage', '고슈인 받기 | Kurage'),
        'h_book' => array('御朱印の帳面｜Kurage 製品パスポート', 'My goshuin book | Kurage', '御朱印册｜Kurage', '고슈인 수첩 | Kurage'),
        'h_temple' => array('{name}の御朱印', 'Goshuin of {name}', '{name}的御朱印', '{name}의 고슈인'),
        'bad_qr' => array('この QR は使えません', 'This QR code cannot be used', '此二维码无法使用', '이 QR 코드는 사용할 수 없습니다'),
        'stopped' => array('いま受け付けを止めています。', 'Goshuin are not being given out at the moment.', '目前暂停发放。', '지금은 접수를 중단하고 있습니다.'),
        'old_qr' => array('受付の QR は時間で切り替わります。受付の画面に出ている、いまの QR を読み直してください。', 'The QR code at the reception desk changes over time. Please scan the code that is on the reception screen now.', '接待处的二维码会定时更换。请重新扫描接待处屏幕上当前显示的二维码。', '접수처의 QR 코드는 일정 시간마다 바뀝니다. 접수처 화면에 지금 표시된 QR 코드를 다시 읽어 주세요.'),
        'open_book' => array('自分の帳面を開く', 'Open my goshuin book', '打开我的御朱印册', '내 고슈인 수첩 열기'),
        'reload' => array('画面を開き直してから、もう一度お試しください。', 'Please reload this page and try again.', '请重新打开页面后再试一次。', '화면을 다시 연 뒤 한 번 더 시도해 주세요.'),
        'not_now' => array('この絵柄は、いま受け取れません。', 'This design is not available now.', '目前无法领取此图案。', '이 도안은 지금 받을 수 없습니다.'),
        'no_design' => array('いまの時期の絵柄がありません。', 'There is no design for this period.', '目前没有当期的图案。', '현재 시기의 도안이 없습니다.'),
        'have' => array('この絵柄は、もう受け取っています。', 'You already have this design.', '您已领取过此图案。', '이 도안은 이미 받았습니다.'),
        'get' => array('御朱印を受け取る', 'Receive this goshuin', '领取御朱印', '고슈인 받기'),
        'get_note' => array('会員登録もアプリもいりません。受け取った御朱印は、このスマホのブラウザの帳面に入ります。同じ絵柄は、1つの帳面に1つです。お参りと、御朱印の納め方は、{name} の案内に従ってください。', 'No sign-up and no app are needed. The goshuin you receive goes into a goshuin book kept in this phone\'s browser. Each book can hold one of each design. For how to worship and how to make an offering for the goshuin, please follow the guidance of {name}.', '无需注册会员，也无需安装应用。领取的御朱印会存入此手机浏览器中的御朱印册。同一图案每册只能领取一枚。参拜方式和御朱印的供奉方式，请遵照 {name} 的说明。', '회원 가입도 앱도 필요 없습니다. 받은 고슈인은 이 휴대폰 브라우저의 고슈인 수첩에 저장됩니다. 같은 도안은 수첩 하나에 하나만 받을 수 있습니다. 참배 방법과 고슈인 봉납 방법은 {name}의 안내를 따라 주세요.'),
        'no_book' => array('この帳面は見つかりません。', 'This goshuin book was not found.', '找不到此御朱印册。', '이 고슈인 수첩을 찾을 수 없습니다.'),
        'kept' => array('このスマホの帳面にしました。次に受け取る御朱印も、ここに入ります。', 'This is now the goshuin book of this phone. The next goshuin you receive will also go here.', '已设为此手机的御朱印册。以后领取的御朱印也会存入这里。', '이 휴대폰의 고슈인 수첩으로 설정했습니다. 다음에 받는 고슈인도 여기에 저장됩니다.'),
        'got' => array('御朱印を受け取りました。', 'You have received the goshuin.', '已领取御朱印。', '고슈인을 받았습니다.'),
        'book' => array('御朱印の帳面', 'My goshuin book', '御朱印册', '고슈인 수첩'),
        'count' => array('集めた御朱印', 'Goshuin collected', '已收集的御朱印', '모은 고슈인'),
        'cert' => array('証明書のページ', 'Certificate page (in Japanese)', '证书页面（日语）', '증명서 페이지(일본어)'),
        'verify' => array('照会のページ', 'Record page (in Japanese)', '查询页面（日语）', '조회 페이지(일본어)'),
        'to_nft' => array('NFT にする', 'Make it an NFT', '制作成 NFT', 'NFT로 만들기'),
        'issuing' => array('発行しています…', 'Issuing…', '正在发行…', '발행 중…'),
        'empty' => array('まだありません。', 'Nothing here yet.', '还没有御朱印。', '아직 없습니다.'),
        'nft_note' => array('「NFT にする」と、ブロックチェーンの上に証明書を1つ作ります。暗号資産の財布はいりません（{org} が預かります）。売り買いや値上がりのためのものではありません。', '"Make it an NFT" creates one certificate on a blockchain. You do not need a crypto wallet ({org} keeps the NFT for you). It is not meant for trading or investment. The next page is in Japanese.', '点击“制作成 NFT”后，会在区块链上生成一份证书。无需加密货币钱包（由 {org} 代为保管）。这不是用于买卖或投资的物品。之后的页面为日语。', '‘NFT로 만들기’를 누르면 블록체인에 증명서가 하나 만들어집니다. 암호화폐 지갑은 필요 없습니다({org}에서 보관합니다). 매매나 투자를 위한 것이 아닙니다. 다음 페이지는 일본어로 표시됩니다.'),
        'url_note' => array('このページの URL は、あなたの帳面です。ブックマークしておいてください。ほかの人に送ると、その人も開けます。スマホを替えるときは、新しいスマホでこの URL を開き、下のボタンを押してください。', 'The URL of this page is your goshuin book. Please bookmark it. Anyone you send it to can also open it. When you change phones, open this URL on the new phone and press the button below.', '此页面的网址就是您的御朱印册，请添加书签。如果发送给他人，对方也能打开。更换手机时，请在新手机上打开此网址，然后点击下方的按钮。', '이 페이지의 URL이 바로 당신의 고슈인 수첩입니다. 북마크해 두세요. 다른 사람에게 보내면 그 사람도 열 수 있습니다. 휴대폰을 바꿀 때는 새 휴대폰에서 이 URL을 열고 아래 버튼을 눌러 주세요.'),
        'keep' => array('この帳面を、このスマホで使う', 'Use this book on this phone', '在此手机上使用此御朱印册', '이 수첩을 이 휴대폰에서 사용'),
        'e_mine' => array('その御朱印は、この帳面にありません。', 'That goshuin is not in this book.', '此御朱印册中没有该御朱印。', '그 고슈인은 이 수첩에 없습니다.'),
        'e_off' => array('この御朱印は、証明書を作れません。', 'A certificate cannot be made for this goshuin.', '此御朱印无法制作证书。', '이 고슈인은 증명서를 만들 수 없습니다.'),
        'e_stop' => array('この寺社は、いま受け付けを止めています。', 'This temple or shrine is not accepting requests at the moment.', '该寺社目前暂停受理。', '이 사찰·신사는 지금 접수를 중단하고 있습니다.'),
        'e_full' => array('この絵柄の NFT は、用意した数の発行が終わりました。', 'All the NFTs prepared for this design have been issued.', '此图案的 NFT 已全部发行完毕。', '이 도안의 NFT는 준비한 수량이 모두 발행되었습니다.'),
        'e_issue' => array('NFT を発行できませんでした（{why}）。時間をおいて、もう一度押してください。', 'The NFT could not be issued. Please wait a while and press the button again.', '未能发行 NFT。请稍后再点击一次。', 'NFT를 발행하지 못했습니다. 잠시 후 다시 눌러 주세요.'),
        'e_gone' => array('この NFT は、もう譲られています。', 'This NFT has already been passed on to someone else.', '此 NFT 已转让给他人。', '이 NFT는 이미 다른 사람에게 양도되었습니다.'),
        'e_demo' => array('{why}', 'The daily limit of this demo has been reached. Please try again tomorrow.', '已达到本演示的每日上限。请明天再试。', '이 데모의 하루 한도에 도달했습니다. 내일 다시 시도해 주세요.'),
        'anytime' => array('いつでも', 'Any time', '不限时间', '언제든지'),
        'demo_bar' => array('', 'This is a demo. The temples and shrines are fictional, but NFTs made here are really issued on a blockchain (we pay the fee).', '这是演示页面。其中的寺社均为虚构，但在此制作的 NFT 会真实发行到区块链上（手续费由本公司承担）。', '이것은 데모입니다. 사찰과 신사는 모두 가상이지만, 여기서 만드는 NFT는 실제로 블록체인에 발행됩니다(수수료는 당사가 부담합니다).'),
        'qr_mark' => array('QRコードは株式会社デンソーウェーブの登録商標です。', 'QR Code is a registered trademark of DENSO WAVE INCORPORATED.', 'QR Code 是 DENSO WAVE INCORPORATED 的注册商标。', 'QR코드는 DENSO WAVE INCORPORATED의 등록상표입니다.'),
        'about' => array('製品の説明を見る', 'About this system (in Japanese)', '查看产品说明（日语）', '제품 설명 보기(일본어)'),
    );
}
