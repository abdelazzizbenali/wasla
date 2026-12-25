/* =====================================================================
   Operational tools — timetable, ticket inspector, reports, support desk
   ===================================================================== */

import {
  api, esc, icon, num, money, sentence, pill, href, state, fmtTime, fmtDate, relTime,
  metaFor, lookup, navigate, debounce,
} from '../core.js';
import {
  areaChart, donut, barList, toast, toastError, emptyState, kpiCard, loadingTable,
  qrSVG, openModal, closeModal, copyText, dataTable,
} from '../ui.js';

/* =====================================================================
   Timetable matrix
   ===================================================================== */
export async function renderTimetable(view, params = {}) {
  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Scheduling</span>
        <h1>Departure board</h1>
        <p>Stop-by-stop timetable for a line, direction and service calendar.</p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="${href('t/trips')}">${icon('calendar')} All trips</a>
      </div>
    </div>
    <section class="card">
      <div class="toolbar" id="ttToolbar"></div>
      <div id="ttBody" style="overflow:auto;max-height:calc(100vh - 320px)">${loadingTable(8)}</div>
    </section>`;

  const toolbar = document.getElementById('ttToolbar');
  const routes = await api('/tables/routes', { query: { per: 100 } });
  const routeOptions = (routes.data || []).map((route) => ({
    value: route.route_id,
    label: `${route.short_name} — ${route.long_name}`,
  }));

  const initialRoute = Number(params.route || routeOptions[0]?.value || 0);
  toolbar.innerHTML = `
    <label class="field-inline" style="min-width:250px">${icon('route')}
      <select id="ttRoute">${routeOptions.map((option) => `<option value="${option.value}" ${Number(option.value) === initialRoute ? 'selected' : ''}>${esc(option.label)}</option>`).join('')}</select>
    </label>
    <label class="field-inline">${icon('swap')}
      <select id="ttDirection"><option value="0">Outbound</option><option value="1">Inbound</option></select>
    </label>
    <label class="field-inline" id="ttServiceWrap">${icon('calendar')}<select id="ttService"></select></label>
    <div class="toolbar__spacer"></div>
    <span class="faint" id="ttInfo" style="font-size:11.8px"></span>`;

  const load = async () => {
    const routeId = Number(document.getElementById('ttRoute').value);
    const direction = Number(document.getElementById('ttDirection').value);
    const serviceId = Number(document.getElementById('ttService').value || 0);
    const body = document.getElementById('ttBody');
    body.style.opacity = '.5';
    try {
      const { data } = await api('/network/timetable', { query: { route_id: routeId, direction, service_id: serviceId } });
      const serviceSelect = document.getElementById('ttService');
      if (serviceSelect.options.length !== data.services.length) {
        serviceSelect.innerHTML = data.services.map((service) => `<option value="${service.service_id}">${esc(service.name)}</option>`).join('');
        serviceSelect.value = String(data.service_id);
      }
      document.getElementById('ttInfo').textContent = `${data.trips.length} departures · ${data.stops.length} stops`;

      if (!data.trips.length) {
        body.innerHTML = emptyState('No trips for this selection', 'Pick another service calendar or create trips for this line.');
        return;
      }

      body.innerHTML = `<table class="timetable">
        <thead><tr>
          <th>Stop</th>
          ${data.trips.map((trip) => `<th>${esc(fmtTime(Object.values(trip.times)[0]?.departure || ''))}</th>`).join('')}
        </tr></thead>
        <tbody>
          ${data.stops.map((stop) => `<tr>
            <td style="min-width:190px">
              <span class="row" style="gap:6px">
                <span class="faint mono" style="font-size:10px">${String(stop.stop_sequence).padStart(2, '0')}</span>
                ${esc(stop.name)}
              </span>
            </td>
            ${data.trips.map((trip) => {
              const time = trip.times[stop.stop_sequence];
              return `<td>${time ? esc(time.departure) : '<span class="faint">·</span>'}</td>`;
            }).join('')}
          </tr>`).join('')}
        </tbody>
      </table>`;
    } catch (error) {
      body.innerHTML = `<div style="padding:16px"><div class="error-box">${esc(error.message)}</div></div>`;
    } finally {
      body.style.opacity = '1';
    }
  };

  document.getElementById('ttRoute').addEventListener('change', load);
  document.getElementById('ttDirection').addEventListener('change', load);
  document.getElementById('ttService').addEventListener('change', load);
  await load();
  return {};
}

/* =====================================================================
   Ticket inspector
   ===================================================================== */
export async function renderInspector(view, params = {}) {
  const [vehicles, stops, tickets] = await Promise.all([
    api('/tables/vehicles', { query: { per: 100, sort: 'fleet_number' } }),
    api('/tables/stops', { query: { per: 200, sort: 'name' } }),
    api('/tables/tickets', { query: { per: 8, sort: 'created_at', direction: 'desc', f: { status: 'active' } } }),
  ]);

  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Revenue protection</span>
        <h1>Ticket inspector</h1>
        <p>Scan or type a ticket code to validate it. Every scan is written to the validations ledger and consumes a ride on multi-ride products.</p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="${href('t/validations')}">${icon('list')} Validation log</a>
      </div>
    </div>
    <div class="grid grid--wide">
      <section class="card">
        <header class="card__head"><div><h2>Scan a ticket</h2><p>Camera scanners can send the QR payload straight into this field</p></div></header>
        <div class="card__body">
          <div class="form-grid">
            <div class="field field--full">
              <label for="scanCode">Ticket code or QR payload</label>
              <input class="input input--mono" id="scanCode" placeholder="e.g. 3f7c1a2e-…" value="${esc(params.code || '')}" autocomplete="off">
            </div>
            <div class="field">
              <label for="scanVehicle">Vehicle</label>
              <select class="select" id="scanVehicle">
                <option value="">— not specified —</option>
                ${(vehicles.data || []).map((vehicle) => `<option value="${vehicle.vehicle_id}">${esc(vehicle.fleet_number)} · ${esc(vehicle.plate_number || '')}</option>`).join('')}
              </select>
            </div>
            <div class="field">
              <label for="scanStop">Stop / station</label>
              <select class="select" id="scanStop">
                <option value="">— not specified —</option>
                ${(stops.data || []).map((stop) => `<option value="${stop.stop_id}">${esc(stop.name)}</option>`).join('')}
              </select>
            </div>
            <div class="field">
              <label for="scanType">Event type</label>
              <select class="select" id="scanType">
                <option value="entry">Entry (tap-in)</option>
                <option value="exit">Exit (tap-out)</option>
                <option value="inspection">Inspection</option>
              </select>
            </div>
            <div class="field" style="justify-content:flex-end">
              <button class="btn btn--primary" id="scanGo" style="justify-content:center">${icon('scan')} Validate</button>
            </div>
          </div>
          <div id="scanResult" style="margin-top:16px"></div>

          <div style="margin-top:20px">
            <h3 style="font-size:11px;text-transform:uppercase;letter-spacing:.1em;color:var(--faint);margin-bottom:8px">Recently issued tickets</h3>
            <div class="row" style="flex-wrap:wrap;gap:6px">
              ${(tickets.data || []).map((ticket) => `<button class="btn btn--sm" data-fill="${esc(ticket.qr_code)}">
                ${icon('qr')} ${esc(String(ticket.qr_code).slice(0, 8))}…</button>`).join('') || '<span class="faint">No active tickets</span>'}
            </div>
          </div>
        </div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Last scans</h2><p>Newest validations in the network</p></div></header>
        <div class="card__body card__body--flush" id="scanLog">${loadingTable(6)}</div>
      </section>
    </div>`;

  const input = document.getElementById('scanCode');
  const resultHost = document.getElementById('scanResult');

  view.querySelectorAll('[data-fill]').forEach((button) => {
    button.addEventListener('click', () => { input.value = button.dataset.fill; input.focus(); });
  });

  const loadLog = async () => {
    const payload = await api('/tables/validations', { query: { per: 12, sort: 'validated_at', direction: 'desc' } });
    const host = document.getElementById('scanLog');
    const rows = payload.data || [];
    host.innerHTML = rows.length ? rows.map((row) => `
      <div class="row" style="gap:10px;padding:10px 14px;border-bottom:1px solid var(--line)">
        <span class="kpi__icon" style="width:28px;height:28px;color:${row.result === 'accepted' ? 'var(--ok)' : 'var(--danger)'}">
          ${icon(row.result === 'accepted' ? 'check' : 'x')}</span>
        <div class="grow" style="min-width:0">
          <div style="font-size:12.4px" class="truncate">${esc(sentence(row.validation_type))} · ticket #${esc(row.ticket_id)}</div>
          <div class="faint" style="font-size:11px">${esc(relTime(row.validated_at))}${row.reject_reason ? ` · ${esc(row.reject_reason)}` : ''}</div>
        </div>
        ${pill(row.result)}
      </div>`).join('') : emptyState('No scans yet', 'Validations will appear here.');
  };

  const validate = async () => {
    const code = input.value.trim();
    if (!code) { toast('Enter a ticket code first', { type: 'error' }); return; }
    try {
      const { data } = await api('/operations/validate', {
        method: 'POST',
        body: {
          qr_code: code,
          vehicle_id: document.getElementById('scanVehicle').value || null,
          stop_id: document.getElementById('scanStop').value || null,
          validation_type: document.getElementById('scanType').value,
        },
      });
      const ok = data.result === 'accepted';
      resultHost.innerHTML = `<div class="scan-result scan-result--${ok ? 'ok' : 'bad'}">
        <span class="kpi__icon" style="width:44px;height:44px;color:${ok ? 'var(--ok)' : 'var(--danger)'}">${icon(ok ? 'check' : 'alert')}</span>
        <h3>${ok ? 'Ticket accepted' : 'Ticket rejected'}</h3>
        <p>${esc(data.message)}</p>
        <div class="row" style="gap:8px;margin-top:6px">
          ${pill(data.ticket?.status)}
          <span class="faint" style="font-size:11.6px">${esc(data.ticket?.product_name || '')}</span>
          ${data.ticket?.rides_remaining !== null && data.ticket?.rides_remaining !== undefined
            ? `<span class="pill pill--info pill--plain">${num(data.ticket.rides_remaining)} rides left</span>` : ''}
        </div>
      </div>`;
      toast(data.message, { type: ok ? 'ok' : 'error', title: ok ? 'Validation recorded' : 'Rejected' });
      input.value = '';
      loadLog();
    } catch (error) {
      toastError(error);
    }
  };

  document.getElementById('scanGo').addEventListener('click', validate);
  input.addEventListener('keydown', (event) => { if (event.key === 'Enter') validate(); });
  await loadLog();
  if (params.code) validate();
  return {};
}

