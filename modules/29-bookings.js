// ======================================================================
// 29-bookings.js
// Booking requests (book.html, from the website or a reminder email):
// confirm a day, turn one into a job in one tap, send a quote the customer
// accepts online, and "while I'm in the area" - other customers due soon
// near that address.
// ======================================================================

const BOOKING_SERVICES = { tags: "Test and tag", rcd: "Safety switches (RCDs)", lights: "Emergency lights", threephase: "3-phase equipment" };
const BOOKING_STATUS = {
  pending: ["New request", "bg-amber-100 text-amber-800"],
  quoted: ["Quote sent", "bg-blue-100 text-blue-800"],
  accepted: ["Quote accepted", "bg-emerald-100 text-emerald-800"],
  confirmed: ["Confirmed", "bg-emerald-600 text-white"],
  declined: ["Declined", "bg-slate-200 text-slate-600"],
};
const TIME_LABEL = { morning: "Morning", afternoon: "Afternoon", any: "Any time" };

function niceDay(ymd) {
  if (!ymd) return "";
  const d = new Date(ymd + "T00:00:00");
  return isNaN(d) ? ymd : d.toLocaleDateString("en-AU", { weekday: "short", day: "numeric", month: "short" });
}
function bkMoney(v) { return "$" + (Number(v) || 0).toFixed(2); }

// Other customers due within 60 days, within 10 km of an address.
function NearbyDue({ site, exclude, compact }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const [st, setSt] = useState(null);     // null | 'loading' | {rows, pending, located} | {error}
  const [forSite, setForSite] = useState("");
  if (!(cfg.token || cfg.session)) return null;
  if (!site || site.trim().length < 6) return compact ? null : e("p", { className: "text-xs text-slate-500" }, "Add the site address to see who else is due nearby.");
  const stale = forSite && forSite !== site;
  const look = () => {
    setSt("loading"); setForSite(site);
    remindersCall(cfg, "nearby", { query: { site: site, days: 60, km: 10, exclude: exclude || "" } })
      .then(d => setSt(d)).catch(err => setSt({ error: err.message }));
  };
  const btn = e("button", { type: "button", onClick: look,
    className: "mt-2 h-10 px-3 inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 text-emerald-800 text-sm font-semibold hover:bg-emerald-50" },
    st === "loading" ? "Looking…" : "📍 Who else is due nearby?");
  if (!st || stale) return btn;
  if (st === "loading") return btn;
  if (st.error) return e("div", null, btn, e("p", { className: "text-xs text-red-600 mt-1" }, st.error));
  return e("div", { className: "mt-2 border border-emerald-200 bg-emerald-50/50 rounded-xl p-3" },
    e("div", { className: "flex items-center justify-between gap-2" },
      e("div", { className: "text-sm font-semibold text-emerald-900" },
        !st.located ? "Couldn't find that suburb on the map." :
        st.rows.length ? st.rows.length + " customer" + (st.rows.length === 1 ? "" : "s") + " due in the next 60 days within 10 km" : "No one else due nearby in the next 60 days."),
      e("button", { type: "button", onClick: () => setSt(null), className: "text-xs text-slate-500 underline" }, "Hide")),
    st.rows.map(r => e("div", { key: r.jobId, className: "mt-2 bg-white border border-slate-200 rounded-lg p-2.5" },
      e("div", { className: "flex justify-between gap-2" },
        e("div", { className: "font-semibold text-sm text-slate-900" }, r.clientCompany || r.clientName || "Customer"),
        e("div", { className: "text-xs font-semibold text-emerald-800 whitespace-nowrap" }, r.km + " km")),
      e("div", { className: "text-xs text-slate-600" }, r.siteAddress),
      e("div", { className: "text-xs text-slate-600 mt-0.5" },
        (r.daysUntil < 0 ? "Overdue since " : "Due ") + niceDay(r.nextTestDate) + " · " + r.itemCount + " items" + (r.estimate ? " · about " + bkMoney(r.estimate) : "") +
        (r.bookedAt ? " · booking requested" : r.remindedAt ? " · reminded" : "")),
      e("div", { className: "flex gap-2 mt-1.5" },
        r.phone && e("a", { href: "tel:" + r.phone.replace(/\s+/g, ""), className: "h-9 px-3 inline-flex items-center rounded-lg border border-slate-300 text-xs font-semibold text-slate-700" }, "📞 Call"),
        r.email && e("a", { href: "mailto:" + r.email + "?subject=" + encodeURIComponent("Test and tag - we're in your area"), className: "h-9 px-3 inline-flex items-center rounded-lg border border-slate-300 text-xs font-semibold text-slate-700" }, "✉ Email")))),
    st.pending > 0 && e("p", { className: "text-xs text-slate-500 mt-2" }, "Still finding " + st.pending + " address" + (st.pending === 1 ? "" : "es") + " on the map. ",
      e("button", { type: "button", onClick: look, className: "underline font-semibold" }, "Check again")),
    e("p", { className: "text-[10px] text-slate-400 mt-2" }, "Suburb locations © OpenStreetMap contributors"));
}

