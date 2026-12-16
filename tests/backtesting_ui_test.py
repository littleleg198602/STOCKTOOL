"""Exercise the actual page in headless Chrome with offline, deterministic data."""
from playwright.sync_api import sync_playwright
from pathlib import Path
from urllib.parse import urlparse,parse_qs
import shutil
def main():
    with sync_playwright() as pw:
        b=pw.chromium.launch(executable_path=shutil.which("google-chrome") or shutil.which("chromium"),args=["--no-sandbox"])
        p=b.new_page(viewport={"width":1440,"height":920})
        p.set_default_timeout(5000)
        errors=[]; p.on("pageerror",lambda e: errors.append(str(e)))
        flags=set()
        def route(r):
            u=urlparse(r.request.url)
            q=parse_qs(u.query)
            name=u.path.rsplit("/",1)[1] or "index.html"
            if u.path=="/buy-scanner/styles.css":return r.fulfill(path="site/buy-scanner/styles.css")
            if name in ["index.html","styles.css","app.js","research.js"]:
                return r.fulfill(path="site/backtesting/"+name)
            if name=="session.php":return r.fulfill(json=dict(ok=True,authenticated=True))
            if name=="logout.php":return r.fulfill(json=dict(ok=True))
            days=[1577836800+86400*i for i in range(500)]
            if name=="candles.php":
                symbol=q['symbol'][0]
                if symbol=="NAS100" or "missing" in flags:return r.fulfill(status=404,json=dict(ok=False,error='dataset_not_found'))
                return r.fulfill(json=dict(ok=True,symbol=symbol,timeframe="D1",dataset="market",bars=[dict(t=t,c=100+i,o=102+i) for i,t in enumerate(days)]))
            if name=="run.php":
                n=int(q['offset'][0]);assert q["format"]==["series"]
                if n:assert q["snapshot"]==["abc"]
                if n and "change" in flags:return r.fulfill(status=409,json=dict(ok=False,error="history_changed"))
                keys=["BUY","SHORT","PANIC_LONG","EXHAUSTION_LONG","PRESSURE_REVERSAL","PRESSURE_CONTINUATION"]
                signals={k:[[i,"PANIC"] for i in range(210 if k in ["BUY","SHORT"] else 80,500,6)] for k in keys}
                rows=[] if n==2 else [dict(symbol="ABC"+str(n),status="ok",stale=n==0,time=days,open=[100+i for i in range(500)],close=[101+i for i in range(500)],signals=signals)]
                return r.fulfill(json=dict(ok=True,version="backtesting-v2.0",snapshot="abc",total=2,offset=n,scanned=len(rows),read_errors=0,rows=rows))
            return r.fulfill(status=404)
        p.route("**/*",route)
        p.goto("https://local.test/backtesting/")
        p.wait_for_function("document.querySelector('#login-controls').hidden")
        def run():
            p.click("#scan-button")
            p.wait_for_function("!document.querySelector('#scan-button').disabled")
            print("status",p.inner_text("#run-status"),errors)
        p.select_option("#strategy","ALL")
        run()
        assert p.locator("#summary-body tr").count()==24
        print(p.inner_text("#positions"),p.inner_text("#comparison"))
        p.select_option("#result-strategy","PRESSURE_CONTINUATION")
        assert "LONG" in p.inner_text("#paired")
        assert p.locator("#pair-table tr").count()==4
        p.select_option("#result-horizon","60")
        assert "60 D1" in p.inner_text("#portfolio-title")
        for btn in ["daily-csv","export-report","export-csv"]:
            with p.expect_download() as e: p.click("#"+btn)
            d=e.value; data=Path(d.path()).read_text()
            assert len(data)>200
            if btn=="export-csv":assert "panic_long_net_pct" in data
            print(d.suggested_filename,len(data))
        for width in [1440,390,320]:
            p.set_viewport_size({"width":width,"height":860})
            p.wait_for_timeout(100)
            print(width,p.evaluate("document.documentElement.scrollWidth"))
            p.locator("#research").scroll_into_view_if_needed()
            assert p.evaluate("document.documentElement.scrollWidth")<=width+1, p.evaluate(
                """Array.from(document.querySelectorAll('body *')).filter(e=>
                  !e.closest('.table-scroll') && e.getBoundingClientRect().right>innerWidth+1)
                  .map(e=>[e.tagName,e.className,e.id,e.getBoundingClientRect().right]).slice(0,12)""")
        p.fill("#capital","50000")
        assert p.is_hidden("#research") and p.is_disabled("#export-report")
        flags.add("change");run()
        assert p.is_disabled("#export-csv") and p.is_hidden("#research") and "změnila" in p.inner_text("#run-status")
        flags.clear();flags.add("missing");p.select_option("#regime","bull");run()
        assert p.is_disabled("#export-csv") and "Chybí index" in p.inner_text("#run-status")
        flags.clear();run()
        assert p.is_visible("#research")
        p.click("#logout-button")
        p.wait_for_selector("#research",state="hidden")
        assert not errors,errors
        print("UI PASS")
        b.close()

if __name__ == "__main__":
    main()
