#!/usr/bin/env bash
# デモの公開。https://proto.exbridge.jp/kpassport/
# 合言葉・契約の住所は .env から入れる（リポジトリに置かない）。
set -euo pipefail
cd "$(dirname "$0")/.."
for f in kpassport kpassport_kiroku kpassport_goshuin kpassport_goshuin_lang kpassport_machine kpassport_maker; do php -l web/$f.php >/dev/null; done
set -a; . /home/kojima/work/aixec/.env; . ./.env; set +a
for k in KP_TOKEN KP_CONTRACT KP_WEB_SECRET KP_ADMIN_PASS; do [ -n "${!k:-}" ] || { echo "$k が .env にない" >&2; exit 1; }; done
curl -s -m 10 https://exbridge.ddns.net:8012/kpassport-signer/health | grep -q '"ok":true' || { echo "発行の窓口が答えない" >&2; exit 1; }
remote="/web/proto_exbridge_jp/kpassport"
# .new に置いてから名前を付け替える（送っている途中のファイルが開かれないように）
up() { local n; n=$(basename "$2"); curl --fail --silent --show-error --ftp-create-dirs -T "$1" -Q "-RNFR ${n}.new" -Q "-RNTO ${n}" "ftp://${FTP_USER}:${FTP_PASS}@${FTP_HOST}${remote}/${2}.new"; echo "up: $2"; }
KEY=$(grep -m1 '^RELAY_CLIENT_KPASSPORT=' /home/kojima/work/kaima/.env | cut -d= -f2); [ -n "$KEY" ] || { echo "AI の中継の合言葉がない" >&2; exit 1; }
tmp=$(mktemp)
sed -e "s/__KP_TOKEN__/${KP_TOKEN}/" -e "s/__KP_CONTRACT__/${KP_CONTRACT}/" -e "s/__KP_WEB_SECRET__/${KP_WEB_SECRET}/" -e "s/__KP_ADMIN_PASS__/${KP_ADMIN_PASS}/" -e "s/__KP_AI_KEY__/${KEY}/" demo/kpassport_config.php > "$tmp"
up web/kpassport-mascot.png kpassport-mascot.png
up web/lib/qrcode.min.js lib/qrcode.min.js
up web/lib/plate.js lib/plate.js
up web/lib/NOTICE.txt lib/NOTICE.txt
for f in web/samples/*.jpg web/samples/*.pdf web/verify/*; do up "$f" "${f#web/}"; done
# ほかのファイルを先に、入口の kpassport.php を最後に替える
up web/kpassport_maker.php kpassport_maker.php
up web/kpassport_machine.php kpassport_machine.php
up web/kpassport_kiroku.php kpassport_kiroku.php
up web/kpassport_goshuin_lang.php kpassport_goshuin_lang.php
up web/kpassport_goshuin.php kpassport_goshuin.php
up "$tmp" kpassport_config.php
rm -f "$tmp"
up web/kpassport.php kpassport.php
up demo/index.php index.php
up demo/llms.txt llms.txt
up demo/kpassport-ogp.png kpassport-ogp.png
up demo/.htaccess .htaccess
echo "published: https://proto.exbridge.jp/kpassport/"
/usr/bin/python3 /home/kojima/work/proto_exbridge_jp/scripts/demo_index_head.py kpassport || true
