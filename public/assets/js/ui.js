/* =====================================================================
   TransitOps · UI kit — toasts, dialogs, drawers, forms, tables, charts, maps
   ===================================================================== */

import {
  state, esc, icon, num, money, fmtDate, fmtDateTime, fmtTime, relTime,
  humanize, sentence, pill, toneFor, lookupLabel, lookup, qs, qsa, api,
} from './core.js';

/* ----------------------------------------------------------------- toast */
const ICONS = { ok: 'calendar-check', error: 'alert', info: 'info' };

export function toast(message, { title = '', type = 'ok', timeout = 4200 } = {}) {
  const root = qs('#toastRoot');
  if (!root) return;
  const node = document.createElement('div');
  node.className = `toast toast--${type}`;
  node.innerHTML = `
    <span class="toast__icon">${icon(ICONS[type] || 'info')}</span>
    <div>${title ? `<strong>${esc(title)}</strong>` : ''}<span>${esc(message)}</span></div>`;
  root.appendChild(node);
  const close = () => {
    node.classList.add('is-leaving');
    setTimeout(() => node.remove(), 200);
  };
  setTimeout(close, timeout);
  node.addEventListener('click', close);
}

export const toastError = (error) => {
  if (error?.fields && Object.keys(error.fields).length) {
    const [field, message] = Object.entries(error.fields)[0];
    toast(`${humanize(field)} — ${message}`, { title: 'Please check the form', type: 'error', timeout: 6000 });
  } else {
    toast(error?.message || 'Something went wrong', { title: 'Error', type: 'error', timeout: 6000 });
  }
};

/* --------------------------------------------------------------- modals */
let modalRoot;

export function openModal({ title, body, footer, width = 460, onMount }) {
  closeModal();
  modalRoot = document.getElementById('modalRoot');
  modalRoot.innerHTML = `
    <div class="overlay" data-close></div>
    <div class="modal" style="width:min(${width}px, 94vw)" role="dialog" aria-modal="true">
      <div class="modal__head"><h2>${esc(title)}</h2></div>
      <div class="modal__body">${body}</div>
      ${footer ? `<div class="modal__foot">${footer}</div>` : ''}
    </div>`;
  modalRoot.querySelectorAll('[data-close]').forEach((node) => node.addEventListener('click', closeModal));
  onMount?.(modalRoot.querySelector('.modal'));
  return modalRoot;
}

export function closeModal() {
  if (modalRoot) {
    modalRoot.innerHTML = '';
    modalRoot = null;
  }
}

export function confirmDialog({ title, message, confirmLabel = 'Confirm', danger = false }) {
  return new Promise((resolve) => {
    const root = openModal({
      title,
      width: 430,
      body: `<p>${esc(message)}</p>`,
      footer: `
        <button class="btn" data-cancel>Cancel</button>
        <button class="btn ${danger ? 'btn--danger' : 'btn--primary'}" data-confirm>${esc(confirmLabel)}</button>`,
      onMount(modal) {
        modal.querySelector('[data-cancel]').onclick = () => { closeModal(); resolve(false); };
        modal.querySelector('[data-confirm]').onclick = () => { closeModal(); resolve(true); };
      },
    });
    root.querySelector('.overlay').onclick = () => resolve(false);
  });
}

/* --------------------------------------------------------------- drawer */
let drawerRoot;

export function openDrawer({ title, subtitle = '', body, footer = '', wide = false, onMount }) {
  closeDrawer();
  drawerRoot = document.getElementById('drawerRoot');
  drawerRoot.innerHTML = `
    <div class="overlay" data-drawer-close></div>
    <aside class="drawer ${wide ? 'drawer--wide' : ''}" role="dialog" aria-modal="true">
      <header class="drawer__head">
        <div class="grow">
          <h2>${esc(title)}</h2>
          ${subtitle ? `<p>${esc(subtitle)}</p>` : ''}
        </div>
        <button class="icon-btn" data-drawer-close aria-label="Close">${icon('x')}</button>
      </header>
      <div class="drawer__body">${body}</div>
      ${footer ? `<footer class="drawer__foot">${footer}</footer>` : ''}
    </aside>`;
  drawerRoot.querySelectorAll('[data-drawer-close]').forEach((node) => {
    node.addEventListener('click', closeDrawer);
  });
  onMount?.(drawerRoot.querySelector('.drawer'));
  return drawerRoot.querySelector('.drawer');
}

