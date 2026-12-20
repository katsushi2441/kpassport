// Kurage 製品パスポート — 発行の窓口（画面とは別のサーバーで動かす・秘密鍵はここだけに置く）
//
// PHP（レンタルサーバー）は秘密鍵を持たない。発行・預かりからの引き渡し・持ち主の照会を
// この窓口に頼む。合言葉（Bearer）が無いと答えない（ガス代はこちら持ちのため）。
//
//   GET  /health
//   GET  /owner/:tokenId           → { tokenId, owner, serialHash, custody }
//   GET  /history/:tokenId         → { transfers: [{from,to,txHash,blockNumber}] }
//   POST /issue    {serial}        → { tokenId, txHash, to }（送り先はいつも預かりの財布＝発行元）
//   POST /transfer {tokenId, to, message, signature} → { txHash }
//        預かり中のものだけ。受け取る財布 to の署名（文に NFT #番号 と to の住所を含む）を窓口でも確かめる
//
// 歯止め（画面のサーバーの合言葉が盗まれたときの被害を小さくする）:
//   - 発行の送り先は預かりの財布に固定（盗んだ合言葉で自分の財布へ発行できない）
//   - 発行・移動の1日の上限（KP_MAX_ISSUE_PER_DAY 既定300・KP_MAX_TRANSFER_PER_DAY 既定30。日本時間で数える）
//   POST /verify   {address, message, signature} → { ok }（財布の持ち主かを署名で確かめる）
//
// 環境変数: KP_RPC_URL, KP_CHAIN_ID, KP_ISSUER_KEY, KP_CONTRACT, KP_TOKEN, KP_PORT, KP_DEPLOY_BLOCK,
//           KP_MAX_ISSUE_PER_DAY, KP_MAX_TRANSFER_PER_DAY
import http from "node:http";
import { timingSafeEqual, createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { createPublicClient, createWalletClient, http as httpTransport, keccak256, toBytes, isAddress, getAddress, parseEventLogs, verifyMessage } from "viem";
import { privateKeyToAccount } from "viem/accounts";

const here = dirname(fileURLToPath(import.meta.url));
const artifact = JSON.parse(readFileSync(join(here, "..", "artifacts", "contracts", "KuragePassport.sol", "KuragePassport.json"), "utf8"));
const abi = artifact.abi;

class BadRequest extends Error {}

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
const MAX_ISSUE = Number(env("KP_MAX_ISSUE_PER_DAY", "300"));
const MAX_TRANSFER = Number(env("KP_MAX_TRANSFER_PER_DAY", "30"));

// 1日の数（日本時間の日付ごと・窓口を起動し直すと0から）
const counts = { day: "", issue: 0, transfer: 0 };
const today = () => new Date(Date.now() + 9 * 3600e3).toISOString().slice(0, 10);
function take(kind, max) {
  if (counts.day !== today()) Object.assign(counts, { day: today(), issue: 0, transfer: 0 });
  if (counts[kind] >= max) throw new BadRequest(`今日の${kind === "issue" ? "発行" : "移動"}の上限（${max}）に達した`);
  counts[kind]++;
}
// 合言葉は長さに関係なく、時間が一定になる比べ方で比べる
const digest = (v) => createHash("sha256").update(String(v ?? "")).digest();
const tokenOk = (header) => timingSafeEqual(digest(header), digest(`Bearer ${TOKEN}`));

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

async function issue(serialText) {
  if (typeof serialText !== "string" || serialText.length < 1 || serialText.length > 128) throw new BadRequest("serial は1〜128文字");
  const dest = account.address; // 送り先は預かりの財布に固定
  const serialHash = keccak256(toBytes(serialText));
  return serial(async () => {
    // 発行済みかの確かめも順番待ちの中で（同じ番号が同時に来ても2本目は already になる）
    const existing = await pub.readContract({ address: CONTRACT, abi, functionName: "tokenIdOfSerialHash", args: [serialHash] });
    if (existing !== 0n) return { tokenId: existing.toString(), txHash: null, to: dest, already: true };
    take("issue", MAX_ISSUE);
    const hash = await wallet.writeContract({ address: CONTRACT, abi, functionName: "issue", args: [dest, serialHash] });
    const receipt = await pub.waitForTransactionReceipt({ hash });
    if (receipt.status !== "success") throw new Error(`issue reverted ${hash}`);
    const [ev] = parseEventLogs({ abi, logs: receipt.logs, eventName: "PassportIssued" });
    return { tokenId: ev.args.tokenId.toString(), txHash: hash, to: dest, already: false };
  });
}

async function transfer(tokenId, to, message, signature) {
  if (!isAddress(to ?? "")) throw new BadRequest("to が財布の住所でない");
  const dest = getAddress(to);
  // 受け取る財布の署名を窓口でも確かめる（文に NFT の番号と受け取る住所が入っていること）
  if (typeof message !== "string" || message.length > 2000 || !/^0x[0-9a-fA-F]{130}$/.test(String(signature ?? ""))) throw new BadRequest("message・signature が要る");
  if (!message.includes(`NFT #${tokenId}`) || !message.toLowerCase().includes(dest.toLowerCase())) throw new BadRequest("署名の文に NFT の番号と受け取る住所が無い");
  const signed = await verifyMessage({ address: dest, message, signature }).catch(() => false);
  if (!signed) throw new BadRequest("受け取る財布の署名ではない");
  const info = await ownerInfo(tokenId);
  if (!info) throw new BadRequest("その番号の NFT は無い");
  if (!info.custody) throw new BadRequest("預かり中ではない（すでに持ち主の財布にある）");
  return serial(async () => {
    take("transfer", MAX_TRANSFER);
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
      const bal = await pub.getBalance({ address: account.address }).catch(() => null);
      // pol は手数料の財布の残り（見張り用）。読めないときは null
      return json(res, 200, { ok: true, chainId: CHAIN_ID, contract: CONTRACT, custody: account.address, pol: bal === null ? null : Number(bal) / 1e18 });
    }
    if (!tokenOk(req.headers.authorization)) return json(res, 401, { error: "unauthorized" });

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
      return json(res, 200, await issue(b.serial));
    }
    if (req.method === "POST" && path === "/transfer") {
      const b = await readBody(req);
      return json(res, 200, await transfer(parseTokenId(b.tokenId), b.to, b.message, b.signature));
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