// Lines a new quote starts with, from what the customer asked for.
function quoteStartLines(b) {
  const n = parseInt(String(b.items || "").replace(/[^0-9]/g, ""), 10) || 0;
  const s = b.services && b.services.length ? b.services : ["tags"];
  const lines = [{ label: "Call-out", qty: 1, price: TT_PRICES.callOut || 30 }];
  if (s.indexOf("tags") >= 0) lines.push({ label: "Test and tag - standard items", qty: n || 1, price: TT_PRICES.standard || 5 });
  if (s.indexOf("threephase") >= 0) lines.push({ label: "3-phase equipment (up to 32 A)", qty: 1, price: TT_PRICES.three_phase || 12 });
  if (s.indexOf("rcd") >= 0) lines.push({ label: "Safety switch (RCD) testing", qty: 1, price: 10 });
  if (s.indexOf("lights") >= 0) lines.push({ label: "Emergency light testing", qty: 1, price: 10 });
  return lines;
}

function QuoteEditor({ booking, onSent, onCancel }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const [lines, setLines] = useState(() => quoteStartLines(booking).map((l, i) => Object.assign({ key: i }, l)));
  const [to, setTo] = useState(booking.email || "");
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");
  const total = lines.reduce((s, l) => s + (Number(l.qty) || 0) * (Number(l.price) || 0), 0);
  const set = (k, patch) => setLines(lines.map(l => l.key === k ? Object.assign({}, l, patch) : l));
  const send = () => {
    if (!window.confirm("Email this quote (" + bkMoney(total) + ") to " + to.trim() + "?")) return;
    setBusy(true); setMsg("");
    remindersCall(cfg, "quote_send", { body: {
      bookingId: booking.id, to: to.trim(), name: booking.name, company: booking.company, site: booking.site, note: note,
      lines: lines.map(l => ({ label: l.label, qty: Number(l.qty) || 0, price: Number(l.price) || 0 })) } })
      .then(() => { setMsg("Sent. You'll get an email when they accept."); setTimeout(onSent, 1200); })
      .catch(err => setMsg(err.message)).finally(() => setBusy(false));
  };
  const f = "h-10 rounded-lg border border-slate-300 px-2 text-sm";
  return e("div", { className: "mt-3 border-t border-slate-200 pt-3" },
    e("div", { className: "text-sm font-semibold text-slate-800 mb-2" }, "Quote"),
    lines.map(l => e("div", { key: l.key, className: "grid grid-cols-[1fr_auto_auto_auto] gap-1.5 mb-1.5 items-center" },
      e("input", { className: f + " min-w-0", value: l.label, "aria-label": "Line", onChange: ev => set(l.key, { label: ev.target.value }) }),
      e("input", { className: f + " w-14 text-center", inputMode: "decimal", value: l.qty, "aria-label": "Quantity", onChange: ev => set(l.key, { qty: ev.target.value }) }),
      e("input", { className: f + " w-20 text-right", inputMode: "decimal", value: l.price, "aria-label": "Price each", onChange: ev => set(l.key, { price: ev.target.value }) }),
      e("button", { type: "button", "aria-label": "Remove line", onClick: () => setLines(lines.filter(x => x.key !== l.key)), className: "w-9 h-10 text-slate-400 hover:text-red-600" }, "✕"))),
    e("button", { type: "button", onClick: () => setLines(lines.concat([{ key: Date.now(), label: "", qty: 1, price: "" }])), className: "text-sm font-semibold text-blue-700 underline" }, "+ Add a line"),
    e("div", { className: "text-right font-bold text-slate-900 mt-1" }, "Total " + bkMoney(total), e("span", { className: "font-normal text-xs text-slate-500" }, " (no GST)")),
    e("label", { className: "block text-xs font-semibold text-slate-600 mt-2 mb-1" }, "Send to"),
    e("input", { type: "email", inputMode: "email", className: f + " w-full", value: to, onChange: ev => setTo(ev.target.value) }),
    e("label", { className: "block text-xs font-semibold text-slate-600 mt-2 mb-1" }, "Note (optional)"),
    e("textarea", { className: "w-full min-h-[60px] p-2 rounded-lg border border-slate-300 text-sm", value: note, onChange: ev => setNote(ev.target.value), placeholder: "e.g. Happy to do it on the 12th." }),
    e("div", { className: "flex gap-2 mt-2" },
      e("button", { type: "button", onClick: send, disabled: busy || !REMINDER_EMAIL_RE.test(to.trim()) || total <= 0,
        className: "h-11 px-4 rounded-xl bg-blue-600 text-white text-sm font-semibold disabled:opacity-40" }, busy ? "Sending…" : "Email quote"),
      e("button", { type: "button", onClick: onCancel, className: "h-11 px-3 rounded-xl text-sm font-semibold text-slate-500" }, "Cancel")),
    msg && e("p", { className: "text-sm mt-2 " + (/^Sent/.test(msg) ? "text-emerald-700" : "text-red-600") }, msg));
}

