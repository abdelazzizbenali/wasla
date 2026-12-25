/* =====================================================================
   Generic resource screen — driven entirely by the live schema
   ===================================================================== */

import {
  api, state, esc, icon, num, money, sentence, humanize, pill, href,
  metaFor, lookup, lookupLabel, debounce, navigate, relTime, fmtDate,
} from '../core.js';
import {
  dataTable, pager, emptyState, openDrawer, closeDrawer, openModal, closeModal,
  formHTML, enhanceForm, readForm, paintFieldErrors, toast, toastError, confirmDialog,
  cellValue, loadingTable, copyText, qrSVG,
} from '../ui.js';

const PAGE_SIZE = 25;

/* contextual actions per table, rendered inside the record drawer */
const EXTRAS = {
  smart_cards: [{ label: 'Top up card', icon: 'wallet', tone: 'primary', handler: topUpCard }],
  orders: [
    { label: 'Mark as paid', icon: 'card', tone: 'primary', handler: payOrder, when: (row) => row.status === 'pending' },
  ],
  tickets: [
    { label: 'Show QR', icon: 'qr', handler: showTicketQr },
    { label: 'Inspect', icon: 'scan', handler: (row) => navigate(`inspector?code=${encodeURIComponent(row.qr_code)}`) },
  ],
  support_tickets: [{ label: 'Open conversation', icon: 'headset', tone: 'primary', handler: (row) => navigate(`support/${row.support_id}`) }],
  refunds: [
    { label: 'Approve', icon: 'check', handler: (row) => decideRefund(row, 'approved'), when: (row) => row.status === 'requested' },
    { label: 'Reject', icon: 'x', tone: 'danger', handler: (row) => decideRefund(row, 'rejected'), when: (row) => row.status === 'requested' },
    { label: 'Mark processed', icon: 'check', tone: 'primary', handler: (row) => decideRefund(row, 'processed'), when: (row) => row.status === 'approved' },
  ],
  stops: [{ label: 'Show on map', icon: 'map-pin', handler: (row) => navigate(`stops/${row.stop_id}`) }],
  routes: [{ label: 'Open line', icon: 'route', handler: (row) => navigate(`routes/${row.route_id}`) }],
  vehicle_positions: [],
};

