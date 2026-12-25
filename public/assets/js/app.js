/* =====================================================================
   TransitOps · application shell
   ===================================================================== */

import {
  state, api, esc, icon, qs, qsa, applyTheme, currentRoute, navigate, href,
  initials, debounce, sentence, humanize, num,
} from './core.js';
import { toast, toastError } from './ui.js';
import { renderDashboard } from './views/dashboard.js';
import { renderResource } from './views/resource.js';
import { renderNetwork, renderLive, renderRoute, renderStop } from './views/map.js';
import { renderTimetable, renderInspector, renderReports, renderSupport, renderProfile } from './views/tools.js';

let activeCleanup = null;

/* ------------------------------------------------------------------ boot */
async function boot() {
  applyTheme(state.theme);
  bindThemeToggle();

  let session = null;
  try {
    session = await api('/session');
  } catch (error) {
    document.body.innerHTML = `<div class="boot"><p>Cannot reach the API — ${esc(error.message)}</p></div>`;
    return;
  }

  state.app = session.app || window.__TRANSIT__?.app || {};
  state.groups = session.groups || {};

  if (!session.user) {
    renderLogin();
    qs('#boot')?.remove();
    return;
  }

  await startApp(session);
}

async function startApp(session) {
  state.user = session.user;
  state.csrf = session.csrf;
  state.nav = session.nav || [];

  qs('#app').hidden = false;
  qs('#auth').hidden = true;
  renderUserChip();
  renderNav();

  window.addEventListener('hashchange', () => route());
  window.addEventListener('transit:signed-out', () => renderLogin());
  bindPalette();
  bindGlobalKeys();
  bindUserMenu();
  bindMobileNav();

  try {
    const counts = await api('/counts');
    state.counts = counts.data || {};
    decorateNavCounts();
  } catch { /* counts are cosmetic */ }

  try {
    const alerts = await api('/alerts/summary');
    const badge = qs('#alertsBadge');
    if (badge && alerts.data?.active) {
      badge.hidden = false;
      badge.textContent = alerts.data.active;
      badge.style.background = alerts.data.critical ? 'var(--danger)' : 'var(--warn)';
    }
  } catch { /* ignore */ }

  if (!location.hash) location.replace('#/dashboard');
  await route();
  qs('#boot')?.remove();
}

