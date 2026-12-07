// ======================================================================
// 30-business.js
// The business side: monthly report, due-work forecast, invoice lines to
// type into Hnry, the paperwork pack, and the weekly backup reminder.
// ======================================================================

// What a job is worth at the published rates (the same maths as the job
// form's estimate): call-out, items by type, parts fitted, fixed RCDs, lights.
function jobInvoiceLines(job, parts) {
  const items = (job.items || []).filter(i => !isUnusedItem(i));
  const counts = {};
  items.forEach(i => { const t = TT_PRICES[i.itemType] !== undefined && i.itemType !== "callOut" ? i.itemType : "standard"; counts[t] = (counts[t] || 0) + 1; });
  const label = {
    standard: "Test and tag - standard items", power_tool: "Test and tag - power tools / heavy equipment",
    three_phase: "Test and tag - 3-phase equipment (up to 32 A)", rcd: "Portable RCD testing", microwave: "Microwave leakage testing",
  };
  const lines = [];
  if (items.length || fixedRcdSummary(job).tested || lightsSummary(job).total) lines.push({ label: "Call-out", qty: 1, price: TT_PRICES.callOut });
  Object.keys(label).forEach(t => { if (counts[t]) lines.push({ label: label[t], qty: counts[t], price: TT_PRICES[t] }); });
  const fr = fixedRcdSummary(job).tested;
  if (fr) lines.push({ label: "Safety switch (RCD) testing", qty: fr, price: fixedRcdTotalPrice(job) / fr });
  const ls = lightsSummary(job); const ln = ls.pass + ls.fail;
  if (ln) lines.push({ label: "Emergency light testing", qty: ln, price: lightsTotalPrice(job) / ln });
  const byPart = {};
  items.forEach(i => { const p = partById(parts || [], i.partId); if (p && !p.consumable) { (byPart[p.id] = byPart[p.id] || { label: "Part: " + p.name, qty: 0, price: Number(p.sell) || 0 }).qty++; } });
  Object.keys(byPart).forEach(k => lines.push(byPart[k]));
  lines.forEach(l => { l.amount = Math.round(l.qty * l.price * 100) / 100; });
  return { lines: lines, total: lines.reduce((s, l) => s + l.amount, 0) };
}

function invoiceText(job, inv) {
  const who = [job.clientCompany, job.clientName].filter(Boolean).join(" - ");
  return [
    "Client: " + who,
    job.clientEmail ? "Email: " + job.clientEmail : "",
    "Reference: " + (job.certNumber || "") + (job.siteAddress ? " - " + job.siteAddress : ""),
    "Date of work: " + formatDisplayDate(job.testDate),
    "",
    inv.lines.map(l => l.label + "\t" + l.qty + " x $" + l.price.toFixed(2) + "\t$" + l.amount.toFixed(2)).join("\n"),
    "",
    "Total: $" + inv.total.toFixed(2) + " (no GST)",
  ].filter((x, i) => x !== "" || i > 2).join("\n");
}

