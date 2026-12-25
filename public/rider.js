const $ = (s) => document.querySelector(s),
  main = $("main"),
  icon = (name) => `<i data-lucide="${name}"></i>`,
  esc = (v) =>
    String(v ?? "")
      .replaceAll("&", "&amp;")
      .replaceAll("<", "&lt;")
      .replaceAll('"', "&quot;"),
  paint = () => lucide.createIcons(),
  now = () => new Date(Date.now() + 3600000).toISOString().slice(0, 16);
let data,
  map,
  demo = false,
  selected = now(),
  from = "",
  to = "",
  mode = "",
  trips = [],
  page = "home";
const stop = (id) => data.stops.find((s) => s.id == id),
  route = (id) => data.routes.find((r) => r.id == id),
  time = (s) => s.slice(0, 5),
  money = (f) => `${Number(f.price).toLocaleString()} ${esc(data.currency)}`;
async function api(action, p = {}) {
  if (demo) return preview(action, p);
  const r = await fetch("rider.php", {
    method: "POST",
    headers: { "Content-Type": "application/json", "X-Rider": "1" },
    body: JSON.stringify({ action, ...p }),
  });
  if (r.headers.get("X-Demo") === "1") {
    demo = true;
    return preview(action, p);
  }
  let j = await r.json();
  if (j.error) throw Error(j.error);
  return j;
}
async function load() {
  data = await api("load", { date: selected.slice(0, 10) });
  let indexed = new Map();
  for (let t of data.times) {
    if (!route(t.route) || !stop(t.stop)) continue;
    if (!indexed.has(t.trip)) indexed.set(t.trip, []);
    indexed.get(t.trip).push(t);
  }
  trips = [...indexed.values()];
  $("#account").innerHTML =
    icon("user-round") +
    (data.user ? esc(data.user.first_name.slice(0, 14)) : "Sign in");
  $("#notice").textContent = demo
    ? "Demo · Sample schedules and fares"
    : "All times in Algiers";
  paint();
}
function view(k) {
  if (location.hash === "#" + k) render();
  else location.hash = k;
}
function shell(title, html) {
  return `<div class="wrap section"><h1>${title}</h1>${html}</div>`;
}
const navCards = [
  ["routes", "calendar-clock", "Timetables", "#e2f5ee", "#00735e"],
  ["map", "map", "Network map", "#e7efff", "#356ed4"],
  ["fares", "tickets", "Tickets & fares", "#fff0dd", "#d97713"],
  ["alerts", "radio", "Service alerts", "#f1eaff", "#8852ce"],
];
function home() {
  return `<section class=hero><div class=wrap><h1>Where <span>to?</span></h1><p>Plan your journey across Algiers.</p><form class=planner id=plan>${["from", "to"].map((k, i) => `<label class=field>${icon(i ? "map-pin" : "circle-dot")}<input autocomplete=off required id=${k} placeholder="${i ? "Where are you going?" : "Enter starting point"}" value="${esc(i ? to : from)}" onfocus="suggest(this)" oninput="suggest(this)" onblur="setTimeout(()=>this.parentNode.nextElementSibling.replaceChildren(),200)"></label><div class=suggest></div>`).join("")}<button class=swap type=button title="Swap stops" onclick="[$('#from').value,$('#to').value]=[$('#to').value,$('#from').value]">${icon("arrow-down-up")}</button><div class=between><button class=plain type=button onclick="$('.extras').hidden=!$('.extras').hidden">${icon("clock-3")}<span id=when>${selected <= now() ? "Leave now" : selected.slice(5).replace("T", " ")}</span>${icon("chevron-down")}</button><select aria-label="Transport mode" id=mode><option value="">All modes</option>${[...new Set(data.routes.map((r) => r.mode))].map((m) => `<option ${mode === m ? "selected" : ""}>${esc(m)}</option>`).join("")}</select></div><div class=extras hidden><input type=datetime-local value="${selected}" id=date onchange="$('#when').textContent=this.value.slice(5).replace('T',' ')"> <button type=button class=plain onclick="$('#date').value=now();$('#when').textContent='Leave now'">Reset to now</button></div><div class=error role=alert></div><button class=wide>${icon("search")} Find journey</button></form></div></section><div class="wrap links">${navCards.map(([id, i, name, bg, c]) => `<a href="#${id}"><span class=tile style="background:${bg};color:${c}">${icon(i)}</span>${name}${icon("arrow-up-right")}</a>`).join("")}</div><div class="wrap status"><div class=between><h2>Service updates</h2><a href="#alerts">View all →</a></div>${alerts()}</div>`;
}
function suggest(input) {
  let list = input.parentNode.nextElementSibling;
  list.replaceChildren();
  for (let s of data.stops
    .filter((s) => normalize(s.name).includes(normalize(input.value)))
    .slice(0, 20)) {
    let b = document.createElement("button");
    b.className = "plain";
    b.type = "button";
    b.textContent = s.name;
    b.onmousedown = (e) => e.preventDefault();
    b.onclick = () => {
      input.value = s.name;
      list.replaceChildren();
    };
    list.append(b);
  }
}
function normalize(s) {
  return s
    .toLowerCase()
    .normalize("NFD")
    .replace(/\p{Diacritic}/gu, "")
    .trim();
}
function alerts() {
  return (
    data.alerts
      .map(
        (a) =>
          `<div class=card><h3>${esc(a.title)}</h3>${esc(a.description)}</div>`,
      )
      .join("") || "No active service alerts."
  );
}
function tag(r) {
  return `<a class=tag href="#line/${r.id}">${esc(r.code)} · ${esc(r.mode)}</a>`;
}
function routes() {
  return shell(
    "Routes & schedules",
    `<div class=flex><input class=control placeholder="Search by route or stop" oninput="filterRoutes(this.value)"><input type=date value=${selected.slice(0, 10)} onchange="changeDay(this.value)"><button onclick="view('map')">${icon("map")} Map</button></div><div class=cards id=lines>${data.routes.map(routeCard).join("") || "No routes yet."}</div>`,
  );
}
function routeCard(r) {
  return `<div class=card>${tag(r)}<p>${esc(r.name)}</p><div class=between><button onclick="view('line/${r.id}')">View timetable</button><button class=plain title="Save route" onclick="favorite(${r.id})">${icon(data.saved.some((id) => id == r.id) ? "bookmark-check" : "bookmark")}</button></div></div>`;
}
async function favorite(id) {
  if (!data.user) return view("login");
  await api("favorite", { route: String(id) });
  await load();
  render();
}
function filterRoutes(q) {
  $("#lines").innerHTML =
    data.routes
      .filter(
        (r) =>
          normalize(r.code + r.name + r.mode).includes(normalize(q)) ||
          trips.some(
            (t) =>
              t[0].route == r.id &&
              t.some((s) =>
                normalize(stop(s.stop).name).includes(normalize(q)),
              ),
          ),
      )
      .map(routeCard)
      .join("") || "No matching routes";
}
async function changeDay(d) {
  if (d) {
    selected = d + "T" + selected.slice(11);
    await load();
    render();
  }
}
function line(r) {
  if (!r) return routes();
  let runs = trips.filter((t) => t[0].route == r.id),
    patterns = new Map();
  for (let t of runs) {
    let key = t.map((s) => s.stop).join(",");
    if (!patterns.has(key)) patterns.set(key, []);
    patterns.get(key).push(t);
  }
  return shell(
    esc(r.code) + " · " + esc(r.name),
    `<div class=flex><a href="#routes">← All routes</a><input type=date value=${selected.slice(0, 10)} onchange="changeDay(this.value)"><button onclick="view('map/${r.id}')">View map</button></div>${
      [...patterns.values()]
        .map(
          (group) =>
            `<h2>To ${esc(stop(group[0].at(-1).stop).name)}</h2>${group[0]
              .map(
                (s, i) =>
                  `<details class=card><summary>${esc(stop(s.stop).name)} · ${group.length} departures</summary><p>${group
                    .map((t) => time(t[i].dep))
                    .sort()
                    .join(" · ")}</p></details>`,
              )
              .join("")}`,
        )
        .join("") || "<p>No service on this date.</p>"
    }`,
  );
}
function journey() {
  let a = data.stops.find((s) => s.name === from),
    b = data.stops.find((s) => s.name === to);
  if (!a || !b) return home();
  let runs = trips.filter((t) => !mode || route(t[0].route).mode === mode),
    start = selected.slice(11),
    options = [],
    best = new Map();
  for (let t of runs) {
    let i = t.findIndex((s) => s.stop == a.id && time(s.dep) >= start);
    if (i < 0) continue;
    for (let j = i + 1; j < t.length; j++) {
      let leg = [t[i], t[j]];
      if (t[j].stop == b.id) {
        options.push([leg]);
        break;
      }
      let prev = best.get(t[j].stop);
      if (!prev || prev[1].arr > t[j].arr) best.set(t[j].stop, leg);
    }
  }
  for (let t of runs) {
    let j = t.findIndex((s) => s.stop == b.id);
    for (let i = 0; i < j; i++) {
      let first = best.get(t[i].stop);
      if (
        first &&
        first[0].route != t[i].route &&
        minutes(t[i].dep) >= minutes(first[1].arr) + 3
      )
        options.push([first, [t[i], t[j]]]);
    }
  }
  options.sort(
    (x, y) =>
      x.at(-1)[1].arr.localeCompare(y.at(-1)[1].arr) || x.length - y.length,
  );
  return shell(
    `${esc(from)} → ${esc(to)}`,
    `<div class=between>${selected.replace("T", " · ")} · ${esc(mode || "All modes")}<a href="#home">Edit journey</a></div>${
      options
        .slice(0, 6)
        .map(
          (legs) =>
            `<div class=card><h3>${time(legs[0][0].dep)} → ${time(legs.at(-1)[1].arr)} · ${minutes(legs.at(-1)[1].arr) - minutes(legs[0][0].dep)} min</h3>${legs.map(([x, y]) => `<p>${tag(route(x.route))} ${time(x.dep)} ${esc(stop(x.stop).name)} → ${time(y.arr)} ${esc(stop(y.stop).name)}</p>`).join("")}<a href="#fares">See fares →</a></div>`,
        )
        .join("") ||
      "<p>No direct or one-transfer service found. Try an earlier departure or another date.</p>"
    }`,
  );
}
function minutes(t) {
  return +t.slice(0, 2) * 60 + Number(t.slice(3, 5));
}
function network(id) {
  let r = route(id);
  return shell(
    "Network map",
    `<select aria-label="Map route" onchange="view('map/'+this.value)"><option value="all">All routes</option>${data.routes.map((x) => `<option value=${x.id} ${x === r ? "selected" : ""}>${esc(x.code + " · " + x.name)}</option>`).join("")}</select><div id=map></div><p id=hint>Stop-to-stop lines are schematic. Select a station for details. ${r ? tag(r) : ""}</p>`,
  );
}
function draw(id) {
  map = L.map("map").setView([36.75, 3.08], 12);
  L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
    maxZoom: 19,
    attribution:
      '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
  })
    .on("tileerror", () => {
      if ($("#hint"))
        $("#hint").textContent =
          "Basemap unavailable. Showing schematic lines and stops only.";
    })
    .addTo(map);
  let seen = new Set(),
    points = new Set();
  for (let t of trips) {
    if (route(id) && t[0].route != id) continue;
    let key = t.map((s) => s.stop).join(",");
    if (seen.has(key)) continue;
    seen.add(key);
    L.polyline(
      t.map((s) => {
        points.add(stop(s.stop));
        return coords(stop(s.stop));
      }),
      {
        color: ["#00776b", "#dd7620", "#3669dc", "#9a46db"][t[0].route % 4],
        weight: 5,
      },
    ).addTo(map);
  }
  if (!route(id)) data.stops.forEach((s) => points.add(s));
  for (let s of points)
    L.circleMarker(coords(s), {
      radius: 7,
      color: "#005a4a",
      fillColor: "white",
      fillOpacity: 1,
    })
      .bindTooltip(esc(s.name))
      .bindPopup(
        `<b>${esc(s.name)}</b><p>${data.routes
          .filter((r) =>
            trips.some(
              (t) => t[0].route == r.id && t.some((x) => x.stop == s.id),
            ),
          )
          .map(tag)
          .join(
            " ",
          )}</p><button onclick="useStop(${s.id})">Start here</button>`,
      )
      .addTo(map);
  if (points.size)
    map.fitBounds([...points].map(coords), { padding: [30, 30], maxZoom: 15 });
}
function coords(s) {
  return [+s.lat, +s.lng];
}
function useStop(id) {
  from = stop(id).name;
  view("home");
}
function fares() {
  return shell(
    "Tickets & fares",
    `<div class=between>Reserve online and pay at the counter. Zone supplements may apply.<a href="#account">My reservations →</a></div><div class=cards>${data.fares.map((f) => `<div class=card><span class=tag>${icon("ticket")}</span><h2>${esc(f.name)}</h2><p>${f.minutes ? f.minutes + " minutes" : f.days ? f.days + " days" : ""} ${f.rides ? " · " + f.rides + " ride(s)" : ""}</p><div class=between><b>${money(f)}</b><button onclick="view('reserve/${f.id}')">Reserve</button></div></div>`).join("")}</div>`,
  );
}
const emailField =
  "<label>Email<input type=email name=email required maxlength=190></label>";
