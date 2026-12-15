// City Admin app: CRUD and search for suppliers, crates, staff, stations, rates, payouts,
// carbon credits and the append-only system log.
const root = document.getElementById('admin-app');
const A = {
  logged: false, admin: null, tab: 'overview', q: '', page: 1,
  data: null, state: null, edit: null, msg: '', err: '', loading: false,
  logAction: '', logEntity: '', logFrom: '', logTo: '',
};

const TABS = [
  ['overview', 'Overview', 'home'],
  ['suppliers', 'Suppliers', 'user'],
  ['crates', 'Crates', 'crate'],
  ['staff', 'Staff', 'phone'],
  ['stations', 'Stations', 'scale'],
  ['payouts', 'Payouts', 'coin'],
  ['rates', 'Rates', 'list'],
  ['carbon', 'Carbon Credits', 'cloud'],
  ['logs', 'System Log', 'clock'],
  ['settings', 'Settings', 'help'],
];

const ERR = {
  bad_pin: 'Wrong PIN.',
  admin_login_required: 'Please sign in again.',
  missing_fields: 'Fill in all required fields.',
  bad_mobile: 'Use an 11-digit mobile number starting with 09.',
  mobile_taken: 'That mobile number is already registered.',
  bad_tag: 'Choose a valid tag.',
  use_station_activation: 'Pending or rejected applications are activated in the station app (FR11).',
  consent_required: 'Consent must be recorded before reactivating.',
  use_station_rejection: 'Reject applications in the station app.',
  bad_code: 'Crate code must be 3–12 letters, numbers or dashes.',
  bad_crate: 'Tare must be positive and capacity must be larger than tare.',
  supplier_not_active: 'Choose an active supplier.',
  supplier_required: 'Assign a supplier first.',
  bad_station: 'Choose a station.',
  last_staff: 'Keep at least one active staff member at this station.',
  station_has_staff: 'Deactivate the station staff first.',
  bad_rate: 'Enter a clean rate. Rates must be numbers and cannot be negative.',
  rate_order: 'The minor and existing-supplier rates cannot be higher than the clean rate.',
  pin_taken: 'Another staff account already uses that PIN. Choose a different one.',
  bad_setting: 'That value is not allowed.',
  no_funding: 'Payouts are blocked: no active funding source (FR50).',
  bad_status: 'That status change is not allowed.',
  bad_period: 'Choose a valid period.',
  bad_factor: 'Factor must be between 0 and 10.',
  nothing_to_credit: 'No verified, facility-confirmed loads from additional suppliers in that period.',
  registry_ref_required: 'Enter a registry reference.',
  note_required: 'Enter a note.',
  bad_op: 'That action is not available.',
  not_found: 'Record not found.',
  unknown_entity: 'Unknown section.',
};
const errText = (e) => ERR[e?.code] || e?.message || 'Something went wrong.';
const say = (text) => { A.msg = text; A.err = ''; };
const p2 = (n) => String(n).padStart(2, '0');
const today = () => { const d = new Date(); return `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}`; };
const monthStart = () => { const d = new Date(); return `${d.getFullYear()}-${p2(d.getMonth() + 1)}-01`; };
const localInput = (d = new Date()) => `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}T${p2(d.getHours())}:${p2(d.getMinutes())}`;
const fmtDateTime = (s) => s ? new Date(String(s).replace(' ', 'T')).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—';
const dash = (v) => (v === null || v === undefined || v === '') ? '—' : esc(v);
const idOf = (row) => String(row.id ?? row.code ?? row.k ?? '');

function badge(status) {
  const s = String(status);
  const tone = ['active', 'issued', 'retired', 'sent', 'verified'].includes(s) ? '' : (['rejected', 'failed', 'void', 'lost'].includes(s) ? 'rejected' : 'minor');
  return `<span class="badge ${tone}">${esc(s)}</span>`;
}

function chip(label, attrs = '', cls = 'chip') {
  return `<button class="${cls}" ${attrs}>${esc(label)}</button>`;
}

function chipIcon(label, ico, attrs = '', cls = 'chip') {
  return `<button class="${cls}" ${attrs}>${icon(ico, 17)}<span>${esc(label)}</span></button>`;
}

function notice() {
  return `${A.err ? `<p class="error" role="alert">${esc(A.err)}</p>` : ''}${A.msg ? `<p class="note" role="status">${esc(A.msg)}</p>` : ''}`;
}