// "Invoice for Hnry": the lines laid out to type (or paste) into a new Hnry
// invoice. Hnry has no import, so each line copies on its own too.
function InvoiceButton({ job }) {
  const e = React.createElement;
  const parts = usePartsCatalogue();
  const [open, setOpen] = useState(false);
  const [copied, setCopied] = useState("");
  const inv = useMemo(() => open ? jobInvoiceLines(job, parts) : null, [open, job, parts]);
  const copy = (text, what) => {
    (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject())
      .then(() => { setCopied(what); setTimeout(() => setCopied(""), 1500); }).catch(() => setCopied("Couldn't copy here"));
  };
  return e(React.Fragment, null,
    e("button", { type: "button", onClick: () => setOpen(true), className: "h-11 px-4 inline-flex items-center gap-2 rounded-lg border border-slate-300 text-slate-700 text-sm font-semibold hover:bg-slate-50" }, "🧾 Invoice for Hnry"),
    open && e("div", { className: "fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center print:hidden", onClick: () => setOpen(false) },
      e("div", { className: "bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl p-5 max-h-[90vh] overflow-y-auto", onClick: ev => ev.stopPropagation() },
        e("h2", { className: "font-bold text-lg text-slate-900" }, "Invoice details for Hnry"),
        e("p", { className: "text-sm text-slate-600 mt-1 mb-3" }, "Start a new invoice in Hnry and copy these across. Tap a line to copy it."),
        e("div", { className: "text-sm text-slate-800 mb-3" },
          e("div", null, e("strong", null, "Client: "), [job.clientCompany, job.clientName].filter(Boolean).join(" - ") || "—"),
          job.clientEmail && e("div", null, e("strong", null, "Email: "), job.clientEmail),
          e("div", null, e("strong", null, "Reference: "), (job.certNumber || "") + (job.siteAddress ? " - " + job.siteAddress : "")),
          e("div", null, e("strong", null, "Date of work: "), formatDisplayDate(job.testDate))),
        e("div", { className: "border border-slate-200 rounded-xl divide-y divide-slate-100" },
          inv.lines.length ? inv.lines.map((l, i) => e("button", { key: i, type: "button", onClick: () => copy(l.label, l.label),
            className: "w-full text-left px-3 py-2.5 flex justify-between gap-3 hover:bg-slate-50" },
            e("span", { className: "text-sm text-slate-800" }, l.label, e("span", { className: "block text-xs text-slate-500" }, l.qty + " × $" + l.price.toFixed(2))),
            e("span", { className: "text-sm font-semibold text-slate-900 whitespace-nowrap" }, "$" + l.amount.toFixed(2))))
            : e("p", { className: "px-3 py-3 text-sm text-slate-500" }, "Nothing to charge yet.")),
        e("div", { className: "flex justify-between font-bold text-slate-900 mt-2 px-1" }, e("span", null, "Total (no GST)"), e("span", null, "$" + inv.total.toFixed(2))),
        e("div", { className: "flex gap-2 mt-4" },
          e("button", { type: "button", onClick: () => copy(invoiceText(job, inv), "all"), className: "flex-1 h-12 rounded-xl bg-blue-600 text-white font-semibold" }, copied === "all" ? "Copied" : "Copy all"),
          e("button", { type: "button", onClick: () => setOpen(false), className: "flex-1 h-12 rounded-xl border border-slate-300 font-semibold text-slate-700" }, "Close")),
        copied && copied !== "all" && e("p", { className: "text-xs text-emerald-700 mt-2" }, /^Couldn/.test(copied) ? copied : "Copied: " + copied))));
}

// ---------------------------------------------------------------------------
// Monthly report, from the jobs in the app.
function customerKey(j) {
  return (String(j.clientEmail || "").trim().toLowerCase()) || (String(j.clientCompany || j.clientName || "").trim().toLowerCase());
}

function monthlyReport(jobs, parts, months) {
  const done = (jobs || []).filter(j => j.testDate && (j.items || []).some(i => !isUnusedItem(i)));
  const firstSeen = {};
  done.slice().sort((a, b) => String(a.testDate).localeCompare(String(b.testDate))).forEach(j => {
    const k = customerKey(j); if (k && !firstSeen[k]) firstSeen[k] = j.testDate.slice(0, 7);
  });
  const out = [];
  const now = new Date();
  for (let m = 0; m < months; m++) {
    const d = new Date(now.getFullYear(), now.getMonth() - m, 1);
    const ym = d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0");
    const js = done.filter(j => j.testDate.slice(0, 7) === ym);
    const row = { ym: ym, label: d.toLocaleDateString("en-AU", { month: "short", year: "numeric" }), jobs: js.length, items: 0, failed: 0, value: 0, newCust: 0, repeatCust: 0 };
    const seen = {};
    js.forEach(j => {
      const items = (j.items || []).filter(i => !isUnusedItem(i));
      row.items += items.length;
      row.failed += items.filter(i => itemStatus(i) === "fail" || i.overallResult === "fail").length;
      row.value += jobInvoiceLines(j, parts).total;
      const k = customerKey(j);
      if (k && !seen[k]) { seen[k] = 1; if (firstSeen[k] === ym) row.newCust++; else row.repeatCust++; }
    });
    out.push(row);
  }
  return out;
}

