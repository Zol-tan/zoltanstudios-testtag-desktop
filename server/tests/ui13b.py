import asyncio, re, datetime
from playwright.async_api import async_playwright
U="http://127.0.0.1:8792"; W="/tmp/remt"
async def main():
    async with async_playwright() as p:
        b=await p.chromium.launch(executable_path="/usr/bin/google-chrome",args=["--no-sandbox"])
        pg=await (await b.new_context(viewport={"width":390,"height":844},is_mobile=True,has_touch=True)).new_page(); errs=[]; pg.on("pageerror",lambda e:errs.append(str(e)))
        m=open(W+"/mailbox").read(); t=re.search(r'(.+)','5a1561558711950ae8b868eb0fc18e07')
        await pg.goto(U+"/book.html"+("?t="+t.group(1) if t else "")); await pg.wait_for_timeout(1500)
        print("book prefilled:", t is not None, await pg.locator("input").evaluate_all("e=>e.map(x=>x.value).filter(Boolean).slice(0,4)"))
        await pg.screenshot(path="/home/claude/shots/54-book.png", full_page=True)
        await pg.goto(U+"/certificate.html"); await pg.wait_for_timeout(800)
        ins=pg.locator("input"); await ins.nth(0).fill("ZS000201"); await ins.nth(1).fill("rita@recent.test")
        await pg.locator("button[type=submit], button:has-text('View')").first.click(); await pg.wait_for_timeout(2500)
        print("equipment list:", await pg.locator("text=T-501").count()>0, "| register button:", await pg.locator("text=Download").count()>0)
        await pg.screenshot(path="/home/claude/shots/55-cert.png", full_page=True)
        print("errors:", errs or "none"); await b.close()
asyncio.run(main())
