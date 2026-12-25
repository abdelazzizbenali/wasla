// Fictional timetable for the isolated preview, not operator data.
async function preview(action, p) {
  const stops = [
    ["Place des Martyrs", 36.784, 3.062],
    ["Tafourah", 36.771, 3.059],
    ["Aïssat Idir", 36.757, 3.057],
    ["Hamma", 36.749, 3.079],
    ["Jardin d’Essai", 36.746, 3.087],
    ["Les Fusillés", 36.74, 3.093],
    ["Haï El Badr", 36.724, 3.095],
    ["El Harrach Centre", 36.721, 3.139],
    ["Caroubier", 36.739, 3.119],
    ["Bab Ezzouar", 36.72, 3.183],
    ["Houari Boumediene Airport", 36.698, 3.207],
    ["Gare d’Alger", 36.779, 3.063],
    ["Bab El Oued", 36.79, 3.05],
    ["Ben Aknoun", 36.758, 3.018],
    ["El Biar", 36.771, 3.034],
    ["Bordj El Kiffan", 36.748, 3.191],
  ].map(([name, lat, lng], id) => ({ id, name, lat, lng }));
  let times = [],
    routes = [
      ["M1", "Metro", [0, 1, 2, 3, 4, 5, 6, 7]],
      ["T1", "Tram", [5, 8, 9, 15]],
      ["B39", "Bus", [0, 11, 1, 8, 10]],
      ["B12", "Bus", [12, 0, 14, 13]],
      ["S1", "Train", [11, 7, 9, 10]],
    ].map(([code, mode, path], id) => {
      for (let dir = 0; dir < 2; dir++)
        for (let m = 300 + id * 2; m < 1410; m += 15)
          (dir ? [...path].reverse() : path).forEach((stop, i) => {
            let n = m + 5 * i,
              dep = [Math.floor(n / 60), n % 60]
                .map((x) => String(x).padStart(2, "0"))
                .join(":");
            times.push({
              stop,
              route: id,
              dep,
              arr: dep,
              trip: `${id}-${m}-${dir}`,
            });
          });
      return {
        id,
        code,
        mode,
        name: stops[path[0]].name + " – " + stops[path.at(-1)].name,
      };
    });
  const store = JSON.parse(localStorage.wasla || '{"members":[]}'),
    email = p.email?.trim().toLowerCase(),
    member = store.members.find((x) => x.email === email),
    person = store.members.find((x) => x.email === sessionStorage.rider),
    owner = person || store;
  for (let k of ["saved", "orders", "support", "tickets"]) owner[k] ??= [];
  const hash = async (salt) =>
    Array.from(
      new Uint8Array(
        await crypto.subtle.deriveBits(
          {
            name: "PBKDF2",
            hash: "SHA-256",
            iterations: 200000,
            salt: new TextEncoder().encode(salt),
          },
          await crypto.subtle.importKey(
            "raw",
            new TextEncoder().encode(p.password),
            "PBKDF2",
            false,
            ["deriveBits"],
          ),
          256,
        ),
      ),
    ).join(".");
  const fares = [
    ["Single ticket", 50, 0, 90, 1],
    ["Return ticket", 90, 1, 0, 2],
    ["Day pass", 200, 1],
    ["10-ride bundle", 400, 365, 0, 10],
    ["Weekly pass", 900, 7],
    ["Monthly pass", 2500, 30],
  ].map(([name, price, days, minutes, rides], id) => ({
    name,
    price,
    days,
    minutes,
    rides,
    id,
  }));
  const ref = "W" + crypto.randomUUID().slice(0, 8).toUpperCase();
  switch (action) {
    case "load":
      return {
        stops,
        routes,
        times,
        fares,
        currency: "DZD",
        alerts: [
          {
            title: "T1 · Weekend track maintenance",
            description:
              "Allow 10 extra minutes between Caroubier and Bab Ezzouar on Friday and Saturday.",
          },
        ],
        user: person && { first_name: person.first_name, email: person.email },
        orders: owner.orders,
        saved: owner.saved,
        support: owner.support,
        tickets: owner.tickets,
      };
    case "register":
      if (member) throw Error("Email already registered");
      store.members.push({
        email,
        first_name: p.first_name,
        salt: ref,
        hash: await hash(ref),
      });
      sessionStorage.rider = email;
      break;
    case "login":
      if (!member || member.hash !== (await hash(member.salt)))
        throw Error("Incorrect email or password");
      sessionStorage.rider = email;
      break;
    case "logout":
      delete sessionStorage.rider;
      break;
    case "reserve":
      owner.orders.unshift({
        name: fares[p.product].name,
        ref,
        status: "pending",
      });
      break;
    case "simulate": {
      let o = owner.orders.find(
        (x) => x.ref === p.ref && x.status === "pending",
      );
      if (o) {
        o.status = "paid";
        owner.tickets.unshift({
          name: o.name,
          qr_code: "DEMO-" + crypto.randomUUID(),
          status: "sample only",
        });
      }
      break;
    }
    case "favorite": {
      let id = +p.route;
      owner.saved = owner.saved.includes(id)
        ? owner.saved.filter((x) => x !== id)
        : [...owner.saved, id];
      break;
    }
    case "help":
      owner.support.push({
        subject: p.subject,
        category: p.category,
        message: p.message,
        status: "open",
      });
      break;
  }
  localStorage.wasla = JSON.stringify(store);
  return ["reserve", "help"].includes(action) ? { ref } : {};
}