export async function renderResource(view, table, { id = null } = {}) {
  const meta = await metaFor(table);
  const canWrite = meta.canWrite;

  // preload lookups for FK columns shown in the grid or used as filters
  const refTables = new Set();
  meta.fields.forEach((field) => { if (field.ref) refTables.add(field.ref.table); });
  (meta.filters || []).forEach((name) => {
    const field = meta.fields.find((f) => f.name === name);
    if (field?.ref) refTables.add(field.ref.table);
  });
  await Promise.all([...refTables].map((name) => lookup(name).catch(() => null)));

  const query = { page: 1, per: PAGE_SIZE, q: '', sort: meta.order?.[0] || '', direction: meta.order?.[1] || 'asc', filters: {} };

  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">${esc(meta.group)}</span>
        <h1>${icon(meta.icon)} ${esc(meta.plural)}</h1>
        <p>${esc(describeTable(table, meta))}</p>
      </div>
      <div class="page-head__actions">
        <button class="btn" id="resRefresh">${icon('refresh')}</button>
        ${canWrite ? `<button class="btn btn--primary" id="resNew">${icon('plus')} New ${esc(meta.label.toLowerCase())}</button>` : '<span class="pill pill--muted">Read only</span>'}
      </div>
    </div>
    <section class="card">
      <div class="toolbar">
        <label class="field-inline" style="min-width:230px">
          ${icon('search')}
          <input id="resSearch" type="search" placeholder="Search ${esc(meta.plural.toLowerCase())}…" autocomplete="off">
        </label>
        ${(meta.filters || []).map((name) => {
          const field = meta.fields.find((f) => f.name === name);
          if (!field) return '';
          if (field.options) {
            return `<label class="field-inline">
              <select data-filter="${esc(name)}">
                <option value="">${esc(field.label)}: all</option>
                ${field.options.map((option) => `<option value="${esc(option.value)}">${esc(option.label)}</option>`).join('')}
              </select></label>`;
          }
          if (field.ref) {
            const choices = state.lookups.get(field.ref.table);
            return `<label class="field-inline">
              <select data-filter="${esc(name)}">
                <option value="">${esc(field.label)}: all</option>
                ${choices ? [...choices.entries()].slice(0, 200).map(([value, label]) => `<option value="${esc(value)}">${esc(label)}</option>`).join('') : ''}
              </select></label>`;
          }
          return '';
        }).join('')}
        <div class="toolbar__spacer"></div>
        <span class="faint" id="resSummary" style="font-size:11.8px"></span>
      </div>
      <div id="resTable">${loadingTable()}</div>
      <div id="resPager"></div>
    </section>`;

  const tableHost = view.querySelector('#resTable');
  const pagerHost = view.querySelector('#resPager');
  const summaryHost = view.querySelector('#resSummary');

  const load = async () => {
    tableHost.style.opacity = '0.55';
    try {
      const params = { page: query.page, per: query.per, q: query.q, sort: query.sort, direction: query.direction };
      if (Object.keys(query.filters).length) params.f = query.filters;
      const payload = await api(`/tables/${table}`, { query: params });

      const rows = (payload.data || []).map((row) => ({ ...row, __key: keyOf(meta, row) }));
      const columns = (payload.meta.definition?.list || meta.list).map((name) => {
        const field = meta.fields.find((f) => f.name === name);
        return field ? { ...field, field: field.name } : null;
      }).filter(Boolean);

      const extras = columns.length ? columns : [{ field: meta.fields[0].name, label: meta.fields[0].label }];

      tableHost.innerHTML = dataTable({
        columns: extras,
        rows,
        sort: payload.meta.sort,
        direction: payload.meta.direction,
        actions: true,
        empty: emptyState(
          `No ${meta.plural.toLowerCase()} found`,
          query.q || Object.keys(query.filters).length ? 'No record matches the current filters.' : 'Create the first record to get started.',
          canWrite ? `<button class="btn btn--primary" data-new-inline>${icon('plus')} New ${esc(meta.label.toLowerCase())}</button>` : '',
        ),
      });

      pagerHost.innerHTML = pager(payload.meta);
      const summary = Object.entries(payload.meta.summary || {});
      summaryHost.textContent = summary.length
        ? `Σ ${humanize(summary[0][0])}: ${money(summary[0][1])}`
        : `${num(payload.meta.total)} record${payload.meta.total === 1 ? '' : 's'}`;

      // sorting
      tableHost.querySelectorAll('[data-sort]').forEach((th) => {
        th.addEventListener('click', () => {
          const field = th.dataset.sort;
          query.direction = query.sort === field && query.direction === 'asc' ? 'desc' : 'asc';
          query.sort = field;
          query.page = 1;
          load();
        });
      });
      tableHost.querySelectorAll('[data-row]').forEach((tr) => {
        tr.addEventListener('click', () => openRecord(tr.dataset.row));
      });
      tableHost.querySelector('[data-new-inline]')?.addEventListener('click', () => openRecord(null));

      pagerHost.querySelectorAll('[data-page]').forEach((button) => {
        button.addEventListener('click', () => {
          query.page = Number(button.dataset.page);
          load();
        });
      });
    } catch (error) {
      tableHost.innerHTML = `<div style="padding:18px"><div class="error-box">${esc(error.message)}</div></div>`;
    } finally {
      tableHost.style.opacity = '1';
    }
  };

  const openRecord = async (key) => {
    const isNew = key === null;
    const values = isNew ? initialValues(meta) : await api(`/tables/${table}/${encodeURIComponent(key)}`).then((r) => r.data);
    const extrasList = (EXTRAS[table] || []).filter((action) => !action.when || action.when(values));

    const drawer = openDrawer({
      title: isNew ? `New ${meta.label.toLowerCase()}` : recordTitle(meta, values),
      subtitle: isNew ? `Add a record to ${meta.plural.toLowerCase()}` : `${meta.plural} · #${esc(key)}`,
      body: formHTML(meta.fields, values, { locked: !canWrite }),
      footer: `
        ${!isNew && canWrite ? `<button class="btn btn--danger" id="resDelete">${icon('trash')} Delete</button>` : ''}
        <div class="spacer"></div>
        ${extrasList.map((action, index) => `<button class="btn ${action.tone === 'primary' ? 'btn--primary' : action.tone === 'danger' ? 'btn--danger' : ''}" data-extra="${index}">${icon(action.icon)} ${esc(action.label)}</button>`).join('')}
        <button class="btn" data-close-drawer>Close</button>
        ${canWrite ? `<button class="btn btn--primary" id="resSave">${icon('check')} ${isNew ? 'Create' : 'Save'}</button>` : ''}`,
    });

    await enhanceForm(drawer, meta.fields);

    drawer.querySelector('[data-close-drawer]')?.addEventListener('click', closeDrawer);
    drawer.querySelectorAll('[data-extra]').forEach((button) => {
      button.addEventListener('click', async () => {
        const action = extrasList[Number(button.dataset.extra)];
        try { await action.handler(values, { reload: load, close: closeDrawer }); } catch (error) { toastError(error); }
      });
    });

    drawer.querySelector('#resSave')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      button.disabled = true;
      const payload = readForm(drawer, meta.fields);
      try {
        if (isNew) await api(`/tables/${table}`, { method: 'POST', body: payload });
        else await api(`/tables/${table}/${encodeURIComponent(key)}`, { method: 'PATCH', body: payload });
        toast(`${meta.label} ${isNew ? 'created' : 'updated'}`, { title: 'Saved', type: 'ok' });
        closeDrawer();
        await load();
      } catch (error) {
        if (error.fields && Object.keys(error.fields).length) {
          paintFieldErrors(drawer, error.fields);
          toast('Some fields need attention', { type: 'error' });
        } else {
          toastError(error);
        }
      } finally {
        button.disabled = false;
      }
    });

    drawer.querySelector('#resDelete')?.addEventListener('click', async () => {
      const confirmed = await confirmDialog({
        title: `Delete this ${meta.label.toLowerCase()}?`,
        message: 'This action cannot be undone. Related records may also be removed by the database.',
        confirmLabel: 'Delete',
        danger: true,
      });
      if (!confirmed) return;
      try {
        await api(`/tables/${table}/${encodeURIComponent(key)}`, { method: 'DELETE' });
        toast(`${meta.label} deleted`, { type: 'ok' });
        closeDrawer();
        await load();
      } catch (error) {
        toastError(error);
      }
    });
  };

  view.querySelector('#resNew')?.addEventListener('click', () => openRecord(null));
  view.querySelector('#resRefresh')?.addEventListener('click', () => load());
  view.querySelector('#resSearch')?.addEventListener('input', debounce((event) => {
    query.q = event.target.value.trim();
    query.page = 1;
    load();
  }, 280));
  view.querySelectorAll('[data-filter]').forEach((select) => {
    select.addEventListener('change', () => {
      const name = select.dataset.filter;
      if (select.value) query.filters[name] = select.value;
      else delete query.filters[name];
      query.page = 1;
      load();
    });
  });

  await load();
  if (id) await openRecord(id);
  return {};
}

