/* Nagybani Gastro Admin – service worker: telepíthetőség és értesítések */
const SHELL = "ng-admin-v1";
self.addEventListener("install", e => { self.skipWaiting(); e.waitUntil(caches.open(SHELL).then(c => c.addAll(["kezelo.html", "app/icon-192.png"])).catch(() => {})); });
self.addEventListener("activate", e => { e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== SHELL).map(k => caches.delete(k)))).then(() => self.clients.claim())); });
/* Hálózat először; ha nincs net, a legutóbb mentett oldal nyílik meg */
self.addEventListener("fetch", e => {
  const r = e.request;
  if(r.method !== "GET" || r.mode !== "navigate") return;
  e.respondWith(fetch(r).then(res => { const cp = res.clone(); caches.open(SHELL).then(c => c.put("kezelo.html", cp)); return res; })
    .catch(() => caches.match("kezelo.html")));
});
self.addEventListener("push", e => {
  let d = {}; try{ d = e.data ? e.data.json() : {}; }catch(err){ d = { title:"Nagybani Gastro", body:e.data ? e.data.text() : "" }; }
  e.waitUntil(Promise.all([
    self.registration.showNotification(d.title || "Nagybani Gastro", {
      body: d.body || "", icon: "app/icon-192.png", badge: "app/badge-96.png", tag: d.tag || undefined, renotify: !!d.tag,
      data: { url: d.url || "kezelo.html" }, vibrate: [120, 60, 120]
    }),
    self.clients.matchAll({ type:"window" }).then(cs => cs.forEach(c => c.postMessage({ type:"push", data:d })))
  ]));
});
self.addEventListener("notificationclick", e => {
  e.notification.close();
  const url = new URL(e.notification.data && e.notification.data.url || "kezelo.html", self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type:"window", includeUncontrolled:true }).then(cs => {
    for(const c of cs){ if(c.url.split("#")[0] === url.split("#")[0]){ c.postMessage({ type:"open", url }); return c.focus(); } }
    return self.clients.openWindow(url);
  }));
});
