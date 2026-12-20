// 試験用: 秘密鍵で文に署名する（財布の署名の代わり）
//   node test/sign.mjs <秘密鍵> <文>   → {"address": "0x…", "signature": "0x…"}
import { privateKeyToAccount } from "viem/accounts";
const [key, message] = process.argv.slice(2);
const a = privateKeyToAccount(key);
console.log(JSON.stringify({ address: a.address, signature: await a.signMessage({ message }) }));
