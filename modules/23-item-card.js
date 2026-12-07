// ======================================================================
// 23-item-card.js
// One equipment item as a card (replaces the old 780 px wide table)
// ======================================================================
//
// Why a card: on a phone the table was twice the screen width, so every
// reading meant scrolling sideways and the description box was a sliver.
// The card stacks the same fields and wraps them into columns on wider
// screens, so it works on the phone, the tablet and the PC.
//
// Why React.memo: the form used to re-render every row on every keystroke.
// A card only re-renders when its own item changes (updateItem keeps the
// other item objects as they were), so big jobs stay quick to type into.

const ITEM_SEG_BASE = "flex-1 min-w-0 h-10 px-2 text-sm font-semibold border first:rounded-l-lg last:rounded-r-lg -ml-px first:ml-0 transition-colors";

function itemSegCls(on, tone) {
  if (!on) return ITEM_SEG_BASE + " bg-white border-slate-300 text-slate-600 hover:bg-slate-50";
  if (tone === "bad") return ITEM_SEG_BASE + " bg-red-600 border-red-600 text-white relative z-10";
  if (tone === "neutral") return ITEM_SEG_BASE + " bg-slate-700 border-slate-700 text-white relative z-10";
  return ITEM_SEG_BASE + " bg-emerald-600 border-emerald-600 text-white relative z-10";
}

function ItemSegmented({ options, value, onPick, label }) {
  return React.createElement("div", { className: "flex", role: "group", "aria-label": label },
    options.map(o => React.createElement("button", {
      key: o.value,
      type: "button",
      "aria-pressed": value === o.value,
      onClick: () => onPick(o.value),
      className: itemSegCls(value === o.value, o.tone)
    }, o.label)));
}

function ItemFieldLabel({ children, htmlFor }) {
  return React.createElement("label", {
    htmlFor: htmlFor,
    className: "block text-[11px] font-semibold text-slate-500 uppercase tracking-wide mb-1"
  }, children);
}

// Has anything been entered on this item yet? Used to confirm a delete,
// because a stray tap on the bin on a phone shouldn't lose readings.
function itemHasData(item) {
  return !!(String(item.description || "").trim() || hasReading(item.earthContinuity) ||
    hasReading(item.insulationResistance) || hasReading(item.leakageCurrent) ||
    (item.visualChecks && Object.keys(item.visualChecks).some(k => item.visualChecks[k])));
}