/* ----------------------------------------------------------------- login */
function renderLogin() {
  const auth = qs('#auth');
  const app = qs('#app');
  if (app) app.hidden = true;
  if (auth) auth.hidden = false;
  qs('#boot')?.remove();

  const accounts = [
    ['admin@transitops.dz', 'Amine Belkacem', 'Administrator', 'admin'],
    ['dispatch@transitops.dz', 'Nadia Hamdi', 'Dispatcher', 'dispatcher'],
    ['support@transitops.dz', 'Lila Meziane', 'Support agent', 'support_agent'],
    ['fleet@transitops.dz', 'Mourad Cherif', 'Mechanic', 'mechanic'],
    ['inspect@transitops.dz', 'Karim Bensalem', 'Controller', 'controller'],
  ];

  auth.innerHTML = `
    <div class="auth__art">
      <div class="auth__brand">
        <svg viewBox="0 0 32 32"><rect x="1.5" y="1.5" width="29" height="29" rx="9" fill="url(#lg)"/>
          <path d="M9 21.5c0-4 2.8-6 7-6s7 2 7 6" fill="none" stroke="#04121f" stroke-width="2.2" stroke-linecap="round"/>
          <circle cx="16" cy="11.5" r="3" fill="#04121f"/><path d="M6 25.5h20" stroke="#04121f" stroke-width="2.2" stroke-linecap="round"/>
          <defs><linearGradient id="lg" x1="0" y1="0" x2="32" y2="32"><stop stop-color="#67e8f9"/><stop offset=".55" stop-color="#38bdf8"/><stop offset="1" stop-color="#a78bfa"/></linearGradient></defs>
        </svg>
        <div>
          <strong>${esc(state.app.name || 'TransitOps')}</strong>
          <small>${esc(state.app.operator || 'Public transport operations')}</small>
        </div>
      </div>

      <div>
        <h1>Run the <em>whole network</em> from one screen.</h1>
        <p>Timetables, fleet, ticketing, revenue and passenger care — built directly on your transit database.</p>
        <svg viewBox="0 0 460 210" fill="none" style="width:100%;max-width:460px;margin-top:26px;opacity:.95">
          <g stroke="#38bdf8" stroke-opacity=".55" stroke-width="2.5" stroke-linecap="round">
            <path d="M18 168C70 168 96 120 150 120s74 44 128 44 70-52 164-52"/>
          </g>
          <g stroke="#a78bfa" stroke-opacity=".5" stroke-width="2.5" stroke-linecap="round">
            <path d="M40 190c46-4 60-58 118-58s80 46 132 46 62-40 130-40"/>
          </g>
          <g stroke="#34d399" stroke-opacity=".45" stroke-width="2.5" stroke-linecap="round">
            <path d="M120 40c30 22 54 58 96 58s66-38 112-38"/>
          </g>
          ${[[18, 168], [150, 120], [278, 164], [442, 112], [40, 190], [158, 132], [120, 40], [328, 60]]
            .map(([cx, cy], index) => `<circle cx="${cx}" cy="${cy}" r="${index % 3 === 0 ? 6 : 4.5}" fill="#0b1220" stroke="#e2e8f0" stroke-opacity=".8" stroke-width="2.5"/>`).join('')}
        </svg>
      </div>

      <div class="auth__stats">
        <div class="auth__stat"><strong>37</strong><span>tables</span></div>
        <div class="auth__stat"><strong>6</strong><span>modes</span></div>
        <div class="auth__stat"><strong>1 380</strong><span>trips</span></div>
        <div class="auth__stat"><strong>11.8k</strong><span>stop times</span></div>
      </div>
    </div>

    <div class="auth__panel">
      <div class="auth__card">
        <h2>Sign in</h2>
        <p>Use a back-office account to manage the network.</p>
        <form id="loginForm" autocomplete="on">
          <div class="field" style="margin-bottom:12px">
            <label for="loginEmail">Email</label>
            <input class="input" id="loginEmail" name="email" type="email" autocomplete="username" placeholder="you@transitops.dz" required>
          </div>
          <div class="field" style="margin-bottom:16px">
            <label for="loginPassword">Password</label>
            <input class="input" id="loginPassword" name="password" type="password" autocomplete="current-password" placeholder="••••••••" required>
          </div>
          <button class="btn btn--primary" type="submit" id="loginButton" style="width:100%;justify-content:center">
            ${icon('lock')} Sign in
          </button>
          <div id="loginError"></div>
        </form>

        <div class="auth__demo">
          <h3>Demo accounts · password <span class="mono">transit2024</span></h3>
          <div class="demo-accounts">
            ${accounts.map(([email, name, role]) => `
              <button type="button" class="demo-account" data-email="${esc(email)}">
                <span class="avatar" style="width:24px;height:24px;font-size:9.5px">${esc(initials(...name.split(' ')))}</span>
                <span><strong>${esc(name)}</strong> · ${esc(role)}</span>
                <small>${esc(email.split('@')[0])}</small>
              </button>`).join('')}
          </div>
        </div>
      </div>
    </div>`;

  const form = qs('#loginForm');
  const email = qs('#loginEmail');
  const password = qs('#loginPassword');

  auth.querySelectorAll('[data-email]').forEach((button) => {
    button.addEventListener('click', () => {
      email.value = button.dataset.email;
      password.value = 'transit2024';
      email.focus();
    });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = qs('#loginButton');
    button.disabled = true;
    qs('#loginError').innerHTML = '';
    try {
      const payload = await api('/auth/login', {
        method: 'POST',
        body: { email: email.value.trim(), password: password.value },
      });
      state.user = payload.user;
      state.csrf = payload.csrf;
      const session = await api('/session');
      await startApp({ ...session, user: payload.user, csrf: payload.csrf });
    } catch (error) {
      qs('#loginError').innerHTML = `<div class="login-error">${esc(error.message)}</div>`;
    } finally {
      button.disabled = false;
    }
  });

  email.focus();
}

/* -------------------------------------------------------------- chrome UI */
function renderUserChip() {
  const user = state.user || {};
  qs('#userAvatar').textContent = initials(user.first_name || '', user.last_name || '');
  qs('#userName').textContent = user.name || user.email || '—';
  qs('#userRole').textContent = sentence(user.role || '');
  qs('#menuName').textContent = user.name || '';
  qs('#menuEmail').textContent = user.email || '';
}

const PINS = [
  { path: 'dashboard', label: 'Dashboard', icon: 'dashboard' },
  { path: 'map', label: 'Live vehicles', icon: 'navigation' },
  { path: 'network', label: 'Network map', icon: 'map' },
  { path: 'timetable', label: 'Departure board', icon: 'clock' },
  { path: 'inspector', label: 'Ticket inspector', icon: 'scan' },
  { path: 'reports', label: 'Reports', icon: 'activity' },
  { path: 'support', label: 'Support desk', icon: 'headset' },
];

