// ======================================================================
// 27-failed-items.js
// Every item that failed (and hasn't passed since), with repair quotes
// ======================================================================
//
// One list across all jobs: items whose latest record is a fail. An item
// counts as fixed once a later job has the same tag (or QR id) at the same
// site passing. From a customer's group, "Quote repairs" builds a quote: each
// item's part (sell price from the parts list) + the labour Ben types, sent
// by email through api/reminders.php or copied as text.

function failedItemGroups(jobs) {
  const latest = {};   // key -> { item, job }
  const fails = {};    // key -> how many visits it failed on (replace-it advice)
  const siteOf = j => String(j.siteAddress || "").trim().toLowerCase().replace(/\s+/g, " ");
  (jobs || []).forEach(job => {
    (job.items || []).forEach(it => {
      if (isUnusedItem(it)) return;
      const id = normTag(it.assetId) || normTag(it.qrId);   // the label first: old jobs re-issued QR ids
      if (!id) return;
      const key = siteOf(job) + "|" + id;
      if (itemStatus(it) === "fail" || it.overallResult === "fail") fails[key] = (fails[key] || 0) + 1;
      const prev = latest[key];
      if (!prev || String(job.testDate || "") > String(prev.job.testDate || "")) latest[key] = { item: it, job: job };
    });
    // Untagged failed items can't be matched later: list them from their own job.
    (job.items || []).forEach(it => {
      if (isUnusedItem(it) || normTag(it.qrId) || normTag(it.assetId)) return;
      latest["job:" + job.id + ":" + it.id] = { item: it, job: job };
    });
  });
  const groups = {};
  Object.keys(latest).forEach(k => {
    const { item, job } = latest[k];
    const failed = itemStatus(item) === "fail" || item.overallResult === "fail" || item.removedFromService;
    if (!failed) return;
    const g = (groups[job.id] = groups[job.id] || { job: job, items: [], failCounts: {} });
    g.items.push(item);
    g.failCounts[item.id] = fails[k] || 1;
  });
  return Object.keys(groups).map(k => groups[k])
    .sort((a, b) => String(b.job.testDate || "").localeCompare(String(a.job.testDate || "")));
}

function suggestedPartFor(item, parts) {
  if (item.partId) return item.partId;
  const want = (item.repairType || "").toLowerCase();
  if (!want) return "";
  const amps = String(item.plugRating || "");
  const match = fittableParts(parts).find(p => {
    const n = String(p.name || "").toLowerCase();
    return n.indexOf(want) >= 0 && (!amps || n.indexOf(amps) >= 0);
  }) || fittableParts(parts).find(p => String(p.name || "").toLowerCase().indexOf(want) >= 0);
  return match ? match.id : "";
}

