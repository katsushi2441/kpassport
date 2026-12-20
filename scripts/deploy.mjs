// Kurage 製品パスポートの契約をチェーンに置く（最初の1回だけ）
//   KP_RPC_URL=… KP_CHAIN_ID=80002 KP_ISSUER_KEY=0x… KP_BASE_URI=https://…/meta/ node scripts/deploy.mjs
// 出力: {"contract": "0x…", "deployBlock": "…", "txHash": "0x…"}
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { createPublicClient, createWalletClient, http } from "viem";
import { privateKeyToAccount } from "viem/accounts";

const here = dirname(fileURLToPath(import.meta.url));
const art = JSON.parse(readFileSync(join(here, "..", "artifacts", "contracts", "KuragePassport.sol", "KuragePassport.json"), "utf8"));

const need = (k) => {
  const v = process.env[k];
  if (!v) throw new Error(`${k} が設定されていない`);
  return v;
};
const RPC = need("KP_RPC_URL");
const chain = {
  id: Number(need("KP_CHAIN_ID")),
  name: "target",
  nativeCurrency: { name: "POL", symbol: "POL", decimals: 18 },
  rpcUrls: { default: { http: [RPC] } },
};
const account = privateKeyToAccount(need("KP_ISSUER_KEY"));
const name = process.env.KP_NAME || "Kurage Product Passport";
const symbol = process.env.KP_SYMBOL || "KPASS";
const base = need("KP_BASE_URI");

const pub = createPublicClient({ chain, transport: http(RPC) });
const wallet = createWalletClient({ chain, account, transport: http(RPC) });

const hash = await wallet.deployContract({ abi: art.abi, bytecode: art.bytecode, args: [name, symbol, base, account.address] });
const receipt = await pub.waitForTransactionReceipt({ hash });
if (receipt.status !== "success") throw new Error(`deploy failed ${hash}`);
console.log(JSON.stringify({ contract: receipt.contractAddress, deployBlock: receipt.blockNumber.toString(), txHash: hash, issuer: account.address }));