// A new job from a booking: the customer and site, and when it came from a
// reminder, the items from their last visit (identity only, no readings).
function jobPrefillFromBooking(b, jobs) {
  const last = b.lastJobId ? (jobs || []).find(j => j.serverId === b.lastJobId || j.id === b.lastJobId) : null;
  const pre = {
    id: uuid(),
    clientName: (last && last.clientName) || b.name || "",
    clientCompany: (last && last.clientCompany) || b.company || "",
    clientEmail: b.email || (last && last.clientEmail) || "",
    clientPhone: b.phone || (last && last.clientPhone) || "",
    siteAddress: b.site || (last && last.siteAddress) || "",
    testDate: b.date || new Date().toISOString().slice(0, 10),
    bookingId: b.id,
  };
  if (last) {
    ["clientId", "environment", "retestMonths", "siteMode"].forEach(k => { if (last[k] !== undefined && last[k] !== "") pre[k] = last[k]; });
    const items = (last.items || []).filter(it => !isUnusedItem(it)).map(itemFromHistory);
    if (items.length) pre.items = items;
  }
  return pre;
}

function BookingCard({ b, jobs, onChanged, onCreateJob }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const [mode, setMode] = useState("");      // '' | confirm | decline | quote
  const [date, setDate] = useState(b.date);
  const [time, setTime] = useState(b.time || "any");
  const [at, setAt] = useState("");
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");
  const st = BOOKING_STATUS[b.status] || BOOKING_STATUS.pending;
  const open = ["pending", "quoted", "accepted"].indexOf(b.status) >= 0;
  const setStatus = (status) => {
    setBusy(true); setMsg("");
    remindersCall(cfg, "booking_set", { body: { id: b.id, status: status, date: date, time: time, at: at, message: note } })
      .then(d => { setMode(""); onChanged(); setMsg(d.emailed ? "Done - " + (b.email || "they") + " has been emailed." : "Done."); })
      .catch(err => setMsg(err.message)).finally(() => setBusy(false));
  };
  const makeJob = () => {
    const pre = jobPrefillFromBooking(b, jobs);
    remindersCall(cfg, "booking_set", { body: { id: b.id, jobId: pre.id } }).catch(() => {}).finally(() => onCreateJob(pre));
  };
  const existing = b.newJobId && (jobs || []).find(j => j.id === b.newJobId || j.serverId === b.newJobId);
  const btn = "h-11 px-3 rounded-xl text-sm font-semibold ";
  return e("div", { className: "bg-white border border-slate-200 rounded-xl p-3" },
    e("div", { className: "flex items-start justify-between gap-2" },
      e("div", { className: "min-w-0" },
        e("div", { className: "font-semibold text-slate-900" }, b.company || b.name),
        b.company && e("div", { className: "text-xs text-slate-500" }, b.name)),
      e("span", { className: "text-[11px] font-semibold px-2 py-1 rounded-full whitespace-nowrap " + st[1] }, st[0])),
    e("div", { className: "text-sm text-slate-700 mt-1" }, b.site),
    e("div", { className: "text-sm text-slate-700" }, "📅 " + niceDay(b.date) + " · " + (TIME_LABEL[b.time] || "Any time")),
    e("div", { className: "text-xs text-slate-500 mt-1" },
      [b.source === "reminder" ? "From a reminder" + (b.lastCert ? " (last job " + b.lastCert + ")" : "") : "From the website",
       b.services.length ? b.services.map(s => BOOKING_SERVICES[s] || s).join(", ") : "",
       b.items ? "about " + b.items + " items" : ""].filter(Boolean).join(" · ")),
    b.notes && e("div", { className: "text-xs text-slate-600 mt-1 italic" }, "“" + b.notes + "”"),
    b.quote && e("div", { className: "text-xs text-slate-600 mt-1" }, "Quote " + bkMoney(b.quote.total) + ": " + b.quote.status),
    e("div", { className: "flex flex-wrap gap-2 mt-2" },
      b.phone && e("a", { href: "tel:" + b.phone.replace(/\s+/g, ""), className: btn + "border border-slate-300 text-slate-700 inline-flex items-center" }, "📞 " + b.phone),
      b.email && e("a", { href: "mailto:" + b.email, className: btn + "border border-slate-300 text-slate-700 inline-flex items-center" }, "✉ Email")),
    e(NearbyDue, { site: b.site, exclude: b.lastJobId }),
    e("div", { className: "flex flex-wrap gap-2 mt-3" },
      existing ? e("button", { type: "button", onClick: () => onCreateJob(null, existing.id), className: btn + "bg-slate-800 text-white" }, "Open job " + (existing.certNumber || "")) :
        b.status !== "declined" && e("button", { type: "button", onClick: makeJob, className: btn + "bg-slate-800 text-white" }, "➕ Create job"),
      open && e("button", { type: "button", onClick: () => setMode(mode === "confirm" ? "" : "confirm"), className: btn + "bg-emerald-600 text-white" }, "✔ Confirm day"),
      open && b.status !== "accepted" && e("button", { type: "button", onClick: () => setMode(mode === "quote" ? "" : "quote"), className: btn + "border border-blue-300 text-blue-700" }, "Quote"),
      open && e("button", { type: "button", onClick: () => setMode(mode === "decline" ? "" : "decline"), className: btn + "text-slate-500" }, "Decline")),
    mode === "confirm" && e("div", { className: "mt-3 border-t border-slate-200 pt-3 grid grid-cols-2 gap-2" },
      e("label", { className: "text-xs font-semibold text-slate-600" }, "Day", e("input", { type: "date", value: date, onChange: ev => setDate(ev.target.value), className: inputCls + " mt-1 h-11" })),
      e("label", { className: "text-xs font-semibold text-slate-600" }, "Time", e("select", { value: time, onChange: ev => setTime(ev.target.value), className: inputCls + " mt-1 h-11" },
        e("option", { value: "morning" }, "Morning"), e("option", { value: "afternoon" }, "Afternoon"), e("option", { value: "any" }, "During the day"))),
      e("label", { className: "text-xs font-semibold text-slate-600 col-span-2" }, "Exact time (optional)", e("input", { type: "time", value: at, onChange: ev => setAt(ev.target.value), className: inputCls + " mt-1 h-11" })),
      e("label", { className: "text-xs font-semibold text-slate-600 col-span-2" }, "Message (optional)", e("textarea", { value: note, onChange: ev => setNote(ev.target.value), className: inputCls + " mt-1", rows: 2, placeholder: "e.g. I'll call 30 minutes before." })),
      e("button", { type: "button", disabled: busy || !date, onClick: () => setStatus("confirmed"), className: btn + "bg-emerald-600 text-white col-span-2" },
        busy ? "Saving…" : b.email ? "Confirm and email " + b.email : "Confirm")),
    mode === "decline" && e("div", { className: "mt-3 border-t border-slate-200 pt-3" },
      e("textarea", { value: note, onChange: ev => setNote(ev.target.value), className: inputCls, rows: 2, placeholder: "Optional message, e.g. Could you do the following Tuesday?" }),
      e("button", { type: "button", disabled: busy, onClick: () => setStatus("declined"), className: btn + "border border-red-300 text-red-700 mt-2" }, b.email ? "Decline and email" : "Decline")),
    mode === "quote" && e(QuoteEditor, { booking: b, onSent: () => { setMode(""); onChanged(); }, onCancel: () => setMode("") }),
    msg && e("p", { className: "text-sm mt-2 " + (/^Done/.test(msg) ? "text-emerald-700" : "text-red-600") }, msg));
}