function RepairQuoteEditor({ group, parts, onDone }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const job = group.job;
  const [lines, setLines] = useState(() => group.items.map(it => ({
    id: it.id, include: true, tag: it.assetId || "", description: it.description || "Item",
    fault: it.faultDescription || "", partId: suggestedPartFor(it, parts), labour: "",
  })));
  const [to, setTo] = useState(job.clientEmail || "");
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");

  const priced = lines.filter(l => l.include).map(l => {
    const p = partById(parts, l.partId);
    return Object.assign({}, l, { part: p ? p.name : "", partPrice: p ? Number(p.sell) || 0 : 0, labourNum: Math.max(0, Number(l.labour) || 0) });
  });
  const total = priced.reduce((s, l) => s + l.partPrice + l.labourNum, 0);
  // Photos taken on the ticked items go with the quote (up to 6).
  const quotePhotos = [];
  priced.forEach(l => (job.attachments || []).forEach(a => {
    if (a.itemId === l.id && a.kind !== "signature" && /^data:image\/jpeg/.test(a.dataUrl || "") && quotePhotos.length < 6)
      quotePhotos.push({ name: (l.tag || l.description || "item"), dataUrl: a.dataUrl });
  }));
  const set = (id, patch) => setLines(lines.map(l => l.id === id ? Object.assign({}, l, patch) : l));

  const asText = () => {
    const rows = priced.map(l => "- " + l.description + (l.tag ? " (" + l.tag + ")" : "") + (l.fault ? " - fault: " + l.fault : "") +
      "\n  " + (l.part ? l.part + " $" + l.partPrice.toFixed(2) : "No part") + (l.labourNum ? " + labour $" + l.labourNum.toFixed(2) : "") +
      " = $" + (l.partPrice + l.labourNum).toFixed(2));
    return "Repair quote - ZoltanStudios\n" + (job.siteAddress ? "Site: " + job.siteAddress + "\n" : "") +
      "These items failed testing on " + formatDisplayDate(job.testDate) + " and are tagged out of service:\n\n" + rows.join("\n") +
      "\n\nTotal: $" + total.toFixed(2) + " (no GST). Each repaired item is retested and retagged." + (note.trim() ? "\n\n" + note.trim() : "");
  };

  const send = async () => {
    if (!priced.length) { setMsg("Tick at least one item."); return; }
    if (!window.confirm("Email this repair quote ($" + total.toFixed(2) + ") to " + to.trim() + "?")) return;
    setBusy(true); setMsg("");
    try {
      await remindersCall(cfg, "repair_quote", { body: {
        jobId: job.serverId || job.id, to: to.trim(), note: note,
        lines: priced.map(l => ({ tag: l.tag, description: l.description, fault: l.fault, part: l.part, partPrice: l.partPrice, labour: l.labourNum })),
        photos: quotePhotos,
      } });
      setMsg("Sent to " + to.trim());
      setTimeout(onDone, 1200);
    } catch (err) {
      setMsg(err.message || String(err));
    }
    setBusy(false);
  };
  const copy = async () => {
    try { await navigator.clipboard.writeText(asText()); setMsg("Copied - paste it into a message or email."); }
    catch (err) { setMsg("Couldn't copy on this device."); }
  };

  const fieldCls = "h-10 px-2 rounded-lg border border-slate-300 text-sm bg-white";
  return e("div", { className: "mt-3 bg-slate-50 border border-slate-200 rounded-xl p-3" },
    lines.map(l => {
      const p = partById(parts, l.partId);
      const sub = (l.include ? (p ? Number(p.sell) || 0 : 0) + Math.max(0, Number(l.labour) || 0) : 0);
      return e("div", { key: l.id, className: "py-2 border-b border-slate-200 last:border-0" },
        e("label", { className: "flex items-start gap-2" },
          e("input", { type: "checkbox", className: "w-5 h-5 mt-0.5", checked: l.include, onChange: ev => set(l.id, { include: ev.target.checked }) }),
          e("span", { className: "text-sm" }, e("strong", null, l.description), l.tag ? " (" + l.tag + ")" : "",
            l.fault ? e("span", { className: "block text-xs text-red-700" }, "Fault: " + l.fault) : null)),
        l.include && e("div", { className: "grid grid-cols-[1fr_auto] gap-2 mt-2 ml-7" },
          e("select", { className: fieldCls, value: l.partId, onChange: ev => set(l.id, { partId: ev.target.value }) },
            e("option", { value: "" }, "No part"),
            fittableParts(parts).map(pp => e("option", { key: pp.id, value: pp.id }, pp.name + " — $" + Number(pp.sell).toFixed(2)))),
          e("input", { className: fieldCls + " w-28", inputMode: "decimal", placeholder: "Labour $", value: l.labour, onChange: ev => set(l.id, { labour: ev.target.value }) }),
          e("div", { className: "col-span-2 text-right text-xs text-slate-600" }, "$" + sub.toFixed(2))));
    }),
    e("div", { className: "text-right font-bold text-slate-800 mt-2" }, "Total $" + total.toFixed(2), e("span", { className: "font-normal text-xs text-slate-500" }, " (no GST)")),
    e("label", { className: "block text-xs font-semibold text-slate-600 mt-3 mb-1" }, "Send to"),
    e("input", { type: "email", inputMode: "email", className: fieldCls + " w-full", value: to, onChange: ev => setTo(ev.target.value), placeholder: "customer@email" }),
    e("label", { className: "block text-xs font-semibold text-slate-600 mt-3 mb-1" }, "Note (optional)"),
    e("textarea", { className: "w-full min-h-[64px] p-2 rounded-lg border border-slate-300 text-sm", value: note, onChange: ev => setNote(ev.target.value), placeholder: "e.g. Can do these on the day of your next test." }),
    quotePhotos.length > 0 && e("div", { className: "flex items-center gap-2 mt-3 text-xs text-slate-600" },
      quotePhotos.slice(0, 4).map((p, i) => e("img", { key: i, src: p.dataUrl, alt: "", className: "w-10 h-10 object-cover rounded border border-slate-200" })),
      quotePhotos.length + " photo" + (quotePhotos.length === 1 ? "" : "s") + " will be attached"),
    e("div", { className: "flex flex-wrap gap-2 mt-3" },
      e("button", { type: "button", onClick: send, disabled: busy || !REMINDER_EMAIL_RE.test(to.trim()),
        className: "h-11 px-4 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold disabled:opacity-40" }, busy ? "Sending…" : "Email quote"),
      e("button", { type: "button", onClick: copy, className: "h-11 px-4 rounded-xl border border-slate-300 text-sm font-semibold text-slate-700" }, "Copy as text"),
      e("button", { type: "button", onClick: onDone, className: "h-11 px-3 rounded-xl text-sm font-semibold text-slate-500" }, "Cancel")),
    msg && e("p", { className: "text-sm mt-2 " + (/^Sent|^Copied/.test(msg) ? "text-emerald-700" : "text-red-700") }, msg));
}