function form(action, title, content, submit) {
  return shell(
    "",
    `<form id=${action} class="card narrow"><h2>${title}</h2>${demo ? "<p class=muted>Local demo only. Use fictional details.</p>" : ""}${content}<p class=error role=alert></p><button class=wide>${submit}</button></form>`,
  );
}
function auth(register) {
  return form(
    register ? "register" : "login",
    register ? "Create an account" : "Sign in",
    `${register ? "<label>First name<input name=first_name maxlength=80 required></label><label>Last name<input name=last_name maxlength=80 required></label>" : ""}${emailField}<label>Password<input name=password type=password required minlength=8 maxlength=72></label><a class=plain href="#${register ? "login" : "register"}">${register ? "Already registered? Sign in" : "New to Wasla? Create an account"}</a>`,
    register ? "Create account" : "Sign in",
  );
}
function reserve(id) {
  let f = data.fares.find((x) => x.id == id);
  if (!f) return fares();
  return form(
    "reserve",
    esc(f.name),
    `<p>Base fare: ${money(f)}. Pay at the station to collect your ticket. This reservation is not valid for boarding.</p><input type=hidden name=product value=${f.id}><input type=hidden name=price value="${esc(f.price)}">${data.user ? esc(data.user.email) : 'Guest reservation · <a href="#login">Sign in instead</a>' + emailField}`,
    "Confirm reservation",
  );
}
function help() {
  return form(
    "help",
    "Passenger support",
    `${data.user ? "" : emailField}<label>Topic<select name=category><option value=other>General inquiry or lost property</option><option value=complaint>Complaint</option><option value=refund>Refund</option><option value=account>Account</option><option value=suggestion>Suggestion</option><option value=technical>Technical problem</option></select></label><label>Subject<input required name=subject maxlength=200></label><label>Message<textarea required rows=5 name=message maxlength=4000></textarea></label>`,
    "Send request",
  );
}
function code(token) {
  let qr = qrcode(0, "M");
  qr.addData(token);
  qr.make();
  return qr.createSvgTag(4, 16);
}
async function simulate(i) {
  await api("simulate", { ref: data.orders[i].ref });
  await refresh();
}
async function refresh() {
  await load();
  render();
}
function historyCards(items) {
  return (
    items
      .map(
        (r, i) =>
          `<div class=card><h3>${esc(r.name || r.subject)}</h3>${esc(r.ref || r.valid_until)} <span class=tag>${esc(r.status)}</span>${demo && r.ref && r.status === "pending" ? `<button onclick="simulate(${i})">Simulate counter payment</button>` : ""}${r.qr_code && ["active", "issued", "sample only"].includes(r.status) ? `<details><summary>Show ticket QR</summary>${code(r.qr_code)}</details>` : ""}</div>`,
      )
      .join("") || "<p>Nothing here yet.</p>"
  );
}
function account() {
  if (!data.user && !data.orders.length) return auth(false);
  return shell(
    data.user ? "Hello, " + esc(data.user.first_name) : "Guest reservations",
    `<div class=between>${esc(data.user?.email || "Keep your reference number for collection.")} ${data.user ? '<button onclick="logout()">Sign out</button>' : '<a href="#login">Sign in</a>'}</div><div class=between><h2>Reservations</h2><button class=plain onclick="refresh()">Refresh</button></div>${historyCards(data.orders)}<a href="#fares">Browse fares →</a><h2>My tickets</h2>${historyCards(data.tickets)}${
      data.user
        ? `<h2>Saved routes</h2><div class=cards>${
            data.routes
              .filter((r) => data.saved.includes(r.id))
              .map(routeCard)
              .join("") || '<a href="#routes">Find routes to save →</a>'
          }</div><h2>Support requests</h2>${historyCards(data.support)}`
        : ""
    }`,
  );
}
async function logout() {
  await api("logout");
  await load();
  view("home");
}
function render() {
  map?.remove();
  map = null;
  let [k, id] = location.hash.slice(1).split("/");
  page = k || "home";
  $("nav").classList.remove("show");
  document
    .querySelectorAll("nav a")
    .forEach((a) => a.classList.toggle("active", a.hash === "#" + page));
  const pages = {
    routes,
    map: () => network(id),
    line: () => line(route(id)),
    fares,
    register: () => auth(true),
    login: () => auth(false),
    account,
    reserve: () => reserve(id),
    help,
    alerts: () => shell("Service alerts", alerts()),
    journey,
    home,
  };
  main.innerHTML = Object.hasOwn(pages, page) ? pages[page]() : home();
  if (page === "map") draw(id);
  paint();
  window.scrollTo(0, 0);
}
main.onsubmit = async (e) => {
  e.preventDefault();
  let f = e.target,
    p = Object.fromEntries(new FormData(f)),
    btn = f.querySelector(".wide");
  btn.disabled = true;
  try {
    if (f.id === "plan") {
      let find = (id) =>
        data.stops.find((s) => normalize(s.name) === normalize($(id).value));
      let a = find("#from"),
        b = find("#to");
      if (!a || !b || a === b)
        throw Error("Select two different stops from the suggestions.");
      from = a.name;
      to = b.name;
      mode = $("#mode").value;
      selected = $("#date").value > now() ? $("#date").value : now();
      await load();
      view("journey");
      return;
    }
    let result = await api(f.id, p);
    await load();
    if (result.ref) {
      main.innerHTML = shell(
        f.id === "help" ? "Request recorded" : "Reservation confirmed",
        `<div class=card>Reference: <b>${esc(result.ref)}</b><p>${f.id === "help" ? "Keep this reference for follow-up." : "Pay at the counter before travelling. This is not a boarding ticket."} ${demo ? "Demo only — no real request was sent." : ""}</p><a href="#home">Plan a trip</a> · <a href="#account">My account</a></div>`,
      );
      window.scrollTo(0, 0);
    } else view("account");
  } catch (err) {
    f.querySelector(".error").textContent = err.message;
  } finally {
    btn.disabled = false;
  }
};
load()
  .then(() => {
    window.onhashchange = render;
    render();
  })
  .catch((e) => (main.textContent = e.message));
