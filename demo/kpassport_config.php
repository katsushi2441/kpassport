<?php
/** デモ（https://proto.exbridge.jp/kpassport/）の設定。架空の会社。合言葉は scripts/deploy_demo.sh が .env から入れる。 */
define('KP_ORG_NAME', 'くらげ工房（デモ）');
define('KP_DEMO', true);
define('KP_ADMIN_PASS', '__KP_ADMIN_PASS__');
define('KP_SECRET', '__KP_WEB_SECRET__');
define('KP_SIGNER_URL', 'https://exbridge.ddns.net:8012/kpassport-signer');
define('KP_SIGNER_TOKEN', '__KP_TOKEN__');
define('KP_CHAIN_ID', 137);
define('KP_CONTRACT', '__KP_CONTRACT__');
define('KP_EXPLORER', 'https://polygonscan.com');
define('KP_DEMO_DAILY', 3);
define('KP_DEMO_DAILY_TOTAL', 20);
define('KP_OWNER_NOTES', true);
define('KP_AI_BASE', 'http://exbridge.ddns.net:18343/v1');
define('KP_AI_KEY', '__KP_AI_KEY__');
define('KP_AI_PER_DAY', 40);