/* ------------------------------------------------------------- helpers */
function keyOf(meta, row) {
  return (meta.pk || []).map((column) => row[column] ?? '').join('~');
}

function recordTitle(meta, row) {
  const candidate = ['order_number', 'card_number', 'qr_code', 'fleet_number', 'subject', 'title', 'name', 'long_name', 'short_name', 'email']
    .find((column) => row[column]);
  if (candidate) return String(row[candidate]);
  if (row.first_name || row.last_name) return `${row.first_name ?? ''} ${row.last_name ?? ''}`.trim();
  return `${meta.label} #${keyOf(meta, row)}`;
}

function initialValues(meta) {
  const values = {};
  for (const field of meta.fields) {
    if (field.default !== null && field.default !== undefined && field.default !== '') {
      if (field.widget === 'toggle') values[field.name] = ['1', 1, 'true', true].includes(field.default);
      else if (['number', 'money'].includes(field.widget)) values[field.name] = Number(field.default);
      else values[field.name] = field.default;
    }
  }
  return values;
}

function describeTable(table, meta) {
  const map = {
    stops: 'Every stop, station, terminal and port of the network, with accessibility and fare-zone data.',
    routes: 'Lines operated across all transport modes — metro, tram, bus, train, ferry and cable car.',
    trips: 'Scheduled vehicle runs. Each trip belongs to a route, a service calendar and a direction.',
    stop_times: 'Arrival and departure times of every trip at every stop — the raw timetable.',
    vehicles: 'Rolling stock inventory with status, mileage and on-board equipment.',
    employees: 'Staff directory with roles, licences and employment status.',
    customers: 'Passenger accounts, categories, verification state and marketing preferences.',
    orders: 'Ticket shop orders from every channel: web, mobile app, kiosks and counters.',
    tickets: 'Issued tickets with QR codes, validity windows and remaining rides.',
    validations: 'Tap-in, tap-out and inspection events captured by the validators.',
    payments: 'Payment attempts and captured revenue per order.',
    refunds: 'Refund requests and their approval workflow.',
    smart_cards: 'Rechargeable transit cards and their current stored balance.',
    service_alerts: 'Passenger-facing disruption notices by mode, route or stop.',
    support_tickets: 'Passenger requests handled by the customer-service team.',
  };
  return map[table] || `${meta.plural} stored in the transit database.`;
}