function BookingsPanel({ jobs, onClose, onCreateJob, onCount }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const [rows, setRows] = useState(null);
  const [err, setErr] = useState("");
  const [showOld, setShowOld] = useState(false);
  const load = () => remindersCall(cfg, "bookings").then(d => { setRows(d.rows || []); setErr(""); }).catch(x => { setErr(x.message); setRows([]); });
  React.useEffect(() => { load(); }, []);
  const today = new Date().toISOString().slice(0, 10);
  const active = (rows || []).filter(b => ["pending", "quoted", "accepted"].indexOf(b.status) >= 0 || (b.status === "confirmed" && b.date >= today));
  React.useEffect(() => { if (rows && onCount) onCount(active.filter(b => b.status !== "confirmed").length); }, [rows]);
  const old = (rows || []).filter(b => active.indexOf(b) < 0);
  return e("div", { className: "bg-slate-50 border border-slate-200 rounded-2xl p-3 sm:p-4 mb-4" },
    e("div", { className: "flex items-center justify-between mb-3" },
      e("h2", { className: "font-bold text-slate-900 text-lg" }, "Bookings"),
      e("button", { type: "button", onClick: onClose, className: "h-10 px-3 text-sm font-semibold text-slate-600" }, "Close")),
    rows === null && e("p", { className: "text-sm text-slate-500" }, "Loading…"),
    err && e("p", { className: "text-sm text-red-600" }, err),
    rows && !active.length && !err && e("p", { className: "text-sm text-slate-500" }, "No open booking requests. Customers book at zoltanstudios.au/book.html."),
    e("div", { className: "flex flex-col gap-3" }, active.map(b => e(BookingCard, { key: b.id, b: b, jobs: jobs, onChanged: load, onCreateJob: onCreateJob }))),
    old.length > 0 && e("button", { type: "button", onClick: () => setShowOld(!showOld), className: "mt-3 text-sm font-semibold text-slate-600 underline" },
      (showOld ? "Hide" : "Show") + " past bookings (" + old.length + ")"),
    showOld && e("div", { className: "flex flex-col gap-3 mt-3" }, old.map(b => e(BookingCard, { key: b.id, b: b, jobs: jobs, onChanged: load, onCreateJob: onCreateJob }))));
}