const ItemCard = React.memo(function ItemCard({ item, idx, isDup, parts, jobCtx, onUpdate, onRemove, onPick, onCopy, photos, onAddPhoto, onRemovePhoto }) {
  const e = React.createElement;
  const set = patch => onUpdate(item.id, patch);
  const unused = isUnusedItem(item);
  const status = itemStatus(item);
  const isClassI = item.equipmentClass === "I";
  const fid = k => k + "-" + item.id;

  const border = unused ? "border-slate-200" : status === "fail" ? "border-red-300" : status === "pending" ? "border-amber-300" : "border-slate-200";

  const iconBtn = "w-10 h-10 shrink-0 rounded-lg flex items-center justify-center transition-colors";

  return e("div", {
    id: "item-" + item.id,
    className: "bg-white border-2 " + border + " rounded-xl p-3 md:p-4 scroll-mt-4"
  },
    // ---- header: number, tag, result, flag, more, delete -----------------
    e("div", { className: "flex items-center gap-2 mb-3" },
      e("div", { className: "w-[6.5rem] shrink-0" },
        e("input", {
          "aria-label": "Tag number for item " + (idx + 1),
          className: inputCls + " h-10 py-1.5 px-2.5 font-mono " + (isDup ? "border-red-400 bg-red-50 text-red-700 font-semibold" : ""),
          value: item.assetId,
          onChange: ev => set({ assetId: ev.target.value, _tagManual: true }),
          placeholder: "T-" + String(idx + 1).padStart(3, "0")
        })),
      e("div", { className: "flex-1 min-w-0 flex" }, unused
        ? e("span", { className: "inline-block whitespace-nowrap text-xs font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-500" }, "Not started")
        : e(ResultBadge, { result: status })),
      e("button", {
        type: "button",
        "aria-label": item.followUp ? "Clear the come-back flag" : "Flag to come back to",
        title: item.followUp ? "Flagged to come back to - tap to clear" : "Flag to come back to this item",
        onClick: () => set({ followUp: !item.followUp }),
        className: iconBtn + " text-lg " + (item.followUp ? "bg-amber-100 text-amber-700" : "text-slate-400 hover:text-amber-500 hover:bg-amber-50")
      }, item.followUp ? "⚑" : "⚐"),
      e("button", {
        type: "button",
        "aria-label": item._expanded ? "Hide more fields" : "More fields",
        "aria-expanded": !!item._expanded,
        title: "Make, model, serial, location, leakage, type, part fitted, remove",
        onClick: () => set({ _expanded: !item._expanded }),
        className: iconBtn + " text-sm font-bold " + (item._expanded ? "bg-slate-200 text-slate-700" : "text-slate-500 hover:bg-slate-100")
      }, "•••")),
    isDup && e("div", { className: "text-xs text-red-600 font-semibold -mt-2 mb-2" }, "This tag number is used more than once in this job"),

    // ---- description -----------------------------------------------------
    e("div", { className: "flex gap-2 mb-3" },
      e("button", {
        type: "button",
        onClick: () => onPick(item.id),
        className: "shrink-0 h-11 px-4 bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold rounded-lg transition-colors",
        title: "Pick appliance from list - fills in description, class and pricing"
      }, "Pick"),
      e("input", {
        "aria-label": "Description",
        className: inputCls + " h-11 flex-1 min-w-0",
        value: item.description,
        onChange: ev => set({ description: ev.target.value }),
        placeholder: "e.g. Kettle - or tap Pick"
      })),

    // ---- class, visual, readings, RCD -------------------------------------
    e("div", { className: "grid grid-cols-2 lg:grid-cols-6 gap-x-3 gap-y-3 mb-1" },
      e("div", null,
        e(ItemFieldLabel, null, "Class"),
        e(ItemSegmented, {
          label: "Class",
          value: item.equipmentClass,
          onPick: v => set({ equipmentClass: v }),
          options: EQUIPMENT_CLASSES.map(c => ({ value: c, label: c, tone: "neutral" }))
        })),
      e("div", null,
        e(ItemFieldLabel, null, "Visual"),
        e(ItemSegmented, {
          label: "Visual",
          value: item.visual,
          onPick: v => set({ visual: v }),
          options: [{ value: "pass", label: "Pass" }, { value: "fail", label: "Fail", tone: "bad" }]
        })),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("earth") }, "Earth (Ω)"),
        e("input", {
          id: fid("earth"),
          className: inputCls + " h-10 py-1.5",
          inputMode: "decimal",
          enterKeyHint: "next",
          value: item.earthContinuity,
          onChange: ev => set({ earthContinuity: ev.target.value }),
          disabled: !isClassI,
          placeholder: isClassI ? "0.xx" : "n/a"
        }),
        isClassI && e(PresetChips, { values: ["0.05", "0.1", "0.2", "OL"], onPick: v => set({ earthContinuity: v }) })),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("ins") }, "Insulation (MΩ)"),
        e("input", {
          id: fid("ins"),
          className: inputCls + " h-10 py-1.5",
          inputMode: "decimal",
          enterKeyHint: "done",
          value: item.insulationResistance,
          onChange: ev => set({ insulationResistance: ev.target.value }),
          placeholder: ">1"
        }),
        e(PresetChips, { values: [">99", "50", "10"], onPick: v => set({ insulationResistance: v }) })),
      e("div", null,
        e(ItemFieldLabel, null, "Test voltage"),
        e(ItemSegmented, {
          label: "Insulation test voltage",
          value: String(item.insulationTestVoltage || "500"),
          onPick: v => set({ insulationTestVoltage: v }),
          options: [{ value: "500", label: "500 V", tone: "neutral" }, { value: "250", label: "250 V", tone: "neutral" }]
        })),
      e("div", null,
        e(ItemFieldLabel, null, "RCD"),
        e(ItemSegmented, {
          label: "RCD",
          value: item.rcdTest,
          onPick: v => set({ rcdTest: v }),
          options: [{ value: "n/a", label: "N/A", tone: "neutral" }, { value: "pass", label: "Pass" }, { value: "fail", label: "Fail", tone: "bad" }]
        }),
        e("button", {
          type: "button",
          onClick: () => set({ rcdTripTestEnabled: !item.rcdTripTestEnabled }),
          className: "mt-1 w-full h-8 text-xs rounded-lg font-semibold transition-colors " + (item.rcdTripTestEnabled ? "bg-blue-100 text-blue-700" : "bg-slate-100 text-slate-600 hover:bg-slate-200")
        }, item.rcdTripTestEnabled ? "Trip test ✓" : "+ Trip test"))),

    // ---- override -----------------------------------------------------------
    e("div", { className: "flex items-center gap-3 flex-wrap mt-2 mb-2" },
      e("label", { className: "inline-flex items-center gap-2 text-xs text-slate-500 h-8" },
        e("input", { type: "checkbox", className: "w-4 h-4", checked: !!item.overrideResult, onChange: ev => set({ overrideResult: ev.target.checked }) }),
        "Override result"),
      item.overrideResult && e("div", { className: "w-40" },
        e(ItemSegmented, {
          label: "Overridden result",
          value: item.overallResult,
          onPick: v => set({ overallResult: v }),
          options: [{ value: "pass", label: "Pass" }, { value: "fail", label: "Fail", tone: "bad" }]
        }))),

    // ---- guided checks (visual checklist, tips, fail handling) -------------
    e(ItemChecksRow, { item: item, job: jobCtx, parts: parts, inputCls: inputCls, onChange: set }),
    e(ItemPhotos, { item: item, photos: photos, onAddPhoto: onAddPhoto, onRemovePhoto: onRemovePhoto, always: !!item._expanded }),

    // ---- RCD trip test -------------------------------------------------------
    item.rcdTripTestEnabled && e("div", { className: "mt-3 bg-blue-50/60 border border-blue-200 rounded-lg p-3" },
      e("div", { className: "text-xs font-semibold text-blue-800 uppercase tracking-wide flex items-center gap-1 mb-2" },
        e(AlertTriangle, { size: 12 }), " RCD Trip Test"),
      e("div", { className: "grid grid-cols-2 lg:grid-cols-4 gap-3" },
        e("div", null,
          e(ItemFieldLabel, null, "RCD type"),
          e(ItemSegmented, {
            label: "RCD type",
            value: item.rcdType,
            onPick: v => set({ rcdType: v }),
            options: [{ value: "II", label: "Type II", tone: "neutral" }, { value: "I", label: "Type I", tone: "neutral" }]
          }),
          e("div", { className: "text-[11px] text-slate-500 mt-0.5" }, item.rcdType === "I" ? "Medical: <40 ms / <10 mA" : "Standard: <300 ms / <30 mA")),
        e("div", null,
          e(ItemFieldLabel, null, "Test mode"),
          e(ItemSegmented, {
            label: "RCD test mode",
            value: item.rcdTestMode,
            onPick: v => set({ rcdTestMode: v }),
            options: [{ value: "time", label: "Trip time", tone: "neutral" }, { value: "ramp", label: "Ramp", tone: "neutral" }]
          })),
        item.rcdTestMode === "time" ? e(React.Fragment, null,
          e("div", null,
            e(ItemFieldLabel, { htmlFor: fid("rcdset") }, "Trip current set (mA)"),
            e("input", { id: fid("rcdset"), className: inputCls + " h-10 py-1.5", inputMode: "decimal", value: item.rcdTripCurrentSetting, onChange: ev => set({ rcdTripCurrentSetting: ev.target.value }), placeholder: "30" })),
          e("div", null,
            e(ItemFieldLabel, { htmlFor: fid("rcdms") }, "Measured trip time (ms)"),
            e("input", { id: fid("rcdms"), className: inputCls + " h-10 py-1.5", inputMode: "decimal", value: item.rcdMeasuredTripTimeMs, onChange: ev => set({ rcdMeasuredTripTimeMs: ev.target.value }), placeholder: item.rcdType === "I" ? "<40" : "<300" })))
        : e("div", { className: "col-span-2" },
            e(ItemFieldLabel, { htmlFor: fid("rcdma") }, "Measured trip current (mA)"),
            e("input", { id: fid("rcdma"), className: inputCls + " h-10 py-1.5", inputMode: "decimal", value: item.rcdMeasuredTripCurrentMa, onChange: ev => set({ rcdMeasuredTripCurrentMa: ev.target.value }), placeholder: "reading before +2mA" }))),
      item.rcdTestMode === "ramp" && e("p", { className: "text-xs text-blue-700 mt-2" },
        "The tester has a nominal 2mA leakage - this is added to your reading automatically when checking pass/fail (e.g. tripped at 22mA reads as 24mA)."),
      e("button", { type: "button", onClick: () => set({ rcdTripTestEnabled: false }), className: "mt-2 h-8 text-xs text-slate-500 hover:text-red-600 underline" }, "Remove trip test")),

    // ---- extra fields ------------------------------------------------------
    item._expanded && e("div", { className: "mt-3 bg-slate-50 border border-slate-200 rounded-lg p-3 grid grid-cols-2 lg:grid-cols-6 gap-3 text-xs" },
      QR_LABELS_ENABLED && e("div", null,
        e(ItemFieldLabel, null, "QR ID"),
        e("div", { className: "font-mono font-bold text-blue-700 bg-blue-50 border border-blue-200 rounded px-2 py-2 text-center" }, item.qrId || "—")),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("type") }, "Item type (pricing)"),
        e("select", { id: fid("type"), className: inputCls + " h-10 py-1", value: item.itemType || "standard", onChange: ev => set({ itemType: ev.target.value }) },
          ITEM_TYPES.map(t => e("option", { key: t.value, value: t.value }, t.label.split(" (")[0])))),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("mm") }, "Make / model"),
        e("input", { id: fid("mm"), className: inputCls + " h-10 py-1", value: item.makeModel, onChange: ev => set({ makeModel: ev.target.value }), placeholder: "e.g. Breville" })),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("sn") }, "Serial no."),
        e("input", { id: fid("sn"), className: inputCls + " h-10 py-1", value: item.serialNumber, onChange: ev => set({ serialNumber: ev.target.value }) })),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("loc") }, "Location"),
        e("input", { id: fid("loc"), className: inputCls + " h-10 py-1", value: item.location, onChange: ev => set({ location: ev.target.value }), placeholder: "e.g. Kitchen" })),
      e("div", null,
        e(ItemFieldLabel, { htmlFor: fid("leak") }, "Leakage (mA)"),
        e("input", { id: fid("leak"), className: inputCls + " h-10 py-1", inputMode: "decimal", value: item.leakageCurrent, onChange: ev => set({ leakageCurrent: ev.target.value }) })),
      e(PartFittedSelect, { item: item, parts: parts, inputCls: inputCls + " h-10", onChange: partId => set({ partId: partId }) }),
      e("div", { className: "col-span-2 lg:col-span-6 flex flex-wrap items-center justify-between gap-2" },
        onCopy ? e("div", { className: "inline-flex items-center gap-1.5" },
          e("span", { className: "text-sm text-slate-600" }, "Copy \u00d7"),
          e("input", { type: "number", inputMode: "numeric", min: 1, max: 100, defaultValue: 1, "aria-label": "Copies", id: fid("copyn"),
            className: inputCls + " h-10 w-16 text-center" }),
          e("button", { type: "button",
            onClick: () => { const el = document.getElementById(fid("copyn")); onCopy(item, el ? el.value : 1); },
            className: "h-10 px-3 rounded-lg border border-blue-300 text-blue-700 text-sm font-semibold hover:bg-blue-50" }, "Copy")) : e("span"),
        e("button", {
          type: "button",
          onClick: () => {
            if (itemHasData(item) && !window.confirm("Remove item " + (item.assetId || (idx + 1)) + (item.description ? " (" + item.description + ")" : "") + "?")) return;
            onRemove(item.id);
          },
          className: "h-10 px-3 inline-flex items-center gap-1.5 rounded-lg text-sm font-semibold text-red-600 hover:bg-red-50"
        }, e(Trash2, { size: 16 }), "Remove item"))));
});

