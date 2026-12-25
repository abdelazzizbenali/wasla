/* =====================================================================
   Network maps, route lines and stop boards
   ===================================================================== */

import {
  api, esc, icon, num, money, fmtTime, relTime, sentence, pill, href, state, navigate, fmtDate,
} from '../core.js';
import {
  createMap, stopIcon, vehicleIcon, toastError, emptyState, openDrawer, closeDrawer,
  areaChart, sparkline, dataTable, loadingTable, openModal,
} from '../ui.js';

const MODE_COLORS = {
  METRO: '#0ea5a4', TRAM: '#e4572e', BUS: '#3d5afe', TRAIN: '#f59e0b', FERRY: '#0ea5e9', CABLE: '#e11d48',
};
const MODE_ICONS = { METRO: 'metro', TRAM: 'tram', BUS: 'bus', TRAIN: 'train', FERRY: 'ferry', CABLE: 'cable' };

/* =====================================================================
   Network map
   ===================================================================== */
export async function renderNetwork(view) {
  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Network</span>
        <h1>Network map</h1>
        <p>All lines and stops across the operator's six modes. Select a line to inspect its alignment and stops.</p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="${href('map')}">${icon('navigation')} Live vehicles</a>
        <a class="btn" href="${href('t/stops')}">${icon('pin')} Stop inventory</a>
      </div>
    </div>
    <div class="grid grid--wide">
      <section class="card">
        <header class="card__head"><div><h2>Alignment</h2><p id="netCount">Loading…</p></div></header>
        <div class="map-shell"><div class="map" id="netMap" style="height:min(64vh, 560px)"></div>
          <div class="map-legend" id="netLegend"></div>
        </div>
      </section>
      <section class="card">
        <header class="card__head"><div><h2>Lines</h2><p>Click to highlight on the map</p></div></header>
        <div class="card__body card__body--flush" id="netRoutes"></div>
      </section>
    </div>`;

  const { data } = await api('/map/network');
  document.getElementById('netCount').textContent = `${data.routes.length} lines · ${data.stops.length} stops`;

  const map = createMap(document.getElementById('netMap'), {
    center: [data.center.lat, data.center.lng],
    zoom: data.center.zoom || 12,
    scrollWheelZoom: true,
  });
  const layers = { routes: L.layerGroup().addTo(map), stops: L.layerGroup().addTo(map) };
  const polylines = {};
  const stopMarkers = [];

  data.routes.forEach((route) => {
    if (!route.stops.length) return;
    const color = route.color || MODE_COLORS[route.mode] || '#38bdf8';
    const line = L.polyline(route.stops.map((stop) => [stop.lat, stop.lng]), {
      color,
      weight: 4,
      opacity: 0.85,
      lineCap: 'round',
    }).addTo(layers.routes);
    line.bindTooltip(`<strong>${esc(route.short_name)}</strong> ${esc(route.long_name)}`, { sticky: true });
    polylines[route.route_id] = { line, route };
  });

  data.stops.forEach((stop) => {
    const color = MODE_COLORS[stop.modes[0]] || '#94a3b8';
    const marker = L.marker([stop.lat, stop.lng], { icon: stopIcon(color, { active: stop.type !== 'stop' }) })
      .addTo(layers.stops)
      .bindPopup(`<strong>${esc(stop.name)}</strong><br>
        <span class="faint">${esc(stop.code)} · ${esc(sentence(stop.type))}${stop.zone ? ` · ${esc(stop.zone)}` : ''}</span><br>
        <a href="${href(`stops/${stop.id}`)}">Stop board →</a>`);
    stopMarkers.push({ marker, stop, color });
  });

  if (data.routes.length) {
    const all = Object.values(polylines).flatMap((entry) => entry.route.stops.map((s) => [s.lat, s.lng]));
    if (all.length) map.fitBounds(L.latLngBounds(all), { padding: [30, 30] });
  }

  // mode filter chips
  const modes = [...new Set(data.routes.map((route) => route.mode))];
  const legend = document.getElementById('netLegend');
  const active = new Set(modes);
  legend.innerHTML = modes.map((mode) => `
    <button class="is-on" data-mode="${esc(mode)}">
      <span class="map-legend__dot" style="background:${MODE_COLORS[mode] || '#94a3b8'}"></span>${esc(sentence(mode))}
    </button>`).join('');

  legend.querySelectorAll('[data-mode]').forEach((button) => {
    button.addEventListener('click', () => {
      const mode = button.dataset.mode;
      if (active.has(mode)) active.delete(mode); else active.add(mode);
      button.classList.toggle('is-on', active.has(mode));
      Object.values(polylines).forEach(({ line, route }) => {
        if (active.has(route.mode)) layers.routes.addLayer(line); else layers.routes.removeLayer(line);
        line.setStyle({ opacity: active.has(route.mode) ? 0.85 : 0.12 });
      });
      stopMarkers.forEach(({ marker, stop }) => {
        if (!stop.modes.length || stop.modes.some((m) => active.has(m))) layers.stops.addLayer(marker);
        else layers.stops.removeLayer(marker);
      });
    });
  });

  const listHost = document.getElementById('netRoutes');
  listHost.innerHTML = data.routes.map((route) => `
    <button class="row" data-route="${route.route_id}"
      style="width:100%;gap:11px;padding:11px 14px;border:0;border-bottom:1px solid var(--line);background:transparent;text-align:left;cursor:pointer">
      <span style="min-width:44px;text-align:center;font-family:var(--mono);font-weight:700;font-size:12px;color:#04121f;background:${esc(route.color)};border-radius:7px;padding:3px 0">${esc(route.short_name)}</span>
      <span class="grow" style="min-width:0">
        <span style="display:block;font-size:12.9px" class="truncate">${esc(route.long_name)}</span>
        <span class="faint" style="font-size:11px">${esc(sentence(route.mode))} · ${route.stops.length} stops</span>
      </span>
      ${icon('chevron-right', 'faint')}
    </button>`).join('');

  listHost.querySelectorAll('[data-route]').forEach((button) => {
    button.addEventListener('click', () => {
      const entry = polylines[button.dataset.route];
      if (!entry) return;
      map.fitBounds(entry.line.getBounds(), { padding: [40, 40] });
      entry.line.setStyle({ weight: 6, opacity: 1 });
      Object.entries(polylines).forEach(([id, other]) => {
        if (id !== button.dataset.route) other.line.setStyle({ weight: 3, opacity: 0.28 });
      });
      openRoutePeek(entry.route);
    });
  });

  setTimeout(() => map.invalidateSize(), 150);
  return { cleanup: () => map.remove() };
}

function openRoutePeek(route) {
  openDrawer({
    title: `${route.short_name} · ${route.long_name}`,
    subtitle: `${sentence(route.mode)} · ${route.stops.length} stops`,
    body: `${lineDiagram(route.stops, route.color)}
      <div class="row" style="margin-top:16px">
        <a class="btn btn--primary" href="${href(`routes/${route.route_id}`)}">${icon('route')} Open line</a>
        <a class="btn" href="${href(`timetable?route=${route.route_id}`)}">${icon('clock')} Timetable</a>
      </div>`,
    onMount(drawer) {
      drawer.querySelectorAll('[data-stop]').forEach((node) => {
        node.addEventListener('click', () => navigate(`stops/${node.dataset.stop}`));
      });
    },
  });
}

export function lineDiagram(stops, color) {
  return `<div class="route-line" style="--route-color:${esc(color || '#38bdf8')}">
    ${stops.map((stop) => `
      <button class="route-line__stop" data-stop="${stop.stop_id || stop.id}" style="background:none;border:0;text-align:left;cursor:pointer;padding:4px 0">
        <span></span>
        <span class="route-line__rail"><span class="route-line__node"></span></span>
        <span class="route-line__name">${esc(stop.name)}<small>${esc(stop.code || '')}${stop.zone ? ` · ${esc(stop.zone)}` : ''}</small></span>
        <span class="faint mono" style="font-size:10.5px">${stop.distance_from_start_km ? `${Number(stop.distance_from_start_km).toFixed(1)} km` : ''}</span>
      </button>`).join('')}
  </div>`;
}

/* =====================================================================
   Live vehicles
   ===================================================================== */
export async function renderLive(view) {
  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">Real time</span>
        <h1>Live vehicles</h1>
        <p>Latest GPS fix reported by each vehicle, with occupancy and delay against the scheduled timetable.</p>
      </div>
      <div class="page-head__actions">
        <span class="faint" id="liveStamp" style="font-size:11.6px"></span>
        <button class="btn" id="liveToggle">${icon('play')} Auto-refresh</button>
        <a class="btn" href="${href('network')}">${icon('map')} Network map</a>
      </div>
    </div>
    <div class="grid grid--wide">
      <section class="card">
        <div class="map-shell"><div class="map" id="liveMap" style="height:min(66vh, 580px)"></div>
          <div class="map-overlay">
            <button class="btn btn--sm" id="liveFit">${icon('compass')} Fit</button>
          </div>
        </div>
      </section>
      <section class="card">
        <header class="card__head">
          <div><h2>Fleet feed</h2><p id="liveCount">—</p></div>
          <div class="card__actions">
            <label class="field-inline">${icon('search')}<input id="liveSearch" placeholder="Fleet / line…"></label>
          </div>
        </header>
        <div id="liveList" style="max-height:min(60vh, 540px);overflow:auto">${loadingTable(6)}</div>
      </section>
    </div>`;

  let map = null;
  let markers = new Map();
  let vehicles = [];
  let timer = null;
  let auto = true;

  const paintMap = () => {
    if (!map) return;
    markers.forEach((marker) => map.removeLayer(marker));
    markers = new Map();
    const bounds = [];
    vehicles.forEach((vehicle) => {
      const marker = L.marker([vehicle.lat, vehicle.lng], { icon: vehicleIcon(vehicle.route_color || '#38bdf8') })
        .addTo(map)
        .bindPopup(vehiclePopup(vehicle));
      marker.on('click', () => highlight(vehicle.vehicle_id));
      markers.set(String(vehicle.vehicle_id), marker);
      bounds.push([vehicle.lat, vehicle.lng]);
    });
    if (bounds.length) map.fitBounds(L.latLngBounds(bounds), { padding: [40, 40], maxZoom: 13 });
  };

  const paintList = (filter = '') => {
    const host = document.getElementById('liveList');
    const term = filter.toLowerCase();
    const visible = vehicles.filter((vehicle) => !term
      || String(vehicle.fleet_number).toLowerCase().includes(term)
      || String(vehicle.route || '').toLowerCase().includes(term)
      || String(vehicle.headsign || '').toLowerCase().includes(term));
    document.getElementById('liveCount').textContent = `${vehicles.length} vehicles · ${visible.length} shown`;
    if (!visible.length) { host.innerHTML = emptyState('No vehicles', 'Nothing matches the current filter.'); return; }
    host.innerHTML = visible.map((vehicle) => `
      <button class="row" data-vehicle="${vehicle.vehicle_id}"
        style="width:100%;gap:11px;padding:10px 14px;border:0;border-bottom:1px solid var(--line);background:transparent;text-align:left;cursor:pointer">
        <span class="kpi__icon" style="width:30px;height:30px;color:${esc(vehicle.route_color || '#38bdf8')}">${icon(MODE_ICONS[vehicle.mode] || 'bus')}</span>
        <span class="grow" style="min-width:0">
          <span class="row" style="gap:6px">
            <strong style="font-size:12.6px">${esc(vehicle.fleet_number)}</strong>
            ${vehicle.route ? `<span class="code-badge">${esc(vehicle.route)}</span>` : ''}
          </span>
          <span class="faint" style="font-size:11px;display:block" class="truncate">${esc(vehicle.headsign || vehicle.vehicle_type || '')}</span>
        </span>
        <span style="text-align:right">
          <span style="display:block;font-size:11.6px;font-variant-numeric:tabular-nums">${Math.round(vehicle.speed || 0)} km/h</span>
          <span class="${vehicle.delay_seconds > 120 ? 'pill pill--danger' : vehicle.delay_seconds > 40 ? 'pill pill--warn' : 'pill pill--ok'}"
            style="font-size:10px">${vehicle.delay_seconds > 0 ? '+' : ''}${Math.round(vehicle.delay_seconds / 60)} min</span>
        </span>
      </button>`).join('');
    host.querySelectorAll('[data-vehicle]').forEach((button) => {
      button.addEventListener('click', () => {
        const vehicle = vehicles.find((v) => String(v.vehicle_id) === button.dataset.vehicle);
        if (!vehicle) return;
        map?.flyTo([vehicle.lat, vehicle.lng], 15, { duration: 0.6 });
        markers.get(button.dataset.vehicle)?.openPopup();
      });
    });
  };

  const highlight = (id) => {
    document.querySelectorAll('[data-vehicle]').forEach((node) => {
      node.style.background = node.dataset.vehicle === String(id) ? 'var(--panel-strong)' : '';
    });
  };

  const load = async ({ first = false } = {}) => {
    const { data } = await api('/map/live');
    vehicles = data.vehicles;
    if (first) {
      map = createMap(document.getElementById('liveMap'), {
        center: [data.center.lat, data.center.lng], zoom: 12, scrollWheelZoom: true,
      });
      document.getElementById('liveFit').onclick = () => paintMap();
    }
    paintMap();
    paintList(document.getElementById('liveSearch')?.value || '');
    document.getElementById('liveStamp').textContent = `Updated ${new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit' })}`;
  };

  try {
    await load({ first: true });
  } catch (error) {
    toastError(error);
  }

  document.getElementById('liveSearch').addEventListener('input', (event) => paintList(event.target.value));
  document.getElementById('liveToggle').addEventListener('click', (event) => {
    auto = !auto;
    event.currentTarget.classList.toggle('btn--primary', auto);
    event.currentTarget.innerHTML = `${icon(auto ? 'play' : 'clock')} ${auto ? 'Auto-refresh' : 'Paused'}`;
    clearTimeout(timer);
    if (auto) tick();
  });

  const tick = () => {
    timer = setTimeout(async () => {
      if (auto) {
        try { await load(); } catch { /* keep last known data */ }
        tick();
      }
    }, 20000);
  };
  tick();

  setTimeout(() => map?.invalidateSize(), 150);

  return { cleanup: () => { clearTimeout(timer); map?.remove(); } };
}