export function closeDrawer() {
  if (drawerRoot) {
    drawerRoot.innerHTML = '';
    drawerRoot = null;
  }
}

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    if (drawerRoot) closeDrawer();
    else if (modalRoot) closeModal();
  }
});

/* ----------------------------------------------------------- form fields */
function control(field, value, ctx) {
  const id = `f_${field.name}`;
  const common = `id="${id}" name="${field.name}"`;
  const disabled = field.readOnly || ctx.locked ? ' disabled' : '';
  const placeholder = field.ref ? `Search ${esc(field.ref.label.toLowerCase())}…` : '';

  switch (field.widget) {
    case 'toggle':
      return `<label class="switch"><input type="checkbox" ${common} ${value ? 'checked' : ''}${disabled}>
        <span class="switch__track"></span><span class="switch__label">${value ? 'Yes' : 'No'}</span></label>`;

    case 'select':
      return `<select class="select" ${common}${disabled}>
        ${field.nullable ? '<option value="">—</option>' : ''}
        ${(field.options || []).map((option) => `<option value="${esc(option.value)}" ${String(value) === String(option.value) ? 'selected' : ''}>${esc(option.label)}</option>`).join('')}
      </select>`;

    case 'ref': {
      const table = field.ref.table;
      const choices = state.lookups.get(table);
      if (choices && choices.size <= 200) {
        return `<select class="select" ${common}${disabled}>
          ${field.nullable ? '<option value="">—</option>' : ''}
          ${[...choices.entries()].map(([key, label]) => `<option value="${esc(key)}" ${String(value) === String(key) ? 'selected' : ''}>${esc(label)}</option>`).join('')}
        </select>`;
      }
      const label = value ? lookupLabel(table, value) : '';
      return `<div class="combo" data-combo data-table="${esc(table)}">
        <input class="input" ${common} autocomplete="off" placeholder="${placeholder}"
               value="${esc(label === '—' ? '' : label)}" data-display${disabled}>
        <input type="hidden" name="${field.name}__value" value="${esc(value ?? '')}" data-value>
        <div class="combo__results" hidden></div>
      </div>`;
    }

    case 'textarea':
      return `<textarea class="textarea" ${common}${disabled} placeholder="${esc(field.label)}">${esc(value ?? '')}</textarea>`;

    case 'json':
      return `<textarea class="textarea input--mono" ${common}${disabled} rows="4">${esc(typeof value === 'object' && value !== null ? JSON.stringify(value, null, 2) : value ?? '')}</textarea>`;

    case 'money':
      return `<input class="input" type="number" step="0.01" min="0" ${common} value="${value ?? ''}"${disabled}>`;

    case 'number':
      return `<input class="input" type="number" step="1" ${common} value="${value ?? ''}"${disabled}>`;

    case 'date':
      return `<input class="input" type="date" ${common} value="${value ? String(value).slice(0, 10) : ''}"${disabled}>`;

    case 'datetime':
      return `<input class="input" type="datetime-local" ${common} value="${value ? String(value).replace(' ', 'T').slice(0, 16) : ''}"${disabled}>`;

    case 'time':
      return `<input class="input" type="time" ${common} value="${value ? String(value).slice(0, 5) : ''}"${disabled}>`;

    case 'color':
      return `<div class="color-field">
        <input type="color" value="${esc(value || '#0055AA')}" data-color-picker>
        <input class="input input--mono" ${common} value="${esc(value ?? '')}" maxlength="7"${disabled}>
      </div>`;

    case 'password':
      return `<input class="input" type="password" ${common} placeholder="Leave blank to keep unchanged" autocomplete="new-password"${disabled}>`;

    case 'email':
      return `<input class="input" type="email" ${common} value="${esc(value ?? '')}" placeholder="name@example.com"${disabled}>`;

    case 'tel':
      return `<input class="input" type="tel" ${common} value="${esc(value ?? '')}" placeholder="+213 …"${disabled}>`;

    case 'url':
      return `<input class="input" type="url" ${common} value="${esc(value ?? '')}" placeholder="https://…"${disabled}>`;

    case 'code':
      return `<input class="input input--mono" ${common} value="${esc(value ?? '')}"${disabled} placeholder="auto-generated">`;

    default:
      return `<input class="input" ${common} value="${esc(value ?? '')}"${disabled}${field.max ? ` maxlength="${field.max}"` : ''}>`;
  }
}

