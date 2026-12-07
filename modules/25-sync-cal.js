// ======================================================================
// 25-sync-cal.js
// Upload status (jobs not on the server yet), tester calibration banner,
// and adding several identical items at once
// ======================================================================

// ---------------------------------------------------------------------------
// Upload status
// ---------------------------------------------------------------------------
// A save that couldn't reach the server used to say "it will retry next time
// you save" - and nothing else. Every save now marks the job as not uploaded
// until pushJobToServer succeeds, the job list shows how many are waiting,
// and they go up by themselves when the app opens or the signal comes back.

const UNSYNCED_KEY = "zoltanstudios-unsynced-v1";

function unsyncedMap() {
  try { return JSON.parse(window.localStorage.getItem(UNSYNCED_KEY) || "{}") || {}; } catch (e) { return {}; }
}
function saveUnsyncedMap(m) {
  try { window.localStorage.setItem(UNSYNCED_KEY, JSON.stringify(m)); } catch (e) {}
  try { window.dispatchEvent(new Event("zs-sync-changed")); } catch (e) {}
}
function markUnsynced(id) {
  if (!id) return;
  const m = unsyncedMap();
  m[id] = Date.now();
  saveUnsyncedMap(m);
}
function clearUnsynced(id) {
  const m = unsyncedMap();
  if (!(id in m)) return;
  delete m[id];
  saveUnsyncedMap(m);
}
function serverConfigured(cfg) {
  return !!(cfg && cfg.url && (cfg.token || cfg.session));
}

// Jobs still waiting (only ones that still exist) + deletes waiting.
function syncBacklog(jobs) {
  const m = unsyncedMap();
  const ids = Object.keys(m).filter(id => (jobs || []).some(j => j.id === id));
  let deletes = 0;
  try { deletes = loadPendingDeletes().length; } catch (e) {}
  return { jobIds: ids, deletes: deletes, total: ids.length + deletes };
}

async function uploadBacklog(jobs, cfg) {
  const b = syncBacklog(jobs);
  let ok = 0, fail = 0, lastError = "";
  for (const id of b.jobIds) {
    const job = jobs.find(j => j.id === id);
    if (!job) { clearUnsynced(id); continue; }
    try { await pushJobToServer(job, cfg); ok++; }
    catch (e) { fail++; lastError = (e && e.message) || String(e); }
  }
  if (b.deletes) {
    try { await flushPendingDeletes(cfg); } catch (e) { lastError = lastError || (e && e.message) || String(e); }
  }
  // Tidy ids of jobs that no longer exist.
  const m = unsyncedMap();
  let changed = false;
  Object.keys(m).forEach(id => { if (!jobs.some(j => j.id === id)) { delete m[id]; changed = true; } });
  if (changed) saveUnsyncedMap(m);
  return { ok: ok, fail: fail, lastError: lastError };
}

function SyncStatusChip({ jobs }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const [, force] = useState(0);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState("");
  const tried = React.useRef(false);

  const run = async (quiet) => {
    if (busy) return;
    setBusy(true); if (!quiet) setMsg("");
    try {
      const r = await uploadBacklog(jobs, cfg);
      if (!quiet || r.fail) setMsg(r.fail ? "Couldn’t upload " + r.fail + (r.lastError ? ": " + r.lastError : "") : "All uploaded");
    } finally {
      setBusy(false); force(x => x + 1);
    }
  };

  React.useEffect(() => {
    const onChange = () => force(x => x + 1);
    const onOnline = () => { if (syncBacklog(jobs).total) run(true); };
    window.addEventListener("zs-sync-changed", onChange);
    window.addEventListener("online", onOnline);
    return () => { window.removeEventListener("zs-sync-changed", onChange); window.removeEventListener("online", onOnline); };
  }, [jobs]);

  // Try once by itself when the list opens with something waiting.
  React.useEffect(() => {
    if (tried.current || !serverConfigured(cfg)) return;
    tried.current = true;
    if (syncBacklog(jobs).total && (typeof navigator === "undefined" || navigator.onLine !== false)) run(true);
  }, [jobs]);

  if (!serverConfigured(cfg)) return null;
  const b = syncBacklog(jobs);
  if (!b.total) {
    return e("span", { className: "inline-flex items-center gap-1 text-xs font-semibold text-emerald-700 px-2 py-1" },
      "✓ All uploaded", msg && msg !== "All uploaded" ? e("span", { className: "text-red-600 font-normal ml-1" }, msg) : null);
  }
  const label = (b.jobIds.length ? b.jobIds.length + (b.jobIds.length === 1 ? " job" : " jobs") : "") +
    (b.jobIds.length && b.deletes ? " + " : "") + (b.deletes ? b.deletes + (b.deletes === 1 ? " delete" : " deletes") : "");
  return e("div", { className: "flex flex-wrap items-center gap-2" },
    e("button", {
      type: "button", onClick: () => run(false), disabled: busy,
      className: "h-9 px-3 rounded-full text-xs font-semibold border border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100 disabled:opacity-60"
    }, busy ? "Uploading…" : "↻ " + label + " not uploaded – upload now"),
    msg && e("span", { className: "text-xs " + (msg === "All uploaded" ? "text-emerald-700" : "text-red-600") }, msg));
}

