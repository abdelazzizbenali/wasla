const $ = (s) => document.querySelector(s),
  dialog = $("dialog"),
  article = $("article"),
  icon = (s) => `<i data-lucide="${s}"></i>`,
  paint = () => lucide.createIcons(),
  esc = (v) =>
    String(v ?? "")
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll('"', "&quot;"),
  label = (s) =>
    s
      .replace(/^v_/, "")
      .replaceAll("_", " ")
      .replace(/^./, (c) => c.toUpperCase()),
  colors = ["#2965f5", "#8751ed", "#0eb690", "#f59b23"];
let schema,
  db,
  page = "dashboard",
  demo = false,
  zoom = 1;
const groups = {
  Overview: { dashboard: "layout-dashboard", service_alerts: "bell-ring" },
  Operations: {
    routes: "route",
    stops: "map-pin",
    trips: "calendar-days",
    vehicles: "bus-front",
    employees: "users-round",
  },
  Commerce: { customers: "contact", tickets: "ticket", payments: "wallet" },
  Management: { support_tickets: "headset", database: "database" },
};
function seed() {
  let d = Object.fromEntries(Object.keys(schema).map((k) => [k, []]));
  const names = [
    "Central Station",
    "University",
    "Airport",
    "West Park",
    "City Hall",
    "Harbour",
    "Old Town",
    "East Market",
    "North Square",
    "Museum",
    "Stadium",
    "South Gate",
  ];
  d.transport_modes = ["Bus", "Tram", "Metro"].map((name, i) => ({
    mode_id: i + 1,
    name,
    code: name.toUpperCase(),
  }));
  d.stops = Array.from({ length: 186 }, (_, i) => ({
    stop_id: i + 1,
    name: names[i % 12] + (i < 12 ? "" : " " + i),
    code: "S" + (101 + i),
    latitude: 36.75 + i / 10000,
    longitude: 3.05 + i / 10000,
    is_active: 1,
  }));
  d.routes = Array.from({ length: 24 }, (_, i) => ({
    route_id: i + 1,
    mode_id: (i % 3) + 1,
    short_name: ["B", "T", "M"][i % 3] + String(i + 1).padStart(2, "0"),
    long_name: names[i % 12] + " → " + names[(i + 5 + Math.floor(i / 12)) % 12],
    color: colors[i % 4],
    is_active: 1,
  }));
  d.vehicles = Array.from({ length: 128 }, (_, i) => ({
    vehicle_id: i + 1,
    type_id: (i % 3) + 1,
    fleet_number: "V-" + (1001 + i),
    status: i < 98 ? "in_service" : i < 116 ? "maintenance" : "out_of_service",
  }));
  d.trips = Array.from({ length: 342 }, (_, i) => ({
    trip_id: 2001 + i,
    route_id: (i % 24) + 1,
    vehicle_id: (i % 98) + 1,
    service_id: 1,
    headsign: names[((i % 24) + 5 + Math.floor((i % 24) / 12)) % 12],
  }));
  d.vehicle_positions = d.trips.slice(0, 12).map((r, i) => ({
    position_id: i + 1,
    vehicle_id: r.vehicle_id,
    trip_id: r.trip_id,
    delay_seconds: i % 4 === 2 ? 240 : 0,
    speed_kmh: 25 + i,
    latitude: 36.75,
    longitude: 3.05,
  }));
  return d;
}
async function request(body) {
  let r = await fetch(
    "api.php",
    body
      ? {
          method: "POST",
          headers: { "X-Transit": "1", "Content-Type": "application/json" },
          body: JSON.stringify(body),
        }
      : {},
  );
  if (r.headers.get("X-Demo") === "1" && !body) {
    demo = true;
    return JSON.parse(localStorage.transitDemo || "null") || seed();
  }
  let j = await r.json();
  if (!r.ok) throw Error(j.error);
  return j;
}
async function init() {
  schema = await (await fetch("schema.json")).json();
  db = await request();
  go(page);
}
function go(k) {
  page = k;
  dialog.close();
  if (innerWidth <= 1050) document.body.classList.remove("open");
  $("#current").textContent = label(k);
  $("aside").innerHTML =
    `<div class=brand><span>${icon("bus-front")}</span>TransitFlow</div>` +
    Object.entries(groups)
      .map(
        ([group, items]) =>
          `<label>${group.toUpperCase()}</label>` +
          Object.entries(items)
            .map(
              ([t, i]) =>
                `<button class="${k === t ? "active" : ""}" onclick="go('${t}')">${icon(i)}${label(t)}</button>`,
            )
            .join(""),
      )
      .join("") +
    `<p style="padding:14px">${demo ? "Demo workspace" : "MySQL workspace"}</p>`;
  if (k === "dashboard") dashboard();
  else if (k === "database")
    ((article.innerHTML =
      '<h1>Database</h1><div class=tools><input placeholder="Find a table…" oninput="list(this.value)"></div><section id=list></section>'),
      list(""));
  else records();
  paint();
  window.scrollTo(0, 0);
}
function list(q) {
  $("#list").innerHTML =
    Object.keys(schema)
      .filter((t) => label(t).toLowerCase().includes(q.toLowerCase()))
      .map(
        (t) =>
          `<button style="width:100%" onclick="go('${t}')">${icon("table-2")}${label(t)} <small>${db[t].length}</small></button>`,
      )
      .join("") || "No results";
  paint();
}
function lookup() {
  dialog.innerHTML = `<input placeholder="Search tables and views…" oninput="list(this.value)"><div id=list></div>`;
  list("");
  dialog.showModal();
}
document.onkeydown = (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key === "k") {
    e.preventDefault();
    lookup();
  }
};
dialog.onclick = (e) => {
  if (e.target === dialog && !e.target.matches(":hover")) dialog.close();
};
function network() {
  let paths = [
    "0,180 108,180 192,96 335,96 443,204 590,204 690,104 800,104",
    "110,0 110,54 260,204 390,204 532,62 680,62 742,0",
    "0,65 164,65 315,216 315,270",
    "520,270 520,143 615,48 615,0",
  ];
  let pins = [
    [106, 180],
    [324, 96],
    [634, 160],
    [204, 148],
    [492, 102],
    [77, 65],
    [315, 235],
    [549, 114],
  ];
  return `<div class=map><div class=canvas><svg viewBox="0 0 800 270" preserveAspectRatio=none>${paths
    .map(
      (p, i) =>
        `<polyline points="${p}" fill=none stroke="${colors[i]}" stroke-width=5 stroke-linejoin=round/>` +
        p
          .split(" ")
          .map(
            (a) =>
              `<circle cx=${a.split(",")[0]} cy=${a.split(",")[1]} r=5 fill=white stroke="${colors[i]}" stroke-width=3/>`,
          )
          .join(""),
    )
    .join("")}</svg>${pins
    .map(
      ([x, y], i) =>
        `<button class=pin title="Vehicle ${i + 1}" onclick="edit('vehicles',${i})" style="left:${x / 8}%;top:${y / 2.7}%;background:${colors[[0, 0, 0, 1, 1, 2, 2, 3][i]]}">${icon("bus-front")}</button>`,
    )
    .slice(0, db.vehicles.length)
    .join(
      "",
    )}</div><div class=zoom>${["plus", "minus"].map((s, i) => `<button onclick="$('.canvas').style.transform='scale('+(zoom=Math.max(1,Math.min(2,zoom+${i ? -0.25 : 0.25})))+')'">${icon(s)}</button>`).join("")}</div></div>`;
}
function dashboard() {
  zoom = 1;
  let fleet = db.vehicles,
    n = fleet.length,
    a = fleet.filter((v) => v.status === "in_service").length,
    b = fleet.filter((v) => v.status === "maintenance").length,
    x = (100 * a) / (n || 1),
    y = (100 * (a + b)) / (n || 1);
  article.innerHTML = `<div class=row><div><h1>Operations overview</h1><p>Monitor your transit network and fleet activity.</p></div><div class=row><button class="border date" onclick="go('service_calendars')">${icon("calendar-days")} ${new Date().toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" })}</button><button class=primary onclick="edit('trips')">${icon("plus")} Add trip</button></div></div><div class=grid>${["vehicles", "routes", "stops", "trips"].map((t, i) => `<section class=stat onclick="go('${t}')"><div class=row><span style="background:${colors[i]}16;color:${colors[i]}">${icon(groups.Operations[t])}</span>${["Total vehicles", "Active routes", "Total stops", "Scheduled trips"][i]}</div><div class=row style="justify-content:space-between"><b>${db[t].filter((r) => i !== 1 || +r.is_active).length}</b><small>${icon("arrow-up-right")}</small></div></section>`).join("")}</div>
 <div class="grid middle"><section><div class="row pad"><h2>${demo ? "Network map" : "Stop coordinates"}</h2><button class=link onclick="go('vehicle_positions')">Vehicle positions ${icon("arrow-up-right")}</button></div>${
   demo
     ? network()
     : `<div class=scroll>${table(
         ["Stop", "Latitude", "Longitude"],
         db.stops
           .slice(0, 5)
           .map((s) => [esc(s.name), esc(s.latitude), esc(s.longitude)]),
         "stops",
       )}</div>`
 }</section><section><div class="row pad"><h2>Fleet status</h2><button class=link onclick="go('vehicles')">View all ${icon("arrow-right")}</button></div><div class=ring style="background:conic-gradient(#2965f5 ${x}%,#ffad38 ${x}% ${y}%,#dce3f1 ${y}%)"><div><b>${n}</b><br><small>Vehicles</small></div></div>${["In service", "Maintenance", "Out of service / retired"].map((s, i) => `<div class=key><span class=dot style="background:${["#2965f5", "#ffad38", "#dce3f1"][i]}"></span>${s}<b>${[a, b, n - a - b][i]}</b></div>`).join("")}</section></div>
 <section><div class="row pad"><h2>Trip overview</h2><button class=link onclick="go('trips')">View all trips ${icon("arrow-right")}</button></div><div class=scroll>${table(
   ["Trip ID", "Route", "Journey", "Vehicle", "Status", ""],
   db.trips.slice(0, 6).map((t) => {
     let r = db.routes.find((r) => r.route_id == t.route_id),
       v = fleet.find((v) => v.vehicle_id == t.vehicle_id),
       p = db.vehicle_positions.filter((p) => p.trip_id == t.trip_id).at(-1),
       late = p?.delay_seconds > 60;
     return [
       "#" + esc(t.trip_id),
       badge(
         r?.short_name || "—",
         /^#[a-f0-9]{6}$/i.test(r?.color) ? r.color : colors[0],
       ),
       esc(r?.long_name || t.headsign),
       esc(v?.fleet_number || "—"),
       badge(
         !p ? "Scheduled" : late ? "● Delayed" : "● On time",
         !p ? colors[0] : late ? "#cc7900" : "#069668",
       ),
       icon("chevron-right"),
     ];
   }),
   "trips",
 )}</div></section>`;
}
function badge(s, c) {
  return `<em style="color:${c};background:${c}15">${esc(s)}</em>`;
}
function table(cols, rows, t, ids) {
  return (
    `<table><thead><tr>${cols.map((c) => `<th>${esc(c)}</th>`).join("")}</tr></thead><tbody>${rows.map((r, i) => `<tr onclick="edit('${t}',${ids?.[i] ?? i})">${r.map((v) => `<td>${v}</td>`).join("")}</tr>`).join("")}</tbody></table>` +
    (rows.length ? "" : "<p class=pad>No records found</p>")
  );
}
const writable = (t) => schema[t].pk.length && t !== "audit_log";
function records() {
  let t = page;
  article.innerHTML = `<div class=row><h1>${label(t)}</h1>${writable(t) ? `<button class=primary onclick="edit('${t}')">${icon("plus")} Add record</button>` : ""}</div><div class=tools><input id=query placeholder="Search records…" oninput="rows(0)"><select onchange="go(this.value)">${Object.keys(
    schema,
  )
    .map(
      (k) =>
        `<option value=${k} ${k === t ? "selected" : ""}>${label(k)}</option>`,
    )
    .join("")}</select></div><section id=results></section>`;
  rows(0);
}
function rows(start) {
  let t = page,
    ids = db[t]
      .map((_, i) => i)
      .filter((i) =>
        Object.values(db[t][i])
          .join(" ")
          .toLowerCase()
          .includes($("#query").value.toLowerCase()),
      ),
    slice = ids.slice(start, start + 25),
    keys = Object.keys(db[t][0] || schema[t].fields).filter(
      (k) => k !== "password_hash",
    );
  $("#results").innerHTML = `<div class=scroll>${table(
    keys.map(label),
    slice.map((i) => keys.map((k) => esc(db[t][i][k] ?? "—"))),
    t,
    slice,
  )}</div><div class="row pad">${ids.length} records<button ${start ? "" : "disabled"} onclick="rows(${start - 25})">Previous</button><button ${ids.length > start + 25 ? "" : "disabled"} onclick="rows(${start + 25})">Next</button></div>`;
}
function edit(t, i) {
  let r = db[t][i],
    meta = schema[t],
    write = writable(t);
  dialog.innerHTML = `<div class=row><h2>${r ? (write ? "Edit" : "View") : "Add"} · ${label(t)}</h2><button onclick="dialog.close()">${icon("x")}</button></div>${!demo && t === "orders" && r?.status === "pending" ? `<button class=primary onclick="collect(${i})">Collect ${esc(r.total)} ${esc(r.currency_code)} cash & issue web ticket</button>` : ""}<form>${Object.entries(
    write ? meta.fields : r,
  )
    .map(([k, f]) => {
      if (!write) return `<p>${label(k)}: ${esc(f)}</p>`;
      if (f.auto) return "";
      let type = f.type,
        v = r?.[k] ?? "",
        required = f.required && !(r && k === "password_hash"),
        attrs = `name="${k}" ${required ? "required" : ""}`,
        options =
          type === "BOOLEAN"
            ? ["0", "1"]
            : type.startsWith("ENUM")
              ? type.slice(5, -1).replaceAll("'", "").split(",")
              : null;
      return `<label>${k === "password_hash" ? "New password" : label(k)}${required ? " *" : ""}${options ? `<select ${attrs}><option value="">—</option>${options.map((o) => `<option ${v !== "" && v == o ? "selected" : ""}>${o}</option>`).join("")}</select>` : `<input ${attrs} type="${k === "password_hash" ? "password" : type === "DATE" ? "date" : k === "email" ? "email" : "text"}" placeholder="${esc(type)}" value="${esc(v)}">`}</label>`;
    })
    .join(
      "",
    )}${write ? `<div class=row>${r ? '<button type=button id=del style="color:#cc3547">Delete</button>' : ""}<button class=primary>Save record</button></div>` : ""}</form>`;
  paint();
  dialog.showModal();
  let form = $("form");
  form.onsubmit = (e) => {
    e.preventDefault();
    save(t, i, r ? "update" : "insert", Object.fromEntries(new FormData(form)));
  };
  if ($("#del"))
    $("#del").onclick = () =>
      confirm("Delete this record and any cascading dependent records?") &&
      save(t, i, "delete", {});
}
async function save(t, i, action, data) {
  let old = db[t][i];
  for (let k in data)
    if (data[k] === "") {
      if (!old || k === "password_hash") delete data[k];
      else data[k] = null;
    }
  try {
    if (demo) {
      delete data.password_hash;
      let pk = schema[t].pk[0];
      if (action === "delete") db[t].splice(i, 1);
      else if (old) Object.assign(old, data);
      else {
        if (schema[t].fields[pk].auto)
          data[pk] = 1 + Math.max(0, ...db[t].map((r) => +r[pk]));
        db[t].unshift(data);
      }
      localStorage.transitDemo = JSON.stringify(db);
    } else {
      await request({ table: t, action, data, old });
      db = await request();
    }
    go(page);
  } catch (e) {
    alert(e.message);
  }
}
init().catch((e) => (article.textContent = e.message));

async function collect(i) {
  const order = db.orders[i];
  if (
    !confirm(
      `Cash received for ${order.order_number}? This issues a ticket immediately.`,
    )
  )
    return;
  try {
    await request({
      action: "collect",
      id: order.order_id,
      amount: order.total,
    });
    db = await request();
    go("orders");
  } catch (e) {
    alert(e.message);
  }
}