function BusinessPanel({ jobs, onClose }) {
  const e = React.createElement;
  const parts = usePartsCatalogue();
  const cfg = loadServerConfig();
  const online = !!(cfg.token || cfg.session);
  const [tab, setTab] = useState("report");
  const rows = useMemo(() => monthlyReport(jobs, parts, 12), [jobs, parts]);
  const [due, setDue] = useState(null);
  const [bookings, setBookings] = useState(null);
  React.useEffect(() => {
    if (!online) return;
    remindersCall(cfg, "due", { query: { days: 365 } }).then(d => setDue(d.rows || [])).catch(() => setDue([]));
    remindersCall(cfg, "bookings").then(d => setBookings(d.rows || [])).catch(() => setBookings([]));
  }, []);
  const tabBtn = (k, label) => e("button", { type: "button", onClick: () => setTab(k),
    className: "h-10 px-3 rounded-lg text-sm font-semibold " + (tab === k ? "bg-slate-800 text-white" : "text-slate-600 hover:bg-slate-100") }, label);
  const year = rows.reduce((s, r) => ({ jobs: s.jobs + r.jobs, items: s.items + r.items, value: s.value + r.value }), { jobs: 0, items: 0, value: 0 });

  const forecast = useMemo(() => {
    if (!due) return null;
    const b = [{ label: "Overdue", f: r => r.daysUntil < 0 }, { label: "Next 3 months", f: r => r.daysUntil >= 0 && r.daysUntil <= 91 },
               { label: "3 to 6 months", f: r => r.daysUntil > 91 && r.daysUntil <= 182 }, { label: "6 to 12 months", f: r => r.daysUntil > 182 }];
    return b.map(x => { const rs = due.filter(x.f); return { label: x.label, sites: rs.length, items: rs.reduce((s, r) => s + r.itemCount, 0), value: rs.reduce((s, r) => s + (r.estimate || 0), 0) }; });
  }, [due]);
  const sources = useMemo(() => {
    if (!bookings) return null;
    const since = new Date(Date.now() - 365 * 864e5).toISOString().slice(0, 10);
    const rs = bookings.filter(b => String(b.createdAt).slice(0, 10) >= since);
    const n = s => rs.filter(b => b.source === s).length;
    return { website: n("website"), reminder: n("reminder"), total: rs.length,
             quotes: rs.filter(b => b.quote).length, accepted: rs.filter(b => b.quote && b.quote.status === "accepted").length,
             confirmed: rs.filter(b => b.status === "confirmed").length };
  }, [bookings]);

  const cell = "px-2 py-2 text-right whitespace-nowrap";
  return e("div", { className: "bg-slate-50 border border-slate-200 rounded-2xl p-3 sm:p-4 mb-4" },
    e("div", { className: "flex items-center justify-between mb-2" },
      e("h2", { className: "font-bold text-slate-900 text-lg" }, "Business"),
      e("button", { type: "button", onClick: onClose, className: "h-10 px-3 text-sm font-semibold text-slate-600" }, "Close")),
    e("div", { className: "flex flex-wrap gap-1 mb-3" }, tabBtn("report", "Monthly"), tabBtn("forecast", "Due work"), tabBtn("paperwork", "Paperwork")),
    tab === "report" && e("div", null,
      e("div", { className: "grid grid-cols-3 gap-2 mb-3" },
        [["Jobs (12 mo)", year.jobs], ["Items tested", year.items], ["Work value", "$" + Math.round(year.value).toLocaleString("en-AU")]].map(x =>
          e("div", { key: x[0], className: "bg-white border border-slate-200 rounded-xl p-2.5" },
            e("div", { className: "text-[11px] text-slate-500" }, x[0]), e("div", { className: "text-lg font-bold text-slate-900" }, x[1])))),
      e("div", { className: "overflow-x-auto bg-white border border-slate-200 rounded-xl" },
        e("table", { className: "w-full text-sm" },
          e("thead", null, e("tr", { className: "text-xs text-slate-500 border-b border-slate-200" },
            e("th", { className: "px-2 py-2 text-left" }, "Month"), e("th", { className: cell }, "Jobs"), e("th", { className: cell }, "Items"),
            e("th", { className: cell }, "Failed"), e("th", { className: cell }, "Value"), e("th", { className: cell }, "New / repeat"))),
          e("tbody", null, rows.map(r => e("tr", { key: r.ym, className: "border-b border-slate-100 " + (r.jobs ? "" : "text-slate-400") },
            e("td", { className: "px-2 py-2" }, r.label), e("td", { className: cell }, r.jobs), e("td", { className: cell }, r.items),
            e("td", { className: cell }, r.failed), e("td", { className: cell }, "$" + Math.round(r.value).toLocaleString("en-AU")),
            e("td", { className: cell }, r.jobs ? r.newCust + " / " + r.repeatCust : "")))))),
      e("p", { className: "text-xs text-slate-500 mt-2" }, "Value is the work at your published rates plus parts fitted, not what was paid (that's in Hnry)."),
      sources && e("div", { className: "mt-3 bg-white border border-slate-200 rounded-xl p-3 text-sm text-slate-700" },
        e("div", { className: "font-semibold text-slate-900 mb-1" }, "Bookings in the last 12 months: " + sources.total),
        e("div", null, "From the website: " + sources.website + " · from reminder emails: " + sources.reminder),
        e("div", null, "Quotes sent: " + sources.quotes + " · accepted: " + sources.accepted + " · confirmed bookings: " + sources.confirmed))),
    tab === "forecast" && e("div", null,
      !online ? e("p", { className: "text-sm text-slate-500" }, "Connect to the server to see due work.") :
      !forecast ? e("p", { className: "text-sm text-slate-500" }, "Loading…") :
      e("div", { className: "grid grid-cols-2 gap-2" }, forecast.map(f => e("div", { key: f.label, className: "bg-white border border-slate-200 rounded-xl p-3" },
        e("div", { className: "text-xs text-slate-500" }, f.label),
        e("div", { className: "text-xl font-bold " + (f.label === "Overdue" && f.sites ? "text-red-700" : "text-slate-900") }, "$" + Math.round(f.value).toLocaleString("en-AU")),
        e("div", { className: "text-xs text-slate-600" }, f.sites + " site" + (f.sites === 1 ? "" : "s") + " · " + f.items + " items")))),
      online && e("p", { className: "text-xs text-slate-500 mt-2" }, "Retests coming due, priced like last time at today's rates. Overdue counts sites up to 120 days past due.")),
    tab === "paperwork" && (online ? e(PaperworkPanel) : e("p", { className: "text-sm text-slate-500" }, "Connect to the server to manage the paperwork pack.")));
}

