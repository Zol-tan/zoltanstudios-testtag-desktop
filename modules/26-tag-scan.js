// ======================================================================
// 26-tag-scan.js
// Find a tag from an earlier job (typed or scanned) and add it to this job
// ======================================================================
//
// On a retest, scan (or type) the tag on the item. Every job on this device
// is searched - the hosted app pulls them all from the server - and the
// latest record of that tag comes up with what it is and how it tested last
// time. "Add to this job" brings over what the item IS (description, class,
// pricing type, make/model, serial, location, cord length, QR id, same tag)
// but none of the readings or checks: those are for today.
//
// Camera: the browser's own BarcodeDetector where there is one (Android
// Chrome: QR and most barcodes); otherwise jsQR (QR codes only), loaded the
// first time the camera is opened.

const JSQR_FILE = "jsQR.min.js";

function normTag(s) {
  return String(s || "").trim().toLowerCase().replace(/\s+/g, "");
}

// What a scanned code means: a verify link (?id=T-001 / ?qr=...), else the text itself.
function tagFromScan(text) {
  const raw = String(text || "").trim();
  try {
    const u = new URL(raw);
    const p = u.searchParams;
    return p.get("id") || p.get("tag") || p.get("qr") || p.get("q") || raw;
  } catch (e) {
    return raw;
  }
}

// All earlier records of tags matching `q` (exact first, then starts-with),
// newest first, one entry per tag/QR id. Skips the job being edited.
function findTagHistory(jobs, q, currentJobId) {
  const n = normTag(q);
  if (!n) return [];
  const hits = [];
  (jobs || []).forEach(job => {
    if (job.id === currentJobId) return;
    (job.items || []).forEach(it => {
      const tag = normTag(it.assetId), qr = normTag(it.qrId);
      const exact = tag === n || (qr && qr === n);
      const starts = !exact && n.length >= 2 && (tag.indexOf(n) === 0 || (qr && qr.indexOf(n) === 0));
      if (exact || starts) hits.push({ item: it, job: job, exact: exact });
    });
  });
  hits.sort((a, b) => (b.exact - a.exact) || String(b.job.testDate || "").localeCompare(String(a.job.testDate || "")));
  const seen = {}, out = [];
  hits.forEach(h => {
    const key = normTag(h.item.assetId) || normTag(h.item.qrId);
    if (seen[key]) { seen[key].times++; return; }
    seen[key] = h; h.times = 1; out.push(h);
  });
  return out.slice(0, 12);
}

// A new item for today from an earlier record of the same physical item.
function itemFromHistory(prev) {
  const base = blankItem();
  const item = Object.assign({}, base, {
    assetId: prev.assetId || "",
    _tagManual: true,
    qrId: prev.qrId || base.qrId,
    description: prev.description || "",
    equipmentClass: prev.equipmentClass || "I",
    itemType: prev.itemType || "standard",
    makeModel: prev.makeModel || "",
    serialNumber: prev.serialNumber || "",
    location: prev.location || "",
    cordLength: prev.cordLength || "",
    insulationTestVoltage: prev.insulationTestVoltage || "500",
    id: base.id,
  });
  item.overallResult = suggestResult(item);
  return item;
}

function ensureJsQR() {
  if (typeof window.jsQR === "function") return Promise.resolve();
  return loadScriptOnce(JSQR_FILE).then(() => {
    if (typeof window.jsQR !== "function") throw new Error("The QR reader didn't load.");
  });
}

