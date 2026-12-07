import asyncio, json, datetime, re, base64, io, sqlite3
from playwright.async_api import async_playwright
from PIL import Image
U="http://127.0.0.1:8792"; W="/tmp/remt"
def mails(): return [m for m in open(W+"/mailbox").read().split("=====MAIL=====") if m.strip()]
buf=io.BytesIO(); Image.new("RGB",(1600,1200),(180,60,40)).save(buf,"JPEG"); open("/tmp/damage.jpg","wb").write(buf.getvalue())
open("/tmp/ins.pdf","wb").write(b"%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n")
async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch(executable_path="/usr/bin/google-chrome", args=["--no-sandbox"])
        ctx = await b.new_context(viewport={"width":390,"height":844}, device_scale_factor=2, is_mobile=True, has_touch=True, accept_downloads=True)
        await ctx.grant_permissions(["clipboard-read","clipboard-write"], origin=U)
        pg = await ctx.new_page(); errs=[]; pg.on("pageerror", lambda e: errs.append(str(e)))
        pg.on("dialog", lambda d: asyncio.ensure_future(d.accept()))
        out=lambda *a: print(*a, flush=True)
        await pg.goto(U+"/testtag-app.html"); await pg.wait_for_timeout(800)
        await pg.evaluate("""async()=>{const m=await (await fetch('/api/auth.php?action=me',{credentials:'include'})).json();
            await fetch('/api/auth.php?action=login',{method:'POST',credentials:'include',headers:{'Content-Type':'application/json','X-CSRF-Token':m.csrf},body:JSON.stringify({email:'admin@example.test',password:'TestPassword123'})})}""")
        await pg.reload(); await pg.wait_for_timeout(2500)
        out("backup banner:", await pg.locator("text=haven't downloaded a backup").count()>0)
        async with pg.expect_download() as dl:
            await pg.locator("button:has-text('Download backup')").click()
        d=await dl.value; out("backup file:", d.suggested_filename, "| banner gone:", await pg.locator("text=haven't downloaded a backup").count()==0)
        chip=pg.locator("button:has-text('Bookings')"); out("bookings chip:", await chip.inner_text())
        await chip.click(); await pg.wait_for_timeout(1500)
        cards=pg.locator("div.bg-white.border.border-slate-200.rounded-xl.p-3")
        out("booking cards:", await cards.count())
        await pg.screenshot(path="/home/claude/shots/60-bookings.png", full_page=True)
        sam=cards.filter(has_text="Acme Cafe").first
        await sam.locator("button:has-text('Who else is due nearby')").click(); await pg.wait_for_timeout(3000)
        out("nearby on booking:", (await sam.locator("div.border-emerald-200").first.inner_text())[:160].replace("\n"," | "))
        await sam.locator("button:has-text('Create job')").click(); await pg.wait_for_timeout(1500)
        cardsj=pg.locator("[id^=item-]")
        out("job from booking: company/site/items:", await pg.locator("input[placeholder='Smith & Co Pty Ltd']").input_value(), "|", await pg.locator("input[placeholder='123 Example St, Melbourne VIC']").input_value(), "|", await cardsj.count())
        out("items carried:", [await cardsj.nth(i).get_by_label("Description").input_value() for i in range(await cardsj.count())])
        # fail one item and photo it
        first=cardsj.nth(0)
        await first.get_by_label("More fields").click(); await pg.wait_for_timeout(200)
        await first.locator("label:has-text('Add photo') input[type=file]").set_input_files("/tmp/damage.jpg"); await pg.wait_for_timeout(1200)
        out("photo thumb on item:", await first.locator("img[alt^='Photo of']").count())
        size=await pg.evaluate("()=>{const i=document.querySelector(\"img[alt^='Photo of']\");return i?i.src.length:0}")
        out("photo compressed to ~KB:", round(size*3/4/1024))
        # sign-off
        await pg.locator("button:has-text('Customer sign-off')").click(); await pg.wait_for_timeout(300)
        cv=pg.locator("div.fixed canvas"); bb=await cv.bounding_box()
        await pg.mouse.move(bb["x"]+20,bb["y"]+60); await pg.mouse.down()
        for i in range(12): await pg.mouse.move(bb["x"]+20+i*20, bb["y"]+60+(i%3)*25)
        await pg.mouse.up(); await pg.wait_for_timeout(200)
        await pg.screenshot(path="/home/claude/shots/61-signoff.png")
        await pg.locator("button:has-text('Save signature')").click(); await pg.wait_for_timeout(300)
        out("signed chip:", await pg.locator("button:has-text('Signed by')").inner_text())
        # invoice
        await pg.locator("button:has-text('Invoice for Hnry')").click(); await pg.wait_for_timeout(400)
        out("invoice:", (await pg.locator("div.fixed").last.inner_text()).replace("\n"," | ")[:300])
        await pg.screenshot(path="/home/claude/shots/62-invoice.png")
        await pg.locator("button:has-text('Copy all')").click(); await pg.wait_for_timeout(200)
        clip=await pg.evaluate("navigator.clipboard.readText()"); out("copied invoice has total:", "Total: $" in clip)
        await pg.locator("div.fixed button:has-text('Close')").click()
        # nearby in job form
        out("nearby button in form:", await pg.locator("button:has-text('Who else is due nearby')").count())
        await pg.locator("div.fixed.bottom-0 button:has-text('Save')").click(); await pg.wait_for_timeout(2000)
        # report view email dialog
        await pg.goto(U+"/testtag-app.html"); await pg.wait_for_timeout(2500)
        # Business panel
        await pg.locator("button:has-text('Business')").click(); await pg.wait_for_timeout(1500)
        out("business tiles:", (await pg.locator("div.grid.grid-cols-3").first.inner_text()).replace("\n"," "))
        await pg.screenshot(path="/home/claude/shots/63-business.png", full_page=True)
        await pg.locator("button:has-text('Due work')").click(); await pg.wait_for_timeout(1500)
        out("forecast:", (await pg.locator("div.grid.grid-cols-2").first.inner_text()).replace("\n"," "))
        await pg.locator("button:has-text('Paperwork')").last.click(); await pg.wait_for_timeout(800)
        await pg.locator("input[aria-label='Add a document']").set_input_files("/tmp/ins.pdf"); await pg.wait_for_timeout(1500)
        out("paperwork listed:", await pg.locator("text=ins.pdf").count())
        await pg.screenshot(path="/home/claude/shots/64-paperwork.png", full_page=True)
        await pg.locator("button:has-text('Close')").first.click()
        # failed items panel: repeat failure flag + photo in quote
        fb=pg.locator("button:has-text('Failed items')")
        if await fb.count():
            await fb.click(); await pg.wait_for_timeout(500)
            out("replace advice shown:", await pg.locator("text=suggest replacing").count())
            await pg.locator("button:has-text('Close')").first.click()
        # quote page
        db=sqlite3.connect(W+"/test.db")
        db.execute("UPDATE tt_quotes SET status='sent', created_at=? ", (datetime.datetime.utcnow().strftime("%Y-%m-%d %H:%M:%S"),)); db.commit()
        tok=db.execute("select token from tt_quotes limit 1").fetchone()[0]
        await pg.goto(U+"/quote.html?q="+tok); await pg.wait_for_timeout(1200)
        await pg.screenshot(path="/home/claude/shots/65-quote.png", full_page=True)
        await pg.fill("#msg","See you then"); await pg.click("#yes"); await pg.wait_for_timeout(1500)
        out("quote page accepted:", await pg.locator("text=You accepted this quote").count())
        # certificate overview
        await pg.goto(U+"/certificate.html"); await pg.wait_for_timeout(800)
        ins=pg.locator("input"); await ins.nth(0).fill("ZS000201"); await ins.nth(1).fill("rita@recent.test")
        await pg.locator("button[type=submit], button:has-text('View')").first.click(); await pg.wait_for_timeout(2500)
        out("cert overview:", await pg.locator("text=All your sites").count(), "| overdue pill:", await pg.locator(".pill.fail:has-text('Overdue')").count(), "| replace note:", await pg.locator("text=consider replacing").count())
        await pg.screenshot(path="/home/claude/shots/66-cert-overview.png", full_page=True)
        out("errors:", errs or "none")
        await b.close()
asyncio.run(main())