export function formHTML(fields, values = {}, { locked = false } = {}) {
  const groups = { identity: [], relations: [], details: [] };
  for (const field of fields) {
    if (field.widget === 'password') groups.relations.push(field);
    else if (field.ref || field.widget === 'select' || field.widget === 'toggle') groups.relations.push(field);
    else groups.identity.push(field);
  }

  const render = (list) => list.map((field) => {
    const wide = ['textarea', 'json'].includes(field.widget);
    const value = values[field.name];
    return `<div class="field ${wide ? 'field--full' : ''}" data-field="${esc(field.name)}">
      <label for="f_${esc(field.name)}">${esc(field.label)}${field.required ? ' <span class="req">*</span>' : ''}
        ${field.max ? `<span class="hint">max ${field.max}</span>` : ''}
      </label>
      ${control(field, value, { locked })}
      <span class="field__error" data-error hidden></span>
    </div>`;
  }).join('');

  return `<div class="form-grid">
    ${render(groups.identity)}
    <div class="form-section"><h3>Classification &amp; relations</h3></div>
    ${render(groups.relations)}
  </div>`;
}

/** Wire combobox lookups + colour pickers + switch labels inside a form. */
export async function enhanceForm(scope, fields) {
  const refFields = fields.filter((f) => f.widget === 'ref');
  await Promise.all(refFields.map((f) => lookup(f.ref.table).catch(() => null)));

  qsa('[data-combo]', scope).forEach((combo) => {
    const table = combo.dataset.table;
    const display = combo.querySelector('[data-display]');
    const hidden = combo.querySelector('[data-value]');
    const results = combo.querySelector('.combo__results');
    let items = [];
    let active = -1;

    const paint = (list) => {
      if (!list.length) {
        results.innerHTML = '<div class="combo__empty">No match</div>';
        results.hidden = false;
        return;
      }
      results.innerHTML = list.map((item, index) => `
        <div class="combo__option ${index === active ? 'is-active' : ''}" data-key="${esc(item.value)}">
          ${esc(item.label)}<small>#${esc(item.value)}</small></div>`).join('');
      results.hidden = false;
    };

    const search = async (term) => {
      try {
        const payload = await api(`/lookup/${table}`, { query: { q: term, limit: 25 } });
        items = payload.data || [];
        active = -1;
        paint(items);
      } catch { results.hidden = true; }
    };

    display.addEventListener('focus', () => search(''));
    display.addEventListener('input', () => {
      hidden.value = '';
      search(display.value.trim());
    });
    display.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        active = Math.max(0, Math.min(items.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
        paint(items);
      } else if (e.key === 'Enter') {
        e.preventDefault();
        const pick = items[active] || items[0];
        if (pick) choose(pick);
      } else if (e.key === 'Escape') {
        results.hidden = true;
      }
    });

    const choose = (item) => {
      hidden.value = item.value;
      display.value = item.label;
      results.hidden = true;
    };

    results.addEventListener('mousedown', (e) => {
      const option = e.target.closest('[data-key]');
      if (!option) return;
      e.preventDefault();
      choose({ value: option.dataset.key, label: option.firstChild.textContent.trim() });
    });
    display.addEventListener('blur', () => setTimeout(() => { results.hidden = true; }, 120));
  });

  qsa('[data-color-picker]', scope).forEach((picker) => {
    const text = picker.parentElement.querySelector('input:not([type="color"])');
    picker.addEventListener('input', () => { text.value = picker.value.toUpperCase(); });
    text.addEventListener('input', () => { if (/^#[0-9a-f]{6}$/i.test(text.value)) picker.value = text.value; });
  });

  qsa('.switch input', scope).forEach((input) => {
    input.addEventListener('change', () => {
      const label = input.parentElement.querySelector('.switch__label');
      if (label) label.textContent = input.checked ? 'Yes' : 'No';
    });
  });
}

/** Read a form back into a plain object, respecting metadata types. */
export function readForm(scope, fields) {
  const data = {};
  for (const field of fields) {
    if (field.readOnly) continue;
    const el = scope.querySelector(`[name="${field.name}"]`);
    if (!el) continue;

    if (field.widget === 'toggle') { data[field.name] = el.checked ? 1 : 0; continue; }
    if (field.widget === 'password') {
      if (el.value) data[field.name] = el.value;
      continue;
    }
    if (field.widget === 'ref' && el.type === 'hidden') {
      data[field.name] = el.value === '' ? null : el.value;
      continue;
    }
    let value = el.value;
    if (value === '') value = null;
    if (value !== null && field.widget === 'number') value = Number(value);
    if (value !== null && field.widget === 'money') value = Number(value);
    if (value !== null && field.widget === 'json') {
      try { value = JSON.parse(value); } catch { /* keep raw string; server validates */ }
    }
    data[field.name] = value;
  }
  return data;
}

export function showFieldErrors(scope, fields) {
  qsa('[data-field]', scope).forEach((node) => {
    node.classList.remove('has-error');
    const error = node.querySelector('[data-error]');
    if (error) { error.hidden = true; error.textContent = ''; }
  });
}

export function paintFieldErrors(scope, errors = {}) {
  showFieldErrors(scope);
  for (const [name, message] of Object.entries(errors || {})) {
    const node = scope.querySelector(`[data-field="${CSS.escape(name)}"]`);
    if (!node) continue;
    node.classList.add('has-error');
    const error = node.querySelector('[data-error]');
    if (error) { error.hidden = false; error.textContent = message; }
  }
}

/* ------------------------------------------------------------ cell values */
export function cellValue(field, value, row = {}) {
  if (value === null || value === undefined || value === '') {
    return '<span class="faint">—</span>';
  }
  switch (field.widget) {
    case 'toggle':
      return value === true || value === 1
        ? `<span class="pill pill--ok pill--plain">Yes</span>`
        : `<span class="pill pill--muted pill--plain">No</span>`;
    case 'money':
      return esc(money(value));
    case 'number':
      return esc(num(value));
    case 'color':
      return `<span class="swatch" style="background:${esc(value)}"></span><span class="mono">${esc(value)}</span>`;
    case 'date':
      return esc(fmtDate(value));
    case 'datetime':
      return esc(fmtDateTime(value));
    case 'time':
      return esc(fmtTime(value));
    case 'ref':
      return esc(field?.ref ? lookupLabel(field.ref.table, value) : value);
    case 'password':
      return '<span class="faint">••••••</span>';
    default:
      if (field.options) return pill(value);
      return `<span class="cell-truncate">${esc(value)}</span>`;
  }
}

/* ------------------------------------------------------------------ table */
export function dataTable({ columns, rows, sort, direction, empty, actions = true }) {
  if (!rows.length) return empty || emptyState();

  const head = columns.map((column) => {
    const sortable = column.sortable !== false;
    const isSorted = sort === column.field;
    const numeric = ['money', 'number'].includes(column.widget);
    return `<th class="${sortable ? 'is-sortable' : ''} ${isSorted ? 'is-sorted' : ''} ${numeric ? 'is-numeric' : ''}"
      ${sortable ? `data-sort="${esc(column.field)}"` : ''}>
      ${esc(column.label)}${sortable ? `<span class="sort-ind">${isSorted ? (direction === 'desc' ? '▼' : '▲') : '↕'}</span>` : ''}
    </th>`;
  }).join('');

  const body = rows.map((row) => {
    const key = row.__key;
    return `<tr data-row="${esc(key)}">
      ${columns.map((column) => {
        const numeric = ['money', 'number'].includes(column.widget);
        return `<td class="${numeric ? 'is-numeric' : ''}">${column.render ? column.render(row) : cellValue(column, row[column.field], row)}</td>`;
      }).join('')}
      ${actions ? `<td class="is-numeric" style="width:1%"><div class="row-actions">
          <button class="btn btn--ghost btn--sm" data-edit="${esc(key)}" title="Open">${icon('pencil')}</button>
        </div></td>` : ''}
    </tr>`;
  }).join('');

  return `<div class="table-wrap"><table class="table">
    <thead><tr>${head}${actions ? '<th></th>' : ''}</tr></thead>
    <tbody>${body}</tbody>
  </table></div>`;
}

export function emptyState(title = 'Nothing here yet', description = 'Adjust your filters or create a new record.', action = '') {
  return `<div class="empty">
    <svg class="empty__art" viewBox="0 0 100 100" fill="none">
      <rect x="14" y="26" width="72" height="52" rx="10" stroke="currentColor" stroke-opacity=".35" stroke-width="2"/>
      <path d="M14 42h72" stroke="currentColor" stroke-opacity=".25" stroke-width="2"/>
      <path d="M30 58h20" stroke="currentColor" stroke-opacity=".5" stroke-width="2.5" stroke-linecap="round"/>
      <circle cx="72" cy="58" r="10" stroke="currentColor" stroke-opacity=".45" stroke-width="2"/>
      <path d="m79 65 6 6" stroke="currentColor" stroke-opacity=".45" stroke-width="2" stroke-linecap="round"/>
    </svg>
    <h3>${esc(title)}</h3>
    <p>${esc(description)}</p>
    ${action}
  </div>`;
}

export function pager(meta, { pages = 5 } = {}) {
  if (!meta || meta.pages <= 1) {
    return `<div class="pager"><span class="pager__info">${num(meta?.total || 0)} record${meta?.total === 1 ? '' : 's'}</span></div>`;
  }
  const current = meta.page;
  const total = meta.pages;
  const window = [];
  const start = Math.max(1, Math.min(current - Math.floor(pages / 2), total - pages + 1));
  for (let i = start; i < start + pages && i <= total; i++) window.push(i);

  const first = (current - 1) * meta.per + 1;
  const last = Math.min(meta.total, current * meta.per);

  return `<div class="pager">
    <span class="pager__info">${num(first)}–${num(last)} of ${num(meta.total)}</span>
    <button class="pager__btn" data-page="${current - 1}" ${current === 1 ? 'disabled' : ''}>${icon('chevron-left')}</button>
    ${window.map((page) => `<button class="pager__btn ${page === current ? 'is-active' : ''}" data-page="${page}">${page}</button>`).join('')}
    <button class="pager__btn" data-page="${current + 1}" ${current === total ? 'disabled' : ''}>${icon('chevron-right')}</button>
  </div>`;
}

/* ----------------------------------------------------------------- charts */
const smoothPath = (points) => {
  if (points.length < 2) return '';
  let d = `M${points[0][0]},${points[0][1]}`;
  for (let i = 0; i < points.length - 1; i++) {
    const [x0, y0] = points[i];
    const [x1, y1] = points[i + 1];
    const cx = (x0 + x1) / 2;
    d += ` C${cx},${y0} ${cx},${y1} ${x1},${y1}`;
  }
  return d;
};

export function areaChart(host, { data = [], height = 190, color = '#38bdf8', valueKey = 'value', labelKey = 'label', format = (v) => num(v), seriesName = '' }) {
  if (!host) return;
  const width = 720;
  const pad = { top: 16, right: 12, bottom: 24, left: 12 };
  const inner = { w: width - pad.left - pad.right, h: height - pad.top - pad.bottom };
  const values = data.map((d) => Number(d[valueKey]) || 0);
  const max = Math.max(1, ...values);
  const stepX = data.length > 1 ? inner.w / (data.length - 1) : inner.w;
  const points = values.map((value, index) => [
    pad.left + index * stepX,
    pad.top + inner.h - (value / max) * inner.h,
  ]);

  const line = smoothPath(points);
  const area = `${line} L${pad.left + (data.length - 1) * stepX},${pad.top + inner.h} L${pad.left},${pad.top + inner.h} Z`;
  const gridLines = [0, 0.25, 0.5, 0.75, 1].map((ratio) => {
    const y = pad.top + inner.h - ratio * inner.h;
    return `<line x1="${pad.left}" x2="${width - pad.right}" y1="${y}" y2="${y}" stroke="currentColor" stroke-opacity=".08" stroke-dasharray="3 5"/>`;
  }).join('');

  const ticks = data.length > 1
    ? [0, Math.floor((data.length - 1) / 3), Math.floor(((data.length - 1) * 2) / 3), data.length - 1]
      .filter((v, i, arr) => arr.indexOf(v) === i)
      .map((index) => `<text x="${pad.left + index * stepX}" y="${height - 6}" fill="currentColor" fill-opacity=".45" font-size="10.5" text-anchor="${index === 0 ? 'start' : index === data.length - 1 ? 'end' : 'middle'}">${esc(data[index]?.[labelKey] ?? '')}</text>`)
      .join('')
    : '';

  const gradientId = `grad${Math.random().toString(36).slice(2, 8)}`;
  host.innerHTML = `<svg class="chart" viewBox="0 0 ${width} ${height}" preserveAspectRatio="none" style="height:${height}px;overflow:visible">
    <defs>
      <linearGradient id="${gradientId}" x1="0" y1="0" x2="0" y2="1">
        <stop offset="0%" stop-color="${color}" stop-opacity=".42"/>
        <stop offset="100%" stop-color="${color}" stop-opacity="0"/>
      </linearGradient>
    </defs>
    ${gridLines}
    <path d="${area}" fill="url(#${gradientId})"/>
    <path d="${line}" fill="none" stroke="${color}" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"
      style="stroke-dasharray:2000;stroke-dashoffset:2000;animation:draw 1.1s var(--ease) forwards"/>
    ${points.map(([x, y], index) => `<circle cx="${x}" cy="${y}" r="3.2" fill="var(--panel-solid)" stroke="${color}" stroke-width="2" opacity="0" data-point="${index}"/>`).join('')}
    ${ticks}
    <rect x="${pad.left}" y="${pad.top}" width="${inner.w}" height="${inner.h}" fill="transparent" data-hover/>
  </svg>
  <style>@keyframes draw{to{stroke-dashoffset:0}}</style>`;

  const svg = host.querySelector('svg');
  const hover = svg.querySelector('[data-hover]');
  const dots = Array.from(svg.querySelectorAll('[data-point]'));
  const tooltip = document.createElement('div');
  tooltip.className = 'chart__tooltip';
  tooltip.hidden = true;
  document.body.appendChild(tooltip);

  hover.addEventListener('mousemove', (event) => {
    const rect = svg.getBoundingClientRect();
    const ratio = (event.clientX - rect.left) / rect.width;
    const index = Math.max(0, Math.min(data.length - 1, Math.round(ratio * (data.length - 1))));
    dots.forEach((dot, i) => { dot.setAttribute('opacity', i === index ? '1' : '0'); });
    const item = data[index];
    if (!item) return;
    tooltip.hidden = false;
    tooltip.style.left = `${event.clientX}px`;
    tooltip.style.top = `${event.clientY}px`;
    tooltip.innerHTML = `<strong>${esc(item[labelKey])}</strong> · ${esc(format(item[valueKey]))}${seriesName ? ` <span class="faint">${esc(seriesName)}</span>` : ''}`;
  });
  hover.addEventListener('mouseleave', () => {
    tooltip.hidden = true;
    dots.forEach((dot) => dot.setAttribute('opacity', '0'));
  });
  host.addEventListener('transit:destroy', () => tooltip.remove());
}

export function donut(host, { items = [], size = 176, thickness = 18, center = '' }) {
  if (!host) return;
  const total = items.reduce((sum, item) => sum + (Number(item.total) || 0), 0) || 1;
  const radius = (size - thickness) / 2;
  const circumference = 2 * Math.PI * radius;
  let offset = 0;

  const arcs = items.map((item) => {
    const fraction = (Number(item.total) || 0) / total;
    const dash = fraction * circumference;
    const arc = `<circle cx="${size / 2}" cy="${size / 2}" r="${radius}" fill="none"
      stroke="${item.color || '#38bdf8'}" stroke-width="${thickness}" stroke-linecap="round"
      stroke-dasharray="${dash} ${circumference - dash}" stroke-dashoffset="${-offset}"
      transform="rotate(-90 ${size / 2} ${size / 2})" style="transition:stroke-dasharray .6s var(--ease)"/>`;
    offset += dash;
    return arc;
  }).join('');

  host.innerHTML = `<div class="row" style="gap:16px;align-items:center;flex-wrap:wrap">
    <div style="position:relative;width:${size}px;height:${size}px;flex:none">
      <svg viewBox="0 0 ${size} ${size}" width="${size}" height="${size}">
        <circle cx="${size / 2}" cy="${size / 2}" r="${radius}" fill="none" stroke="currentColor" stroke-opacity=".08" stroke-width="${thickness}"/>
        ${arcs}
      </svg>
      <div style="position:absolute;inset:0;display:grid;place-items:center;text-align:center">
        <div>${center}</div>
      </div>
    </div>
    <div class="stack" style="gap:6px;flex:1;min-width:120px">
      ${items.map((item) => `<div class="row" style="gap:8px;font-size:12px">
        <span class="chart-legend__dot" style="background:${item.color || '#38bdf8'}"></span>
        <span class="muted grow truncate">${esc(sentence(item.label))}</span>
        <strong style="font-variant-numeric:tabular-nums">${num(item.total)}</strong>
      </div>`).join('')}
    </div>
  </div>`;
}

export function barList(host, { items = [], format = (v) => num(v), color = '' }) {
  if (!host) return;
  const max = Math.max(1, ...items.map((item) => Number(item.total) || 0));
  host.innerHTML = `<div class="bars">${items.map((item) => `
    <div class="bar-row">
      <span class="bar-row__label" title="${esc(item.label)}">${esc(sentence(item.label))}</span>
      <span class="bar-track"><span class="bar-fill" style="width:${((Number(item.total) || 0) / max) * 100}%;${color ? `background:${color}` : ''}"></span></span>
      <span class="bar-row__value">${esc(format(item.total))}</span>
    </div>`).join('')}</div>`;
}

export function sparkline(values = [], { width = 84, height = 26, color = 'currentColor' } = {}) {
  if (!values.length) return '';
  const max = Math.max(1, ...values);
  const step = width / Math.max(1, values.length - 1);
  const points = values.map((value, index) => [index * step, height - (value / max) * (height - 4) - 2]);
  return `<svg class="kpi__spark" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}" fill="none" aria-hidden="true">
    <path d="${smoothPath(points)}" stroke="${color}" stroke-width="1.8" stroke-linecap="round" stroke-opacity=".9"/>
  </svg>`;
}

/* -------------------------------------------------------------------- map */
const TILE_LIGHT = 'https://{s}.basemaps.cartocdn.com/light_all/{z}/{x}/{y}{r}.png';
const TILE_DARK = 'https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png';

export function createMap(node, { center = [36.7538, 3.0588], zoom = 12, scrollWheelZoom = true } = {}) {
  if (!node || !window.L) return null;
  const map = L.map(node, {
    center,
    zoom,
    zoomControl: true,
    scrollWheelZoom,
    attributionControl: true,
    preferCanvas: true,
  });
  const layer = L.tileLayer(state.theme === 'light' ? TILE_LIGHT : TILE_DARK, {
    subdomains: 'abcd',
    maxZoom: 19,
    attribution: '© OpenStreetMap · © CARTO',
  }).addTo(map);

  window.addEventListener('transit:theme', () => {
    layer.setUrl(state.theme === 'light' ? TILE_LIGHT : TILE_DARK);
  });
  return map;
}

export function stopIcon(color = '#38bdf8', { active = false } = {}) {
  return L.divIcon({
    className: '',
    iconSize: [14, 14],
    iconAnchor: [7, 7],
    html: `<span style="display:block;width:14px;height:14px;border-radius:50%;background:${active ? color : 'var(--panel-solid)'};border:2.5px solid ${color};box-shadow:0 0 0 3px rgba(2,6,23,.18)"></span>`,
  });
}

export function vehicleIcon(color = '#38bdf8') {
  return L.divIcon({
    className: '',
    iconSize: [20, 20],
    iconAnchor: [10, 10],
    html: `<span class="vehicle-dot" style="color:${color}">
      <span class="vehicle-dot__pulse"></span>
      <span class="vehicle-dot__core" style="background:${color}"></span>
    </span>`,
  });
}

/* ------------------------------------------------------------------- misc */
export function copyText(text) {
  if (navigator.clipboard?.writeText) {
    navigator.clipboard.writeText(text).then(
      () => toast('Copied to clipboard', { type: 'ok', timeout: 1800 }),
      () => toast('Copy failed', { type: 'error' }),
    );
  }
}

export function qrSVG(text, size = 148) {
  try {
    const qr = window.qrcode(0, 'M');
    qr.addData(String(text));
    qr.make();
    return qr.createSvgTag({ cellSize: Math.max(2, Math.floor(size / 33)), margin: 0, scalable: true });
  } catch {
    return `<div class="mono faint">${esc(text)}</div>`;
  }
}

export function kpiCard({ label, value, icon: iconName = 'activity', foot = '', trend = null, spark = '', accent = '' }) {
  const trendHTML = trend === null ? ''
    : `<span class="trend trend--${trend > 0 ? 'up' : trend < 0 ? 'down' : 'flat'}">
        ${icon(trend > 0 ? 'trending-up' : trend < 0 ? 'trending-down' : 'activity')}${Math.abs(trend).toFixed(1)}%</span>`;
  return `<article class="kpi">
    <div class="kpi__top">
      <span class="kpi__icon" ${accent ? `style="color:${accent}"` : ''}>${icon(iconName)}</span>
      <span class="kpi__label">${esc(label)}</span>
    </div>
    <div class="kpi__value">${value}</div>
    <div class="kpi__foot">${trendHTML}${foot ? `<span class="kpi__foot-text" title="${esc(foot)}">${foot}</span>` : ''}${spark}</div>
  </article>`;
}

export function loadingCards(count = 4) {
  return Array.from({ length: count }, () => '<div class="skeleton skeleton--card"></div>').join('');
}

export function loadingTable(rows = 6) {
  return `<div style="padding:16px">${Array.from({ length: rows }, () => '<div class="skeleton skeleton--line" style="height:34px;margin-bottom:8px"></div>').join('')}</div>`;
}