function FailedItemsPanel({ jobs, onClose }) {
  const e = React.createElement;
  const parts = usePartsCatalogue();
  const groups = useMemo(() => failedItemGroups(jobs), [jobs]);
  const [quoting, setQuoting] = useState(null);
  const count = groups.reduce((s, g) => s + g.items.length, 0);
  return e("div", { className: "bg-white border-2 border-red-200 rounded-xl p-4 md:p-5 mb-5" },
    e("div", { className: "flex items-start justify-between gap-3" },
      e("div", null,
        e("h2", { className: "text-lg font-bold text-slate-800" }, "Failed items (" + count + ")"),
        e("p", { className: "text-xs text-slate-500 mt-0.5" }, "Items whose latest test was a fail. They drop off once the same tag passes at that site.")),
      e("button", { type: "button", onClick: onClose, className: "shrink-0 h-9 px-3 rounded-lg text-sm font-semibold text-slate-500 hover:bg-slate-100" }, "Close")),
    count === 0 && e("p", { className: "py-6 text-center text-sm text-slate-500" }, "No failed items. 👍"),
    groups.map(g => e("div", { key: g.job.id, className: "mt-4 border border-slate-200 rounded-xl p-3" },
      e("div", { className: "flex flex-wrap items-start justify-between gap-2" },
        e("div", null,
          e("div", { className: "font-semibold text-slate-800" }, g.job.clientCompany || g.job.clientName || "No name"),
          e("div", { className: "text-xs text-slate-500" }, [g.job.siteAddress, formatDisplayDate(g.job.testDate), g.job.certNumber].filter(Boolean).join(" · "))),
        quoting !== g.job.id && e("button", { type: "button", onClick: () => setQuoting(g.job.id),
          className: "h-9 px-3 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold" }, "Quote repairs")),
      g.items.map(it => e("div", { key: it.id, className: "flex items-start gap-2 mt-2 text-sm" },
        e("span", { className: "font-mono font-bold text-slate-700 w-16 shrink-0" }, it.assetId || "—"),
        e("div", { className: "flex-1 min-w-0" },
          e("div", { className: "text-slate-800" }, it.description || "No description"),
          (it.faultDescription || it.removedFromService) && e("div", { className: "text-xs text-red-700" },
            [it.faultDescription && "Fault: " + it.faultDescription, it.removedFromService && "Removed from service"].filter(Boolean).join(" · ")),
          (g.failCounts || {})[it.id] >= 2 && e("div", { className: "text-xs font-semibold text-amber-800" },
            "Failed " + g.failCounts[it.id] + " times - suggest replacing rather than repairing")))),
      quoting === g.job.id && e(RepairQuoteEditor, { group: g, parts: parts, onDone: () => setQuoting(null) }))));
}
