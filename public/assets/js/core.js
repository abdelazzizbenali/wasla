/* =====================================================================
   TransitOps · core — state, API client, formatting, icons, router
   ===================================================================== */

export const state = {
  user: null,
  csrf: null,
  nav: [],
  groups: {},
  app: {},
  counts: {},
  meta: new Map(),      // table -> definition
  lookups: new Map(),   // table -> Map(value -> label)
  theme: localStorage.getItem('transit.theme') || 'dark',
  sidebarCollapsed: localStorage.getItem('transit.sidebar') === '1',
};

/* ------------------------------------------------------------------ api */
export class ApiError extends Error {
  constructor(message, status = 0, fields = {}, code = 'error') {
    super(message);
    this.status = status;
    this.fields = fields || {};
    this.code = code;
  }
}

export async function api(path, { method = 'GET', body, query } = {}) {
  const url = new URL('/api' + path, location.origin);
  if (query) {
    // nested objects become PHP bracket syntax: { f: { status: 'paid' } } → f[status]=paid
    const append = (key, value) => {
      if (value === undefined || value === null || value === '') return;
      if (typeof value === 'object' && !Array.isArray(value)) {
        for (const [sub, subValue] of Object.entries(value)) append(`${key}[${sub}]`, subValue);
        return;
      }
      url.searchParams.set(key, String(value));
    };
    for (const [key, value] of Object.entries(query)) append(key, value);
  }

  const headers = { Accept: 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (method !== 'GET' && state.csrf) headers['X-CSRF-Token'] = state.csrf;

  let response;
  try {
    response = await fetch(url, {
      method,
      headers,
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch (error) {
    throw new ApiError('Network error — is the server running?', 0);
  }

  const text = await response.text();
  let payload = null;
  try { payload = text ? JSON.parse(text) : null; } catch { payload = null; }

  if (!response.ok) {
    if (response.status === 401) {
      state.user = null;
      window.dispatchEvent(new CustomEvent('transit:signed-out'));
    }
    throw new ApiError(
      payload?.message || `Request failed (${response.status})`,
      response.status,
      payload?.fields || payload?.details || {},
      payload?.error || 'error',
    );
  }
  return payload;
}

/* --------------------------------------------------------------- format */
export const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => (
  { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
));

export const currency = () => state.app?.currency || 'DZD';
export const num = (value, digits = 0) => Number(value ?? 0).toLocaleString('en-US', {
  minimumFractionDigits: digits, maximumFractionDigits: digits,
});
export const money = (value, { compact = false, sign = false } = {}) => {
  const amount = Number(value ?? 0);
  if (compact && Math.abs(amount) >= 1000) {
    const units = [[1e9, 'B'], [1e6, 'M'], [1e3, 'k']];
    for (const [size, suffix] of units) {
      if (Math.abs(amount) >= size) {
        return `${sign && amount > 0 ? '+' : ''}${(amount / size).toFixed(1).replace(/\.0$/, '')}${suffix} ${currency()}`;
      }
    }
  }
  return `${sign && amount > 0 ? '+' : ''}${num(amount, Math.abs(amount) % 1 === 0 ? 0 : 2)} ${currency()}`;
};

export const parseDate = (value) => {
  if (!value) return null;
  if (value instanceof Date) return value;
  const normalised = String(value).replace(' ', 'T');
  const date = new Date(normalised);
  return Number.isNaN(date.getTime()) ? null : date;
};

export const fmtDate = (value, fallback = '—') => {
  const date = parseDate(value);
  if (!date) return fallback;
  return date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
};
export const fmtDateTime = (value, fallback = '—') => {
  const date = parseDate(value);
  if (!date) return fallback;
  return `${date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })}, ${date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}`;
};
export const fmtTime = (value, fallback = '—') => {
  if (!value) return fallback;
  const raw = String(value);
  if (/^\d{1,2}:\d{2}/.test(raw)) return raw.slice(0, 5);
  const date = parseDate(raw);
  return date ? date.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }) : fallback;
};
export const relTime = (value) => {
  const date = parseDate(value);
  if (!date) return '—';
  const diff = (Date.now() - date.getTime()) / 1000;
  const future = diff < 0;
  const abs = Math.abs(diff);
  const units = [[60, 's'], [3600, 'm'], [86400, 'h'], [86400 * 30, 'd'], [86400 * 365, 'mo']];
  let label = 'now';
  if (abs < 45) label = 'just now';
  else if (abs < 3600) label = `${Math.round(abs / 60)} min`;
  else if (abs < 86400) label = `${Math.round(abs / 3600)} h`;
  else if (abs < 86400 * 30) label = `${Math.round(abs / 86400)} d`;
  else label = `${Math.round(abs / (86400 * 30))} mo`;
  if (label === 'just now') return label;
  return future ? `in ${label}` : `${label} ago`;
};

export const humanize = (key) => {
  const text = String(key ?? '').replace(/_id$/, '').replace(/_/g, ' ').trim();
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : String(key ?? '');
};
export const sentence = (value) => {
  const text = String(value ?? '').replace(/_/g, ' ');
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : '—';
};
export const initials = (first = '', last = '') => `${(first[0] || '')}${(last[0] || '')}`.toUpperCase() || '··';
export const titleCase = (value) => String(value ?? '').replace(/\b\w/g, (c) => c.toUpperCase());

export const debounce = (fn, wait = 250) => {
  let timer;
  return (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => fn(...args), wait);
  };
};

/* ---------------------------------------------------------------- icons */
const PATHS = {
  dashboard: '<rect x="3" y="3" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="2"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="2"/>',
  map: '<path d="M9 3 3 6v15l6-3 6 3 6-3V3l-6 3-6-3Z"/><path d="M9 3v15M15 6v15"/>',
  'map-pin': '<path d="M12 21s7-5.7 7-11a7 7 0 1 0-14 0c0 5.3 7 11 7 11Z"/><circle cx="12" cy="10" r="2.6"/>',
  pin: '<path d="M12 21s7-5.7 7-11a7 7 0 1 0-14 0c0 5.3 7 11 7 11Z"/><circle cx="12" cy="10" r="2.6"/>',
  route: '<circle cx="6" cy="5" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="M6 7.5v4a4 4 0 0 0 4 4h4a4 4 0 0 1 4 4"/>',
  layers: '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
  circle: '<circle cx="12" cy="12" r="8.5"/>',
  calendar: '<rect x="3" y="5" width="18" height="16" rx="2.5"/><path d="M8 3v4M16 3v4M3 11h18"/>',
  'calendar-off': '<path d="M6.5 4H19a2 2 0 0 1 2 2v12M4 8v11a2 2 0 0 0 2 2h11"/><path d="M3 3l18 18"/><path d="M8 3v3M3 11h6"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3 2"/>',
  timer: '<circle cx="12" cy="13.5" r="8"/><path d="M12 9.5v4l2.5 1.5M9 2.5h6"/>',
  list: '<path d="M8.5 6H21M8.5 12H21M8.5 18H21"/><path d="M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>',
  bus: '<rect x="4" y="3" width="16" height="14" rx="3"/><path d="M4 10h16"/><path d="M7.5 21v-4M16.5 21v-4"/><circle cx="8" cy="14" r=".9"/><circle cx="16" cy="14" r=".9"/>',
  tram: '<rect x="5" y="3" width="14" height="13" rx="3"/><path d="M12 3V1M9 20l1.5-4M15 20l-1.5-4"/><circle cx="9" cy="12" r=".9"/><circle cx="15" cy="12" r=".9"/>',
  metro: '<circle cx="12" cy="12" r="9"/><path d="M8 16V8l4 5 4-5v8"/>',
  train: '<rect x="5" y="3" width="14" height="13" rx="2.5"/><path d="M5 10h14M8.5 20l-2 1M15.5 20l2 1M8 16l-1.5 4M16 16l1.5 4"/>',
  ferry: '<path d="M3 18c2 0 2 1.6 4 1.6s2-1.6 4-1.6 2 1.6 4 1.6 2-1.6 4-1.6"/><path d="M5.5 14 4 18h16l-1.5-4"/><path d="M7 14V8h10v6M12 4v4"/>',
  cable: '<path d="M2.5 6.5 21.5 10"/><path d="M7 8.5v4M17 11.5v4"/><circle cx="7" cy="15" r="2"/><circle cx="17" cy="18" r="2"/>',
  wrench: '<path d="M15.5 3.5a5 5 0 0 0-6.2 6.6L3 16.4V21h4.6l6.3-6.3a5 5 0 0 0 6.6-6.2l-3.3 3.3-3.4-3.4 3.3-3.3Z"/>',
  users: '<circle cx="9" cy="8" r="3.4"/><path d="M2.8 20a6.2 6.2 0 0 1 12.4 0"/><path d="M16.5 5.2a3.4 3.4 0 0 1 0 6.4M18 14.5a6.2 6.2 0 0 1 3.2 5.5"/>',
  user: '<circle cx="12" cy="8" r="3.8"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/>',
  'id-card': '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><circle cx="8.5" cy="11" r="2.2"/><path d="M5.5 16.2a3.6 3.6 0 0 1 6 0M14 10h4M14 13.5h4"/>',
  tag: '<path d="M3 12.5V4a1 1 0 0 1 1-1h8.5L21 11.5a1.5 1.5 0 0 1 0 2L13.5 21a1.5 1.5 0 0 1-2 0L3 12.5Z"/><circle cx="7.5" cy="7.5" r="1.3"/>',
  home: '<path d="M3.5 11 12 3.5l8.5 7.5V20a1 1 0 0 1-1 1h-5v-6h-5v6h-5a1 1 0 0 1-1-1v-9Z"/>',
  card: '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M6 15h4"/>',
  star: '<path d="m12 3.5 2.7 5.6 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1L3.2 10l6.1-.9L12 3.5Z"/>',
  bell: '<path d="M18 8.5a6 6 0 1 0-12 0c0 6-2.5 7.5-2.5 7.5h17S18 14.5 18 8.5Z"/><path d="M13.7 20a2 2 0 0 1-3.4 0"/>',
  wallet: '<rect x="3" y="6" width="18" height="13" rx="3"/><path d="M3 10h18M16.5 14.5h1.5"/>',
  ticket: '<path d="M4 8.5A2.5 2.5 0 0 1 6.5 6h11a2.5 2.5 0 0 1 2.5 2.5v1a2.5 2.5 0 0 0 0 5v1A2.5 2.5 0 0 1 17.5 18h-11A2.5 2.5 0 0 1 4 15.5v-1a2.5 2.5 0 0 0 0-5v-1Z"/><path d="M12 8v8"/>',
  qr: '<rect x="3.5" y="3.5" width="6" height="6" rx="1"/><rect x="14.5" y="3.5" width="6" height="6" rx="1"/><rect x="3.5" y="14.5" width="6" height="6" rx="1"/><path d="M14.5 14.5h2v2h-2zM18.5 14.5h2v2h-2zM14.5 18.5h2v2h-2zM18.5 18.5h2v2h-2z"/>',
  scan: '<path d="M3.5 8V5.5a2 2 0 0 1 2-2H8M16 3.5h2.5a2 2 0 0 1 2 2V8M20.5 16v2.5a2 2 0 0 1-2 2H16M8 20.5H5.5a2 2 0 0 1-2-2V16M3.5 12h17"/>',
  receipt: '<path d="M5.5 3h13v18l-3.2-2-3.3 2-3.3-2-3.2 2V3Z"/><path d="M9 8h6M9 12h6"/>',
  swap: '<path d="M7.5 4.5v12M4.5 7.5l3-3 3 3M16.5 19.5v-12M13.5 16.5l3 3 3-3"/>',
  percent: '<path d="M19 5 5 19"/><circle cx="7.5" cy="7.5" r="2.5"/><circle cx="16.5" cy="16.5" r="2.5"/>',
  grid: '<rect x="3" y="3" width="18" height="18" rx="2.5"/><path d="M3 9h18M3 15h18M9 3v18M15 3v18"/>',
  refresh: '<path d="M20.5 12a8.5 8.5 0 1 1-2.6-6.1M20.5 3.5v5h-5"/>',
  undo: '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
  alert: '<path d="M12 3.5 21 20H3l9-16.5Z"/><path d="M12 9.5v5M12 17.5h.01"/>',
  headset: '<path d="M4 14a8 8 0 0 1 16 0"/><path d="M4 14v3.5A2.5 2.5 0 0 0 6.5 20H8v-6H4M20 14v3.5A2.5 2.5 0 0 1 17.5 20H16v-6h4"/>',
  message: '<path d="M21 12a8.5 8.5 0 0 1-8.5 8.5H8L3 23l1.6-5.2A8.5 8.5 0 1 1 21 12Z"/>',
  box: '<path d="m3 7.5 9-4.5 9 4.5v9l-9 4.5-9-4.5v-9Z"/><path d="m3 7.5 9 4.5 9-4.5M12 12v8.5"/>',
  shield: '<path d="M12 3 20 6v6c0 5-3.6 8.2-8 9.5C7.6 20.2 4 17 4 12V6l8-3Z"/>',
  navigation: '<path d="M3 11 21 3l-8 18-2.2-8L3 11Z"/>',
  search: '<circle cx="11" cy="11" r="7"/><path d="m16.5 16.5 4.5 4.5"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  pencil: '<path d="m4 20 4.2-1L19 8.2 15.8 5 5 15.8 4 20Z"/><path d="m14.5 6.5 3.2 3.2"/>',
  trash: '<path d="M3.5 6.5h17M9 6.5V4h6v2.5M6 6.5 7 20.5h10l1-14M10 10v7M14 10v7"/>',
  x: '<path d="M6 6l12 12M18 6 6 18"/>',
  'chevron-left': '<path d="M15 18 9 12l6-6"/>',
  'chevron-right': '<path d="M9 6l6 6-6 6"/>',
  'chevron-down': '<path d="M6 9l6 6 6-6"/>',
  sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M19.1 4.9l-1.8 1.8M6.7 17.3l-1.8 1.8"/>',
  moon: '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/>',
  logout: '<path d="M9.5 21H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.5"/><path d="m16 16.5 4.5-4.5L16 7.5M20.5 12H9"/>',
  filter: '<path d="M3.5 5.5h17l-6.5 7.5v6l-4-2v-4L3.5 5.5Z"/>',
  download: '<path d="M12 3.5v11M7.5 10.5 12 15l4.5-4.5M4 20.5h16"/>',
  external: '<path d="M14 4h6v6M20 4l-8.5 8.5"/><path d="M18.5 14v5.5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5.5"/>',
  check: '<path d="M20 6.5 9.5 17 4 11.5"/>',
  more: '<circle cx="5" cy="12" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="19" cy="12" r="1.4"/>',
  'arrow-up': '<path d="M12 19.5V5M5.5 11.5 12 5l6.5 6.5"/>',
  'arrow-down': '<path d="M12 4.5V19M5.5 12.5 12 19l6.5-6.5"/>',
  'trending-up': '<path d="m3 17 6-6 4 4 8-8"/><path d="M15.5 7H21v5.5"/>',
  'trending-down': '<path d="m3 7 6 6 4-4 8 8"/><path d="M15.5 17H21v-5.5"/>',
  sparkles: '<path d="m12 3 1.7 4.6L18 9.3l-4.3 1.7L12 15.6l-1.7-4.6L6 9.3l4.3-1.7L12 3Z"/><path d="M18.5 15.5 19.4 18l2.5.9-2.5.9-.9 2.5-.9-2.5-2.5-.9 2.5-.9.9-2.5Z"/>',
  wifi: '<path d="M2.5 8.5a14 14 0 0 1 19 0M5.5 12a10 10 0 0 1 13 0M8.5 15.4a6 6 0 0 1 7 0"/><circle cx="12" cy="19" r="1"/>',
  wheelchair: '<circle cx="10" cy="18.5" r="3"/><circle cx="9.5" cy="4.5" r="1.8"/><path d="M9.5 7v6.5H15l2.5 6"/>',
  building: '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8.5 7h2M13.5 7h2M8.5 11h2M13.5 11h2M8.5 15h2M13.5 15h2"/>',
  info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.5M12 7.8h.01"/>',
  table: '<rect x="3" y="4" width="18" height="16" rx="2.5"/><path d="M3 9.5h18M9 9.5V20"/>',
  activity: '<path d="M3 12.5h3.5L10 4l4 16 3.5-7.5H21"/>',
  gauge: '<path d="M4 17a9 9 0 1 1 16 0"/><path d="m12 13 4-4"/><circle cx="12" cy="14" r="1.5"/>',
  database: '<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6"/><path d="M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
  lock: '<rect x="4.5" y="10" width="15" height="10.5" rx="2.5"/><path d="M8 10V7.5a4 4 0 0 1 8 0V10"/>',
  mail: '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="m3.5 6.5 8.5 7 8.5-7"/>',
  phone: '<path d="M5 3.5h3.5l2 5-3 2a13 13 0 0 0 6 6l2-3 5 2V19a2.5 2.5 0 0 1-2.5 2.5A18.5 18.5 0 0 1 2.5 6 2.5 2.5 0 0 1 5 3.5Z"/>',
  eye: '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="3"/>',
  copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M15 5.5A2.5 2.5 0 0 0 12.5 3h-7A2.5 2.5 0 0 0 3 5.5v7A2.5 2.5 0 0 0 5.5 15"/>',
  play: '<path d="M8 5.5 19 12 8 18.5v-13Z"/>',
  signal: '<path d="M4 20v-4M9.3 20v-7M14.7 20V9M20 20V5"/>',
  'calendar-check': '<rect x="3" y="5" width="18" height="16" rx="2.5"/><path d="M8 3v4M16 3v4M3 11h18M8.5 15.5l2 2 4-4"/>',
  'arrow-right': '<path d="M4.5 12h15M13 5.5l6.5 6.5L13 18.5"/>',
  heart: '<path d="M12 20.5S3.5 15 3.5 9.2A4.7 4.7 0 0 1 12 6a4.7 4.7 0 0 1 8.5 3.2C20.5 15 12 20.5 12 20.5Z"/>',
  bolt: '<path d="M13.5 2.5 5 13.5h5.5L9.5 21.5 19 10h-5.5l.5-7.5Z"/>',
  compass: '<circle cx="12" cy="12" r="9"/><path d="m15 9-2 5-5 2 2-5 5-2Z"/>',
};

export function icon(name, className = '') {
  const body = PATHS[name] || PATHS.table;
  // width/height attributes act as a default; any CSS rule can still override them
  return `<svg class="${className}" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${body}</svg>`;
}

/* --------------------------------------------------------------- router */
export function currentRoute() {
  const raw = location.hash.replace(/^#\/?/, '') || 'dashboard';
  const [pathPart, queryPart] = raw.split('?');
  const segments = pathPart.split('/').filter(Boolean).map(decodeURIComponent);
  const query = Object.fromEntries(new URLSearchParams(queryPart || ''));
  return { path: '/' + segments.join('/'), segments, query, raw };
}

export function navigate(path, { replace = false } = {}) {
  const target = `#/${String(path).replace(/^#?\//, '')}`;
  if (replace) history.replaceState(null, '', target);
  else location.hash = target;
  if (replace) window.dispatchEvent(new HashChangeEvent('hashchange'));
}

export function href(path) {
  return `#/${String(path).replace(/^#?\//, '')}`;
}

/* ---------------------------------------------------------- lookup cache */
export async function lookup(table, { refresh = false } = {}) {
  if (!refresh && state.lookups.has(table)) return state.lookups.get(table);
  const payload = await api(`/lookup/${table}`, { query: { limit: 200 } });
  const map = new Map((payload?.data || []).map((row) => [String(row.value), row.label]));
  state.lookups.set(table, map);
  return map;
}

export function lookupLabel(table, value) {
  if (value === null || value === undefined || value === '') return '—';
  const map = state.lookups.get(table);
  return map?.get(String(value)) ?? `#${value}`;
}

export async function metaFor(table, { refresh = false } = {}) {
  if (!refresh && state.meta.has(table)) return state.meta.get(table);
  const payload = await api(`/tables/${table}/meta`);
  state.meta.set(table, payload.data);
  return payload.data;
}

/* -------------------------------------------------------------- statuses */
const TONES = {
  ok: ['active', 'paid', 'succeeded', 'accepted', 'resolved', 'in_service', 'claimed', 'approved', 'processed', 'completed', 'confirmed'],
  warn: ['pending', 'requested', 'maintenance', 'on_leave', 'waiting_customer', 'partially_refunded', 'paused', 'issued', 'few_seats'],
  danger: ['failed', 'cancelled', 'rejected', 'suspended', 'terminated', 'closed', 'blocked', 'lost', 'expired', 'critical', 'out_of_service'],
  info: ['in_progress', 'open', 'active_alert', 'standing_only', 'many_seats', 'retired', 'retired'],
  accent: ['major', 'urgent', 'high', 'full'],
};

export function toneFor(value) {
  const key = String(value ?? '').toLowerCase();
  for (const [tone, values] of Object.entries(TONES)) {
    if (values.includes(key)) return tone;
  }
  return 'muted';
}

export function pill(value, { tone, plain = false } = {}) {
  if (value === null || value === undefined || value === '') return '<span class="faint">—</span>';
  const resolved = tone || toneFor(value);
  return `<span class="pill pill--${resolved}${plain ? ' pill--plain' : ''}">${esc(sentence(value))}</span>`;
}

export function severityTone(severity) {
  return { critical: 'danger', major: 'accent', minor: 'warn', info: 'info' }[severity] || 'muted';
}

/* ------------------------------------------------------------ dom helper */
export function qs(selector, root = document) { return root.querySelector(selector); }
export function qsa(selector, root = document) { return Array.from(root.querySelectorAll(selector)); }

export function on(root, event, selector, handler) {
  root.addEventListener(event, (e) => {
    const target = e.target.closest(selector);
    if (target && root.contains(target)) handler(e, target);
  });
}

export function setHTML(target, html) {
  const node = typeof target === 'string' ? qs(target) : target;
  if (node) node.innerHTML = html;
  return node;
}

/* ----------------------------------------------------------- theme setup */
export function applyTheme(theme = state.theme) {
  state.theme = theme;
  document.documentElement.dataset.theme = theme;
  localStorage.setItem('transit.theme', theme);
  window.dispatchEvent(new CustomEvent('transit:theme', { detail: theme }));
}