function renderNav() {
  const nav = qs('#nav');
  const grouped = new Map();
  for (const item of state.nav) {
    if (item.hidden) continue;
    if (!grouped.has(item.group)) grouped.set(item.group, []);
    grouped.get(item.group).push(item);
  }

  const groupOrder = Object.keys(state.groups);
  const html = [];

  html.push(`<div class="nav__group">
    ${PINS.map((pin) => `<a class="nav__link" href="${href(pin.path)}" data-path="${pin.path}">${icon(pin.icon)}<span>${esc(pin.label)}</span></a>`).join('')}
  </div>`);

  for (const group of groupOrder) {
    const items = grouped.get(group) || [];
    if (!items.length) continue;
    html.push(`<div class="nav__group">
      <div class="nav__label"><span>${esc(state.groups[group].label)}</span></div>
      ${items.map((item) => `<a class="nav__link" href="${href(`t/${item.table}`)}" data-path="t/${item.table}" data-table="${item.table}">
        ${icon(item.icon)}<span>${esc(item.plural)}</span>
        ${item.canWrite ? '' : `<span class="nav__lock" title="Read only for your role">${icon('lock')}</span>`}
        <span class="nav__count" data-count="${item.table}"></span>
      </a>`).join('')}
    </div>`);
  }

  html.push(`<div class="nav__group">
    <div class="nav__label"><span>Everything</span></div>
    <button class="nav__link" id="allTables" style="width:100%;border:0;background:transparent;cursor:pointer">
      ${icon('database')}<span>All tables</span><span class="nav__count">${state.nav.length}</span>
    </button>
  </div>`);

  nav.innerHTML = html.join('');

  qs('#allTables')?.addEventListener('click', openAllTables);
  markActiveNav();
}

function decorateNavCounts() {
  qsa('[data-count]').forEach((node) => {
    const count = state.counts[node.dataset.count];
    node.textContent = count === undefined ? '' : num(count);
    node.style.display = count === undefined ? 'none' : '';
  });
}

function markActiveNav() {
  const { segments } = currentRoute();
  const key = segments[0] === 't' ? `t/${segments[1]}` : segments[0];
  qsa('.nav__link').forEach((link) => {
    const match = link.dataset.path === key
      || (key === 'routes' && link.dataset.path === 'network')
      || (key === 'stops' && link.dataset.path === 'network');
    link.classList.toggle('is-active', !!match);
  });
  qs('#app')?.classList.remove('is-nav-open');
}

function openAllTables() {
  const groups = Object.keys(state.groups);
  const body = `<div class="stack" style="gap:16px">${groups.map((group) => {
    const items = state.nav.filter((item) => item.group === group);
    if (!items.length) return '';
    return `<div>
      <h3 style="font-size:10.5px;text-transform:uppercase;letter-spacing:.1em;color:var(--faint);margin-bottom:6px">${esc(state.groups[group].label)}</h3>
      <div class="row" style="flex-wrap:wrap;gap:6px">
        ${items.map((item) => `<a class="btn btn--sm" href="${href(`t/${item.table}`)}" data-close-menu>${icon(item.icon)} ${esc(item.plural)}</a>`).join('')}
      </div></div>`;
  }).join('')}</div>`;

  import('./ui.js').then(({ openModal, closeModal }) => {
    const root = openModal({ title: 'All database tables', body, width: 720 });
    root.querySelectorAll('[data-close-menu]').forEach((link) => link.addEventListener('click', closeModal));
  });
}

function bindUserMenu() {
  const chip = qs('#userChip');
  const menu = qs('#userDropdown');
  chip.addEventListener('click', (event) => {
    event.stopPropagation();
    const open = menu.hidden;
    menu.hidden = !open;
    chip.setAttribute('aria-expanded', String(open));
  });
  document.addEventListener('click', () => { menu.hidden = true; });
  menu.addEventListener('click', (event) => event.stopPropagation());
  qs('#logoutButton').addEventListener('click', async () => {
    try { await api('/auth/logout', { method: 'POST', body: {} }); } catch { /* ignore */ }
    location.hash = '';
    location.reload();
  });
}

