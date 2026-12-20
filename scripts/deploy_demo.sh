#!/usr/bin/env bash
# デモの公開。https://proto.exbridge.jp/kpassport/
# 合言葉・契約の住所は .env から入れる（リポジトリに置かない）。
set -euo pipefail
cd "$(dirname "$0")/.."
php -l web/kpassport.php >/dev/null
set -a; . /home/kojima/work/aixec/.env; . ./.env; set +a
for k in KP_TOKEN KP_CONTRACT KP_WEB_SECRET KP_ADMIN_PASS; do [ -n "${!k:-}" ] || { echo "$k が .env にない" >&2; exit 1; }; done
curl -s -m 10 https://exbridge.ddns.net:8012/kpassport-signer/health | grep -q '"ok":true' || { echo "発行の窓口が答えない" >&2; exit 1; }
remote="/web/proto_exbridge_jp/kpassport"
up() { curl --fail --silent --show-error --ftp-create-dirs -T "$1" "ftp://${FTP_USER}:${FTP_PASS}@${FTP_HOST}${remote}/${2}"; echo "up: $2"; }
tmp=$(mktemp)
sed -e "s/__KP_TOKEN__/${KP_TOKEN}/" -e "s/__KP_CONTRACT__/${KP_CONTRACT}/" -e "s/__KP_WEB_SECRET__/${KP_WEB_SECRET}/" -e "s/__KP_ADMIN_PASS__/${KP_ADMIN_PASS}/" demo/kpassport_config.php > "$tmp"
up web/kpassport.php kpassport.php
up "$tmp" kpassport_config.php
rm -f "$tmp"
up web/kpassport-mascot.png kpassport-mascot.png
up web/lib/qrcode.min.js lib/qrcode.min.js
up web/lib/NOTICE.txt lib/NOTICE.txt
up demo/index.php index.php
up demo/llms.txt llms.txt
up demo/kpassport-ogp.png kpassport-ogp.png
up demo/.htaccess .htaccess
echo "published: https://proto.exbridge.jp/kpassport/"
/usr/bin/python3 /home/kojima/work/proto_exbridge_jp/scripts/demo_index_head.py kpassport || true