/* =====================================================================
   Reports
   ===================================================================== */
export async function renderReports(view) {
  let days = 30;

  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Analytics</span>
        <h1>Reports</h1>
        <p>Revenue, ridership, payment mix and fleet costs across the network.</p>
      </div>
      <div class="page-head__actions">
        <div class="tabs" id="rangeTabs">
          <button data-days="7">7d</button>
          <button class="is-active" data-days="30">30d</button>
          <button data-days="90">90d</button>
          <button data-days="365">1y</button>
        </div>
        <button class="btn" id="exportCsv">${icon('download')} CSV</button>
      </div>
    </div>
    <div class="grid grid--kpi" id="reportKpis">${Array.from({ length: 5 }, () => '<div class="skeleton skeleton--card"></div>').join('')}</div>
    <div class="grid grid--dash" style="margin-top:16px">
      <section class="card">
        <header class="card__head"><div><h2>Revenue</h2><p>Captured payments per day</p></div></header>
        <div class="card__body" id="reportRevenue"></div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Payment mix</h2><p>Volume by payment type</p></div></header>
        <div class="card__body" id="reportPayments"></div>
      </section>
    </div>
    <div class="grid grid--3" style="margin-top:16px">
      <section class="card"><header class="card__head"><div><h2>Revenue by mode</h2></div></header>
        <div class="card__body" id="reportModes"></div></section>
      <section class="card"><header class="card__head"><div><h2>Busiest routes</h2><p>Validations</p></div></header>
        <div class="card__body" id="reportRoutes"></div></section>
      <section class="card"><header class="card__head"><div><h2>Passenger categories</h2></div></header>
        <div class="card__body" id="reportCategories"></div></section>
    </div>
    <div class="grid grid--2" style="margin-top:16px">
      <section class="card">
        <header class="card__head"><div><h2>Tap activity by hour</h2><p>All validations in range</p></div></header>
        <div class="card__body" id="reportHours"></div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Maintenance cost by fleet type</h2></div></header>
        <div class="card__body" id="reportFleet"></div>
      </section>
    </div>`;

  let cache = null;

  const load = async () => {
    try {
      const { data } = await api('/reports/overview', { query: { days } });
      cache = data;
      const t = data.totals;

      document.getElementById('reportKpis').innerHTML = [
        kpiCard({ label: 'Revenue', value: money(t.revenue, { compact: true }), icon: 'wallet', foot: `${num(t.payments)} payments` }),
        kpiCard({ label: 'Tickets sold', value: num(t.tickets), icon: 'ticket', foot: `${num(t.validations)} validations` }),
        kpiCard({ label: 'Average ticket', value: money(t.tickets ? t.revenue / t.tickets : 0), icon: 'receipt', foot: 'per issued ticket' }),
        kpiCard({ label: 'Refunded', value: money(t.refunds, { compact: true }), icon: 'undo', foot: 'processed refunds' }),
        kpiCard({ label: 'Maintenance', value: money(t.maintenance_cost, { compact: true }), icon: 'wrench', foot: 'lifetime cost' }),
      ].join('');

      areaChart(document.getElementById('reportRevenue'), {
        data: data.revenue.map((row) => ({ label: String(row.day).slice(5), value: Number(row.revenue) })),
        height: 200,
        color: '#34d399',
        format: (value) => money(value),
      });

      donut(document.getElementById('reportPayments'), {
        items: data.payment_types.map((row, index) => ({
          label: row.payment_type,
          total: Number(row.revenue),
          color: ['#38bdf8', '#a78bfa', '#34d399', '#fbbf24', '#fb7185'][index % 5],
        })),
        size: 160,
        center: `<div style="font-size:15px;font-weight:660">${esc(money(t.revenue, { compact: true }))}</div><div class="faint" style="font-size:10px">total</div>`,
      });

      barList(document.getElementById('reportModes'), {
        items: data.by_mode.map((row) => ({ label: row.name || row.code, total: Number(row.revenue) })),
        format: (value) => money(value, { compact: true }),
      });

      barList(document.getElementById('reportRoutes'), {
        items: data.by_route.map((row) => ({ label: row.short_name, total: Number(row.taps) })),
        format: (value) => num(value),
      });

      barList(document.getElementById('reportCategories'), {
        items: data.by_category.map((row) => ({ label: row.name, total: Number(row.customers) })),
        format: (value) => num(value),
        color: 'linear-gradient(90deg, #a78bfa, #38bdf8)',
      });

      const hourHost = document.getElementById('reportHours');
      const hours = Array.from({ length: 24 }, (_, hour) => {
        const found = data.hours.find((row) => Number(row.hour) === hour);
        return { hour, total: found ? Number(found.total) : 0 };
      });
      const maxHour = Math.max(1, ...hours.map((h) => h.total));
      hourHost.innerHTML = `<div style="display:flex;align-items:flex-end;gap:3px;height:140px">
        ${hours.map((entry) => `<div style="flex:1;display:flex;flex-direction:column;justify-content:flex-end;height:100%"
            title="${String(entry.hour).padStart(2, '0')}:00 — ${num(entry.total)} taps">
          <div style="height:${Math.max(3, (entry.total / maxHour) * 100)}%;border-radius:5px 5px 2px 2px;background:linear-gradient(180deg,var(--accent),rgba(56,189,248,.25));opacity:${0.45 + (entry.total / maxHour) * 0.55}"></div>
        </div>`).join('')}
      </div>
      <div class="row" style="justify-content:space-between;margin-top:6px;font-size:10px;color:var(--faint)">
        <span>00h</span><span>06h</span><span>12h</span><span>18h</span><span>23h</span>
      </div>`;

      barList(document.getElementById('reportFleet'), {
        items: data.fleet_costs.map((row) => ({ label: row.vehicle_type, total: Number(row.cost) })),
        format: (value) => money(value, { compact: true }),
        color: 'linear-gradient(90deg, #fbbf24, #fb7185)',
      });
    } catch (error) {
      toastError(error);
    }
  };

  view.querySelectorAll('#rangeTabs button').forEach((button) => {
    button.addEventListener('click', () => {
      view.querySelectorAll('#rangeTabs button').forEach((other) => other.classList.remove('is-active'));
      button.classList.add('is-active');
      days = Number(button.dataset.days);
      load();
    });
  });

  document.getElementById('exportCsv').addEventListener('click', () => {
    if (!cache) return;
    const rows = [['day', 'revenue', 'payments'], ...cache.revenue.map((row) => [row.day, row.revenue, row.payments])];
    const csv = rows.map((row) => row.join(',')).join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = `transitops-revenue-${days}d.csv`;
    link.click();
    URL.revokeObjectURL(link.href);
    toast('CSV exported', { type: 'ok' });
  });

  await load();
  return {};
}

/* =====================================================================
   Support desk
   ===================================================================== */
export async function renderSupport(view, supportId = null) {
  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Customer care</span>
        <h1>Support desk</h1>
        <p>Conversations with passengers — complaints, refunds, technical issues and suggestions.</p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="${href('t/support_tickets')}">${icon('table')} Table view</a>
      </div>
    </div>
    <div class="grid" style="grid-template-columns:minmax(0,340px) minmax(0,1fr)">
      <section class="card" style="max-height:calc(100vh - 210px);display:flex;flex-direction:column">
        <div class="toolbar" style="padding:10px 12px">
          <label class="field-inline grow">${icon('search')}<input id="supSearch" placeholder="Search conversations…"></label>
        </div>
        <div id="supList" style="overflow:auto;flex:1">${loadingTable(6)}</div>
      </section>
      <section class="card" id="supThread" style="min-height:420px;display:flex;flex-direction:column">
        <div class="empty"><p>Select a conversation</p></div>
      </section>
    </div>`;

  let selected = supportId;
  let tickets = [];

  const loadList = async (term = '') => {
    const payload = await api('/tables/support_tickets', {
      query: { per: 40, sort: 'created_at', direction: 'desc', q: term },
    });
    tickets = payload.data || [];
    const host = document.getElementById('supList');
    if (!tickets.length) { host.innerHTML = emptyState('No conversations', 'Support requests from passengers appear here.'); return; }
    host.innerHTML = tickets.map((ticket) => `
      <button data-open="${ticket.support_id}" style="width:100%;display:flex;gap:10px;padding:11px 13px;border:0;
        border-bottom:1px solid var(--line);background:${String(ticket.support_id) === String(selected) ? 'var(--panel-strong)' : 'transparent'};
        text-align:left;cursor:pointer;align-items:flex-start">
        <span class="pill pill--${ticket.priority === 'urgent' ? 'danger' : ticket.priority === 'high' ? 'accent' : 'muted'}" style="margin-top:1px">${esc(ticket.priority)}</span>
        <span class="grow" style="min-width:0">
          <span style="display:block;font-size:12.6px;line-height:1.35" class="truncate">${esc(ticket.subject)}</span>
          <span class="faint" style="font-size:10.8px">${esc(sentence(ticket.category))} · ${esc(relTime(ticket.created_at))}</span>
        </span>
        ${pill(ticket.status)}
      </button>`).join('');
    host.querySelectorAll('[data-open]').forEach((button) => {
      button.addEventListener('click', () => {
        selected = button.dataset.open;
        loadList(document.getElementById('supSearch').value.trim());
        loadThread(selected);
      });
    });
  };

  const loadThread = async (id) => {
    const host = document.getElementById('supThread');
    if (!id) return;
    try {
      const { data } = await api(`/operations/support/${id}`);
      const ticket = data.ticket;
      host.innerHTML = `
        <header class="card__head" style="flex:none">
          <div class="grow" style="min-width:0">
            <h2 class="truncate">${esc(ticket.subject)}</h2>
            <p>${esc(ticket.customer_name || ticket.contact_email || 'Guest')} · ${esc(sentence(ticket.category))} · opened ${esc(relTime(ticket.created_at))}</p>
          </div>
          <div class="card__actions">
            ${pill(ticket.priority)}
            <select class="select" id="supStatus" style="width:auto;padding:5px 26px 5px 9px;font-size:11.6px">
              ${['open', 'in_progress', 'waiting_customer', 'resolved', 'closed'].map((status) => `<option value="${status}" ${ticket.status === status ? 'selected' : ''}>${esc(sentence(status))}</option>`).join('')}
            </select>
          </div>
        </header>
        <div class="thread" style="flex:1;overflow:auto">
          ${data.messages.map((message) => `
            <div class="msg ${message.sender_type === 'employee' ? 'msg--out' : ''}">
              <span class="msg__avatar">${message.sender_type === 'employee' ? esc(initialsOf(message.employee_name || 'Support')) : esc(initialsOf(ticket.customer_name || 'Guest'))}</span>
              <div>
                <div class="msg__bubble">${esc(message.body).replace(/\n/g, '<br>')}</div>
                <div class="msg__meta">${esc(message.sender_type === 'employee' ? (message.employee_name || 'Agent') : (ticket.customer_name || 'Passenger'))} · ${esc(relTime(message.created_at))}</div>
              </div>
            </div>`).join('')}
        </div>
        <div class="composer">
          <textarea class="textarea" id="supReply" placeholder="Write a reply to the passenger…"></textarea>
          <button class="btn btn--primary" id="supSend" style="align-self:flex-end">${icon('message')} Send</button>
        </div>`;

      document.getElementById('supStatus').addEventListener('change', async (event) => {
        try {
          await api(`/operations/support/${id}`, { method: 'PATCH', body: { status: event.target.value } });
          toast('Status updated', { type: 'ok' });
          loadList(document.getElementById('supSearch').value.trim());
        } catch (error) { toastError(error); }
      });

      document.getElementById('supSend').addEventListener('click', async () => {
        const body = document.getElementById('supReply').value.trim();
        if (!body) return;
        try {
          await api(`/operations/support/${id}/messages`, { method: 'POST', body: { body } });
          await loadThread(id);
          toast('Reply sent', { type: 'ok' });
          loadList(document.getElementById('supSearch').value.trim());
        } catch (error) { toastError(error); }
      });
    } catch (error) {
      host.innerHTML = `<div style="padding:16px"><div class="error-box">${esc(error.message)}</div></div>`;
    }
  };

  document.getElementById('supSearch').addEventListener('input', debounce((event) => loadList(event.target.value.trim()), 250));

  await loadList();
  const firstId = selected || tickets[0]?.support_id;
  if (firstId) { selected = firstId; await loadThread(firstId); }
  return {};
}

