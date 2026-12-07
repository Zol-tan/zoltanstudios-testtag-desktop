// ======================================================================
// 28-field.js
// On-site extras for working from a phone: photos on items (they go on the
// certificate and the repair quote), the customer signing off on the phone,
// and the paperwork pack attached to certificate emails.
// ======================================================================

// Shrinks a camera photo to something a job can carry: longest side
// maxSide px, JPEG. Phone photos are 3-5 MB; this makes them ~100-200 KB.
function compressImage(file, maxSide, quality) {
  maxSide = maxSide || 1280; quality = quality || 0.72;
  return new Promise(function (resolve, reject) {
    var url = URL.createObjectURL(file);
    var img = new Image();
    img.onload = function () {
      var s = Math.min(1, maxSide / Math.max(img.width, img.height));
      var c = document.createElement('canvas');
      c.width = Math.max(1, Math.round(img.width * s));
      c.height = Math.max(1, Math.round(img.height * s));
      var ctx = c.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
      ctx.drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(url);
      resolve(c.toDataURL('image/jpeg', quality));
    };
    img.onerror = function () { URL.revokeObjectURL(url); reject(new Error("That photo couldn't be opened.")); };
    img.src = url;
  });
}

function itemPhotoNote(item) {
  return [item.assetId ? 'Tag ' + item.assetId : '', item.description || '',
          item.faultDescription ? '- ' + item.faultDescription : ''].filter(Boolean).join(' ');
}

// Photos for one item. Shown on failed items, or any item that has photos.
function ItemPhotos({ item, photos, onAddPhoto, onRemovePhoto, always }) {
  const e = React.createElement;
  const [busy, setBusy] = useState(false);
  const inputRef = React.useRef(null);
  const failed = itemStatus(item) === 'fail' || item.overallResult === 'fail' || item.removedFromService;
  if (!onAddPhoto || (!always && !failed && !(photos && photos.length))) return null;
  const pick = function (ev) {
    const files = Array.prototype.slice.call(ev.target.files || []).slice(0, 4);
    ev.target.value = '';
    if (!files.length) return;
    setBusy(true);
    Promise.all(files.map(function (f) { return compressImage(f); }))
      .then(function (urls) { urls.forEach(function (u) { onAddPhoto(item, u); }); })
      .catch(function (err) { alert(err.message); })
      .finally(function () { setBusy(false); });
  };
  return e('div', { className: 'mt-3 flex flex-wrap items-center gap-2' },
    (photos || []).map(function (p) {
      return e('div', { key: p.id, className: 'relative' },
        e('img', { src: p.dataUrl, alt: 'Photo of ' + (item.assetId || 'item'), className: 'w-16 h-16 object-cover rounded-lg border border-slate-200' }),
        e('button', { type: 'button', 'aria-label': 'Remove photo',
          onClick: function () { if (window.confirm('Remove this photo?')) onRemovePhoto(p.id); },
          className: 'absolute -top-2 -right-2 w-6 h-6 rounded-full bg-white border border-slate-300 text-slate-600 text-xs leading-none' }, '✕'));
    }),
    e('label', { className: 'h-11 px-3 inline-flex items-center gap-1.5 rounded-lg border text-sm font-semibold cursor-pointer ' +
        (failed ? 'border-red-300 text-red-700 bg-white hover:bg-red-50' : 'border-slate-300 text-slate-700 hover:bg-slate-50') },
      e('input', { ref: inputRef, type: 'file', accept: 'image/*', capture: 'environment', multiple: true, className: 'sr-only', onChange: pick, 'aria-label': 'Add photo' }),
      busy ? 'Adding…' : '📷 ' + (photos && photos.length ? 'Add another' : (failed ? 'Photo the damage' : 'Add photo'))));
}

// The customer signs on the phone at the end of the job.
function SignOffButton({ job, onSigned }) {
  const e = React.createElement;
  const [open, setOpen] = useState(false);
  const [name, setName] = useState('');
  const [sig, setSig] = useState('');
  const last = latestSignature(job);
  const items = (job.items || []).filter(function (i) { return !isUnusedItem(i); });
  const fails = items.filter(function (i) { return itemStatus(i) === 'fail' || i.overallResult === 'fail'; }).length;
  const save = function () {
    if (!sig) return;
    onSigned({ id: uuid(), kind: 'signature', note: name.trim() || job.clientName || '', dataUrl: sig, createdAt: new Date().toISOString() });
    setOpen(false); setSig('');
  };
  return e(React.Fragment, null,
    e('button', { type: 'button', onClick: function () { setName((last && last.note) || job.clientName || ''); setOpen(true); },
      className: 'h-11 px-4 inline-flex items-center gap-2 rounded-lg border text-sm font-semibold ' +
        (last ? 'border-emerald-300 text-emerald-700 bg-emerald-50' : 'border-slate-300 text-slate-700 hover:bg-slate-50') },
      last ? '✔ Signed by ' + (last.note || 'customer') : '✍️ Customer sign-off'),
    open && e('div', { className: 'fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center print:hidden', onClick: function () { setOpen(false); } },
      e('div', { className: 'bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl p-5', onClick: function (ev) { ev.stopPropagation(); } },
        e('h2', { className: 'font-bold text-lg text-slate-900' }, 'Customer sign-off'),
        e('p', { className: 'text-sm text-slate-600 mt-1 mb-3' },
          items.length + ' item' + (items.length === 1 ? '' : 's') + ' tested' + (fails ? ', ' + fails + ' failed and tagged out of service' : ', all passed') +
          (job.siteAddress ? ' at ' + job.siteAddress : '') + '. Hand the phone over to sign.'),
        e('label', { htmlFor: 'signoff-name', className: 'block text-sm font-semibold text-slate-700 mb-1' }, 'Name'),
        e('input', { id: 'signoff-name', value: name, onChange: function (ev) { setName(ev.target.value); }, autoComplete: 'off',
          className: inputCls + ' mb-3', placeholder: 'Who is signing' }),
        e(SignaturePad, { value: sig, onChange: setSig, height: 170, hint: 'Sign above with a finger' }),
        e('div', { className: 'flex gap-2 mt-4' },
          e('button', { type: 'button', onClick: function () { setOpen(false); }, className: 'flex-1 h-12 rounded-xl border border-slate-300 font-semibold text-slate-700' }, 'Cancel'),
          e('button', { type: 'button', disabled: !sig, onClick: save,
            className: 'flex-1 h-12 rounded-xl font-semibold text-white ' + (sig ? 'bg-blue-600 hover:bg-blue-700' : 'bg-slate-300') }, 'Save signature')))));
}

