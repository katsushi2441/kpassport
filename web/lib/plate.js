/* Kurage 製品パスポート 1.4 — 銘板の QR の図面（SVG・DXF・CSV）を、この端末の中で作って ZIP にする。MIT License / (c) 株式会社エクスブリッジ
   qrcode-generator（lib/qrcode.min.js）の QR のマス目を読み、横に続く黒いマスを1つの四角にまとめる。寸法の単位は mm。 */
(function (root) {
  "use strict";
  var QUIET = 4;
  function cells(text, level) { var q = root.qrcode(0, level); q.addData(text); q.make(); return q; }
  /* 黒い（invert なら白い）マスを、横に続く分ずつ [x, y, 幅] で返す。余白の4マスを含む座標 */
  function runs(q, invert) {
    var n = q.getModuleCount(), N = n + QUIET * 2, out = [];
    for (var y = 0; y < N; y++) for (var x = 0, s = -1; x <= N; x++) {
      var r = y - QUIET, c = x - QUIET, dark = r >= 0 && c >= 0 && r < n && c < n && q.isDark(r, c), on = x < N && (invert ? !dark : dark);
      if (on && s < 0) s = x; if (!on && s >= 0) { out.push([s, y, x - s]); s = -1; }
    }
    return { N: N, runs: out };
  }
  var mm = function (v) { return String(Math.round(v * 10000) / 10000); };
  function svg(text, level, cell, invert) {
    var r = runs(cells(text, level), invert), w = mm(r.N * cell), d = r.runs.map(function (a) { return "M" + a[0] + " " + a[1] + "h" + a[2] + "v1h-" + a[2] + "z"; }).join("");
    return '<?xml version="1.0" encoding="UTF-8"?>\n<svg xmlns="http://www.w3.org/2000/svg" width="' + w + 'mm" height="' + w + 'mm" viewBox="0 0 ' + r.N + " " + r.N + '" shape-rendering="crispEdges"><path fill="#000" d="' + d + '"/></svg>\n';
  }
  /* AutoCAD R12 の形（多くの彫刻機・レーザーのソフトが読む）。塗りの四角（SOLID）を並べる。左下が原点 */
  function dxf(text, level, cell, invert) {
    var r = runs(cells(text, level), invert), H = r.N * cell, o = ["0", "SECTION", "2", "HEADER", "9", "$ACADVER", "1", "AC1009", "9", "$INSUNITS", "70", "4", "0", "ENDSEC", "0", "SECTION", "2", "ENTITIES"];
    r.runs.forEach(function (a) { var x0 = mm(a[0] * cell), x1 = mm((a[0] + a[2]) * cell), y0 = mm(H - (a[1] + 1) * cell), y1 = mm(H - a[1] * cell); o.push("0", "SOLID", "8", "QR", "10", x0, "20", y0, "30", "0", "11", x1, "21", y0, "31", "0", "12", x0, "22", y1, "32", "0", "13", x1, "23", y1, "33", "0"); });
    o.push("0", "ENDSEC", "0", "EOF"); return o.join("\r\n") + "\r\n";
  }
  var T = null;
  function crc(b) { if (!T) { T = []; for (var i = 0; i < 256; i++) { for (var c = i, k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; T[i] = c >>> 0; } } for (var v = 0xFFFFFFFF, j = 0; j < b.length; j++) v = T[(v ^ b[j]) & 255] ^ (v >>> 8); return (v ^ 0xFFFFFFFF) >>> 0; }
  /* 圧縮なしの ZIP。files = [[名前, 文字列]] */
  function zip(files) {
    var e = new TextEncoder(), parts = [], cd = [], off = 0, size = 0, le = function (v, n) { var a = []; for (var i = 0; i < n; i++) a.push((v / Math.pow(256, i)) & 255); return a; };
    files.forEach(function (f) { var n = e.encode(f[0]), b = e.encode(f[1]), h = [].concat(le(20, 2), le(0x800, 2), le(0, 2), le(0, 2), le(33, 2), le(crc(b), 4), le(b.length, 4), le(b.length, 4), le(n.length, 2), le(0, 2)), l = new Uint8Array([0x50, 0x4B, 3, 4].concat(h)); parts.push(l, n, b); var c = new Uint8Array([0x50, 0x4B, 1, 2].concat(le(20, 2), h, le(0, 2), le(0, 2), le(0, 2), le(0, 4), le(off, 4))); cd.push(c, n); size += c.length + n.length; off += l.length + n.length + b.length; });
    return new Blob(parts.concat(cd, [new Uint8Array([0x50, 0x4B, 5, 6, 0, 0, 0, 0].concat(le(files.length, 2), le(files.length, 2), le(size, 4), le(off, 4), [0, 0]))]), { type: "application/zip" });
  }
  function csv(rows) { return "\uFEFF" + rows.map(function (r) { return r.map(function (v) { v = String(v); return '"' + (/^[=+\-@\t]/.test(v) ? "'" : "") + v.replace(/"/g, '""') + '"'; }).join(","); }).join("\r\n") + "\r\n"; }
  function files(items, level, cell, invert) {
    var rows = [["会社の記号", "型番", "製造番号", "製造年", "QR に入る URL", "図面の名前", "1マス（mm）", "余白を含む一辺（mm）"]], out = [];
    items.forEach(function (d) { var N = cells(d.u, level).getModuleCount() + QUIET * 2; rows.push([d.c, d.m, d.s, d.y, d.u, d.f, mm(cell), mm(N * cell)]); out.push(["svg/" + d.f + ".svg", svg(d.u, level, cell, invert)], ["dxf/" + d.f + ".dxf", dxf(d.u, level, cell, invert)]); });
    return [["ichiran.csv", csv(rows)]].concat(out);
  }
  root.kpPlateLib = { svg: svg, dxf: dxf, zip: zip, files: files };
  root.kpPlate = function (items) {
    var $ = function (i) { return document.getElementById(i); }, opt = function () { var c = parseFloat($("pc").value); return [$("pe").value, c >= 0.2 && c <= 3 ? c : 0.5, $("pn").checked]; };
    function draw() {
      var o = opt(), Ns = items.map(function (d) { return cells(d.u, o[0]).getModuleCount() + QUIET * 2; }), a = Math.min.apply(null, Ns), b = Math.max.apply(null, Ns);
      $("ps").textContent = "できあがりの大きさ: 一辺 " + mm(a * o[1]) + (a !== b ? "〜" + mm(b * o[1]) : "") + "mm（余白を含む・" + b + "マス）";
      $("pv").textContent = ""; items.slice(0, 12).forEach(function (d) { var x = document.createElement("div"); x.innerHTML = svg(d.u, o[0], o[1], o[2]).replace(/^<\?xml[^>]*>\s*/, "").replace(/width="[^"]*" height="[^"]*"/, 'width="150" height="150"'); var t = document.createElement("small"); t.textContent = d.m + " / " + d.s; x.appendChild(t); $("pv").appendChild(x); });
    }
    ["pc", "pe", "pn"].forEach(function (i) { $(i).onchange = draw; }); draw();
    $("pz").onclick = function () { var o = opt(), b = zip(files(items, o[0], o[1], o[2])), a = document.createElement("a"); a.href = URL.createObjectURL(b); a.download = "meiban-qr.zip"; document.body.appendChild(a); a.click(); a.remove(); $("pd").hidden = false; $("pd").textContent = items.length + " 台分の図面と一覧を保存しました。"; };
  };
})(typeof window !== "undefined" ? window : globalThis);