function TagScanModal({ jobs, job, onAdd, onClose }) {
  const e = React.createElement;
  const [q, setQ] = useState("");
  const [camOn, setCamOn] = useState(false);
  const [camMsg, setCamMsg] = useState("");
  const videoRef = React.useRef(null);
  const streamRef = React.useRef(null);
  const loopRef = React.useRef(0);
  const inputRef = React.useRef(null);

  const stopCam = () => {
    cancelAnimationFrame(loopRef.current);
    loopRef.current = 0;
    if (streamRef.current) { streamRef.current.getTracks().forEach(t => t.stop()); streamRef.current = null; }
    setCamOn(false);
  };
  React.useEffect(() => () => stopCam(), []);
  React.useEffect(() => { if (!camOn && inputRef.current) inputRef.current.focus(); }, []);

  const found = (text) => {
    const tag = tagFromScan(text);
    stopCam();
    setQ(tag);
    setCamMsg("Scanned: " + tag);
    try { if (navigator.vibrate) navigator.vibrate(60); } catch (x) {}
  };

  const startCam = async () => {
    setCamMsg("");
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      setCamMsg("This browser can't use the camera here - type the tag instead.");
      return;
    }
    let detector = null;
    try {
      if ("BarcodeDetector" in window) {
        const formats = await window.BarcodeDetector.getSupportedFormats();
        if (formats && formats.length) detector = new window.BarcodeDetector({ formats: formats });
      }
      if (!detector) await ensureJsQR();
    } catch (err) {
      setCamMsg((err && err.message) || "The scanner didn't load - type the tag instead.");
      return;
    }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: "environment" } }, audio: false });
      streamRef.current = stream;
      setCamOn(true);
      const v = videoRef.current;
      v.srcObject = stream;
      v.setAttribute("playsinline", "");
      await v.play();
      const canvas = document.createElement("canvas");
      const ctx = canvas.getContext("2d", { willReadFrequently: true });
      let busy = false;
      const tick = async () => {
        if (!streamRef.current) return;
        if (!busy && v.readyState >= 2 && v.videoWidth) {
          busy = true;
          try {
            if (detector) {
              const codes = await detector.detect(v);
              if (codes && codes.length && codes[0].rawValue) { found(codes[0].rawValue); return; }
            } else {
              const scale = Math.min(1, 640 / v.videoWidth);
              canvas.width = Math.round(v.videoWidth * scale);
              canvas.height = Math.round(v.videoHeight * scale);
              ctx.drawImage(v, 0, 0, canvas.width, canvas.height);
              const img = ctx.getImageData(0, 0, canvas.width, canvas.height);
              const code = window.jsQR(img.data, img.width, img.height, { inversionAttempts: "dontInvert" });
              if (code && code.data) { found(code.data); return; }
            }
          } catch (x) {}
          busy = false;
        }
        loopRef.current = requestAnimationFrame(tick);
      };
      loopRef.current = requestAnimationFrame(tick);
    } catch (err) {
      stopCam();
      setCamMsg(err && err.name === "NotAllowedError" ? "Camera permission was refused - allow it in the browser settings, or type the tag." : "Couldn't start the camera - type the tag instead.");
    }
  };

  const results = findTagHistory(jobs, q, job.id);
  const inJob = (it) => (job.items || []).some(x => (x.qrId && it.qrId && x.qrId === it.qrId) || (normTag(x.assetId) && normTag(x.assetId) === normTag(it.assetId)));
  const exactHit = results.some(r => r.exact);

  return e("div", { className: "fixed inset-0 z-50 bg-black/50 flex items-end md:items-center justify-center", onClick: () => { stopCam(); onClose(); } },
    e("div", { className: "bg-white w-full md:max-w-lg rounded-t-2xl md:rounded-2xl flex flex-col", style: { maxHeight: "92vh" }, onClick: ev => ev.stopPropagation() },
      e("div", { className: "p-4 border-b border-slate-200 flex items-center justify-between" },
        e("h2", { className: "text-lg font-bold text-slate-800" }, "Find a tag"),
        e("button", { type: "button", onClick: () => { stopCam(); onClose(); }, className: "h-9 px-3 rounded-lg text-sm font-semibold text-slate-500 hover:bg-slate-100" }, "Close")),
      e("div", { className: "p-4 overflow-y-auto" },
        e("div", { className: "flex gap-2" },
          e("input", {
            ref: inputRef, value: q, onChange: ev => { setQ(ev.target.value); setCamMsg(""); },
            placeholder: "Tag number, e.g. T-012", autoCapitalize: "characters", autoComplete: "off",
            className: "flex-1 min-w-0 h-12 px-3 rounded-xl border border-slate-300 text-base font-mono"
          }),
          e("button", {
            type: "button", onClick: () => camOn ? stopCam() : startCam(),
            className: "shrink-0 h-12 px-4 rounded-xl font-semibold text-sm " + (camOn ? "bg-slate-700 text-white" : "bg-blue-600 text-white")
          }, camOn ? "Stop" : "📷 Scan")),
        e("video", { ref: videoRef, muted: true, playsInline: true, className: "w-full rounded-xl bg-black mt-3 " + (camOn ? "" : "hidden"), style: { maxHeight: "40vh", objectFit: "cover" } }),
        camOn && e("p", { className: "text-xs text-slate-500 mt-1" }, "Point the camera at the tag's QR code or barcode."),
        camMsg && e("p", { className: "text-sm text-slate-600 mt-2" }, camMsg),

        q.trim() && results.length === 0 && e("div", { className: "mt-4 text-sm text-slate-600" },
          "No earlier record of ", e("strong", { className: "font-mono" }, q.trim()), " on this device."),
        results.map(r => {
          const it = r.item, j = r.job, already = inJob(it);
          const last = [it.equipmentClass && "Class " + it.equipmentClass,
            hasReading(it.earthContinuity) && "earth " + it.earthContinuity + " Ω",
            hasReading(it.insulationResistance) && "insulation " + it.insulationResistance + " MΩ"].filter(Boolean).join(" · ");
          return e("div", { key: it.id + j.id, className: "mt-3 border border-slate-200 rounded-xl p-3" },
            e("div", { className: "flex items-center gap-2 flex-wrap" },
              e("span", { className: "font-mono font-bold text-slate-800" }, it.assetId || "(no tag)"),
              e(ResultBadge, { result: it.overallResult || "pass" }),
              r.times > 1 && e("span", { className: "text-xs text-slate-500" }, "tested " + r.times + " times")),
            e("div", { className: "font-semibold text-slate-800 mt-1" }, it.description || "No description"),
            e("div", { className: "text-xs text-slate-500 mt-0.5" },
              "Last tested " + formatDisplayDate(j.testDate) + " · " + (j.clientCompany || j.clientName || "") + (j.siteAddress ? " · " + j.siteAddress : "")),
            last && e("div", { className: "text-xs text-slate-500 mt-0.5" }, "Last time: " + last),
            e("button", {
              type: "button", disabled: already,
              onClick: () => { onAdd([itemFromHistory(it)]); stopCam(); onClose(); },
              className: "mt-2 w-full h-11 rounded-xl text-sm font-semibold " + (already ? "bg-slate-100 text-slate-400" : "bg-blue-600 hover:bg-blue-700 text-white")
            }, already ? "Already in this job" : "Add to this job"));
        }),
        q.trim() && !exactHit && e("button", {
          type: "button",
          onClick: () => { const it = blankItem(); onAdd([Object.assign(it, { assetId: q.trim(), _tagManual: true })]); stopCam(); onClose(); },
          className: "mt-4 w-full h-11 rounded-xl text-sm font-semibold border-2 border-dashed border-blue-300 text-blue-700"
        }, "Add a new item tagged " + q.trim()))));
}
