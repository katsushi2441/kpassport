// 中継の財布（kjpycpay/.env の RELAY_PRIVATE_KEY・JPYC 決済のガス代用 0xb757…aC9A）から、
// 製品パスポートの発行の財布へ Polygon 本番の POL を送る。鍵は画面に出さない。
//   node scripts/fund_from_relay.mjs <POL の量>
import fs from "node:fs";
import { createWalletClient, createPublicClient, http, parseEther, formatEther } from "viem";
import { privateKeyToAccount } from "viem/accounts";
import { polygon } from "viem/chains";
const amount = process.argv[2];
if (!amount || Number(amount) <= 0 || Number(amount) > 10) throw new Error("量は 0〜10 POL");
const rd = (f) => Object.fromEntries(fs.readFileSync(f, "utf8").split("\n").map((l) => l.match(/^([A-Z0-9_]+)=(.*)$/)).filter(Boolean).map((m) => [m[1], m[2].trim()]));
const relay = privateKeyToAccount(rd(new URL("../../kjpycpay/.env", import.meta.url)).RELAY_PRIVATE_KEY);
if (relay.address.toLowerCase() !== "0xb7570cf37f3eb64e9446b6f2c84f7ef8a617ac9a") throw new Error("中継の財布の住所が違う");
const to = rd(new URL("../.env", import.meta.url)).KP_ISSUER_ADDRESS;
if (to.toLowerCase() !== "0x8b3ec45324d3d50d1f41a99ff87025f5924f50be") throw new Error("発行の財布の住所が違う");
const transport = http("https://polygon-bor-rpc.publicnode.com");
const pub = createPublicClient({ chain: polygon, transport });
const wal = createWalletClient({ chain: polygon, transport, account: relay });
console.log("前", "relay", formatEther(await pub.getBalance({ address: relay.address })), "issuer", formatEther(await pub.getBalance({ address: to })));
const hash = await wal.sendTransaction({ to, value: parseEther(amount) });
const r = await pub.waitForTransactionReceipt({ hash });
console.log("tx", hash, r.status);
console.log("後", "relay", formatEther(await pub.getBalance({ address: relay.address })), "issuer", formatEther(await pub.getBalance({ address: to })));
