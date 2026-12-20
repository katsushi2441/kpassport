# 置き方

## 1. 契約をチェーンに置く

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
heteml など既定の PHP が古いサーバーでは `.htaccess.example` を `.htaccess` にする。データは `kpassport_data/`（SQLite）に入り、外から読めないように `.htaccess` を自動で置く。

## 4. 確かめる

管理画面で1件登録 → NFT を発行 → QR を開いて照会・受け取り・譲渡を試す。