function vehiclePopup(vehicle) {
  return `<strong>${esc(vehicle.fleet_number)}</strong> <span class="mono faint">${esc(vehicle.plate_number || '')}</span><br>
    ${vehicle.route ? `Line <strong>${esc(vehicle.route)}</strong> → ${esc(vehicle.headsign || '')}<br>` : ''}
    <span class="faint">${esc(sentence(vehicle.mode))} · ${esc(vehicle.vehicle_type || '')}</span><br>
    <span class="faint">${Math.round(vehicle.speed || 0)} km/h · ${esc(sentence(vehicle.occupancy || 'unknown'))} · delay ${Math.round((vehicle.delay_seconds || 0) / 60)} min</span><br>
    <span class="faint">fix ${esc(relTime(vehicle.recorded_at))}</span>`;
}

/* =====================================================================
   Route detail
   ===================================================================== */
export async function renderRoute(view, routeId) {
  view.innerHTML = `<div class="page-head"><div class="page-head__text"><span class="eyebrow">Line</span><h1>Loading…</h1></div></div>
    <div class="grid grid--2">${loadingTable(4)}${loadingTable(4)}</div>`;

  const { data } = await api(`/network/routes/${routeId}`);
  const route = data.route;
  const ridership = data.ridership || [];
  const totalTrips = data.trips.length;
  const headways = data.trips
    .filter((trip) => trip.direction_id === 0)
    .map((trip) => trip.first_departure)
    .filter(Boolean)
    .sort();

  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">${esc(route.mode_name || route.mode_code)}</span>
        <h1>
          <span style="background:${esc(route.color)};color:#04121f;border-radius:9px;padding:2px 10px;font-family:var(--mono);font-size:16px">${esc(route.short_name)}</span>
          ${esc(route.long_name)}
        </h1>
        <p>${esc(route.description && route.description !== route.long_name
          ? route.description
          : `${num(route.stops.length)} stops · ${esc(route.mode_name || route.mode_code)} · ${num(totalTrips)} scheduled trips`)}</p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="${href(`timetable?route=${route.route_id}`)}">${icon('clock')} Timetable</a>
        <a class="btn" href="${href(`t/route_stops?f[route_id]=${route.route_id}`)}">${icon('list')} Edit stops</a>
        <a class="btn btn--primary" href="${href(`t/trips?f[route_id]=${route.route_id}`)}">${icon('calendar')} Trips</a>
      </div>
    </div>

    <div class="grid grid--kpi" style="margin-bottom:16px">
      <article class="kpi"><div class="kpi__top"><span class="kpi__icon">${icon('pin')}</span><span class="kpi__label">Stops</span></div>
        <div class="kpi__value">${num(route.stops.length)}</div><div class="kpi__foot"><span>both directions served</span></div></article>
      <article class="kpi"><div class="kpi__top"><span class="kpi__icon">${icon('calendar')}</span><span class="kpi__label">Scheduled trips</span></div>
        <div class="kpi__value">${num(totalTrips)}</div><div class="kpi__foot"><span>across ${data.services.length} calendars</span></div></article>
      <article class="kpi"><div class="kpi__top"><span class="kpi__icon">${icon('clock')}</span><span class="kpi__label">First departure</span></div>
        <div class="kpi__value">${esc(fmtTime(headways[0] || ''))}</div><div class="kpi__foot"><span>outbound direction</span></div></article>
      <article class="kpi"><div class="kpi__top"><span class="kpi__icon">${icon('activity')}</span><span class="kpi__label">Taps (14d)</span></div>
        <div class="kpi__value">${num(ridership.reduce((sum, row) => sum + Number(row.total), 0))}</div>
        <div class="kpi__foot"><span>validations on this line</span></div></article>
    </div>

    <div class="grid grid--wide">
      <section class="card">
        <header class="card__head">
          <div><h2>Alignment</h2><p>Stops in travel order</p></div>
          <div class="card__actions">
            <div class="tabs" id="dirTabs">
              <button class="is-active" data-dir="0">Outbound</button>
              <button data-dir="1">Inbound</button>
            </div>
          </div>
        </header>
        <div class="card__body" id="routeLine">${lineDiagram(data.directions['0'], route.color)}</div>
      </section>
      <div class="stack" style="gap:16px">
        <section class="card">
          <header class="card__head"><div><h2>Ridership</h2><p>Validations, last 14 days</p></div></header>
          <div class="card__body" id="routeRidership"></div>
        </section>
        <section class="card">
          <header class="card__head"><div><h2>Timetable sample</h2><p>Next departures from the origin</p></div></header>
          <div class="card__body card__body--flush" id="routeTrips"></div>
        </section>
      </div>
    </div>`;

  areaChart(document.getElementById('routeRidership'), {
    data: ridership.map((row) => ({ label: String(row.day).slice(5), value: Number(row.total) })),
    height: 150,
    color: route.color || '#38bdf8',
    format: (value) => `${num(value)} taps`,
  });

  const tripsHost = document.getElementById('routeTrips');
  tripsHost.innerHTML = data.trips.slice(0, 12).map((trip) => `
    <div class="row" style="gap:10px;padding:9px 14px;border-bottom:1px solid var(--line)">
      <span class="mono" style="font-size:11.5px;min-width:44px">${esc(fmtTime(trip.first_departure))}</span>
      <span class="grow truncate" style="font-size:12.4px">${esc(trip.headsign || '—')}</span>
      <span class="faint" style="font-size:11px">${esc(trip.service_name)} · ${trip.stop_count} stops</span>
    </div>`).join('') || emptyState('No trips', 'Create trips to build the timetable.');

  view.querySelectorAll('#dirTabs button').forEach((button) => {
    button.addEventListener('click', () => {
      view.querySelectorAll('#dirTabs button').forEach((other) => other.classList.remove('is-active'));
      button.classList.add('is-active');
      document.getElementById('routeLine').innerHTML = lineDiagram(data.directions[button.dataset.dir], route.color);
      bindStops(document.getElementById('routeLine'));
    });
  });
  bindStops(document.getElementById('routeLine'));
  return {};
}

function bindStops(scope) {
  scope.querySelectorAll('[data-stop]').forEach((node) => {
    node.addEventListener('click', () => navigate(`stops/${node.dataset.stop}`));
  });
}

/* =====================================================================
   Stop board
   ===================================================================== */
export async function renderStop(view, stopId) {
  view.innerHTML = `<div class="page-head"><div class="page-head__text"><h1>Loading stop…</h1></div></div><div class="grid grid--2">${loadingTable(4)}</div>`;
  const { data } = await api(`/network/stops/${stopId}`);
  const stop = data.stop;
  const departures = data.departures?.departures || [];

  view.innerHTML = `
    <div class="page-head">
      <div class="page-head__text">
        <span class="eyebrow">${esc(sentence(stop.stop_type))}${stop.zone_name ? ` · ${esc(stop.zone_name)}` : ''}</span>
        <h1>${esc(stop.name)}</h1>
        <p><span class="code-badge">${esc(stop.code)}</span>
          ${stop.address ? ` ${esc(stop.address)} ·` : ''}
          ${stop.latitude}, ${stop.longitude}
          ${stop.wheelchair_accessible ? ' · ♿ step-free access' : ''}
        </p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="${href(`t/stops/${stopId}`)}">${icon('pencil')} Edit stop</a>
        <a class="btn" href="${href('network')}">${icon('map')} Network map</a>
      </div>
    </div>

    <div class="grid grid--wide">
      <section class="card">
        <header class="card__head"><div><h2>Next departures</h2><p>Today's remaining service · ${esc(data.departures?.service_day || '')}</p></div>
          <div class="card__actions"><span class="pill pill--muted pill--plain">${num(data.departures?.total_today || 0)} departures today</span></div>
        </header>
        <div class="card__body card__body--flush">
          ${departures.length ? `<div class="departures" style="padding:6px">${departures.map((departure) => `
            <div class="departure">
              <span class="departure__route" style="background:${esc(departure.color)};color:#04121f">${esc(departure.route)}</span>
              <span class="departure__dest">${esc(departure.headsign || departure.long_name)}
                <small>${esc(sentence(departure.mode))}${departure.platform ? ` · platform ${esc(departure.platform)}` : ''}</small></span>
              <span class="departure__time ${departure.minutes <= 3 ? 'is-soon' : ''}">
                <strong>${esc(fmtTime(departure.departure_time))}</strong>
                <small>${departure.day === 'tomorrow' ? 'tomorrow' : departure.minutes <= 0 ? 'now' : `in ${departure.minutes} min`}</small></span>
            </div>`).join('')}</div>`
            : emptyState('No more departures today', 'Service resumes tomorrow morning.')}
        </div>
      </section>
      <div class="stack" style="gap:16px">
        <section class="card">
          <header class="card__head"><div><h2>Location</h2><p>${esc(sentence(stop.stop_type))}</p></div></header>
          <div class="map" id="stopMap" style="height:260px"></div>
        </section>
        <section class="card">
          <header class="card__head"><div><h2>Lines serving this stop</h2></div></header>
          <div class="card__body">
            <div class="row" style="flex-wrap:wrap;gap:6px">
              ${(data.routes || []).map((route) => `<a class="pill pill--plain" href="${href(`routes/${route.route_id}`)}"
                style="background:${esc(route.color)}1f;border-color:${esc(route.color)}55;color:var(--text)">
                <span class="swatch" style="background:${esc(route.color)};margin-right:2px"></span>${esc(route.short_name)} · ${esc(sentence(route.mode))}</a>`).join('') || '<span class="faint">No line serves this stop yet.</span>'}
            </div>
          </div>
        </section>
        <section class="card">
          <header class="card__head"><div><h2>Tap activity</h2><p>Last 14 days</p></div></header>
          <div class="card__body" id="stopActivity"></div>
        </section>
      </div>
    </div>`;

  const map = createMap(document.getElementById('stopMap'), { center: [stop.latitude, stop.longitude], zoom: 16, scrollWheelZoom: false });
  if (map) {
    L.marker([stop.latitude, stop.longitude], { icon: stopIcon('#38bdf8', { active: true }) }).addTo(map).bindPopup(esc(stop.name));
  }
  areaChart(document.getElementById('stopActivity'), {
    data: (data.throughput || []).map((row) => ({ label: String(row.day).slice(5), value: Number(row.total) })),
    height: 130,
    color: '#a78bfa',
    format: (value) => `${num(value)} taps`,
  });

  setTimeout(() => map?.invalidateSize(), 150);
  return { cleanup: () => map?.remove() };
}
