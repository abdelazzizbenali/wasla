/* =====================================================================
   Dashboard — the control room
   ===================================================================== */

import { api, esc, icon, num, money, fmtDateTime, relTime, sentence, state, pill, severityTone, href } from '../core.js';
import {
  kpiCard, areaChart, donut, barList, sparkline, createMap, vehicleIcon, dataTable,
  loadingCards, toastError, emptyState,
} from '../ui.js';

const MODE_COLORS = {
  METRO: '#0ea5a4', TRAM: '#e4572e', BUS: '#3d5afe', TRAIN: '#f59e0b', FERRY: '#0ea5e9', CABLE: '#e11d48',
};

export async function renderDashboard(view) {
  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Operations control</span>
        <h1>Network overview</h1>
        <p>Live picture of ${esc(state.app.operator || 'your network')} — revenue, ridership, fleet health and service disruptions.</p>
      </div>
      <div class="page-head__actions">
        <span class="faint" id="dashStamp" style="font-size:11.6px"></span>
        <button class="btn" id="dashRefresh">${icon('refresh')} Refresh</button>
        <a class="btn btn--primary" href="${href('reports')}">${icon('activity')} Reports</a>
      </div>
    </div>
    <div class="grid grid--kpi" id="dashKpis">${loadingCards(5)}</div>
    <div class="grid grid--dash" style="margin-top:16px">
      <section class="card">
        <header class="card__head">
          <div><h2>Ticket revenue</h2><p>Successful payments, last 30 days</p></div>
          <div class="card__actions"><span class="pill pill--accent pill--plain" id="revTotal">—</span></div>
        </header>
        <div class="card__body" id="revChart"></div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Ridership by mode</h2><p>Validations, last 30 days</p></div></header>
        <div class="card__body" id="modeChart"></div>
      </section>
    </div>
    <div class="grid grid--wide" style="margin-top:16px">
      <section class="card">
        <header class="card__head">
          <div><h2>Live fleet</h2><p id="liveHint">Vehicles reporting positions</p></div>
          <div class="card__actions"><a class="btn btn--sm" href="${href('map')}">${icon('external')} Full map</a></div>
        </header>
        <div class="card__body card__body--flush">
          <div class="map" id="dashMap" style="height:330px"></div>
        </div>
      </section>
      <section class="card">
        <header class="card__head">
          <div><h2>Service alerts</h2><p>Currently affecting the network</p></div>
          <div class="card__actions"><a class="btn btn--sm btn--ghost" href="${href('alerts')}">All</a></div>
        </header>
        <div class="card__body card__body--flush" id="alertFeed"></div>
      </section>
    </div>
    <div class="grid grid--3" style="margin-top:16px">
      <section class="card">
        <header class="card__head"><div><h2>Busiest routes</h2><p>Taps in the last 7 days</p></div></header>
        <div class="card__body" id="topRoutes"></div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Product mix</h2><p>Tickets sold per fare product</p></div></header>
        <div class="card__body" id="productMix"></div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Fleet status</h2><p>Vehicles by operational state</p></div></header>
        <div class="card__body" id="fleetStatus"></div>
      </section>
    </div>
    <div class="grid grid--wide" style="margin-top:16px">
      <section class="card">
        <header class="card__head">
          <div><h2>Recent orders</h2><p>Latest purchases across all channels</p></div>
          <div class="card__actions"><a class="btn btn--sm btn--ghost" href="${href('t/orders')}">Open orders</a></div>
        </header>
        <div id="recentOrders"></div>
      </section>
      <section class="card">
        <header class="card__head">
          <div><h2>Maintenance watchlist</h2><p>Open jobs and upcoming inspections</p></div>
          <div class="card__actions"><a class="btn btn--sm btn--ghost" href="${href('t/maintenance_records')}">All</a></div>
        </header>
        <div class="card__body card__body--flush" id="maintenance"></div>
      </section>
    </div>`;

  const load = async () => {
    try {
      const { data } = await api('/dashboard');
      paint(data);
      const stamp = document.getElementById('dashStamp');
      if (stamp) stamp.textContent = `Updated ${new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}`;
    } catch (error) {
      toastError(error);
    }
  };

  document.getElementById('dashRefresh')?.addEventListener('click', (event) => {
    event.currentTarget.disabled = true;
    load().finally(() => { event.currentTarget.disabled = false; });
  });

  await load();
  return {};
}

function paint(data) {
  const k = data.kpis;

  const revenueSeries = data.series.revenue || [];
  const validationsSeries = data.series.validations || [];

  document.getElementById('dashKpis').innerHTML = [
    kpiCard({
      label: 'Revenue today',
      value: money(k.revenue_today, { compact: true }),
      icon: 'wallet',
      trend: k.revenue_delta,
      foot: `vs yesterday · ${money(k.revenue_30d, { compact: true })} / 30d`,
      spark: sparkline(revenueSeries.slice(-10).map((r) => Number(r.revenue)), { color: 'var(--accent-3)' }),
    }),
    kpiCard({
      label: 'Tickets today',
      value: num(k.tickets_today),
      icon: 'ticket',
      foot: `${num(k.validations_today)} validations today`,
      spark: sparkline(validationsSeries.slice(-10).map((r) => Number(r.total)), { color: 'var(--accent)' }),
    }),
    kpiCard({
      label: 'Fleet in service',
      value: `${num(k.vehicles_in_service)}<small>${k.vehicles_delayed ? `${k.vehicles_delayed} delayed` : 'on time'}</small>`,
      icon: 'bus',
      foot: `${num(k.vehicles_tracked)} currently tracked`,
    }),
    kpiCard({
      label: 'Active alerts',
      value: num(k.active_alerts),
      icon: 'alert',
      accent: k.active_alerts ? 'var(--danger)' : '',
      foot: `${num(k.open_maintenance)} open maintenance jobs`,
    }),
    kpiCard({
      label: 'Support queue',
      value: num(k.open_support),
      icon: 'headset',
      foot: `${num(k.customers_total)} customers · ${num(k.customers_new_7d)} new / 7d`,
    }),
  ].join('');

  const revHost = document.getElementById('revChart');
  areaChart(revHost, {
    data: revenueSeries.map((row) => ({ label: row.day?.slice(5), value: Number(row.revenue), payments: row.payments })),
    valueKey: 'value',
    height: 196,
    color: '#38bdf8',
    format: (value) => money(value),
    seriesName: 'revenue',
  });
  const total = revenueSeries.reduce((sum, row) => sum + Number(row.revenue), 0);
  document.getElementById('revTotal').textContent = money(total, { compact: true });

  donut(document.getElementById('modeChart'), {
    items: (data.mode_split || []).map((row) => ({
      label: row.name || row.code,
      total: Number(row.total),
      color: MODE_COLORS[row.code] || '#64748b',
    })),
    size: 168,
    thickness: 17,
    center: `<div><div style="font-size:20px;font-weight:660">${num((data.mode_split || []).reduce((s, r) => s + Number(r.total), 0))}</div><div class="faint" style="font-size:10px;text-transform:uppercase;letter-spacing:.08em">total</div></div>`,
  });

  paintLiveMap(data.live);
  paintAlerts(data.alerts);

  const topHost = document.getElementById('topRoutes');
  barList(topHost, {
    items: (data.top_routes || []).map((row) => ({ label: `${row.short_name} · ${row.long_name.split('—')[0].trim()}`, total: Number(row.taps) })),
    format: (v) => num(v),
  });
  if (!(data.top_routes || []).length) {
    topHost.innerHTML = emptyState('No ridership yet', 'Validations will appear here once passengers travel.');
  }

  donut(document.getElementById('productMix'), {
    items: (data.product_mix || []).map((row, index) => ({
      label: row.name,
      total: Number(row.tickets),
      color: ['#38bdf8', '#a78bfa', '#34d399', '#fbbf24', '#fb7185', '#60a5fa'][index % 6],
    })),
    size: 150,
    thickness: 15,
    center: `<div><div style="font-size:18px;font-weight:660">${num((data.product_mix || []).reduce((s, r) => s + Number(r.tickets), 0))}</div><div class="faint" style="font-size:10px">tickets</div></div>`,
  });

  donut(document.getElementById('fleetStatus'), {
    items: (data.fleet_status || []).map((row) => ({
      label: row.label,
      total: Number(row.total),
      color: { in_service: '#34d399', maintenance: '#fbbf24', out_of_service: '#fb7185', retired: '#64748b' }[row.label] || '#64748b',
    })),
    size: 150,
    thickness: 15,
    center: `<div><div style="font-size:18px;font-weight:660">${num((data.fleet_status || []).reduce((s, r) => s + Number(r.total), 0))}</div><div class="faint" style="font-size:10px">vehicles</div></div>`,
  });

  const ordersHost = document.getElementById('recentOrders');
  if ((data.recent_orders || []).length) {
    ordersHost.innerHTML = dataTable({
      actions: false,
      columns: [
        { field: 'order_number', label: 'Order', render: (row) => `<span class="mono">${esc(row.order_number)}</span>` },
        { field: 'customer_name', label: 'Customer', render: (row) => esc(row.customer_name || 'Guest') },
        { field: 'channel', label: 'Channel', render: (row) => `<span class="faint">${esc(sentence(row.channel))}</span>` },
        { field: 'total', label: 'Total', widget: 'money' },
        { field: 'status', label: 'Status', render: (row) => pill(row.status) },
        { field: 'created_at', label: 'When', render: (row) => `<span class="faint">${esc(relTime(row.created_at))}</span>` },
      ],
      rows: data.recent_orders,
    });
  } else {
    ordersHost.innerHTML = emptyState('No orders yet', 'Purchases from the web shop and kiosks will show up here.');
  }

  const maintenanceHost = document.getElementById('maintenance');
  maintenanceHost.innerHTML = (data.upcoming_maintenance || []).length
    ? `<div class="stack" style="gap:0">${data.upcoming_maintenance.map((row) => `
        <div class="row" style="gap:12px;padding:11px 16px;border-bottom:1px solid var(--line)">
          <span class="kpi__icon" style="width:30px;height:30px">${icon(row.finished_at ? 'calendar-check' : 'wrench')}</span>
          <div class="grow" style="min-width:0">
            <div style="font-size:12.8px">${esc(row.fleet_number)} · ${esc(sentence(row.maintenance_type))}</div>
            <div class="faint" style="font-size:11px">${esc(row.vehicle_type || '')} · ${row.finished_at ? `next due ${esc(row.next_due_date || '—')}` : 'in progress'}</div>
          </div>
          <span class="${row.finished_at ? 'pill pill--muted' : 'pill pill--warn'}">${row.finished_at ? 'planned' : 'open'}</span>
        </div>`).join('')}</div>`
    : emptyState('Fleet is healthy', 'No open maintenance jobs right now.');
}

function paintAlerts(alerts = []) {
  const host = document.getElementById('alertFeed');
  if (!alerts.length) {
    host.innerHTML = emptyState('No active alerts', 'The network is running normally.');
    return;
  }
  host.innerHTML = `<div class="stack" style="gap:0">${alerts.map((alert) => `
    <a class="row" href="${href('t/service_alerts')}" style="gap:12px;padding:11px 16px;border-bottom:1px solid var(--line);align-items:flex-start">
      <span class="pill pill--${severityTone(alert.severity)}" style="margin-top:2px">${esc(alert.severity)}</span>
      <div class="grow" style="min-width:0">
        <div style="font-size:12.8px;line-height:1.35">${esc(alert.title)}</div>
        <div class="faint" style="font-size:11px;margin-top:2px">
          ${esc(sentence(alert.cause))}${alert.route_short ? ` · line ${esc(alert.route_short)}` : ''}${alert.mode_code ? ` · ${esc(alert.mode_code)}` : ''}
          · since ${esc(relTime(alert.starts_at))}
        </div>
      </div>
      ${icon('chevron-right', 'faint')}
    </a>`).join('')}</div>`;
}

let dashMap = null;

function paintLiveMap(live) {
  const node = document.getElementById('dashMap');
  if (!node) return;
  if (!dashMap) {
    dashMap = createMap(node, {
      center: [live?.center?.lat || 36.7538, live?.center?.lng || 3.0588],
      zoom: 11,
      scrollWheelZoom: false,
    });
  }
  if (!dashMap) {
    node.innerHTML = '<div class="empty"><p>Map unavailable offline</p></div>';
    return;
  }
  dashMap.eachLayer((layer) => {
    if (layer instanceof L.Marker) dashMap.removeLayer(layer);
  });
  const vehicles = live?.vehicles || [];
  const bounds = [];
  vehicles.forEach((vehicle) => {
    const marker = L.marker([vehicle.lat, vehicle.lng], { icon: vehicleIcon(vehicle.route_color || '#38bdf8') })
      .addTo(dashMap)
      .bindPopup(`<strong>${esc(vehicle.fleet_number)}</strong><br>
        ${vehicle.route ? `Line ${esc(vehicle.route)} → ${esc(vehicle.headsign || '')}<br>` : ''}
        <span class="faint">${esc(sentence(vehicle.mode || ''))} · ${esc(vehicle.speed || 0)} km/h · delay ${Math.round((vehicle.delay_seconds || 0) / 60)} min</span>`);
    bounds.push([vehicle.lat, vehicle.lng]);
    marker.on('click', () => {});
  });
  if (bounds.length > 1) {
    dashMap.fitBounds(bounds, { padding: [24, 24], maxZoom: 13 });
  }
  const hint = document.getElementById('liveHint');
  if (hint) hint.textContent = `${vehicles.length} vehicles reporting · updated ${new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}`;
  setTimeout(() => dashMap?.invalidateSize(), 120);
}