const initialsOf = (name) => String(name || '?').split(' ').filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

/* =====================================================================
   Profile
   ===================================================================== */
export async function renderProfile(view) {
  const user = state.user || {};
  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Account</span>
        <h1>${esc(user.name || 'Profile')}</h1>
        <p>Signed in as <strong>${esc(user.role)}</strong> · ${esc(user.email || '')}</p>
      </div>
    </div>
    <div class="grid grid--2">
      <section class="card">
        <header class="card__head"><div><h2>Identity</h2></div></header>
        <div class="card__body">
          <dl class="dl">
            <dt>Full name</dt><dd>${esc(user.name || '—')}</dd>
            <dt>Role</dt><dd>${pill(user.role)}</dd>
            <dt>Email</dt><dd>${esc(user.email || '—')}</dd>
            <dt>Employee no.</dt><dd class="mono">${esc(user.employee_number || '—')}</dd>
            <dt>Status</dt><dd>${pill(user.status)}</dd>
          </dl>
        </div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Permissions</h2><p>What this role may modify</p></div></header>
        <div class="card__body">
          <div class="stack" style="gap:6px">
            ${state.nav.filter((item) => !item.hidden).map((item) => `
              <div class="row" style="justify-content:space-between;font-size:12.4px">
                <span>${esc(item.plural)}</span>
                ${item.canWrite ? '<span class="pill pill--ok">read · write</span>' : '<span class="pill pill--muted">read only</span>'}
              </div>`).join('')}
          </div>
        </div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Database</h2><p>Where this data lives</p></div></header>
        <div class="card__body">
          <dl class="dl">
            <dt>Driver</dt><dd>${esc(state.app.driver || '—')}</dd>
            <dt>Tables</dt><dd>${num(state.nav.length)}</dd>
            <dt>Currency</dt><dd>${esc(state.app.currency || '—')}</dd>
            <dt>Timezone</dt><dd>${esc(state.app.timezone || '—')}</dd>
          </dl>
        </div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Session</h2></div></header>
        <div class="card__body">
          <p class="muted" style="font-size:12.6px">Sessions are signed cookies valid for 12 hours. Sign out to revoke this browser's access immediately.</p>
          <button class="btn btn--danger" id="profileLogout" style="margin-top:12px">${icon('logout')} Sign out</button>
        </div>
      </section>
    </div>`;

  document.getElementById('profileLogout').addEventListener('click', async () => {
    await api('/auth/logout', { method: 'POST', body: {} }).catch(() => null);
    location.reload();
  });
  return {};
}
