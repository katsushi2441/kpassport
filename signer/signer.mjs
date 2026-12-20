// Kurage 製品パスポート — 発行の窓口（0.3 で動かす・秘密鍵はここだけに置く）
//
// PHP（レンタルサーバー）は秘密鍵を持たない。発行・預かりからの引き渡し・持ち主の照会を
// この窓口に頼む。合言葉（Bearer）が無いと答えない（ガス代はこちら持ちのため）。
//
//   GET  /health
//   GET  /owner/:tokenId           → { tokenId, owner, serialHash, custody }
//   GET  /history/:tokenId         → { transfers: [{from,to,txHash,blockNumber}] }
//   POST /issue    {serial, to?}   → { tokenId, txHash, to }（to が無ければ預かりの財布＝発行元）
//   POST /transfer {tokenId, to}   → { txHash }（預かり中のものだけ・持ち主が財布を作ったとき）
//   POST /verify   {address, message, signature} → { ok }（財布の持ち主かを署名で確かめる）
//
// 環境変数: KP_RPC_URL, KP_CHAIN_ID, KP_ISSUER_KEY, KP_CONTRACT, KP_TOKEN, KP_PORT, KP_DEPLOY_BLOCK
import http from "node:http";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { createPublicClient, createWalletClient, http as httpTransport, keccak256, toBytes, isAddress, getAddress, parseEventLogs, verifyMessage } from "viem";
import { privateKeyToAccount } from "viem/accounts";

const here = dirname(fileURLToPath(import.meta.url));
const artifact = JSON.parse(readFileSync(join(here, "..", "artifacts", "contracts", "KuragePassport.sol", "KuragePassport.json"), "utf8"));
const abi = artifact.abi;

const env = (k, d) => {
  const v = process.env[k];
  if (v === undefined || v === "") {
    if (d === undefined) throw new Error(`${k} が設定されていない`);
    return d;
  }
  return v;
};

const RPC = env("KP_RPC_URL");
const CHAIN_ID = Number(env("KP_CHAIN_ID"));
const CONTRACT = getAddress(env("KP_CONTRACT"));
const TOKEN = env("KP_TOKEN");
const PORT = Number(env("KP_PORT", "18376"));
const DEPLOY_BLOCK = BigInt(env("KP_DEPLOY_BLOCK", "0"));
const account = privateKeyToAccount(env("KP_ISSUER_KEY"));

const chain = {
  id: CHAIN_ID,
  name: `chain-${CHAIN_ID}`,
  nativeCurrency: { name: "POL", symbol: "POL", decimals: 18 },
  rpcUrls: { default: { http: [RPC] } },
};
const pub = createPublicClient({ chain, transport: httpTransport(RPC) });
const wallet = createWalletClient({ chain, account, transport: httpTransport(RPC) });

// 送る取引は1本ずつ（nonce がぶつからないように）
let queue = Promise.resolve();
const serial = (fn) => {
  const run = queue.then(fn, fn);
  queue = run.catch(() => {});
  return run;
};

const json = (res, code, body) => {
  res.writeHead(code, { "content-type": "application/json; charset=utf-8" });
  res.end(JSON.stringify(body));
};

const readBody = (req) =>
  new Promise((resolve, reject) => {
    let s = "";
    req.on("data", (c) => {
      s += c;
      if (s.length > 10_000) reject(new Error("body too large"));
    });
    req.on("end", () => {
      try {
        resolve(s ? JSON.parse(s) : {});
      } catch {
        reject(new Error("invalid json"));
      }
    });
    req.on("error", reject);
  });

class BadRequest extends Error {}

const parseTokenId = (v) => {
  if (!/^[0-9]{1,18}$/.test(String(v ?? ""))) throw new BadRequest("tokenId が数字でない");
  return BigInt(v);
};

async function ownerInfo(tokenId) {
  const [owner, serialHash] = await Promise.all([
    pub.readContract({ address: CONTRACT, abi, functionName: "ownerOf", args: [tokenId] }).catch(() => null),
    pub.readContract({ address: CONTRACT, abi, functionName: "serialHashOf", args: [tokenId] }),
  ]);
  if (!owner) return null;
  return { tokenId: tokenId.toString(), owner, serialHash, custody: owner.toLowerCase() === account.address.toLowerCase() };
}

