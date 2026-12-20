// 試験用: 契約そのものを確かめる（e2e.py から呼ぶ）
//   node test/contract_check.mjs <RPC> <契約> <発行の鍵> <ほかの鍵> <発行済みの製造番号>
import { createPublicClient, createWalletClient, http, keccak256, toBytes } from "viem";
import { privateKeyToAccount } from "viem/accounts";
import { readFileSync } from "node:fs";
const [rpc, contract, ownerKey, otherKey, serial] = process.argv.slice(2);
const abi = JSON.parse(readFileSync(new URL("../artifacts/contracts/KuragePassport.sol/KuragePassport.json", import.meta.url))).abi;
const chain = { id: 31337, name: "local", nativeCurrency: { name: "ETH", symbol: "ETH", decimals: 18 }, rpcUrls: { default: { http: [rpc] } } };
const pub = createPublicClient({ chain, transport: http(rpc) });
const w = (k) => createWalletClient({ chain, transport: http(rpc), account: privateKeyToAccount(k) });
const reverts = async (k, args) => { try { await pub.simulateContract({ address: contract, abi, functionName: "issue", args, account: privateKeyToAccount(k) }); return false; } catch { return true; } };
const out = {
  other_cannot_issue: await reverts(otherKey, [privateKeyToAccount(otherKey).address, keccak256(toBytes("KP-OTHER-1"))]),
  duplicate_reverts: await reverts(ownerKey, [privateKeyToAccount(ownerKey).address, keccak256(toBytes(serial))]),
  empty_reverts: await reverts(ownerKey, [privateKeyToAccount(ownerKey).address, "0x" + "00".repeat(32)]),
  matches_true: await pub.readContract({ address: contract, abi, functionName: "matchesSerial", args: [1n, serial] }),
  matches_false: !(await pub.readContract({ address: contract, abi, functionName: "matchesSerial", args: [1n, serial + "x"] })),
};
console.log(JSON.stringify(out));