function bindMobileNav() {
  paintChromeIcons();
  qs('#navToggle')?.addEventListener('click', (event) => {
    event.stopPropagation();
    qs('#app').classList.toggle('is-nav-open');
  });
  // tapping the page or picking a destination closes the off-canvas nav
  document.addEventListener('click', (event) => {
    const app = qs('#app');
    if (!app?.classList.contains('is-nav-open')) return;
    if (event.target.closest('.sidebar') || event.target.closest('#navToggle')) return;
    app.classList.remove('is-nav-open');
  });
  qs('#nav')?.addEventListener('click', (event) => {
    if (event.target.closest('a')) qs('#app').classList.remove('is-nav-open');
  });
}

/** The shell ships empty icon slots; fill them once at boot. */
function paintChromeIcons() {
  const toggle = qs('#navToggle');
  if (toggle) toggle.innerHTML = icon('list');
  const bell = qs('#alertsButton');
  if (bell && !bell.querySelector('svg')) bell.insertAdjacentHTML('afterbegin', icon('bell'));
  const search = qs('.search-trigger__icon');
  if (search) search.innerHTML = icon('search');
  const chev = qs('.user-chip__chev');
  if (chev) chev.setAttribute('aria-hidden', 'true');
}

function bindThemeToggle() {
  const button = qs('#themeToggle');
  if (!button) return;
  const paint = () => {
    button.innerHTML = icon(state.theme === 'light' ? 'sun' : 'moon');
    button.title = state.theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode';
  };
  paint();
  button.addEventListener('click', () => {
    applyTheme(state.theme === 'light' ? 'dark' : 'light');
    paint();
  });
}

function bindGlobalKeys() {
  document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      openPalette();
    }
  });
}

/* ---------------------------------------------------------------- router */
async function route() {
  const { segments } = currentRoute();
  const view = qs('#view');
  const [head, ...rest] = segments;

  if (activeCleanup) {
    try { activeCleanup(); } catch { /* ignore */ }
    activeCleanup = null;
  }

  markActiveNav();
  setCrumbs(segments);
  view.scrollTop = 0;

  try {
    let result;
    switch (head) {
      case undefined:
      case 'dashboard':
        result = await renderDashboard(view);
        break;
      case 'map':
        result = await renderLive(view);
        break;
      case 'network':
        result = await renderNetwork(view);
        break;
      case 'routes':
        result = await renderRoute(view, rest[0]);
        break;
      case 'stops':
        result = await renderStop(view, rest[0]);
        break;
      case 'timetable':
        result = await renderTimetable(view, currentRoute().query);
        break;
      case 'inspector':
        result = await renderInspector(view, currentRoute().query);
        break;
      case 'reports':
        result = await renderReports(view);
        break;
      case 'support':
        result = await renderSupport(view, rest[0]);
        break;
      case 'profile':
        result = await renderProfile(view);
        break;
      case 'alerts':
        result = await renderResource(view, 'service_alerts');
        break;
      case 't':
        result = await renderResource(view, rest[0], { id: rest[1] || null });
        break;
      default:
        view.innerHTML = `<div class="empty"><h3>Page not found</h3><p>The address <span class="mono">${esc(location.hash)}</span> does not match any screen.</p>
          <a class="btn btn--primary" href="${href('dashboard')}">Back to dashboard</a></div>`;
    }
    if (result && typeof result.cleanup === 'function') activeCleanup = result.cleanup;
  } catch (error) {
    if (error.status === 401) { renderLogin(); return; }
    view.innerHTML = `<div class="page-head"><div class="page-head__text"><h1>Something went wrong</h1>
      <p>${esc(error.message)}</p></div></div>
      <div class="error-box">${esc(error.message)}${error.fields ? `<pre style="margin:8px 0 0;font-size:11px;white-space:pre-wrap">${esc(JSON.stringify(error.fields, null, 2))}</pre>` : ''}</div>`;
    toastError(error);
  }
}

function setCrumbs(segments) {
  const host = qs('#crumbs');
  if (!host) return;
  const [head, sub] = segments;
  const labels = {
    dashboard: 'Dashboard', map: 'Live vehicles', network: 'Network map', routes: 'Line', stops: 'Stop',
    timetable: 'Departure board', inspector: 'Ticket inspector', reports: 'Reports',
    support: 'Support', profile: 'Profile', alerts: 'Service alerts', t: 'Data',
  };
  let html = `<span>${esc(state.app.operator || 'Transit')}</span><span class="crumbs__sep">/</span>`;
  if (head === 't' && sub) {
    const definition = state.nav.find((item) => item.table === sub);
    html += `<strong>${esc(definition?.plural || humanize(sub))}</strong>`;
    if (segments[2]) html += `<span class="crumbs__sep">/</span><span class="mono">#${esc(segments[2])}</span>`;
  } else {
    html += `<strong>${esc(labels[head] || humanize(head || 'dashboard'))}</strong>`;
    if (sub) html += `<span class="crumbs__sep">/</span><span class="mono">#${esc(sub)}</span>`;
  }
  host.innerHTML = html;
}