async function history(tokenId) {
  const latest = await pub.getBlockNumber();
  const out = [];
  const step = 9_000n; // 公開の RPC は1回の範囲に上限がある
  const event = abi.find((x) => x.type === "event" && x.name === "Transfer");
  for (let from = DEPLOY_BLOCK; from <= latest; from += step + 1n) {
    const to = from + step > latest ? latest : from + step;
    const logs = await pub.getLogs({ address: CONTRACT, event, args: { tokenId }, fromBlock: from, toBlock: to });
    for (const l of logs) out.push({ from: l.args.from, to: l.args.to, txHash: l.transactionHash, blockNumber: l.blockNumber.toString() });
  }
  return out;
}

async function issue(serialText, to) {
  if (typeof serialText !== "string" || serialText.length < 1 || serialText.length > 128) throw new BadRequest("serial は1〜128文字");
  const dest = to ? (isAddress(to) ? getAddress(to) : null) : account.address;
  if (!dest) throw new BadRequest("to が財布の住所でない");
  const serialHash = keccak256(toBytes(serialText));
  const existing = await pub.readContract({ address: CONTRACT, abi, functionName: "tokenIdOfSerialHash", args: [serialHash] });
  if (existing !== 0n) return { tokenId: existing.toString(), txHash: null, to: dest, already: true };
  return serial(async () => {
    const hash = await wallet.writeContract({ address: CONTRACT, abi, functionName: "issue", args: [dest, serialHash] });
    const receipt = await pub.waitForTransactionReceipt({ hash });
    if (receipt.status !== "success") throw new Error(`issue reverted ${hash}`);
    const [ev] = parseEventLogs({ abi, logs: receipt.logs, eventName: "PassportIssued" });
    return { tokenId: ev.args.tokenId.toString(), txHash: hash, to: dest, already: false };
  });
}

async function transfer(tokenId, to) {
  if (!isAddress(to ?? "")) throw new BadRequest("to が財布の住所でない");
  const dest = getAddress(to);
  const info = await ownerInfo(tokenId);
  if (!info) throw new BadRequest("その番号の NFT は無い");
  if (!info.custody) throw new BadRequest("預かり中ではない（すでに持ち主の財布にある）");
  return serial(async () => {
    const hash = await wallet.writeContract({
      address: CONTRACT,
      abi,
      functionName: "safeTransferFrom",
      args: [account.address, dest, tokenId],
    });
    const receipt = await pub.waitForTransactionReceipt({ hash });
    if (receipt.status !== "success") throw new Error(`transfer reverted ${hash}`);
    return { txHash: hash, to: dest };
  });
}

const server = http.createServer(async (req, res) => {
  try {
    const url = new URL(req.url, "http://localhost");
    const path = url.pathname.replace(/^\/kpassport-signer/, "");
    if (req.method === "GET" && path === "/health") {
      return json(res, 200, { ok: true, chainId: CHAIN_ID, contract: CONTRACT, custody: account.address });
    }
    if (req.headers.authorization !== `Bearer ${TOKEN}`) return json(res, 401, { error: "unauthorized" });

    let m;
    if (req.method === "GET" && (m = path.match(/^\/owner\/([^/]+)$/))) {
      const info = await ownerInfo(parseTokenId(m[1]));
      return info ? json(res, 200, info) : json(res, 404, { error: "not found" });
    }
    if (req.method === "GET" && (m = path.match(/^\/history\/([^/]+)$/))) {
      return json(res, 200, { transfers: await history(parseTokenId(m[1])) });
    }
    if (req.method === "POST" && path === "/issue") {
      const b = await readBody(req);
      return json(res, 200, await issue(b.serial, b.to));
    }
    if (req.method === "POST" && path === "/transfer") {
      const b = await readBody(req);
      return json(res, 200, await transfer(parseTokenId(b.tokenId), b.to));
    }
    if (req.method === "POST" && path === "/verify") {
      const b = await readBody(req);
      if (!isAddress(b.address ?? "") || typeof b.message !== "string" || !/^0x[0-9a-fA-F]{130}$/.test(String(b.signature ?? ""))) throw new BadRequest("address・message・signature の形が違う");
      const ok = await verifyMessage({ address: getAddress(b.address), message: b.message, signature: b.signature }).catch(() => false);
      return json(res, 200, { ok });
    }
    return json(res, 404, { error: "not found" });
  } catch (e) {
    if (e instanceof BadRequest || e.message === "invalid json" || e.message === "body too large") return json(res, 400, { error: e.message });
    console.error(e);
    return json(res, 502, { error: "chain error", detail: String(e.shortMessage ?? e.message).slice(0, 300) });
  }
});

server.listen(PORT, "127.0.0.1", () => {
  console.log(`kpassport signer :${PORT} chain=${CHAIN_ID} contract=${CONTRACT} custody=${account.address}`);
});
