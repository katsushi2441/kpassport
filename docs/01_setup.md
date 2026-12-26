# 置き方

## 1. 契約をチェーンに置く

Node.js 22 以上を使う。

```
npm install
npx hardhat compile
cp .env.example .env   # KP_RPC_URL・KP_CHAIN_ID・KP_ISSUER_KEY・KP_BASE_URI を書く。財布にガス代の POL を入れておく
set -a; . ./.env; set +a
node scripts/deploy.mjs   # → {"contract": "0x…", "deployBlock": "…"}
```

`KP_BASE_URI` は画面の `kpassport.php?p=meta&id=` までの URL。出てきた `contract` と `deployBlock` を `.env` の `KP_CONTRACT`・`KP_DEPLOY_BLOCK` に書く。

## 2. 発行の窓口を動かす

秘密鍵を持つので、外から直接は開けず、127.0.0.1 で動かして HTTPS の中継（nginx など）の後ろに置く。

```
set -a; . ./.env; set +a
node signer/signer.mjs
```

systemd で動かすときは `signer/kpassport-signer.service` を参考に。中継では `/kpassport-signer/` を窓口へ渡す（窓口が頭の `/kpassport-signer` を外して読む）。

## 3. 画面を置く

`web/` の中身を PHP 8.1 以上のサーバーに置き、`kpassport_config.php.example` を `kpassport_config.php` にして書き換える。
heteml など既定の PHP が古いサーバーでは `.htaccess.example` を `.htaccess` にする。データは `kpassport_data/`（SQLite）に入り、外から読めないように `.htaccess` を自動で置く。`web/samples/` はデモの見本の写真なので、デモにしないなら置かなくてよい。
写真の登録には PHP の GD が要る。

## 4. 確かめる

管理画面で1件登録 → NFT を発行 → QR を開いて照会・受け取り・譲渡を試す。

## 5. 1.0 から 1.1 への上げ方

1. `kpassport_data/` をまるごと控える（SQLite は `kpassport.sqlite` のほかに `-wal` があれば一緒に）。
2. `kpassport.php` を新しいものに置き換える。設定ファイル・契約・発行の窓口・配った QR はそのまま。
3. 画面を1回開くと、データに列と表が足される（前の行は書き換えない）。前に登録したものは「製品」の種類になる。
4. 前に配った QR を1つ読み、同じ中身で開くことを確かめる。

戻すときは `kpassport.php` を前のものに置き換えれば動く（1.1 で足した種類・来歴・スタンプラリーは画面に出なくなり、氏名の入る証明書も製品と同じ扱いで出る。1.1 で証明書を出したあとに戻すのは勧めない）。

## 6. 証明書の種類と CSV の並び

| 種類 | 並び |
|---|---|
| 製品 | 製造番号,名前,ロット,メモ |
| 作品証明書 | 証明書番号,作品名,作家名,制作年,技法・素材,寸法,エディション,メモ |
| 限定品 | 証明書番号,商品名,造り手,限定番号,発売日,ロット,メモ |
| 修了証 | 証明書番号,講座名,氏名,主催者,修了日,メモ |
| 表彰状 | 証明書番号,大会・行事の名前,氏名,賞,主催者,授与日,メモ |

氏名は氏名の欄だけに入れる。番号はブロックチェーンに指紋（keccak256）が残り、名前と項目は NFT の説明に出るため、そこに氏名が入った行は登録しない（姓だけ・読みがなだけの場合までは見つけられない）。

## 7. スタンプラリーの発行の数

記念証を出すときは、ラリーごとの上限のほかに、発行の窓口の `KP_MAX_ISSUE_PER_DAY`（既定 300）と、手数料の財布の残り（`/health` の `pol`）を、来る人の数に合わせて確かめる。上限に達した人は、次の日にもう一度押せば受け取れる。