// ---------------------------------------------------------------------------
// Item filter: "To do", "Failed", "Flagged"
// ---------------------------------------------------------------------------
// The list a filter shows is fixed when the filter is picked, so an item
// doesn't vanish from under your thumb the moment its last reading makes it
// pass. Items added after that are always shown.

const ITEM_FILTERS = [
  { value: "all", label: "All" },
  { value: "todo", label: "To do", test: it => isUnusedItem(it) || itemStatus(it) === "pending" },
  { value: "fail", label: "Failed", test: it => !isUnusedItem(it) && itemStatus(it) === "fail" },
  { value: "flag", label: "Flagged", test: it => !!it.followUp },
];

function itemFilterCounts(items) {
  const c = { all: items.length, todo: 0, fail: 0, flag: 0 };
  items.forEach(it => {
    const s = itemStatus(it);
    if (isUnusedItem(it) || s === "pending") c.todo++;
    else if (s === "fail") c.fail++;
    if (it.followUp) c.flag++;
  });
  return c;
}

function ItemFilterBar({ items, filter, onFilter }) {
  const counts = itemFilterCounts(items);
  return React.createElement("div", { className: "flex gap-2 overflow-x-auto pb-1 mb-3 -mx-1 px-1" },
    ITEM_FILTERS.map(f => {
      const on = filter.value === f.value;
      return React.createElement("button", {
        key: f.value,
        type: "button",
        "aria-pressed": on,
        onClick: () => onFilter(f.value),
        className: "shrink-0 h-9 px-3.5 rounded-full text-sm font-semibold border transition-colors " +
          (on ? "bg-slate-800 border-slate-800 text-white" : "bg-white border-slate-300 text-slate-600 hover:bg-slate-50")
      }, f.label + " (" + counts[f.value] + ")");
    }));
}

// Filter state: { value, ids } where ids is the frozen set (null for "all").
function makeItemFilter(value, items) {
  const def = ITEM_FILTERS.find(f => f.value === value) || ITEM_FILTERS[0];
  if (!def.test) return { value: "all", ids: null, known: null };
  const ids = {};
  const known = {};
  items.forEach(it => { known[it.id] = true; if (def.test(it)) ids[it.id] = true; });
  return { value: def.value, ids: ids, known: known };
}

function itemVisible(filter, item) {
  if (!filter.ids) return true;
  return !!filter.ids[item.id] || !filter.known[item.id];
}