// ---------------------------------------------------------------------------
// Weekly backup reminder: a banner after 7 days, one tap downloads.
const LAST_BACKUP_KEY = "zoltanstudios-last-backup-v1";
function downloadBackupNow(jobs) {
  const data = buildBackup(jobs);
  const json = JSON.stringify(data, null, 2);
  const name = "testtag-backup-" + new Date().toISOString().slice(0, 10) + ".json";
  if (isDesktopShell()) {
    const esc = json.replace(/&/g, "&amp;").replace(/</g, "&lt;");
    openHtmlInWindow("<title>" + name + "</title><div style=\"font:13px/1.5 -apple-system,Segoe UI,Arial,sans-serif;padding:16px\"><p style=\"margin:0 0 10px\"><strong>" + data.counts.jobs + " jobs.</strong> Select all (Ctrl+A), copy, and save into a file named <code>" + name + "</code>.</p><textarea style=\"width:100%;height:70vh;font:12px monospace\">" + esc + "</textarea></div>", name);
  } else {
    downloadSingleFile(json, name, "application/json");
  }
  try { localStorage.setItem(LAST_BACKUP_KEY, new Date().toISOString()); window.dispatchEvent(new Event("zs-backup-done")); } catch (e) {}
}

function BackupBanner({ jobs }) {
  const e = React.createElement;
  const read = () => { try { return localStorage.getItem(LAST_BACKUP_KEY) || ""; } catch (x) { return ""; } };
  const [last, setLast] = useState(read);
  const [snooze, setSnooze] = useState(false);
  React.useEffect(() => {
    const f = () => setLast(read());
    window.addEventListener("zs-backup-done", f);
    return () => window.removeEventListener("zs-backup-done", f);
  }, []);
  const days = last ? Math.floor((Date.now() - Date.parse(last)) / 864e5) : null;
  if (snooze || !(jobs || []).length || (days !== null && days < 7)) return null;
  return e("div", { className: "mb-3 bg-indigo-50 border border-indigo-200 rounded-xl p-3 flex flex-wrap items-center gap-2 justify-between" },
    e("div", { className: "text-sm text-indigo-900" }, e("strong", null, "Backup. "),
      days === null ? "You haven't downloaded a backup on this device yet." : "Last backup " + days + " days ago.",
      " Keeps a copy of every job, photo and setting."),
    e("div", { className: "flex gap-2" },
      e("button", { type: "button", onClick: () => { try { downloadBackupNow(jobs); } catch (x) { alert("Backup failed: " + x.message); } },
        className: "h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-semibold" }, "Download backup"),
      e("button", { type: "button", onClick: () => setSnooze(true), className: "h-10 px-3 text-sm text-indigo-700" }, "Later")));
}
