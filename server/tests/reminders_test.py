# Retest reminder tests. Run server/tests/reminders_setup.sh first.
import json, urllib.request, urllib.parse, subprocess, re, os, sys, html as htmlmod
B="http://127.0.0.1:8792/api/reminders.php"; W="/tmp/remt"; TOK="TESTAPITOKEN"
fails=[]
def check(label, cond, extra=""):
    print(("PASS " if cond else "FAIL ")+label+((" -- "+str(extra)[:300]) if not cond else ""))
    if not cond: fails.append(label)
def req(action, query=None, body=None, token=TOK, method=None):
    q=urllib.parse.urlencode(dict({"action":action}, **(query or {})))
    h={"Content-Type":"application/json"}
    if token: h["Authorization"]="Bearer "+token
    r=urllib.request.Request(B+"?"+q, data=json.dumps(body).encode() if body is not None else None, headers=h, method=method)
    try: resp=urllib.request.urlopen(r, timeout=30); return resp.status, json.loads(resp.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")
def mails():
    t=open(W+"/mailbox").read()
    return [m for m in t.split("=====MAIL=====") if m.strip()]
def body_html(m):
    # multipart: plain then html; html is 8bit
    i=m.find("<!DOCTYPE html>"); return m[i:m.find("</html>",i)+7] if i>=0 else ""

c,d=req("due", token=None); check("no auth -> 401", c==401)
c,d=req("due", token="WRONG"); check("bad token -> 401", c==401)
c,d=req("due", {"days":30}); rows={r["jobId"]:r for r in d["data"]["rows"]}
check("lists A (due in 5), C (3, no email), D (overdue, opted out), E (20), H (generator)", set(rows)=={"jA","jC","jD","jE","jH"}, sorted(rows))
check("older job at same site (jA0) not listed", "jA0" not in rows)
check("200 days out (jF) and 200 overdue (jG) not listed", "jF" not in rows and "jG" not in rows)
check("A email from the client's portal account", rows["jA"]["email"]=="sam@acmecafe.test" and rows["jA"]["firstName"]=="Sam", rows["jA"])
check("A has 3 items", rows["jA"]["itemCount"]==3)
check("C has no email, phone kept", rows["jC"]["email"]=="" and rows["jC"]["phone"]=="0400 111 222")
check("D opted out", rows["jD"]["optedOut"] is True)
check("sorted by due", [r["jobId"] for r in d["data"]["rows"]][0]=="jD")

c,d=req("preview", {"jobId":"jA"}); p=d["data"]
check("preview subject", p["subject"].startswith("Your test and tag is due on "), p["subject"])
h=p["html"]
check("preview names site, due date, items, cert, phone, book button", all(x in h for x in ["1 Main St, Coburg","ZS000101","3</li>","0411 866 761","Book your retest","Hi Sam,"]), h[:400])
check("preview has stop link and sender footer (ABN)", "Stop these emails" in h and "ABN" in h)
c,d=req("preview", {"jobId":"jD"}); check("overdue wording", "was due on" in d["data"]["subject"] and "overdue" in d["data"]["html"])
c,d=req("preview", {"jobId":"jH"}); check("generator wording", "generator inspection" in d["data"]["subject"] and "The generator we inspected" in d["data"]["html"] and "Hi Hal," in d["data"]["html"])

open(W+"/mailbox","w").close()
c,d=req("send", body={"jobIds":["jA","jC","jD"]})
res={r["jobId"]:r for r in d["data"]["results"]}
check("A sent", res["jA"]["status"]=="sent", res)
check("C skipped: no email", res["jC"]["status"]=="skipped" and "No email" in res["jC"]["reason"])
check("D skipped: unsubscribed", res["jD"]["status"]=="skipped" and "Unsubscribed" in res["jD"]["reason"])
ms=mails(); check("exactly one email went out, to Sam", len(ms)==1 and "To: sam@acmecafe.test" in ms[0] or (len(ms)==1 and "sam@acmecafe.test" in ms[0]), [m[:200] for m in ms])
c,d=req("due", {"days":30}); rows={r["jobId"]:r for r in d["data"]["rows"]}
check("A now shows remindedAt", bool(rows["jA"]["remindedAt"]))
c,d=req("send", body={"jobIds":["jA"]}); check("send A again -> skipped (already)", d["data"]["results"][0]["status"]=="skipped" and "Already" in d["data"]["results"][0]["reason"])
c,d=req("send", body={"jobIds":["jA"], "force":True}); check("force resend works", d["data"]["results"][0]["status"]=="sent")
check("two emails now", len(mails())==2)
c,d=req("send", body={"jobIds":[]}); check("empty send refused", c==400)
c,d=req("send", body={"jobIds":["nope"]}); check("unknown job skipped", d["data"]["results"][0]["status"]=="skipped")
c,d=req("send", method="GET"); check("send needs POST", c in (400,405))

# Unsubscribe link from the real email
m=body_html(mails()[-1]); link=htmlmod.unescape(re.search(r'href="([^"]*action=unsubscribe[^"]*)"', m).group(1))
g=urllib.request.urlopen(link, timeout=20).read().decode()
check("unsubscribe GET shows a button, doesn't opt out", "Yes, stop these emails" in g)
c,d=req("due", {"days":30}); check("still subscribed after GET (link scanners safe)", {r["jobId"]:r for r in d["data"]["rows"]}["jA"]["optedOut"] is False)
t=urllib.parse.parse_qs(urllib.parse.urlparse(link).query)["t"][0]
pg=urllib.request.urlopen(urllib.request.Request(link, data=urllib.parse.urlencode({"t":t}).encode(), method="POST"), timeout=20).read().decode()
check("unsubscribe POST confirms", "You're unsubscribed" in pg or "unsubscribed" in pg)
c,d=req("due", {"days":30}); check("A now opted out", {r["jobId"]:r for r in d["data"]["rows"]}["jA"]["optedOut"] is True)
bad=urllib.request.urlopen(B+"?action=unsubscribe&t=deadbeefdeadbeefdeadbeefdeadbeef", timeout=20).read().decode()
check("unknown token -> friendly page", "not recognised" in bad)
c,d=req("optouts"); check("optouts lists sam + dana", {o["email"] for o in d["data"]}=={"sam@acmecafe.test","dana@deedental.test"})
c,d=req("optin", body={"email":"sam@acmecafe.test"}); c,d=req("optouts"); check("optin removes", {o["email"] for o in d["data"]}=={"dana@deedental.test"})

# Digest (cron, CLI)
open(W+"/mailbox","w").close()
env=dict(os.environ)
out=subprocess.run(["php","-d","sendmail_path="+W+"/sendmail.sh", W+"/www/api/reminders.php","digest"],capture_output=True,text=True,cwd=W+"/www/api")
check("digest CLI runs", out.returncode==0, out.stdout+out.stderr)
ms=mails(); check("digest emailed admin once", len(ms)==1 and "admin@example.test" in ms[0], [m[:300] for m in ms])
dh=body_html(ms[0]) if ms else ""
check("digest lists Bob (no email, phone) and Hal; not Sam (reminded), not Dana (unsubscribed), not Eve (20 days)",
      "Bob Builds" in dh and "0400 111 222" in dh and "Hal Hire" in dh and "Acme Cafe" not in dh and "Dee Dental" not in dh and "Eve" not in dh, dh[:800])
check("digest links to the app's reminders", "testtag-app.html#reminders" in dh)
out=subprocess.run(["php","-d","sendmail_path="+W+"/sendmail.sh", W+"/www/api/reminders.php","digest"],capture_output=True,text=True,cwd=W+"/www/api")
check("second digest run sends nothing", out.returncode==0 and len(mails())==1)
# Any time frame, typed addresses
open(W+"/mailbox","w").close()
c,d=req("send", body={"jobIds":["jE"]}); check("Eve (due in 20 days) can be sent now", d["data"]["results"][0]["status"]=="sent", d)
c,d=req("send", body={"jobIds":["jC"], "to":{"jC":"Bob@BobBuilds.test"}}); r=d["data"]["results"][0]
check("Bob (no email on file) sent to a typed address", r["status"]=="sent" and r["to"]=="bob@bobbuilds.test", r)
check("typed address used in the email", any("bob@bobbuilds.test" in m for m in mails()))
c,d=req("send", body={"jobIds":["jC"], "to":{"jC":"not-an-email"}, "force":True}); r=d["data"]["results"][0]
check("bad typed address refused", r["status"]=="skipped" and "valid" in r["reason"], r)
c,d=req("send", body={"jobIds":["jC"], "to":{"jC":"dana@deedental.test"}, "force":True}); r=d["data"]["results"][0]
check("typed address that unsubscribed is still respected", r["status"]=="skipped" and "Unsubscribed" in r["reason"], r)
c,d=req("due", {"days":365}); ids365={r["jobId"] for r in d["data"]["rows"]}
check("12-month range includes Fay (200 days)", "jF" in ids365)
log=open(W+"/server.log").read()
check("no PHP warnings/notices in server log", not re.search(r"PHP (Warning|Notice|Deprecated|Fatal)", log), re.findall(r"PHP (?:Warning|Notice|Deprecated|Fatal).*", log)[:3])
print(f"\n{len(fails)} failed")

# ======================================================================
# 0.13: estimates, booking, reviews, repair quotes, customer equipment list
# ======================================================================
import sqlite3, datetime
db=sqlite3.connect(W+"/test.db")
today=datetime.date.today()
def days(n): return (today+datetime.timedelta(days=n)).isoformat()
# Acme: 3 items -> give them types and tags; a fixed RCD log on the job
db.execute("UPDATE tt_items SET item_type='three_phase', asset_id='T-101' WHERE id='i0'")
db.execute("UPDATE tt_items SET item_type='power_tool', asset_id='T-102' WHERE id='i1'")
db.execute("UPDATE tt_items SET asset_id='T-103' WHERE id='i2'")
db.execute("""UPDATE tt_jobs SET extra_json=? WHERE id='jA'""", (json.dumps({"fixedRcd":{"rows":[{"method":"time"},{"method":"push"},{"method":"nt"}]}}),))
# Dee Dental (opted out earlier in this run? re-check) - give Eve a recent job for reviews, and a failed item
db.execute("""INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated)
  VALUES ('jR','ZS000201','','Rita Recent','Recent Co','rita@recent.test','','3 New St','office',12,?,?,'Ben','x','complete','2026-01-01','2026-01-01')""",(days(-3),days(362)))
db.execute("""INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated)
  VALUES ('jT','ZS000202','','Tom Today','','tom@today.test','','4 Now St','office',12,?,?,'Ben','x','complete','2026-01-01','2026-01-01')""",(days(0),days(365)))
# Rita: an older job at the same site where T-500 failed, then passed now
db.execute("""INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated)
  VALUES ('jRold','ZS000150','','Rita Recent','Recent Co','RITA@recent.test','','3 New St','office',12,?,?,'Ben','x','complete','2025-01-01','2025-01-01')""",(days(-368),days(-3)))
for iid,job,tag,desc,res in [("r1","jR","T-500","Heater","pass"),("r2","jR","T-501","Lamp","fail"),("r0","jRold","T-500","Heater","fail")]:
    db.execute("INSERT INTO tt_items (id,job_id,qr_id,asset_id,description,equipment_class,overall_result,sort_order) VALUES (?,?,?,?,?,?,?,0)",(iid,job,"Q"+iid,tag,desc,"I",res))
db.commit()

c,d=req("due",{"days":30}); rows={r["jobId"]:r for r in d["data"]["rows"]}
a=rows["jA"]
check("estimate: $30 + 3-phase $12 + power tool $8 + standard $5 + 2 safety switches $20 = $75", abs(a["estimate"]-75.0)<0.001, a)
check("estimate parts text", "1 3-phase items" in a["estimateParts"] and "2 safety switches" in a["estimateParts"], a["estimateParts"])
c,d=req("preview",{"jobId":"jA"}); h=d["data"]["html"]
check("reminder shows the estimate and links to book.html", "$75.00" in h and "book.html?t=preview" in h, h[:300])

# Booking via the token from a real reminder
open(W+"/mailbox","w").close()
req("optin", body={"email":"sam@acmecafe.test"})
c,d=req("send", body={"jobIds":["jA"],"force":True})
m=body_html(mails()[-1]); book=htmlmod.unescape(re.search(r'href="([^"]*book\.html\?t=[^"]*)"', m).group(1))
t=urllib.parse.parse_qs(urllib.parse.urlparse(book).query)["t"][0]
def pub(action, query=None, body=None, method=None):
    q=urllib.parse.urlencode(dict({"action":action}, **(query or {})))
    r=urllib.request.Request(B+"?"+q, data=json.dumps(body).encode() if body is not None else None, headers={"Content-Type":"application/json"}, method=method)
    try: x=urllib.request.urlopen(r, timeout=30); return x.status, json.loads(x.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")
c,d=pub("booking_info",{"t":t}); bi=d["data"]
check("booking_info pre-fills from the reminder", bi["known"] and bi["site"]=="1 Main St, Coburg" and bi["itemCount"]==3 and abs(bi["estimate"]-75)<0.001 and bi["email"]=="sam@acmecafe.test", bi)
c,d=pub("booking_info",{"t":"0"*32}); check("unknown token -> generic form", d["data"]["known"] is False)
open(W+"/mailbox","w").close()
c,d=pub("book", body={"t":t,"name":"Sam Lee","email":"sam@acmecafe.test","phone":"0400 000 000","site":"1 Main St, Coburg","date":days(9),"time":"morning","items":"3","notes":"Back door"})
check("booking accepted", c==200 and d.get("ok"), d)
ev=db.execute("SELECT user_id,title,event_date,event_time,status,notes FROM events WHERE title LIKE '%Acme Cafe%'").fetchone()
check("pending event created under Sam's portal account", ev and ev[0]=="cli00000000000000001" and ev[4]=="pending" and ev[2]==days(9) and ev[3]=="08:00" and "Acme Cafe" in ev[1], ev)
check("event notes carry contact, site, last job, estimate", ev and all(x in ev[5] for x in ["0400 000 000","1 Main St, Coburg","ZS000101","$75.00","Back door"]), ev and ev[5])
ms=mails(); check("Ben notified and customer gets a copy", len(ms)==2 and any("admin@example.test" in x for x in ms) and any("sam@acmecafe.test" in x for x in ms), [x[:120] for x in ms])
c,d=req("due",{"days":30}); check("reminder row shows booking requested", bool({r["jobId"]:r for r in d["data"]["rows"]}["jA"]["bookedAt"]))
c,d=pub("book", body={"name":"Walk In","company":"Walk In Bakery","email":"walk@in.test","site":"9 Any St","date":days(5),"time":"any","services":["tags","rcd","bogus"],"items":"25"})
ev2=db.execute("SELECT user_id,title,notes FROM events WHERE title LIKE '%Walk In%'").fetchone()
check("website booking (no token) goes under the admin account, titled by business", c==200 and ev2[0]=="adm00000000000000001" and "Walk In Bakery" in ev2[1], (c,d,ev2))
check("website booking notes list business and services (junk dropped)", "Business: Walk In Bakery" in ev2[2] and "Wants: Test and tag, Safety switches (RCDs)\n" in ev2[2] and "from the website" in ev2[2], ev2[2])
c,d=pub("book", body={"name":"X","email":"x@x.test","site":"S","date":today.isoformat()}); check("today refused (from tomorrow)", c==400)
c,d=pub("book", body={"name":"X","site":"S","date":days(3)}); check("needs email or phone", c==400)
n0=db.execute("SELECT COUNT(*) FROM events").fetchone()[0]
c,d=pub("book", body={"name":"Bot","email":"b@b.test","site":"S","date":days(3),"website":"http://spam"}); n1=db.execute("SELECT COUNT(*) FROM events").fetchone()[0]
check("honeypot: looks OK, nothing stored", c==200 and n1==n0)
codes=[pub("book", body={"name":"Y","email":"y@y.test","site":"S","date":days(4)})[0] for _ in range(6)]
check("per-IP limit kicks in (429)", 429 in codes, codes)

# Reviews
c,d=req("reviews"); rv={r["jobId"]:r for r in d["data"]["rows"]}
check("reviews: Rita (3 days ago) listed, Tom (today) not, one row per email", "jR" in rv and "jT" not in rv and "jRold" not in rv, sorted(rv))
check("review link is Ben's", d["data"]["reviewUrl"]=="https://g.page/r/CZAb_fi8Ca-EECE/review")
open(W+"/mailbox","w").close()
c,d=req("review_send", body={"jobIds":["jR"]}); check("review sent", d["data"]["results"][0]["status"]=="sent", d)
m=body_html(mails()[-1]); check("review email: thanks, link, stop link", "g.page/r/CZAb_fi8Ca-EECE/review" in m and "Leave a Google review" in m and "Stop these emails" in m and "Hi Rita" in m)
c,d=req("reviews"); check("Rita now shows asked", bool({r["jobId"]:r for r in d["data"]["rows"]}["jR"]["askedAt"]))

# Repair quote
open(W+"/mailbox","w").close()
c,d=req("repair_quote", body={"jobId":"jR","to":"rita@recent.test","note":"Can do it Tuesday","lines":[{"tag":"T-501","description":"Lamp","fault":"Cracked plug","part":"10A plug top","partPrice":12.5,"labour":20},{"tag":"T-9","description":"Fan","fault":"","part":"","partPrice":0,"labour":15}]})
check("repair quote sent, total $47.50", c==200 and abs(d["data"]["total"]-47.5)<0.001, d)
m=body_html(mails()[-1]); check("quote email lists items, fault, part, labour, total, note", all(x in m for x in ["Lamp","Cracked plug","10A plug top","$12.50","labour $20.00","$47.50","Can do it Tuesday","tagged out of service"]), m[:500])
c,d=req("repair_quote", body={"to":"not-email","lines":[{"description":"x"}]}); check("quote needs a valid email", c==400)
c,d=req("repair_quote", body={"to":"dana@deedental.test","lines":[{"description":"x","labour":5}]}); check("quote refused for an unsubscribed address", c==400 and "unsubscribed" in d.get("error",""))

# Customer equipment list (portal.php)
P="http://127.0.0.1:8792/api/portal.php"
def portal(cert,email):
    try: x=urllib.request.urlopen(P+"?"+urllib.parse.urlencode({"action":"equipment","cert":cert,"email":email}),timeout=20); return x.status, json.loads(x.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")
c,d=portal("ZS000201","Rita@Recent.test")
s0=d["data"]["sites"][0]; items={i["tag"]:i for i in s0["items"]}
check("portal: both of Rita's jobs, matched case-insensitively", c==200 and {x["certNumber"] for x in d["data"]["certificates"]}=={"ZS000201","ZS000150"}, d)
check("T-500 latest PASS with earlier FAIL in history", items["T-500"]["result"]=="pass" and [h["result"] for h in items["T-500"]["history"]]==["pass","fail"], items.get("T-500"))
check("T-501 shows FAIL; site counts 2 items, 1 failed", items["T-501"]["result"]=="fail" and s0["counts"]["total"]==2 and s0["counts"]["fail"]==1, s0["counts"])
check("no readings/notes/ids leaked", not any(k in json.dumps(d) for k in ['"earth','"insulation','"notes"','"qrId"','"id"','"clientEmail"']))
c1,d1=portal("ZS000201","wrong@recent.test"); c2,d2=portal("ZS999999","rita@recent.test")
check("wrong email and wrong cert give the same answer", c1==c2==404 and d1.get("error")==d2.get("error"), (d1,d2))
c,d=portal("ZS000101","sam@acmecafe.test"); check("Sam via his portal account sees Acme only", c==200 and [x["certNumber"] for x in d["data"]["certificates"]]==["ZS000101","ZS000050"] and all("Rita" not in json.dumps(s) for s in d["data"]["sites"]), d["data"]["certificates"] if c==200 else d)


# ======================================================================
# 0.14: bookings -> jobs, quotes, nearby, paperwork pack, portal overview
# ======================================================================
db.execute("DELETE FROM tt_public_hits"); db.commit()
db.execute("""INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated)
  VALUES ('jB2','ZS000301','','Bea Brun','Brun Bakery','bea@brun.test','0400 333 444','9 Sydney Rd, Brunswick VIC 3056','office',12,?,?,'Ben','x','complete','2026-01-01','2026-01-01')""",(days(-350),days(15)))
db.execute("""INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated)
  VALUES ('jGee','ZS000302','','Gee Long','','gee@long.test','','1 Bay St, Geelong VIC 3220','office',12,?,?,'Ben','x','complete','2026-01-01','2026-01-01')""",(days(-355),days(10)))
db.execute("INSERT INTO tt_items (id,job_id,qr_id,asset_id,description,equipment_class,overall_result,sort_order) VALUES ('b1','jB2','Qb1','B-1','Mixer','I','pass',0)")
db.commit()

c,d=pub("book", body={"name":"Nina New","company":"Nina's Nails","email":"nina@nails.test","phone":"0400 555 666","site":"12 Railway Pde Fawkner VIC 3060","date":days(6),"time":"morning","services":["tags","rcd"],"items":"30","notes":"Ring the bell"})
check("public booking accepted", c==200, d)
c,d=req("bookings"); bk={b["name"]:b for b in d["data"]["rows"]}
nb=bk.get("Nina New") or {}
check("bookings list: structured fields", nb.get("company")=="Nina's Nails" and nb.get("services")==["tags","rcd"] and nb.get("items")=="30" and nb.get("source")=="website" and nb.get("status")=="pending", nb)
sb=bk.get("Sam Lee") or {}
check("reminder booking carries the last job", sb.get("source")=="reminder" and sb.get("lastJobId")=="jA" and sb.get("lastCert")=="ZS000101", sb)
c,d=req("bookings", token=None); check("bookings need auth", c==401)

# link a job without status change: no email, status kept
open(W+"/mailbox","w").close()
c,d=req("booking_set", body={"id":nb["id"],"jobId":"local-job-1"})
c2,d2=req("bookings"); nb2={b["id"]:b for b in d2["data"]["rows"]}[nb["id"]]
check("link job only: status kept, no email", c==200 and nb2["status"]=="pending" and nb2["newJobId"]=="local-job-1" and not mails(), (d,nb2))

# nearby: Fawkner -> Coburg (~4.6 km) and Brunswick (~7 km) due; Geelong too far; unlocated skipped
c,d=req("nearby", {"site":nb["site"],"days":60,"km":10})
check("first lookup caps new places per request", d["data"]["pending"]>0 or d["data"]["located"], d["data"]["pending"])
for _ in range(6):
    if d["data"]["pending"]==0: break
    c,d=req("nearby", {"site":nb["site"],"days":60,"km":10})
check("all addresses located after a few looks", d["data"]["pending"]==0, d["data"]["pending"])
nr={r["jobId"]:r for r in d["data"]["rows"]}
check("nearby finds Coburg and Brunswick, not Geelong", d["data"]["located"] and "jA" in nr and "jB2" in nr and "jGee" not in nr, (d["data"]["pending"], {k:v["km"] for k,v in nr.items()}))
check("nearby sorted by distance with km", [r["jobId"] for r in d["data"]["rows"]][:2]==["jA","jB2"] and 3 < nr["jA"]["km"] < 6, [(r["jobId"],r["km"]) for r in d["data"]["rows"]])
check("OpenStreetMap credit returned", "OpenStreetMap" in d["data"]["credit"])
hits0=len(open(W+"/geo/hits.log").read().splitlines())
c,d=req("nearby", {"site":nb["site"]}); hits1=len(open(W+"/geo/hits.log").read().splitlines())
check("second lookup is cached (no new geocoder calls)", hits1==hits0, (hits0,hits1))
c,d=req("nearby", {"site":"Somewhere Unknown"}); check("unknown place -> located false", d["data"]["located"] is False)

# confirm with email
open(W+"/mailbox","w").close()
c,d=req("booking_set", body={"id":nb["id"],"status":"confirmed","date":days(7),"time":"morning","at":"09:30","message":"Park out the back"})
check("confirm: emailed", c==200 and d["data"]["emailed"], d)
m=body_html(mails()[-1]) if mails() else ""
check("confirmation email: day, time, message", "booked in" in m and "around 9:30 am" in m and "Park out the back" in m and "Hi Nina" in m, m[:400])
ev=db.execute("SELECT e.status,e.event_date,e.event_time FROM events e JOIN tt_bookings b ON b.event_id=e.id WHERE b.id=?",(nb["id"],)).fetchone()
check("calendar event confirmed and moved", ev==("confirmed",days(7),"09:30"), ev)

# quote flow on the walk-in booking
wb=bk.get("Walk In") or {}
open(W+"/mailbox","w").close()
c,d=req("quote_send", body={"bookingId":wb["id"],"to":"walk@in.test","name":"Walk In","company":"Walk In Bakery","site":"9 Any St","note":"Can do Tuesday",
  "lines":[{"label":"Call-out","qty":1,"price":30},{"label":"Test and tag - standard items","qty":25,"price":5},{"label":"","qty":1,"price":9},{"label":"Junk","qty":0,"price":5}]})
check("quote sent, junk lines dropped, total $155", c==200 and abs(d["data"]["total"]-155)<0.001, d)
q=urllib.parse.parse_qs(urllib.parse.urlparse(d["data"]["url"]).query)["q"][0]
m=body_html(mails()[-1]); check("quote email: lines, total, link, note", all(x in m for x in ["25 &times; $5.00","$125.00","$155.00","quote.html?q="+q,"Can do Tuesday","View and accept"]), m[:500])
c,d=req("bookings"); check("booking now 'quoted'", {b["id"]:b for b in d["data"]["rows"]}[wb["id"]]["status"]=="quoted")
c,d=pub("quote_info",{"q":q}); qi=d["data"]
check("quote_info public", c==200 and qi["status"]=="sent" and abs(qi["total"]-155)<0.001 and len(qi["lines"])==2 and qi["expired"] is False, qi)
c,d=pub("quote_info",{"q":"f"*32}); check("unknown quote 404", c==404)
open(W+"/mailbox","w").close()
c,d=pub("quote_respond", body={"q":q,"decision":"accept","message":"Tuesdays best"})
check("quote accepted", c==200 and d["data"]["status"]=="accepted", d)
ms=mails(); check("Ben told, customer thanked", any("admin@example.test" in x and "Tuesdays best" in x for x in ms) and any("walk@in.test" in x for x in ms), [x[:100] for x in ms])
c,d=pub("quote_respond", body={"q":q,"decision":"decline"}); check("can't respond twice (409)", c==409)
c,d=req("bookings"); check("booking now 'accepted'", {b["id"]:b for b in d["data"]["rows"]}[wb["id"]]["status"]=="accepted")
db.execute("UPDATE tt_quotes SET created_at=?, status='sent' WHERE token=?", ("2020-01-01 00:00:00", q)); db.commit()
c,d=pub("quote_respond", body={"q":q,"decision":"accept"}); check("expired quote refused (410)", c==410)
c,d=req("quote_send", body={"to":"dana@deedental.test","lines":[{"label":"x","qty":1,"price":1}]}); check("quote refused to unsubscribed", c==400)

# decline
c,d=pub("book", body={"name":"Dee Cline","email":"dee@cline.test","site":"1 X St","date":days(8)}); 
c,d=req("bookings"); dc={b["name"]:b for b in d["data"]["rows"]}["Dee Cline"]
open(W+"/mailbox","w").close()
c,d=req("booking_set", body={"id":dc["id"],"status":"declined","message":"Could you do the week after?"})
m=body_html(mails()[-1]); check("decline email with message", c==200 and "the week after" in m and "can't make" in m)
ev=db.execute("SELECT e.status FROM events e JOIN tt_bookings b ON b.event_id=e.id WHERE b.id=?",(dc["id"],)).fetchone()
check("declined booking cancels the event", ev and ev[0]=="cancelled", ev)

# repair quote with photos attached
import base64, io
from PIL import Image
buf=io.BytesIO(); Image.new("RGB",(60,40),(200,30,30)).save(buf,"JPEG"); jpg="data:image/jpeg;base64,"+base64.b64encode(buf.getvalue()).decode()
open(W+"/mailbox","w").close()
c,d=req("repair_quote", body={"jobId":"jR","to":"rita@recent.test","lines":[{"tag":"T-501","description":"Lamp","partPrice":0,"labour":20}],"photos":[{"name":"T-501","dataUrl":jpg},{"name":"bad","dataUrl":"data:image/jpeg;base64,AAAA"}]})
m=mails()[-1] if mails() else ""
check("repair quote with a photo attached (bad one dropped)", c==200 and m.count('filename="T-501-1.jpg"')==1 and "filename=\"bad" not in m and "multipart/mixed" in m, (c,d,m[:300]))

# paperwork pack (email.php)
E="http://127.0.0.1:8792/api/email.php"
def em(action, body):
    r=urllib.request.Request(E+"?action="+action, data=json.dumps(body).encode(), headers={"Content-Type":"application/json","Authorization":"Bearer "+TOK})
    try: x=urllib.request.urlopen(r,timeout=30); return x.status, json.loads(x.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")
pdf=b"%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"
c,d=em("paperwork_save", {"name":"Insurance certificate 2026.pdf","dataUrl":"data:application/pdf;base64,"+base64.b64encode(pdf).decode()})
check("paperwork: PDF saved", c==200, d)
c,d=em("paperwork_save", {"name":"fake.pdf","dataUrl":"data:application/pdf;base64,"+base64.b64encode(b"hello").decode()}); check("paperwork: fake PDF refused", c==400)
c,d=em("paperwork_save", {"name":"x.exe","dataUrl":"data:application/octet-stream;base64,AAAA"}); check("paperwork: other types refused", c==400)
c,d=em("paperwork_list", {}); docs=d["data"]["docs"]; check("paperwork listed", len(docs)==1 and docs[0]["name"]=="Insurance certificate 2026.pdf", docs)
c,d=urllib.request.urlopen("http://127.0.0.1:8792/testtag_uploads/files/").status if False else (0,0)
open(W+"/mailbox","w").close()
c,d=em("send", {"to":"rita@recent.test","pdfBase64":base64.b64encode(pdf).decode(),"certNumber":"ZS000201","clientName":"Rita","paperwork":True,"summary":{"items":10,"passed":9,"failed":1}})
m=mails()[-1] if mails() else ""
check("certificate email carries the pack + summary", c==200 and 'filename="Insurance certificate 2026.pdf"' in m and m.count("Content-Disposition: attachment")==2, (c,d,m[:200]))
import quopri
bodytxt=base64.b64decode(re.search(r'Content-Type: text/html; charset=UTF-8\r?\nContent-Transfer-Encoding: base64\r?\n\r?\n([A-Za-z0-9+/=\r\n]+)', m).group(1)).decode()
check("summary in body: tested / failed / tagged out", "Items tested" in bodytxt and ">10<" in bodytxt and "tagged out of service" in bodytxt and "insurance" in bodytxt.lower(), bodytxt[:300])
open(W+"/mailbox","w").close()
c,d=em("send", {"to":"rita@recent.test","pdfBase64":base64.b64encode(pdf).decode(),"certNumber":"ZS000201"})
m=mails()[-1]; check("without the tick: just the certificate", m.count("Content-Disposition: attachment")==1)
c,d=em("paperwork_delete", {"id":docs[0]["id"]}); c2,d2=em("paperwork_list", {}); check("paperwork removed", c==200 and d2["data"]["docs"]==[])

# portal overview: Rita has one site; add a second site job for her
db.execute("""INSERT INTO tt_jobs (id,cert_number,client_id,client_name,client_company,client_email,client_phone,site_address,environment,retest_months,test_date,next_test_date,tester_name,tester_license,status,created_at,last_updated)
  VALUES ('jR2','ZS000203','','Rita Recent','Recent Co','rita@recent.test','','8 Second St','office',12,?,?,'Ben','x','complete','2026-01-01','2026-01-01')""",(days(-400),days(-35)))
db.execute("INSERT INTO tt_items (id,job_id,qr_id,asset_id,description,equipment_class,overall_result,sort_order) VALUES ('r9','jR2','Qr9','S-1','Fridge','I','pass',0)")
db.execute("UPDATE tt_items SET overall_result='fail' WHERE id='r1'"); db.commit()
c,d=portal("ZS000201","rita@recent.test")
sm=d["data"]["summary"]; st={s["site"]:s for s in d["data"]["sites"]}
check("portal summary across sites", sm["sites"]==2 and sm["items"]==3 and sm["overdue"]==1 and sm["nextDue"]==days(-35), sm)
check("site status overdue / ok", st["8 Second St"]["status"]=="overdue" and st["3 New St"]["status"]=="ok", {k:v["status"] for k,v in st.items()})
t500={i["tag"]:i for i in st["3 New St"]["items"]}["T-500"]
check("T-500 failed twice -> replace", t500["failCount"]==2 and t500["replace"] is True and st["3 New St"]["counts"]["replace"]==1, t500)

log=open(W+"/server.log").read()
check("still no PHP warnings", not re.search(r"PHP (Warning|Notice|Deprecated|Fatal)", log), re.findall(r"PHP (?:Warning|Notice|Deprecated|Fatal).*", log)[:3])
print(f"\n{len(fails)} failed (all sections)")