// ---------------------------------------------------------------------------
// Paperwork pack: insurance certificate and qualifications, attached to
// certificate emails when ticked. Stored on the server (api/email.php).
function paperworkCall(action, body) {
  return remindersCall(loadServerConfig(), action, { api: 'email.php', body: body || {} });
}

function readFileAsDataUrl(file) {
  return new Promise(function (res, rej) {
    const r = new FileReader();
    r.onload = function () { res(String(r.result)); };
    r.onerror = function () { rej(new Error("That file couldn't be read.")); };
    r.readAsDataURL(file);
  });
}

function PaperworkPanel() {
  const e = React.createElement;
  const [docs, setDocs] = useState(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const load = function () {
    paperworkCall('paperwork_list').then(function (d) { setDocs(d.docs || []); setErr(''); }).catch(function (x) { setErr(x.message); setDocs([]); });
  };
  React.useEffect(load, []);
  const add = function (ev) {
    const f = ev.target.files && ev.target.files[0];
    ev.target.value = '';
    if (!f) return;
    setBusy(true); setErr('');
    const go = /^image\//.test(f.type) ? compressImage(f, 2000, 0.85) : readFileAsDataUrl(f);
    go.then(function (u) { return paperworkCall('paperwork_save', { name: f.name.replace(/\.(heic|webp)$/i, '.jpg'), dataUrl: u }); })
      .then(load).catch(function (x) { setErr(x.message); }).finally(function () { setBusy(false); });
  };
  const del = function (d) {
    if (!window.confirm('Remove ' + d.name + ' from the pack?')) return;
    paperworkCall('paperwork_delete', { id: d.id }).then(load).catch(function (x) { setErr(x.message); });
  };
  return e('div', null,
    e('p', { className: 'text-sm text-slate-600 mb-3' }, 'Attached to certificate emails when "Include paperwork" is ticked. Add your public liability insurance certificate, your test and tag qualification, and anything else customers ask for (up to 6 files, 3 MB each).'),
    docs === null ? e('p', { className: 'text-sm text-slate-500' }, 'Loading…') :
      e('ul', { className: 'divide-y divide-slate-100 border border-slate-200 rounded-xl mb-3' },
        docs.length ? docs.map(function (d) {
          return e('li', { key: d.id, className: 'flex items-center justify-between gap-2 px-3 py-2.5' },
            e('span', { className: 'text-sm text-slate-800 break-all' }, (d.mime === 'application/pdf' ? '📄 ' : '🖼️ ') + d.name,
              e('span', { className: 'text-xs text-slate-400 ml-2' }, Math.max(1, Math.round(d.bytes / 1024)) + ' KB')),
            e('button', { type: 'button', onClick: function () { del(d); }, className: 'h-9 px-3 text-sm text-red-600 rounded-lg hover:bg-red-50' }, 'Remove'));
        }) : e('li', { className: 'px-3 py-3 text-sm text-slate-500' }, 'Nothing in the pack yet.')),
    e('label', { className: 'h-11 px-4 inline-flex items-center gap-2 rounded-lg bg-blue-600 text-white text-sm font-semibold cursor-pointer hover:bg-blue-700' },
      e('input', { type: 'file', accept: 'application/pdf,image/*', className: 'sr-only', onChange: add, 'aria-label': 'Add a document' }),
      busy ? 'Uploading…' : '+ Add a document'),
    err && e('p', { className: 'text-sm text-red-600 mt-2' }, err));
}

// Pass / fail counts for the email's compliance summary.
function complianceSummary(job) {
  const items = (job.items || []).filter(function (i) { return !isUnusedItem(i); });
  const failed = items.filter(function (i) { return itemStatus(i) === 'fail' || i.overallResult === 'fail' || i.removedFromService; }).length;
  return { items: items.length, passed: items.length - failed, failed: failed };
}