// ---------------------------------------------------------------------------
// Tester calibration
// ---------------------------------------------------------------------------
// Certificates are blocked once the tester's calibration is over 12 months
// old (jobReadiness). This says so 30 days ahead, on the job list.

function localTodayISO() {
  const d = new Date();
  return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
}

function calibrationNotice() {
  const t = loadTesterSettings() || {};
  const name = t.testEquipment || "Your tester";
  const cal = t.testEquipmentCalibrationDate;
  if (!cal) return { tone: "info", text: "Add your tester’s calibration date in Tester Defaults so the app can remind you before it runs out." };
  const due = addMonths(cal, 12);
  if (!due) return null;
  const today = localTodayISO();
  const days = Math.round((new Date(due + "T00:00:00") - new Date(today + "T00:00:00")) / 86400000);
  if (days < 0) return { tone: "bad", text: name + " calibration ran out on " + formatDisplayDate(due) + ". Certificates are blocked until it’s recalibrated and the new date is in Tester Defaults." };
  if (days <= 30) return { tone: "warn", text: name + " calibration is due " + (days === 0 ? "today" : "in " + days + (days === 1 ? " day" : " days")) + " (" + formatDisplayDate(due) + "). Book it in before certificates are blocked." };
  return null;
}

function CalibrationBanner() {
  const n = calibrationNotice();
  if (!n) return null;
  const cls = n.tone === "bad" ? "bg-red-50 border-red-200 text-red-800" : n.tone === "warn" ? "bg-amber-50 border-amber-200 text-amber-900" : "bg-slate-50 border-slate-200 text-slate-600";
  return React.createElement("div", { className: "border rounded-xl p-3 mb-4 text-sm " + cls, role: n.tone === "info" ? undefined : "alert" },
    React.createElement("strong", null, n.tone === "info" ? "Calibration date missing. " : "Calibration. "), n.text);
}

// ---------------------------------------------------------------------------
// Several identical items at once
// ---------------------------------------------------------------------------
// `template` is the item to copy (its description, class, type, make/model,
// location...) or null for blank items with carry-forward. Readings and
// checks are never copied. Tags continue the job's sequence.

function itemsFromTemplate(job, template, count) {
  const out = [];
  let j = job;
  for (let i = 0; i < count; i++) {
    const prev = (j.items && j.items.length) ? j.items[j.items.length - 1] : null;
    const base = blankItem();
    const copy = template ? {
      description: template.description || "",
      equipmentClass: template.equipmentClass || "I",
      itemType: template.itemType || "standard",
      makeModel: template.makeModel || "",
      location: template.location || "",
      insulationTestVoltage: template.insulationTestVoltage || "500",
      cordLength: template.cordLength || "",
    } : carryForwardFrom(prev);
    const item = Object.assign({}, base, copy, j.autoTag !== false ? { assetId: nextTagFor(j) } : {}, { id: base.id });
    item.overallResult = suggestResult(item);
    out.push(item);
    j = Object.assign({}, j, { items: (j.items || []).concat([item]) });
  }
  return out;
}
