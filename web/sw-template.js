// Dibuat saat build. Menyimpan aplikasi supaya tetap terbuka tanpa internet. Data API tidak pernah disimpan di sini.
const V = 'kasir-__VERSION__'
const FILES = __FILES__
self.addEventListener('install', e => {
  e.waitUntil(caches.open(V).then(async c => {
    await c.addAll(FILES)
    const r = await fetch('/', { cache: 'no-store' })
    if (r.ok) await c.put('/', r)
  }))
})
self.addEventListener('message', e => { if (e.data === 'aktifkan') self.skipWaiting() })
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.startsWith('kasir-') && k !== V && k !== 'kasir-gambar').map(k => caches.delete(k)))).then(() => self.clients.claim()))
})
self.addEventListener('fetch', e => {
  const u = new URL(e.request.url)
  if (e.request.method !== 'GET' || u.origin !== location.origin || u.pathname.startsWith('/api/')) return
  if (u.pathname.startsWith('/gambar/')) {
    e.respondWith(caches.open('kasir-gambar').then(async c => (await c.match(e.request)) || fetch(e.request).then(r => { if (r.ok) c.put(e.request, r.clone()); return r })))
    return
  }
  if (e.request.mode === 'navigate') {
    // Versi yang sudah terpasang dipakai dulu; versi baru menunggu sampai pengguna setuju memuat ulang.
    e.respondWith(caches.open(V).then(c => c.match('/')).then(r => r || fetch(e.request)))
    return
  }
  e.respondWith(caches.open(V).then(c => c.match(e.request)).then(r => r || fetch(e.request)))
})
