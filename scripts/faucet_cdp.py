#!/usr/bin/env python3
"""共有 Chrome（CDP 19222）で Amoy の蛇口を開き、発行の財布の住所を入れて申し込む。
ロボット避け（captcha）は解かない。出たら止めて人に渡す。
  python3 scripts/faucet_cdp.py view|submit [URL]
"""
import sys, json, time, urllib.request, base64, websocket, os
PORT = 19222
MODE = sys.argv[1] if len(sys.argv) > 1 else "view"
URL = sys.argv[2] if len(sys.argv) > 2 else "https://www.alchemy.com/faucets/polygon-amoy"
ADDR = "0x8B3ec45324D3D50d1f41a99FF87025f5924F50be"
OUT = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "outputs")
os.makedirs(OUT, exist_ok=True)
tab = json.load(urllib.request.urlopen(urllib.request.Request(f"http://127.0.0.1:{PORT}/json/new?about:blank", method="PUT"), timeout=15))
ws = websocket.create_connection(tab["webSocketDebuggerUrl"], timeout=120, suppress_origin=True); i = [0]
def send(m, p=None):
    i[0] += 1; ws.send(json.dumps({"id": i[0], "method": m, "params": p or {}}))
    while True:
        r = json.loads(ws.recv())
        if r.get("id") == i[0]: return r.get("result", {})
v = lambda e: (send("Runtime.evaluate", {"expression": e, "returnByValue": True, "awaitPromise": True}).get("result") or {}).get("value")
def shot(n): open(os.path.join(OUT, n), "wb").write(base64.b64decode(send("Page.captureScreenshot", {"format": "png"})["data"]))
try:
    send("Emulation.setDeviceMetricsOverride", {"width": 1400, "height": 1000, "deviceScaleFactor": 1, "mobile": False})
    send("Page.enable"); send("Page.navigate", {"url": URL}); time.sleep(15)
    print("URL", v("location.href"))
    print(v("document.body.innerText.slice(0,2500)"))
    print("inputs", v("JSON.stringify([...document.querySelectorAll('input,button')].map(e=>[e.tagName,e.type,e.name,e.placeholder,(e.innerText||'').slice(0,40)]))"))
    shot("faucet_view.png")
    if MODE == "submit":
        print(v("""(()=>{const i=[...document.querySelectorAll('input')].find(e=>/address|0x|wallet/i.test((e.placeholder||'')+(e.name||'')));if(!i)return 'no input';
        const s=Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set;s.call(i,'%s');i.dispatchEvent(new Event('input',{bubbles:true}));return 'filled'})()""" % ADDR))
        time.sleep(2)
        print(v("""(()=>{const b=[...document.querySelectorAll('button')].find(e=>/send|request|get|claim/i.test(e.innerText||''));if(!b)return 'no button';b.click();return 'clicked '+b.innerText})()"""))
        time.sleep(20); print(v("document.body.innerText.slice(0,2500)")); shot("faucet_after.png")
finally:
    try: urllib.request.urlopen(f"http://127.0.0.1:{PORT}/json/close/{tab['id']}", timeout=10)
    except Exception: pass
