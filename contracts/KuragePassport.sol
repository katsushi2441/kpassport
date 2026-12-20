// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

import {ERC721} from "@openzeppelin/contracts/token/ERC721/ERC721.sol";
import {Ownable} from "@openzeppelin/contracts/access/Ownable.sol";

/// @title Kurage 製品パスポート
/// @notice 製品1個ごとに1つの NFT。番号 → 持ち主の財布 を台帳に持つ。
///         製造番号そのものはチェーンに書かず、そのハッシュだけを残す
///         （番号を知っている人は「この NFT はこの製品のもの」とチェーンで確かめられる）。
contract KuragePassport is ERC721, Ownable {
    /// 次に発行する番号（1 から）
    uint256 public nextTokenId = 1;

    /// tokenId → keccak256(製造番号)
    mapping(uint256 => bytes32) public serialHashOf;
    /// keccak256(製造番号) → tokenId（同じ製造番号を2回発行しない）
    mapping(bytes32 => uint256) public tokenIdOfSerialHash;

    string private _base;

    event PassportIssued(uint256 indexed tokenId, bytes32 indexed serialHash, address indexed to);
    event BaseURIChanged(string baseURI);

    constructor(string memory name_, string memory symbol_, string memory baseURI_, address issuer)
        ERC721(name_, symbol_)
        Ownable(issuer)
    {
        _base = baseURI_;
    }

    /// @notice 発行（発行元だけ）。出荷のときに当社の預かりの財布へ発行するのが基本。
    function issue(address to, bytes32 serialHash) external onlyOwner returns (uint256 tokenId) {
        require(serialHash != bytes32(0), "serial hash is empty");
        require(tokenIdOfSerialHash[serialHash] == 0, "serial already issued");
        tokenId = nextTokenId++;
        serialHashOf[tokenId] = serialHash;
        tokenIdOfSerialHash[serialHash] = tokenId;
        _safeMint(to, tokenId);
        emit PassportIssued(tokenId, serialHash, to);
    }

    /// @notice 製造番号（平文）がこの NFT のものかを確かめる
    function matchesSerial(uint256 tokenId, string calldata serial) external view returns (bool) {
        return serialHashOf[tokenId] != bytes32(0) && serialHashOf[tokenId] == keccak256(bytes(serial));
    }

    function setBaseURI(string calldata baseURI_) external onlyOwner {
        _base = baseURI_;
        emit BaseURIChanged(baseURI_);
    }

    function _baseURI() internal view override returns (string memory) {
        return _base;
    }
}
