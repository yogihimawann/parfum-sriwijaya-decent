/* Service Worker sederhana – hanya meng-cache ASET STATIS.
   Halaman PHP, API, checkout, admin, kurir, dan semua request POST TIDAK pernah di-cache
   (isinya dinamis dan memuat token keamanan). Naikkan VERSI saat style.css / ikon diubah. */
const VERSI = 'ss-v2';
const STATIS = ['style.css', 'manifest.json', 'offline.html', 'icons/icon-192.png', 'icons/icon-512.png', 'icons/maskable-512.png'];
const BYPASS = /\/(admin|kurir|keuangan|checkout|ai_advisor)\.php/;

self.addEventListener('install', e => {
  e.waitUntil(caches.open(VERSI).then(c => c.addAll(STATIS)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== VERSI).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
async function batasi(nama, maks) {
  const c = await caches.open(nama), ks = await c.keys();
  if (ks.length > maks) { await c.delete(ks[0]); batasi(nama, maks); }
}
self.addEventListener('fetch', e => {
  const r = e.request;
  if (r.method !== 'GET') return;
  const u = new URL(r.url);
  if (u.origin !== location.origin || BYPASS.test(u.pathname) || u.searchParams.has('aksi')) return;

  // Navigasi halaman: selalu ke jaringan; bila offline tampilkan offline.html
  if (r.mode === 'navigate') {
    e.respondWith(fetch(r).catch(() => caches.match('offline.html')));
    return;
  }
  // CSS & manifest: stale-while-revalidate (cepat, tetap segar)
  if (/\/(style\.css|manifest\.json)$/.test(u.pathname)) {
    e.respondWith(caches.open(VERSI).then(async c => {
      const lama = await c.match(r);
      const baru = fetch(r).then(res => { if (res.ok) c.put(r, res.clone()); return res; }).catch(() => lama);
      return lama || baru;
    }));
    return;
  }
  // Ikon & foto produk/review (nama file acak = tidak pernah berubah): cache-first
  if (/\/icons\//.test(u.pathname) || /\/uploads\/(produk|review)\//.test(u.pathname) || u.pathname.endsWith('/offline.html')) {
    e.respondWith(caches.match(r).then(hit => hit || fetch(r).then(res => {
      if (res.ok) { const salin = res.clone(); caches.open(VERSI).then(c => c.put(r, salin)).then(() => batasi(VERSI, 90)); }
      return res;
    })));
  }
});
