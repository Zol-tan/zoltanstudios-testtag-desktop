import asyncio, json, sqlite3, datetime, re
from playwright.async_api import async_playwright
U="http://127.0.0.1:8792"; W="/tmp/remt"
def mails(): return [m for m in open(W+"/mailbox").read().split("=====MAIL=====") if m.strip()]
async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch(executable_path="/usr/bin/google-chrome", args=["--no-sandbox","--use-fake-ui-for-media-stream","--use-fake-device-for-media-stream","--use-file-for-fake-video-capture=/tmp/qr.y4m"])
        ctx = await b.new_context(viewport={"width":390,"height":844}, device_scale_factor=2, is_mobile=True, has_touch=True, permissions=["camera"])
        pg = await ctx.new_page(); errs=[]; pg.on("pageerror", lambda e: errs.append(str(e)))
        pg.on("dialog", lambda d: asyncio.ensure_future(d.accept()))
        out=lambda *a: print(*a, flush=True)
        await pg.goto(U+"/testtag-app.html"); await pg.wait_for_timeout(800)
        await pg.evaluate("""async()=>{const m=await (await fetch('/api/auth.php?action=me',{credentials:'include'})).json();
            await fetch('/api/auth.php?action=login',{method:'POST',credentials:'include',headers:{'Content-Type':'application/json','X-CSRF-Token':m.csrf},body:JSON.stringify({email:'admin@example.test',password:'TestPassword123'})})}""")
        cal=(datetime.date.today()-datetime.timedelta(days=350)).isoformat()
        await pg.evaluate("(c)=>{const k='zoltanstudios-tester-settings-v1';const t=JSON.parse(localStorage.getItem(k)||'{}');t.testEquipment='Wavecom TnT RCD';t.testEquipmentCalibrationDate=c;localStorage.setItem(k,JSON.stringify(t))}", cal)
        await pg.reload(); await pg.wait_for_timeout(2500)
        out("jobs pulled:", await pg.locator("text=Recent Co").count()>0)
        out("upload status:", await pg.locator("text=All uploaded").count()>0)
        out("calibration banner:", (await pg.locator("text=calibration is due").first.inner_text()) if await pg.locator("text=calibration is due").count() else "MISSING")
        fbtn=pg.locator("button:has-text('Failed items')"); out("failed chip:", await fbtn.inner_text() if await fbtn.count() else "MISSING")
        await fbtn.click(); await pg.wait_for_timeout(500)
        panel=pg.locator("div.border-red-200").first
        out("failed panel lists Lamp T-501:", await panel.locator("text=Lamp").count()>0, "| Heater (since passed) hidden:", await panel.locator("text=Heater").count()==0)
        await pg.screenshot(path="/home/claude/shots/50-failed.png")
        await panel.locator("button:has-text('Quote repairs')").click(); await pg.wait_for_timeout(300)
        await panel.locator("input[placeholder='Labour $']").first.fill("20")
        out("quote total:", await panel.locator("text=Total $").inner_text())
        open(W+"/mailbox","w").close()
        await panel.locator("button:has-text('Email quote')").click(); await pg.wait_for_timeout(1500)
        out("quote mail to rita:", any("rita@recent.test" in m for m in mails()))
        await pg.screenshot(path="/home/claude/shots/51-quote.png")
        await pg.locator("button:has-text('Reminders')").first.click(); await pg.wait_for_timeout(1500)
        await pg.locator("button:has-text('Review requests')").click(); await pg.wait_for_timeout(1500)
        out("reviews tab:", await pg.locator("text=Recent Co").count()>0, "| asked chip:", await pg.locator("span:has-text('Asked')").count())
        await pg.locator("button:has-text('Retest reminders')").click(); await pg.wait_for_timeout(1500)
        out("retest row estimate:", await pg.locator("text=about $75.00").count()>0, "| booking chip:", await pg.locator("span:has-text('Booking requested')").count()>0)
        await pg.locator("button:has-text('Close')").first.click()
        # New job: find by camera
        await pg.get_by_role("button", name="New Job").first.click(); await pg.wait_for_timeout(800)
        await pg.locator("button[aria-label='Find or scan a tag']").click(); await pg.wait_for_timeout(300)
        await pg.locator("button:has-text('Scan')").last.click()
        for i in range(40):
            await pg.wait_for_timeout(250)
            v=await pg.locator("input[placeholder^='Tag number']").input_value()
            if v: break
        out("camera scanned:", repr(v))
        await pg.screenshot(path="/home/claude/shots/52-scan-result.png")
        await pg.locator("button:has-text('Add to this job')").first.click(); await pg.wait_for_timeout(500)
        cards=pg.locator("[id^=item-]"); n=await cards.count()
        last=cards.nth(n-1)
        out("added card tag/desc/type:", await last.locator("input[aria-label^='Tag number']").input_value(), "|", await last.get_by_label("Description").input_value(), "| earth empty:", await last.locator("input[id^=earth]").input_value()=="")
        # typed search
        await pg.locator("button[aria-label='Find or scan a tag']").click(); await pg.wait_for_timeout(200)
        await pg.locator("input[placeholder^='Tag number']").fill("T-10"); await pg.wait_for_timeout(300)
        out("typed T-10 matches:", await pg.locator("button:has-text('Add to this job'), button:has-text('Already in this job')").count(), "| T-101 already:", await pg.locator("button:has-text('Already in this job')").count())
        await pg.locator("button:has-text('Close')").last.click()
        # add several
        before=await cards.count()
        inp=pg.locator("input[aria-label='How many items to add']"); await inp.fill("5")
        await pg.locator("button:has-text('items')").last.click(); await pg.wait_for_timeout(400)
        after=await cards.count(); tags=[await cards.nth(i).locator("input[aria-label^='Tag number']").input_value() for i in range(before, after)]
        out("add 5:", after-before, tags)
        # copy x3 from the scanned card
        sc=cards.nth(n-1); await sc.get_by_label("More fields").click(); await pg.wait_for_timeout(200)
        await sc.locator("input[aria-label='Copies']").fill("3"); await sc.locator("button:has-text('Copy')").last.click(); await pg.wait_for_timeout(400)
        c2=await cards.count(); out("copy x3:", c2-after, [await cards.nth(i).get_by_label("Description").input_value() for i in range(after, c2)])
        # sync: fail the save, then upload
        await pg.locator("input[placeholder*='Business']").first.fill("Sync Test Pty") if await pg.locator("input[placeholder*='Business']").count() else None
        async def fail(route): await route.abort()
        await pg.route("**/services.php?resource=testtag&action=job_save*", fail)
        await pg.locator("div.fixed.bottom-0 button:has-text('Save')").click(); await pg.wait_for_timeout(1500)
        await pg.unroute("**/services.php?resource=testtag&action=job_save*")
        await pg.goto(U+"/testtag-app.html"); await pg.wait_for_timeout(2500)
        chip=pg.locator("button:has-text('not uploaded')")
        out("after failed save, chip shows / auto-uploads:", await chip.count(), "->", await pg.locator("text=All uploaded").count()>0)
        out("errors:", errs or "none")
        await pg.screenshot(path="/home/claude/shots/53-list.png")
        await b.close()
asyncio.run(main())
