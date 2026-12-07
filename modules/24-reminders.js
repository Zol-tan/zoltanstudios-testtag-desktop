// ======================================================================
// 24-reminders.js
// Retest reminders: customers coming due, checked and sent by Ben
// ======================================================================
//
// The server (api/reminders.php) works out which client + site is coming due
// (its latest job only) and emails Ben a morning list when a site reaches
// 7 days. Nothing goes to a customer until Ben ticks it here and taps Send.
// Opened from "Reminders" on the job list, or the link in that email
// (testtag-app.html#reminders).

async function remindersCall(cfg, action, opts) {
  opts = opts || {};
  const base = (cfg.url || '').replace(/\/+$/, '');
  if (!base) throw new Error('No server configured.');
  const qs = new URLSearchParams(Object.assign({ action: action }, opts.query || {})).toString();
  const url = base + '/api/' + (opts.api || 'reminders.php') + '?' + qs;
  const body = opts.body;
  const go = async (useSession) => {
    const headers = body ? { 'Content-Type': 'application/json' } : {};
    if (useSession) { if (body) headers['X-CSRF-Token'] = await getCsrf(base); }
    else headers['Authorization'] = 'Bearer ' + cfg.token;
    const res = await fetch(url, {
      method: body ? 'POST' : 'GET',
      credentials: useSession ? 'include' : 'omit',
      cache: 'no-store',
      headers: headers,
      body: body ? JSON.stringify(body) : undefined,
    });
    let d = null;
    try { d = await res.json(); } catch (e) {}
    if (!res.ok || !d || !d.ok) throw new Error((d && d.error) || ('HTTP ' + res.status));
    return d.data;
  };
  if (cfg.session) {
    try { return await go(true); } catch (e) { if (!cfg.token) throw e; }
  }
  if (!cfg.token) throw new Error('Connect to the server first (Server settings).');
  return go(false);
}

function reminderWhen(r) {
  if (r.daysUntil < 0) return 'Overdue ' + (-r.daysUntil) + (r.daysUntil === -1 ? ' day' : ' days');
  if (r.daysUntil === 0) return 'Due today';
  return 'Due in ' + r.daysUntil + (r.daysUntil === 1 ? ' day' : ' days');
}

// The server stores times in UTC ("2026-12-06 17:40:00"): show the local date.
function reminderLocalDate(utc) {
  const d = new Date(String(utc || '').replace(' ', 'T') + 'Z');
  if (isNaN(d)) return String(utc || '').slice(0, 10);
  return d.toLocaleDateString('en-AU', { day: '2-digit', month: 'short', year: 'numeric' });
}

const REMINDER_EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

// Sendable whenever there's an address (on file, or typed in) and the
// customer hasn't unsubscribed - whatever the due date.
function reminderCanSend(r, typed) {
  if (r.optedOut) return false;
  return !!r.email || REMINDER_EMAIL_RE.test(String(typed || '').trim());
}