/* ------------------------------------------------------- record actions */
async function topUpCard(row, { reload, close }) {
  openModal({
    title: 'Top up smart card',
    body: `
      <p style="margin-bottom:14px">Card <span class="mono">${esc(row.card_number)}</span> — balance
        <strong>${esc(money(row.balance))}</strong></p>
      <div class="field">
        <label for="topupAmount">Amount (${esc(state.app.currency || 'DZD')})</label>
        <input class="input" id="topupAmount" type="number" min="1" step="50" value="1000">
      </div>`,
    footer: `<button class="btn" data-cancel>Cancel</button>
             <button class="btn btn--primary" data-do>${icon('plus')} Top up</button>`,
    onMount(modal) {
      modal.querySelector('[data-cancel]').onclick = closeModal;
      modal.querySelector('[data-do]').onclick = async () => {
        const amount = Number(modal.querySelector('#topupAmount').value);
        try {
          const { data } = await api('/operations/topup', { method: 'POST', body: { card_id: row.card_id, amount } });
          toast(`New balance: ${money(data.balance)}`, { title: 'Card topped up', type: 'ok' });
          closeModal();
          close();
          reload();
        } catch (error) { toastError(error); }
      };
    },
  });
}

async function payOrder(row, { reload, close }) {
  const confirmed = await confirmDialog({
    title: 'Mark this order as paid?',
    message: `A successful payment of ${money(row.total)} will be recorded and all tickets will be activated.`,
    confirmLabel: 'Record payment',
  });
  if (!confirmed) return;
  try {
    const { data } = await api(`/operations/orders/${row.order_id}/pay`, { method: 'POST', body: { payment_type: 'card' } });
    toast(`${data.tickets_activated} ticket(s) activated`, { title: 'Payment recorded', type: 'ok' });
    close();
    reload();
  } catch (error) { toastError(error); }
}

function showTicketQr(row) {
  openModal({
    title: 'Ticket QR code',
    width: 380,
    body: `<div class="qr-card">
        ${qrSVG(row.qr_code, 200)}
        <code>${esc(row.qr_code)}</code>
        <button class="btn btn--sm" data-copy>${icon('copy')} Copy code</button>
      </div>
      <div class="row" style="margin-top:12px;gap:8px">${pill(row.status)}
        <span class="faint" style="font-size:11.8px">${row.valid_until ? `valid until ${esc(row.valid_until)}` : 'no expiry'}</span>
      </div>`,
    onMount(modal) {
      modal.querySelector('[data-copy]').onclick = () => copyText(row.qr_code);
    },
  });
}

async function decideRefund(row, status) {
  try {
    await api(`/operations/refunds/${row.refund_id}/decision`, { method: 'POST', body: { status } });
    toast(`Refund ${status}`, { type: 'ok' });
    closeDrawer();
    window.dispatchEvent(new HashChangeEvent('hashchange'));
  } catch (error) { toastError(error); }
}