function table(headers, rows) {
  return `<div class="admin-table-wrap"><table class="admin-table">
    <thead><tr>${headers.map((h) => `<th>${esc(h)}</th>`).join('')}</tr></thead>
    <tbody>${rows.map((cells) => `<tr>${cells.map((c) => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody>
  </table></div>`;
}

function pager() {
  if (!A.data || A.data.pages <= 1) return '';
  const prev = A.data.page > 1;
  const next = A.data.page < A.data.pages;
  return `<div class="admin-pager">
    ${chip('Previous', `data-act="page" data-page="${A.data.page - 1}" ${prev ? '' : 'disabled'}`)}
    <span class="sub small">Page ${A.data.page} of ${A.data.pages} · ${A.data.total} records</span>
    ${chip('Next', `data-act="page" data-page="${A.data.page + 1}" ${next ? '' : 'disabled'}`)}
  </div>`;
}

function searchForm(placeholder) {
  return `<form id="search-form" class="admin-search">
    <div class="search-field"><span class="search-ico" aria-hidden="true">${icon('search', 20)}</span>
      <input name="q" value="${esc(A.q)}" placeholder="${esc(placeholder)}" aria-label="${esc(placeholder)}"></div>
    ${chipIcon('Search', 'search', 'type="submit"')}
    ${A.q ? chipIcon('Clear', 'x', 'data-act="clear-search" type="button"') : ''}
  </form>`;
}

// ---- Overview ----
function overviewHtml() {
  const c = A.state?.counts || {};
  const stat = (label, value, ico) => `<div class="admin-stat"><i class="stat-ico" aria-hidden="true">${icon(ico, 19)}</i><span>${esc(label)}</span><b>${esc(value)}</b></div>`;
  const recent = A.state?.recent || [];
  const carbon = A.state?.carbon_recent || [];
  return `<section class="admin-grid">
    ${stat('Active suppliers', c.active_suppliers ?? 0, 'user')}
    ${stat('Pending applications', c.pending_suppliers ?? 0, 'clock')}
    ${stat('Active crates', c.active_crates ?? 0, 'crate')}
    ${stat('Active staff', c.staff ?? 0, 'phone')}
    ${stat('Active stations', c.stations ?? 0, 'scale')}
    ${stat('Pending payouts', c.pending_payouts ?? 0, 'coin')}
    ${stat('Carbon credits issued (t CO2e)', Number(c.carbon_issued_tonnes || 0).toFixed(4), 'cloud')}
    ${stat('Carbon credits retired (t CO2e)', Number(c.carbon_retired_tonnes || 0).toFixed(4), 'check')}
  </section>
  <section class="card">
    <div class="spread"><div><h2>Recent system activity</h2><p class="sub small">Every sign-in, change, correction and approval is written here. It cannot be edited.</p></div>${chipIcon('Open system log', 'clock', 'data-tab="logs"')}</div>
    ${recent.length ? table(['Time', 'Actor', 'Action', 'Entity', 'Detail'], recent.map((r) => [
      esc(fmtDateTime(r.created_at)), esc(r.actor), esc(r.action), esc(`${r.entity_type || '—'}${r.entity_id ? ' · ' + r.entity_id : ''}`), esc(r.detail || '—'),
    ])) : '<p class="admin-empty">No activity yet.</p>'}
  </section>
  <section class="card">
    <div class="spread"><div><h2>Carbon credit batches</h2><p class="sub small">Only accepted, facility-confirmed loads from additional suppliers are counted.</p></div>${chipIcon('Open carbon credits', 'cloud', 'data-tab="carbon"')}</div>
    ${carbon.length ? table(['Credit', 'Period', 'Basis', 't CO2e', 'Status'], carbon.map((r) => [
      esc(r.credit_no), `${esc(r.period_start)} to ${esc(r.period_end)}`, esc(kg(r.basis_kg)), Number(r.tonnes_co2e).toFixed(4), badge(r.status),
    ])) : '<p class="admin-empty">No carbon credit batches yet.</p>'}
  </section>`;
}

// ---- Generic lists ----
const GENERIC = {
  suppliers: {
    title: 'Suppliers', sub: 'Create, edit, search and deactivate supplier accounts. Activation stays with station staff (FR11).',
    search: 'Search name, ID, mobile or section', create: 'New supplier',
    headers: ['ID', 'Name', 'Type', 'Section', 'Mobile', 'Status', 'Balance', 'Crates', 'Actions'],
    row: (r) => {
      const acts = [chip('Edit', `data-act="edit" data-entity="suppliers" data-id="${esc(r.id)}"`)];
      if (r.status === 'active') acts.push(chip('Deactivate', `data-act="supplier-status" data-id="${esc(r.id)}" data-status="inactive"`));
      if (r.status === 'inactive') acts.push(chip('Reactivate', `data-act="supplier-status" data-id="${esc(r.id)}" data-status="active"`));
      if (r.status === 'pending') acts.push('<span class="badge minor">Station activation</span>');
      return [esc(r.id), esc(r.name), esc(r.type), esc(r.section), esc(r.mobile), badge(r.status), esc(peso(r.balance)), esc(r.crate_count), `<div class="admin-actions">${acts.join('')}</div>`];
    },
  },
  crates: {
    title: 'Crates', sub: 'Create crates, edit tare and capacity, and reassign, retire or report a crate lost. History is kept (FR6).',
    search: 'Search crate code, supplier or status', create: 'New crate',
    headers: ['Code', 'Supplier', 'Tare', 'Capacity', 'Status', 'Actions'],
    row: (r) => {
      const acts = [chip('Edit', `data-act="edit" data-entity="crates" data-id="${esc(r.code)}"`)];
      if (r.status === 'active') {
        acts.push(chip('Retire', `data-act="crate-op" data-code="${esc(r.code)}" data-op="retire"`));
        acts.push(chip('Lost', `data-act="crate-op" data-code="${esc(r.code)}" data-op="lost"`));
      } else {
        acts.push(chip('Reactivate', `data-act="crate-op" data-code="${esc(r.code)}" data-op="activate"`));
      }
      return [esc(r.code), esc(r.supplier_name || 'Unassigned'), esc(kg(r.tare_kg)), esc(kg(r.capacity_kg)), badge(r.status), `<div class="admin-actions">${acts.join('')}</div>`];
    },
  },
  staff: {
    title: 'Staff', sub: 'Add, edit and deactivate station staff accounts. PINs are never shown.',
    search: 'Search staff name or station', create: 'New staff account',
    headers: ['Name', 'Station', 'Status', 'Actions'],
    row: (r) => {
      const active = Number(r.is_active) === 1;
      const acts = [chip('Edit', `data-act="edit" data-entity="staff" data-id="${esc(r.id)}"`)];
      acts.push(chip(active ? 'Deactivate' : 'Activate', `data-act="staff-status" data-id="${esc(r.id)}" data-active="${active ? '0' : '1'}"`));
      return [esc(r.name), esc(r.station), badge(active ? 'active' : 'inactive'), `<div class="admin-actions">${acts.join('')}</div>`];
    },
  },
  stations: {
    title: 'Stations', sub: 'Add, rename and deactivate weigh stations without losing their history (FR78).',
    search: 'Search station name', create: 'New station',
    headers: ['Station', 'Active staff', 'Drop-offs', 'Status', 'Actions'],
    row: (r) => {
      const active = Number(r.is_active) === 1;
      const acts = [chip('Edit', `data-act="edit" data-entity="stations" data-id="${esc(r.id)}"`)];
      acts.push(chip(active ? 'Deactivate' : 'Activate', `data-act="station-status" data-id="${esc(r.id)}" data-active="${active ? '0' : '1'}"`));
      return [esc(r.name), esc(r.staff_count), esc(r.dropoff_count), badge(active ? 'active' : 'inactive'), `<div class="admin-actions">${acts.join('')}</div>`];
    },
  },
  rates: {
    title: 'Rates', sub: 'Rates are versioned. A change adds a new row; past values stay for old drop-offs (FR36, FR41).',
    search: 'Search changed by or clean rate', create: 'New rate version',
    headers: ['Effective from', 'Clean / kg', 'Minor / kg', 'Existing bonus / kg', 'Changed by'],
    row: (r) => [esc(fmtDateTime(r.effective_at)), esc(peso(r.clean)), r.minor === null ? '[TBD]' : esc(peso(r.minor)), r.existing_bonus === null ? '[TBD]' : esc(peso(r.existing_bonus)), esc(r.changed_by)],
  },
  settings: {
    title: 'Settings', sub: 'City-specific values are settings, not code (NFR13). Each change is written to the system log.',
    search: 'Search key, value or note', create: '',
    headers: ['Key', 'Value', 'Note', 'Actions'],
    row: (r) => [esc(r.k), esc(r.k === 'admin_pin' ? '••••••' : r.v), esc(r.note || '—'), `<div class="admin-actions">${chip('Edit', `data-act="edit" data-entity="settings" data-id="${esc(r.k)}"`)}</div>`],
  },
};

function genericHtml(entity) {
  const def = GENERIC[entity];
  const rows = A.data?.rows || [];
  return `<section class="card">
    <div class="spread"><div><h2>${esc(def.title)}</h2><p class="sub small">${esc(def.sub)}</p></div>
      ${def.create ? `<button class="btn compact" data-act="new" data-entity="${entity}">${icon('plus', 18)}<span>${esc(def.create)}</span></button>` : ''}</div>
    ${searchForm(def.search)}
    ${rows.length ? table(def.headers, rows.map(def.row)) : `<p class="admin-empty">${A.data ? 'No matches.' : 'Loading…'}</p>`}
    ${pager()}
  </section>
  ${A.edit?.entity === entity ? formHtml(entity, A.edit.row, A.edit.isNew) : ''}`;
}

// ---- Payouts ----
function payoutsHtml() {
  const rows = A.data?.rows || [];
  const threshold = A.state?.settings?.find((s) => s.k === 'payout_threshold')?.v;
  const funding = A.state?.settings?.find((s) => s.k === 'funding_active')?.v === '1';
  return `<section class="card">
    <div class="spread"><div><h2>Payouts</h2><p class="sub small">Threshold ${esc(peso(threshold))} · Funding source ${funding ? 'active' : 'blocked'}</p></div>
      <div class="admin-actions">${chipIcon('Generate payout list', 'plus', 'data-act="payout-generate"')}${chipIcon('Approve list', 'check', 'data-act="payout-approve"')}</div></div>
    ${searchForm('Search reference, supplier or status')}
    ${rows.length ? table(['Reference', 'Supplier', 'Amount', 'Status', 'Approved', 'Actions'], rows.map((r) => {
      const acts = [];
      if (r.status === 'pending' && r.approved_at) {
        acts.push(chip('Sent', `data-act="payout-mark" data-id="${esc(r.id)}" data-status="sent"`));
        acts.push(chip('Failed', `data-act="payout-mark" data-id="${esc(r.id)}" data-status="failed"`));
      }
      if (r.status === 'sent') acts.push(chip('Returned', `data-act="payout-mark" data-id="${esc(r.id)}" data-status="returned"`));
      return [esc(r.ref || '—'), esc(r.name), esc(peso(r.amount)), badge(r.status), r.approved_at ? 'yes' : 'no', `<div class="admin-actions">${acts.join('') || '—'}</div>`];
    })) : `<p class="admin-empty">${A.data ? 'No payouts.' : 'Loading…'}</p>`}
    ${pager()}
  </section>`;
}

// ---- Carbon credits ----
function carbonHtml() {
  const c = A.state?.counts || {};
  const rows = A.data?.rows || [];
  const factor = A.state?.settings?.find((s) => s.k === 'carbon_factor_kg_co2e_per_kg')?.v || '0.5800';
  const registry = A.state?.settings?.find((s) => s.k === 'carbon_registry')?.v || '';
  const stat = (label, value, ico) => `<div class="admin-stat"><i class="stat-ico" aria-hidden="true">${icon(ico, 19)}</i><span>${esc(label)}</span><b>${esc(value)}</b></div>`;
  return `<section class="admin-grid">
    ${stat('Draft batches', c.carbon_draft ?? 0, 'clock')}
    ${stat('Verified batches', c.carbon_verified ?? 0, 'check')}
    ${stat('Issued batches', c.carbon_issued ?? 0, 'cloud')}
    ${stat('Retired batches', c.carbon_retired ?? 0, 'coin')}
    ${stat('Issued t CO2e', Number(c.carbon_issued_tonnes || 0).toFixed(4), 'cloud')}
    ${stat('Retired t CO2e', Number(c.carbon_retired_tonnes || 0).toFixed(4), 'check')}
  </section>
  <section class="card">
    <h2>Generate a carbon credit batch</h2>
    <p class="sub small">Counts accepted, facility-confirmed loads from suppliers tagged additional. Each load can be counted once. Registry: ${esc(registry || '[TBD]')}.</p>
    <form id="carbon-generate-form" class="admin-form">
      <div class="grid">
        <label class="field">Period start<input type="date" name="period_start" value="${monthStart()}" required></label>
        <label class="field">Period end<input type="date" name="period_end" value="${today()}" required></label>
        <label class="field">Factor (kg CO2e per kg)<input type="number" name="factor" step="0.0001" min="0.0001" max="10" value="${esc(factor)}" required></label>
        <label class="field">Notes<input name="notes" maxlength="240" placeholder="Optional"></label>
      </div>
      <button class="btn compact" type="submit">${icon('plus', 18)}<span>Generate draft</span></button>
    </form>
  </section>
  <section class="card">
    <div class="spread"><div><h2>Carbon credit batches</h2><p class="sub small">Draft → verified → issued → retired. Void cancels a draft or verified batch.</p></div></div>
    ${searchForm('Search credit number, status, registry or notes')}
    ${rows.length ? table(['Credit', 'Period', 'Basis', 'Factor', 't CO2e', 'Status', 'Registry', 'Actions'], rows.map((r) => {
      const acts = [];
      if (r.status === 'draft') {
        acts.push(chip('Verify', `data-act="carbon-op" data-id="${esc(r.id)}" data-op="verify"`));
        acts.push(chip('Void', `data-act="carbon-op" data-id="${esc(r.id)}" data-op="void"`));
      }
      if (r.status === 'verified') {
        acts.push(chip('Issue', `data-act="carbon-op" data-id="${esc(r.id)}" data-op="issue"`));
        acts.push(chip('Void', `data-act="carbon-op" data-id="${esc(r.id)}" data-op="void"`));
      }
      if (r.status === 'issued') acts.push(chip('Retire', `data-act="carbon-op" data-id="${esc(r.id)}" data-op="retire"`));
      if (['issued', 'retired'].includes(r.status)) acts.push(chip('Export CSV', `data-act="carbon-export" data-id="${esc(r.id)}"`));
      return [esc(r.credit_no), `${esc(r.period_start)} to ${esc(r.period_end)}`, esc(kg(r.basis_kg)), esc(r.factor_kg_co2e_per_kg), Number(r.tonnes_co2e).toFixed(4), badge(r.status), esc(r.registry_ref || '—'), `<div class="admin-actions">${acts.join('') || '—'}</div>`];
    })) : `<p class="admin-empty">${A.data ? 'No carbon credit batches.' : 'Loading…'}</p>`}
    ${pager()}
  </section>`;
}

// ---- System log ----
function logsHtml() {
  const rows = A.data?.rows || [];
  const actions = ['', 'sign_in', 'sign_out', 'supplier_create', 'supplier_update', 'crate_create', 'crate_update', 'crate_reassign', 'crate_retire', 'crate_lost', 'staff_create', 'staff_update', 'station_create', 'station_update', 'rate_create', 'setting_update', 'payout_list', 'payout_approve', 'payout_sent', 'payout_failed', 'payout_returned', 'carbon_generate', 'carbon_verify', 'carbon_issue', 'carbon_retire', 'carbon_void', 'dropoff', 'correction', 'activate', 'reject', 'calibration', 'manifest'];
  const entities = ['', 'session', 'supplier', 'crate', 'staff', 'station', 'rate', 'setting', 'payout', 'carbon_credit', 'dropoff', 'database'];
  const beforeAfter = (r) => {
    if (!r.before_data && !r.after_data) return '';
    const pretty = (s) => { try { return JSON.stringify(JSON.parse(s), null, 2); } catch (e) { return s; } };
    return `<details><summary>Before / after</summary><pre class="admin-pre">${esc(`Before:\n${pretty(r.before_data || 'null')}\n\nAfter:\n${pretty(r.after_data || 'null')}`)}</pre></details>`;
  };
  return `<section class="card">
    <div class="spread"><div><h2>System log</h2><p class="sub small">Append-only record of sign-ins, changes, corrections, reviews and approvals (FR79). Search and filter only; rows cannot be edited or deleted.</p></div></div>
    <form id="log-filter" class="admin-filters">
      <label class="field">Search<input name="q" value="${esc(A.q)}" placeholder="Actor, action, entity or detail"></label>
      <label class="field">Action<select name="log_action">${actions.map((a) => `<option value="${esc(a)}" ${A.logAction === a ? 'selected' : ''}>${esc(a || 'All actions')}</option>`).join('')}</select></label>
      <label class="field">Entity<select name="log_entity">${entities.map((e) => `<option value="${esc(e)}" ${A.logEntity === e ? 'selected' : ''}>${esc(e || 'All entities')}</option>`).join('')}</select></label>
      <label class="field">From<input type="date" name="from" value="${esc(A.logFrom)}"></label>
      <label class="field">To<input type="date" name="to" value="${esc(A.logTo)}"></label>
      <button class="chip" type="submit">Apply filters</button>
    </form>
    ${rows.length ? table(['Time', 'Actor', 'Action', 'Entity', 'Detail', 'Snapshot'], rows.map((r) => [
      esc(fmtDateTime(r.created_at)), esc(r.actor), esc(r.action), esc(`${r.entity_type || '—'}${r.entity_id ? ' · ' + r.entity_id : ''}`), esc(r.detail || '—'), beforeAfter(r),
    ])) : `<p class="admin-empty">${A.data ? 'No log entries match.' : 'Loading…'}</p>`}
    ${pager()}
  </section>`;
}

// ---- Forms ----
const FIELDS = {
  suppliers: [
    { k: 'name', label: 'Name', required: true },
    { k: 'type', label: 'Type', type: 'select', options: [['vendor', 'Vendor'], ['coop', 'Co-op'], ['household', 'Household']] },
    { k: 'section', label: 'Market section or farm', required: true },
    { k: 'mobile', label: 'Mobile number', required: true, placeholder: '09XXXXXXXXX' },
    { k: 'payout_channel', label: 'Payout channel', type: 'select', options: [['gcash', 'GCash'], ['bank', 'Bank']] },
    { k: 'payout_account', label: 'Payout account', required: true },
    { k: 'tag', label: 'Diversion tag', type: 'select', options: [['', 'Not set'], ['additional', 'Additional'], ['existing', 'Existing']] },
    { k: 'lang', label: 'SMS language', type: 'select', options: [['fil', 'Filipino'], ['ilo', 'Ilokano'], ['en', 'English']] },
    { k: 'status', label: 'Status', type: 'select', options: [['pending', 'Pending'], ['active', 'Active'], ['inactive', 'Inactive'], ['rejected', 'Rejected']], editOnly: true },
    { k: 'ubak', label: 'Scraps also go to animal-feed (ubak) collectors', type: 'checkbox' },
  ],
  crates: [
    { k: 'code', label: 'Crate code', required: true, readonlyOnEdit: true, placeholder: 'CR-0207C' },
    { k: 'supplier_id', label: 'Assigned supplier', type: 'select', optionsFrom: 'suppliers' },
    { k: 'tare_kg', label: 'Tare weight (kg)', type: 'number', step: '0.1', required: true },
    { k: 'capacity_kg', label: 'Capacity (kg)', type: 'number', step: '0.1', required: true },
  ],
  staff: [
    { k: 'name', label: 'Name', required: true },
    { k: 'station_id', label: 'Station', type: 'select', optionsFrom: 'stations' },
    { k: 'pin', label: 'PIN', placeholder: '4–10 digits; leave blank to keep' },
    { k: 'is_active', label: 'Active', type: 'checkbox', editOnly: true, default: true },
  ],
  stations: [
    { k: 'name', label: 'Station name', required: true },
    { k: 'is_active', label: 'Active', type: 'checkbox', editOnly: true, default: true },
  ],
  rates: [
    { k: 'effective_at', label: 'Effective from', type: 'datetime-local', required: true, default: localInput() },
    { k: 'clean', label: 'Clean rate per kg', type: 'number', step: '0.01', required: true },
    { k: 'minor', label: 'Minor contamination rate per kg (blank = TBD)', type: 'number', step: '0.01' },
    { k: 'existing_bonus', label: 'Existing supplier bonus per kg (blank = TBD)', type: 'number', step: '0.01' },
  ],
};

function settingFields(row) {
  const key = row.k;
  let value = { k: 'v', label: 'Value', required: true };
  if (['baseline_mode', 'funding_active'].includes(key)) {
    value = { k: 'v', label: 'Value', type: 'select', options: [['0', 'Off'], ['1', 'On']] };
  } else if (key === 'admin_pin') {
    value = { k: 'v', label: 'Value', type: 'password' };
  } else if (['payout_threshold', 'flag_jump_multiple', 'carbon_factor_kg_co2e_per_kg'].includes(key)) {
    value = { k: 'v', label: 'Value', type: 'number', step: '0.0001' };
  }
  return [{ k: 'k', label: 'Key', readonly: true }, value, { k: 'note', label: 'Note', readonly: true }];
}

function fieldHtml(f, row, isNew) {
  let v = row?.[f.k];
  if (v === null || v === undefined) v = f.default ?? '';
  if (f.type === 'checkbox') {
    const on = v === true || Number(v) === 1 || v === '1';
    return `<label class="check"><input type="checkbox" name="${f.k}" ${on ? 'checked' : ''}><span>${esc(f.label)}</span></label>`;
  }
  if (f.type === 'datetime-local') v = String(v).replace(' ', 'T').slice(0, 16);
  if (f.type === 'select') {
    let opts = f.options || [];
    if (f.optionsFrom === 'suppliers') {
      opts = [['', 'Unassigned'], ...(A.state?.supplier_options || []).map((s) => [s.id, `${s.name} (${s.status})`])];
    }
    if (f.optionsFrom === 'stations') {
      opts = (A.state?.station_options || []).map((s) => [String(s.id), `${s.name}${Number(s.is_active) === 1 ? '' : ' (inactive)'}`]);
    }
    return `<label class="field">${esc(f.label)}<select name="${f.k}">${opts.map(([val, label]) => `<option value="${esc(val)}" ${String(v) === String(val) ? 'selected' : ''}>${esc(label)}</option>`).join('')}</select></label>`;
  }
  const attrs = [];
  if (f.required) attrs.push('required');
  if (f.readonly) attrs.push('readonly');
  if (f.readonlyOnEdit && !isNew) attrs.push('readonly');
  if (f.type === 'number') attrs.push(`step="${f.step || '0.01'}"`);
  if (f.placeholder) attrs.push(`placeholder="${esc(f.placeholder)}"`);
  return `<label class="field">${esc(f.label)}<input type="${f.type || 'text'}" name="${f.k}" value="${esc(v)}" ${attrs.join(' ')}></label>`;
}

function formHtml(entity, row, isNew) {
  const fields = entity === 'settings' ? settingFields(row) : (FIELDS[entity] || []);
  const visible = fields.filter((f) => !(f.editOnly && isNew));
  const title = isNew ? `New ${entity.replace(/s$/, '')}` : `Edit ${entity.replace(/s$/, '')}`;
  return `<section class="card admin-form">
    <div class="spread"><h2>${esc(title)}</h2>${chip('Cancel', 'data-act="cancel-edit"')}</div>
    ${entity === 'suppliers' && !isNew && ['pending', 'rejected'].includes(row.status) ? '<p class="note small">Pending and rejected applications are activated or rejected in the station app (FR11).</p>' : ''}
    <form id="admin-form" data-entity="${entity}" data-id="${esc(idOf(row))}">
      <div class="grid">${visible.map((f) => fieldHtml(f, row, isNew)).join('')}</div>
      <button class="btn compact" type="submit">Save</button>
    </form>
  </section>`;
}

function formValues(form) {
  const data = {};
  for (const el of form.elements) {
    if (!el.name) continue;
    data[el.name] = el.type === 'checkbox' ? el.checked : el.value;
  }
  return data;
}

// ---- Login and shell ----
function loginHtml() {
  return `<section class="card admin-login">
    <img src="${APP_ROOT}assets/images/logo.png" alt="WasteLedger PH" width="84" height="84" class="logo">
    <h1 class="center">City Admin</h1>
    <p class="sub center">Sign in to manage suppliers, rates, payouts, carbon credits and the system log.</p>
    ${notice()}
    <form id="admin-login-form">
      <label class="field">Admin PIN<input name="pin" type="password" inputmode="numeric" autocomplete="current-password" required autofocus></label>
      <button class="btn compact" type="submit">${icon('check', 18)}<span>Sign in</span></button>
    </form>
    <p class="sub small center">Demo PIN: 9999</p>
    <p class="center"><a href="${APP_ROOT}index.html">Back to launcher</a></p>
  </section>`;
}

function toolbar() {
  return `<header class="admin-toolbar">
    <div class="row"><img src="${APP_ROOT}assets/images/logo.png" alt="" width="56" height="56"><div><h1>WasteLedger City Admin</h1><p class="sub">${esc(A.admin?.name || 'City Admin')} · sample data only</p></div></div>
    <div class="admin-actions"><a class="chip" href="${APP_ROOT}index.html">${icon('home', 17)}<span>Launcher</span></a>${chipIcon('Sign out', 'logout', 'data-act="logout"')}</div>
  </header>`;
}

function tabs() {
  return `<nav class="admin-tabs" aria-label="Admin sections">${TABS.map(([key, label, ico]) => `<button class="admin-tab" data-tab="${key}" ${A.tab === key ? 'aria-current="page"' : ''}>${icon(ico, 18)}<span>${esc(label)}</span></button>`).join('')}</nav>`;
}

function content() {
  if (A.tab === 'overview') return overviewHtml();
  if (A.tab === 'payouts') return payoutsHtml();
  if (A.tab === 'carbon') return carbonHtml();
  if (A.tab === 'logs') return logsHtml();
  return genericHtml(A.tab);
}

function render() {
  if (!A.logged) { root.innerHTML = loginHtml(); return; }
  root.innerHTML = `<div class="admin-shell">${toolbar()}${notice()}${tabs()}${content()}</div>`;
}

// ---- Data loading ----
async function load() {
  A.loading = true;
  A.err = '';
  try {
    const state = await api('admin', 'state');
    if (!state.logged_in) {
      A.logged = false;
      A.state = null;
      A.data = null;
      render();
      return;
    }
    A.logged = true;
    A.state = state;
    A.admin = state.admin;
    if (A.tab === 'overview') {
      A.data = null;
    } else {
      const params = { entity: A.tab, q: A.q, page: A.page };
      if (A.tab === 'logs') {
        params.log_action = A.logAction;
        params.log_entity = A.logEntity;
        params.from = A.logFrom;
        params.to = A.logTo;
      }
      A.data = await api('admin', 'list', params);
    }
  } catch (e) {
    if (e.status === 401) {
      A.logged = false;
      A.state = null;
      A.data = null;
    } else {
      A.err = errText(e);
    }
  } finally {
    A.loading = false;
  }
  render();
}

// ---- Actions ----
async function supplierStatus(id, status) {
  const row = (A.data?.rows || []).find((r) => String(r.id) === String(id));
  if (!row) return;
  if (!confirm(`${status === 'inactive' ? 'Deactivate' : 'Reactivate'} ${row.name}?`)) return;
  try {
    await api('admin', 'supplier_save', {
      id, name: row.name, type: row.type, section: row.section, mobile: row.mobile,
      payout_channel: row.payout_channel, payout_account: row.payout_account,
      tag: row.tag, lang: row.lang, ubak: Number(row.ubak) === 1, status,
    });
    say(status === 'inactive' ? 'Supplier deactivated.' : 'Supplier reactivated.');
    await load();
  } catch (e) { A.err = errText(e); render(); }
}

async function staffStatus(id, active) {
  const row = (A.data?.rows || []).find((r) => String(r.id) === String(id));
  if (!row) return;
  if (!confirm(`${active ? 'Activate' : 'Deactivate'} ${row.name}?`)) return;
  try {
    await api('admin', 'staff_save', { id: row.id, name: row.name, station_id: row.station_id, pin: '', is_active: active });
    say('Staff account updated.');
    await load();
  } catch (e) { A.err = errText(e); render(); }
}

async function stationStatus(id, active) {
  const row = (A.data?.rows || []).find((r) => String(r.id) === String(id));
  if (!row) return;
  if (!confirm(`${active ? 'Activate' : 'Deactivate'} ${row.name}?`)) return;
  try {
    await api('admin', 'station_save', { id: row.id, name: row.name, is_active: active });
    say('Station updated.');
    await load();
  } catch (e) { A.err = errText(e); render(); }
}

async function payoutAction(op, extra = {}) {
  try {
    const r = await api('admin', 'payout_op', { op, ...extra });
    if (op === 'generate') say(`${r.made} supplier${r.made === 1 ? '' : 's'} added to the payout list.`);
    else if (op === 'approve') say(`${r.approved} payout${r.approved === 1 ? '' : 's'} approved.`);
    else say('Payout updated.');
    await load();
  } catch (e) { A.err = errText(e); render(); }
}

async function carbonAction(id, op) {
  const data = { id, op };
  if (op === 'issue') {
    const ref = prompt('Registry reference for this issuance:');
    if (!ref) return;
    data.registry_ref = ref;
  }
  if (op === 'retire') {
    const note = prompt('Retirement note (beneficiary or use):');
    if (!note) return;
    data.note = note;
  }
  if (op === 'void') {
    const note = prompt('Reason for voiding this batch:');
    if (!note) return;
    data.note = note;
  }
  try {
    await api('admin', 'carbon_op', data);
    say(`Carbon credit batch ${op}.`);
    await load();
  } catch (e) { A.err = errText(e); render(); }
}

document.addEventListener('click', async (ev) => {
  const tab = ev.target.closest('[data-tab]');
  if (tab && !tab.disabled) {
    A.tab = tab.dataset.tab;
    A.q = '';
    A.page = 1;
    A.edit = null;
    A.msg = '';
    A.err = '';
    await load();
    return;
  }
  const el = ev.target.closest('[data-act]');
  if (!el || el.disabled) return;
  const act = el.dataset.act;
  if (act === 'logout') {
    try { await api('admin', 'logout', {}); } catch (e) { /* already signed out */ }
    A.logged = false;
    A.admin = null;
    A.state = null;
    A.data = null;
    A.edit = null;
    A.msg = '';
    A.err = '';
    render();
    return;
  }
  if (act === 'new') {
    A.edit = { entity: el.dataset.entity, row: {}, isNew: true };
    render();
    return;
  }
  if (act === 'edit') {
    const entity = el.dataset.entity;
    const id = el.dataset.id;
    const row = (A.data?.rows || []).find((r) => idOf(r) === String(id));
    if (!row) return;
    A.edit = { entity, row: { ...row }, isNew: false };
    render();
    return;
  }
  if (act === 'cancel-edit') { A.edit = null; render(); return; }
  if (act === 'clear-search') { A.q = ''; A.page = 1; await load(); return; }
  if (act === 'page') { A.page = Number(el.dataset.page) || 1; await load(); return; }
  if (act === 'supplier-status') { await supplierStatus(el.dataset.id, el.dataset.status); return; }
  if (act === 'staff-status') { await staffStatus(el.dataset.id, el.dataset.active === '1'); return; }
  if (act === 'station-status') { await stationStatus(el.dataset.id, el.dataset.active === '1'); return; }
  if (act === 'crate-op') {
    if (!confirm(`${el.dataset.op === 'retire' ? 'Retire' : el.dataset.op === 'lost' ? 'Report lost' : 'Reactivate'} crate ${el.dataset.code}?`)) return;
    try {
      await api('admin', 'crate_op', { code: el.dataset.code, op: el.dataset.op });
      say('Crate updated.');
      await load();
    } catch (e) { A.err = errText(e); render(); }
    return;
  }
  if (act === 'payout-generate') { await payoutAction('generate'); return; }
  if (act === 'payout-approve') {
    if (!confirm('Approve every payout waiting for approval?')) return;
    await payoutAction('approve');
    return;
  }
  if (act === 'payout-mark') { await payoutAction('mark', { id: el.dataset.id, status: el.dataset.status }); return; }
  if (act === 'carbon-op') { await carbonAction(el.dataset.id, el.dataset.op); return; }
  if (act === 'carbon-export') {
    window.open(`${APP_ROOT}api/admin/index.php?action=carbon_csv&id=${encodeURIComponent(el.dataset.id)}`, '_blank');
  }
});

document.addEventListener('submit', async (ev) => {
  const form = ev.target;
  if (form.id === 'admin-login-form') {
    ev.preventDefault();
    A.err = '';
    try {
      await api('admin', 'login', { pin: form.pin.value });
      await load();
    } catch (e) { A.err = errText(e); render(); }
    return;
  }
  if (form.id === 'search-form') {
    ev.preventDefault();
    A.q = new FormData(form).get('q') || '';
    A.page = 1;
    await load();
    return;
  }
  if (form.id === 'log-filter') {
    ev.preventDefault();
    const data = new FormData(form);
    A.q = data.get('q') || '';
    A.logAction = data.get('log_action') || '';
    A.logEntity = data.get('log_entity') || '';
    A.logFrom = data.get('from') || '';
    A.logTo = data.get('to') || '';
    A.page = 1;
    await load();
    return;
  }
  if (form.id === 'carbon-generate-form') {
    ev.preventDefault();
    try {
      const r = await api('admin', 'carbon_generate', formValues(form));
      say(`Draft ${r.credit_no} created: ${kg(r.basis_kg)} basis, ${Number(r.tonnes_co2e).toFixed(4)} t CO2e.`);
      await load();
    } catch (e) { A.err = errText(e); render(); }
    return;
  }
  if (form.id === 'admin-form') {
    ev.preventDefault();
    const entity = form.dataset.entity;
    const id = form.dataset.id;
    const actions = { suppliers: 'supplier_save', crates: 'crate_save', staff: 'staff_save', stations: 'station_save', rates: 'rate_save', settings: 'setting_save' };
    const data = formValues(form);
    if (id) data.id = id;
    if (entity === 'crates' && id) data.code = id;
    if (entity === 'settings') data.k = id;
    try {
      await api('admin', actions[entity], data);
      A.edit = null;
      say('Saved.');
      await load();
    } catch (e) { A.err = errText(e); render(); }
  }
});

(async function start() {
  await load();
})();