function RemindersPanel({ onClose }) {
  const e = React.createElement;
  const cfg = loadServerConfig();
  const [data, setData] = useState(null);         // { today, daysBefore, rows }
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [picked, setPicked] = useState({});
  const [preview, setPreview] = useState(null);   // { to, subject, html }
  const [sending, setSending] = useState(false);
  const [results, setResults] = useState(null);
  const [range, setRange] = useState(30);          // days ahead to list
  const [tab, setTab] = useState('retest');        // 'retest' | 'reviews'
  const [typed, setTyped] = useState({});          // jobId -> email typed for customers with none on file

  const load = async (days) => {
    setLoading(true); setError('');
    try {
      const d = await remindersCall(cfg, 'due', { query: { days: days || range } });
      setData(d);
      const p = {};
      (d.rows || []).forEach(r => {
        if (reminderCanSend(r) && !r.remindedAt && r.daysUntil <= d.daysBefore) p[r.jobId] = true;
      });
      setPicked(p);
    } catch (err) {
      setError(err.message || String(err));
    }
    setLoading(false);
  };
  React.useEffect(() => { load(); }, []);
  const changeRange = (days) => { setRange(days); load(days); };

  const rows = (data && data.rows) || [];
  const ids = Object.keys(picked).filter(k => picked[k]);
  const resending = rows.filter(r => picked[r.jobId] && r.remindedAt).length;

  const resubscribe = async (r) => {
    if (!window.confirm('Start sending reminders to ' + r.email + ' again? Only do this if the customer asked.')) return;
    try { await remindersCall(cfg, 'optin', { body: { email: r.email } }); await load(range); }
    catch (err) { setError(err.message || String(err)); }
  };

  const showPreview = async (r) => {
    try { setPreview(await remindersCall(cfg, 'preview', { query: { jobId: r.jobId } })); }
    catch (err) { setError(err.message || String(err)); }
  };

  const toMap = (list) => {
    const m = {};
    list.forEach(id => { const r = rows.find(x => x.jobId === id); if (r && !r.email && typed[id]) m[id] = String(typed[id]).trim(); });
    return m;
  };
  const send = async (only) => {
    const list = only ? [only.jobId] : ids.filter(id => { const r = rows.find(x => x.jobId === id); return r && reminderCanSend(r, typed[id]); });
    if (!list.length) return;
    const again = rows.filter(r => list.indexOf(r.jobId) >= 0 && r.remindedAt).length;
    const msg = only
      ? 'Email ' + (only.clientCompany || only.clientName) + ' (' + (only.email || String(typed[only.jobId] || '').trim()) + ') a retest reminder now?'
        + (only.remindedAt ? '\n\nThey already had one for this due date.' : '')
      : 'Email ' + list.length + (list.length === 1 ? ' customer' : ' customers') + ' a retest reminder?'
        + (again ? '\n\n' + again + ' of them already had one for this due date.' : '');
    if (!window.confirm(msg)) return;
    setSending(true); setError(''); setResults(null);
    try {
      const d = await remindersCall(cfg, 'send', { body: { jobIds: list, force: again > 0, to: toMap(list) } });
      setResults(d.results || []);
      await load(range);
    } catch (err) {
      setError(err.message || String(err));
    }
    setSending(false);
  };

  const chip = (cls, text) => e('span', { className: 'inline-block text-[11px] font-semibold px-2 py-0.5 rounded-full ' + cls }, text);

  const tabs = e('div', { className: 'flex gap-1 mt-3 bg-slate-100 rounded-xl p-1' },
    [['retest', 'Retest reminders'], ['reviews', 'Review requests']].map(([k, label]) => e('button', {
      key: k, type: 'button', 'aria-pressed': tab === k, onClick: () => setTab(k),
      className: 'flex-1 h-10 rounded-lg text-sm font-semibold ' + (tab === k ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500')
    }, label)));

  if (tab === 'reviews') {
    return e('div', { className: 'bg-white border-2 border-blue-200 rounded-xl p-4 md:p-5 mb-5' },
      e('div', { className: 'flex items-start justify-between gap-3 mb-1' },
        e('h2', { className: 'text-lg font-bold text-slate-800' }, 'Reminders'),
        e('button', { type: 'button', onClick: onClose, className: 'shrink-0 h-9 px-3 rounded-lg text-sm font-semibold text-slate-500 hover:bg-slate-100' }, 'Close')),
      tabs,
      e(ReviewRequests, { cfg: cfg }));
  }

  return e('div', { className: 'bg-white border-2 border-blue-200 rounded-xl p-4 md:p-5 mb-5' },
    e('div', { className: 'flex items-start justify-between gap-3 mb-1' },
      e('div', null,
        e('h2', { className: 'text-lg font-bold text-slate-800' }, 'Reminders'),
        e('p', { className: 'text-xs text-slate-500 mt-0.5' },
          'Each client + site\u2019s latest job. You can send to anyone with an email, whenever you like; the ones due within ',
          (data && data.daysBefore) || 7, ' days that haven\u2019t had a reminder are ticked for you.')),
      e('button', { type: 'button', onClick: onClose, className: 'shrink-0 h-9 px-3 rounded-lg text-sm font-semibold text-slate-500 hover:bg-slate-100' }, 'Close')),
    tabs,

    e('div', { className: 'flex flex-wrap gap-2 mt-3' },
      [[30, 'Next 30 days'], [90, 'Next 90 days'], [365, 'Next 12 months']].map(([d, label]) => e('button', {
        key: d, type: 'button', 'aria-pressed': range === d, onClick: () => changeRange(d),
        className: 'h-9 px-3.5 rounded-full text-sm font-semibold border ' + (range === d ? 'bg-slate-800 border-slate-800 text-white' : 'bg-white border-slate-300 text-slate-600')
      }, label))),

    error && e('div', { className: 'my-3 text-sm bg-red-50 border border-red-200 text-red-700 rounded-lg p-3' }, error),
    loading && e('div', { className: 'py-6 text-center text-sm text-slate-400' }, 'Loading…'),

    !loading && !error && rows.length === 0 && e('div', { className: 'py-6 text-center text-sm text-slate-500' },
      'Nobody is due in the next ' + (range === 365 ? '12 months' : range + ' days') + '.'),

    results && e('div', { className: 'my-3 text-sm bg-slate-50 border border-slate-200 rounded-lg p-3' },
      e('div', { className: 'font-semibold text-slate-700 mb-1' },
        results.filter(r => r.status === 'sent').length + ' sent'
        + (results.some(r => r.status !== 'sent') ? ', ' + results.filter(r => r.status !== 'sent').length + ' not sent' : '')),
      results.filter(r => r.status !== 'sent').map(r => e('div', { key: r.jobId, className: 'text-xs text-amber-800' },
        (r.clientName || r.jobId) + ': ' + (r.reason || r.status)))),

    !loading && rows.length > 0 && e('div', { className: 'flex flex-col gap-2 mt-3' },
      rows.map(r => {
        const can = reminderCanSend(r, typed[r.jobId]);
        const on = !!picked[r.jobId];
        const tone = r.daysUntil < 0 ? 'bg-red-100 text-red-700' : r.daysUntil <= ((data && data.daysBefore) || 7) ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-600';
        return e('label', {
          key: r.jobId,
          className: 'flex items-start gap-3 rounded-xl border p-3 ' + (can ? 'cursor-pointer ' : '') + (on && can ? 'border-blue-400 bg-blue-50/50' : 'border-slate-200')
        },
          e('input', {
            type: 'checkbox', className: 'w-5 h-5 mt-0.5 shrink-0', disabled: !can, checked: on && can,
            onChange: ev => setPicked(Object.assign({}, picked, { [r.jobId]: ev.target.checked }))
          }),
          e('div', { className: 'flex-1 min-w-0' },
            e('div', { className: 'flex flex-wrap items-center gap-x-2 gap-y-1' },
              e('span', { className: 'font-semibold text-slate-800' }, r.clientCompany || r.clientName || 'No name'),
              chip(tone, reminderWhen(r))),
            r.siteAddress && e('div', { className: 'text-xs text-slate-600 mt-0.5' }, r.siteAddress),
            e('div', { className: 'text-xs text-slate-500 mt-0.5' },
              'Due ' + formatDisplayDate(r.nextTestDate) + ' · last tested ' + formatDisplayDate(r.testDate)
              + (r.itemCount ? ' \u00b7 ' + r.itemCount + ' items' : '') + (r.estimate > 0 ? ' \u00b7 about $' + Number(r.estimate).toFixed(2) : '') + (r.certNumber ? ' \u00b7 ' + r.certNumber : '')),
            e('div', { className: 'flex flex-wrap items-center gap-1.5 mt-1.5' },
              r.email ? e('span', { className: 'text-xs text-slate-600 break-all' }, r.email)
                      : chip('bg-amber-100 text-amber-800', 'No email on file' + (r.phone ? ' \u2013 phone ' + r.phone : '')),
              r.optedOut && chip('bg-slate-200 text-slate-600', 'Unsubscribed'),
              r.optedOut && e('button', {
                type: 'button', onClick: ev => { ev.preventDefault(); resubscribe(r); },
                className: 'text-xs font-semibold text-slate-600 underline'
              }, 'Resubscribe'),
              r.remindedAt && chip('bg-emerald-100 text-emerald-700', 'Reminded ' + reminderLocalDate(r.remindedAt)),
              r.failedAt && !r.remindedAt && chip('bg-red-100 text-red-700', 'Last send failed'),
              r.bookedAt && chip('bg-blue-100 text-blue-700', 'Booking requested ' + reminderLocalDate(r.bookedAt)),
              can && e('button', {
                type: 'button',
                onClick: ev => { ev.preventDefault(); showPreview(r); },
                className: 'text-xs font-semibold text-blue-700 underline ml-1'
              }, 'Preview'),
              can && e('button', {
                type: 'button', disabled: sending,
                onClick: ev => { ev.preventDefault(); send(r); },
                className: 'ml-auto h-9 px-3.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold disabled:opacity-40'
              }, r.remindedAt ? 'Send again' : 'Send now')),
            !r.email && !r.optedOut && e('input', {
              type: 'email', inputMode: 'email', autoComplete: 'off',
              placeholder: 'Type their email to send',
              value: typed[r.jobId] || '',
              onClick: ev => ev.preventDefault(),
              onChange: ev => {
                const v = ev.target.value;
                setTyped(Object.assign({}, typed, { [r.jobId]: v }));
                if (REMINDER_EMAIL_RE.test(v.trim())) setPicked(Object.assign({}, picked, { [r.jobId]: true }));
              },
              className: 'mt-2 w-full h-10 px-3 rounded-lg border border-slate-300 text-sm'
            })));
      })),

    !loading && rows.length > 0 && e('div', { className: 'sticky bottom-0 z-10 mt-4 -mx-4 md:-mx-5 -mb-4 md:-mb-5 px-4 md:px-5 py-3 flex flex-wrap items-center gap-3 bg-white border-t border-slate-200 rounded-b-xl', style: { paddingBottom: 'calc(0.75rem + env(safe-area-inset-bottom))' } },
      e('button', {
        type: 'button', onClick: () => send(null), disabled: sending || ids.length === 0,
        className: 'h-12 px-5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm disabled:opacity-40'
      }, sending ? 'Sending…' : ids.length ? 'Send ' + ids.length + (ids.length === 1 ? ' reminder' : ' reminders') : 'Tick customers to remind'),
      resending > 0 && e('span', { className: 'text-xs text-amber-700' }, resending + ' already reminded - they’ll get another')),

    preview && e('div', { className: 'fixed inset-0 z-50 bg-black/50 flex items-end md:items-center justify-center p-0 md:p-6', onClick: () => setPreview(null) },
      e('div', { className: 'bg-white w-full md:max-w-2xl rounded-t-2xl md:rounded-2xl overflow-hidden flex flex-col', style: { maxHeight: '90vh' }, onClick: ev => ev.stopPropagation() },
        e('div', { className: 'p-4 border-b border-slate-200' },
          e('div', { className: 'text-xs text-slate-500' }, 'To: ' + preview.to),
          e('div', { className: 'text-sm font-semibold text-slate-800 mt-0.5' }, preview.subject)),
        e('iframe', { title: 'Reminder preview', srcDoc: preview.html, sandbox: '', className: 'w-full flex-1 border-0', style: { minHeight: '60vh' } }),
        e('button', { type: 'button', onClick: () => setPreview(null), className: 'h-12 font-semibold text-sm text-slate-700 border-t border-slate-200' }, 'Close preview'))));
}

// ---------------------------------------------------------------------------
// Review requests: jobs from the last 60 days (a day or more ago), one per
// customer email, not asked in the last year. Ben ticks and sends.
// ---------------------------------------------------------------------------
function ReviewRequests({ cfg }) {
  const e = React.createElement;
  const [rows, setRows] = useState(null);
  const [error, setError] = useState('');
  const [picked, setPicked] = useState({});
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState('');

  const load = async () => {
    setError('');
    try {
      const d = await remindersCall(cfg, 'reviews');
      setRows(d.rows || []);
      const p = {};
      (d.rows || []).forEach(r => { if (r.email && !r.optedOut && !r.askedAt) p[r.jobId] = true; });
      setPicked(p);
    } catch (err) { setError(err.message || String(err)); setRows([]); }
  };
  React.useEffect(() => { load(); }, []);

  const send = async (only) => {
    const ids = only ? [only.jobId] : Object.keys(picked).filter(k => picked[k]);
    if (!ids.length) return;
    if (!window.confirm('Ask ' + (only ? (only.clientCompany || only.clientName) : ids.length + (ids.length === 1 ? ' customer' : ' customers')) + ' for a Google review?')) return;
    setBusy(true); setResult('');
    try {
      const d = await remindersCall(cfg, 'review_send', { body: { jobIds: ids } });
      const res = d.results || [];
      const sent = res.filter(r => r.status === 'sent').length;
      setResult(sent + ' sent' + (res.length > sent ? ', ' + (res.length - sent) + ' not sent: ' + res.filter(r => r.status !== 'sent').map(r => (r.clientName || '') + ' (' + (r.reason || r.status) + ')').join(', ') : ''));
      await load();
    } catch (err) { setError(err.message || String(err)); }
    setBusy(false);
  };

  if (rows === null) return e('div', { className: 'py-6 text-center text-sm text-slate-400' }, 'Loading\u2026');
  const ids = Object.keys(picked).filter(k => picked[k]);
  return e('div', null,
    e('p', { className: 'text-xs text-slate-500 mt-3' }, 'Customers from the last 60 days. The email thanks them and links to your Google review page.'),
    error && e('div', { className: 'my-3 text-sm bg-red-50 border border-red-200 text-red-700 rounded-lg p-3' }, error),
    result && e('div', { className: 'my-3 text-sm bg-slate-50 border border-slate-200 rounded-lg p-3' }, result),
    rows.length === 0 && !error && e('div', { className: 'py-6 text-center text-sm text-slate-500' }, 'No recent jobs to ask about.'),
    e('div', { className: 'flex flex-col gap-2 mt-3' }, rows.map(r => {
      const can = !!r.email && !r.optedOut;
      return e('label', { key: r.jobId, className: 'flex items-start gap-3 rounded-xl border p-3 ' + (picked[r.jobId] && can ? 'border-blue-400 bg-blue-50/50' : 'border-slate-200') },
        e('input', { type: 'checkbox', className: 'w-5 h-5 mt-0.5 shrink-0', disabled: !can, checked: !!picked[r.jobId] && can,
          onChange: ev => setPicked(Object.assign({}, picked, { [r.jobId]: ev.target.checked })) }),
        e('div', { className: 'flex-1 min-w-0' },
          e('div', { className: 'font-semibold text-slate-800' }, r.clientCompany || r.clientName || 'No name'),
          e('div', { className: 'text-xs text-slate-500' }, 'Tested ' + formatDisplayDate(r.testDate) + (r.siteAddress ? ' \u00b7 ' + r.siteAddress : '')),
          e('div', { className: 'flex flex-wrap items-center gap-1.5 mt-1.5' },
            e('span', { className: 'text-xs text-slate-600 break-all' }, r.email || 'No email on file'),
            r.askedAt && e('span', { className: 'text-[11px] font-semibold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700' }, 'Asked ' + reminderLocalDate(r.askedAt)),
            r.optedOut && e('span', { className: 'text-[11px] font-semibold px-2 py-0.5 rounded-full bg-slate-200 text-slate-600' }, 'Unsubscribed'),
            can && e('button', { type: 'button', disabled: busy, onClick: ev => { ev.preventDefault(); send(r); },
              className: 'ml-auto h-9 px-3.5 rounded-lg bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold disabled:opacity-40' }, r.askedAt ? 'Ask again' : 'Ask now'))));
    })),
    rows.length > 0 && e('div', { className: 'sticky bottom-0 z-10 mt-4 -mx-4 md:-mx-5 -mb-4 md:-mb-5 px-4 md:px-5 py-3 bg-white border-t border-slate-200 rounded-b-xl', style: { paddingBottom: 'calc(0.75rem + env(safe-area-inset-bottom))' } },
      e('button', { type: 'button', onClick: () => send(null), disabled: busy || !ids.length,
        className: 'h-12 px-5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm disabled:opacity-40' },
        busy ? 'Sending\u2026' : ids.length ? 'Ask ' + ids.length + (ids.length === 1 ? ' customer' : ' customers') : 'Tick customers to ask')));
}