/* --------------------------------------------------------------- palette */
let paletteOpen = false;
let paletteIndex = 0;
let paletteItems = [];

function bindPalette() {
  qs('#searchTrigger')?.addEventListener('click', openPalette);
}

function openPalette() {
  if (paletteOpen) return;
  paletteOpen = true;
  const root = qs('#paletteRoot');
  root.innerHTML = `
    <div class="overlay" data-palette-close></div>
    <div class="palette" role="dialog" aria-modal="true">
      <div class="palette__input">
        ${icon('search')}
        <input id="paletteInput" placeholder="Search routes, stops, tickets, pages…" autocomplete="off">
        <kbd>esc</kbd>
      </div>
      <div class="palette__results" id="paletteResults"></div>
    </div>`;

  const input = qs('#paletteInput');
  input.focus();
  input.addEventListener('input', debounce(async (event) => {
    const term = event.target.value.trim();
    await paintPalette(term);
  }, 180));
  input.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closePalette();
    if (event.key === 'ArrowDown') { event.preventDefault(); paletteIndex = Math.min(paletteItems.length - 1, paletteIndex + 1); highlightPalette(); }
    if (event.key === 'ArrowUp') { event.preventDefault(); paletteIndex = Math.max(0, paletteIndex - 1); highlightPalette(); }
    if (event.key === 'Enter') {
      event.preventDefault();
      paletteItems[paletteIndex]?.run();
    }
  });
  root.querySelector('[data-palette-close]')?.addEventListener('click', closePalette);
  paintPalette('');
}

function closePalette() {
  paletteOpen = false;
  qs('#paletteRoot').innerHTML = '';
}

async function paintPalette(term) {
  const host = qs('#paletteResults');
  if (!host) return;
  paletteItems = [];

  const pages = PINS.filter((pin) => !term || pin.label.toLowerCase().includes(term.toLowerCase()));
  const tables = term
    ? state.nav.filter((item) => item.plural.toLowerCase().includes(term.toLowerCase())).slice(0, 6)
    : [];

  const sections = [];

  if (pages.length) {
    sections.push(`<div class="palette__group">Navigate</div>`);
    for (const pin of pages) {
      sections.push(`<div class="palette__item" data-index="${paletteItems.length}">${icon(pin.icon)}${esc(pin.label)}
        <small>page</small></div>`);
      paletteItems.push({ run: () => { closePalette(); navigate(pin.path); } });
    }
  }

  if (tables.length) {
    sections.push(`<div class="palette__group">Tables</div>`);
    for (const table of tables) {
      sections.push(`<div class="palette__item" data-index="${paletteItems.length}">${icon(table.icon)}${esc(table.plural)}
        <small>${num(state.counts[table.table] ?? 0)} rows</small></div>`);
      paletteItems.push({ run: () => { closePalette(); navigate(`t/${table.table}`); } });
    }
  }

  if (term.length >= 2) {
    try {
      const { data } = await api('/search', { query: { q: term } });
      if (data.length) {
        sections.push(`<div class="palette__group">Records</div>`);
        for (const row of data) {
          sections.push(`<div class="palette__item" data-index="${paletteItems.length}">
            ${icon(row.icon || 'table')}
            <span class="truncate" style="max-width:70%">${esc(row.title)}</span>
            <small>${esc(row.label)} #${esc(row.id)}</small></div>`);
          paletteItems.push({ run: () => { closePalette(); navigate(`t/${row.table}/${row.id}`); } });
        }
      }
    } catch { /* offline */ }
  }

  if (!paletteItems.length) {
    host.innerHTML = `<div class="palette__group">No results</div>`;
    return;
  }

  host.innerHTML = sections.join('');
  paletteIndex = 0;
  highlightPalette();
  host.querySelectorAll('[data-index]').forEach((node) => {
    node.addEventListener('click', () => paletteItems[Number(node.dataset.index)]?.run());
    node.addEventListener('mouseenter', () => { paletteIndex = Number(node.dataset.index); highlightPalette(); });
  });
}

function highlightPalette() {
  qsa('#paletteResults [data-index]').forEach((node) => {
    node.classList.toggle('is-active', Number(node.dataset.index) === paletteIndex);
  });
  qs('#paletteResults [data-index].is-active')?.scrollIntoView({ block: 'nearest' });
}

/* ------------------------------------------------------------------ start */
boot();
