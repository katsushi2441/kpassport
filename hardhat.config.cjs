/** Kurage 製品パスポート — 契約のコンパイルと手元の試験用チェーン */
module.exports = {
  solidity: { version: "0.8.24", settings: { optimizer: { enabled: true, runs: 200 }, evmVersion: "cancun" } },
  networks: {
    hardhat: { chainId: 31337 },
  },
};
