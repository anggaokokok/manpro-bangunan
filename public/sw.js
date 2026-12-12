/*
 * Service worker lapangan ManPro (Task 7 Tahap 5).
 *
 * Batas cache (ruling K6, lebih ketat dari cache-first aset
 * same-origin umum): cache-first HANYA untuk aset statis shell
 * tangkap /field/* (halaman /field/capture, manifest, ikon).
 * Semua POST dan semua path di luar /field/* — termasuk
 * /field-sync/* dan /admin/* pada semua method — selalu
 * network-only: tidak pernah dijawab dari cache dan tidak
 * pernah disimpan ke cache. Shell Filament Livewire yang
 * terautentikasi sengaja di luar cache agar tidak pernah
 * menyajikan halaman admin basi atau bocor antar sesi.
 *
 * Navigasi GET network-first; fallback ke cache
 * /field/capture hanya bila tujuan navigasi itu sendiri
 * /field/capture (navigasi /admin/* offline tidak pernah
 * dijawab dengan shell tangkap).
 *
 * Logout Filament adalah POST /admin/logout existing: saat
 * fetch menangkap permintaan itu, seluruh cache shell field
 * dihapus sesudah respons jaringan tiba (jangan karang pola
 * auth baru). Service worker tidak pernah memicu request
 * terautentikasi sendiri — sinkron hanya dari halaman tangkap.
 *
 * Risiko residual yang diterima: HTML /field/capture
 * terautentikasi ter-cache untuk kerja offline; sesudah sesi
 * berakhir abnormal tanpa logout lewat panel, entri cache
 * bertahan sampai logout berikutnya atau upgrade versi cache.
 */
const CACHE_NAME = 'manpro-field-v1';
const SHELL_ASSETS = [
    '/field/capture',
    '/manifest.webmanifest',
    '/field/icon-192.png',
    '/field/icon-512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(SHELL_ASSETS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(names
                .filter((name) => name.startsWith('manpro-field-') && name !== CACHE_NAME)
                .map((name) => caches.delete(name))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    // Logout Filament existing: jaringan tetap dijalankan,
    // lalu cache shell field dibersihkan.
    if (request.method === 'POST' && url.pathname === '/admin/logout') {
        event.respondWith(fetch(request).then((response) => {
            const purge = caches.keys().then((names) => Promise.all(names
                .filter((name) => name.startsWith('manpro-field-'))
                .map((name) => caches.delete(name))));
            event.waitUntil(purge);
            return response;
        }));
        return;
    }

    // Semua non-GET network-only (termasuk POST /field-sync/*):
    // tidak di-cache, tidak dijawab dari cache.
    if (request.method !== 'GET') {
        return;
    }

    const isFieldPath = url.pathname === '/field/capture' || url.pathname.startsWith('/field/');
    const isShellAsset = SHELL_ASSETS.includes(url.pathname);

    // Di luar shell tangkap (termasuk semua /admin/* dan aset
    // Filament same-origin lain): network-only.
    if (!isFieldPath && !isShellAsset) {
        return;
    }

    // Halaman tangkap adalah navigasi: network-first dengan
    // fallback cache hanya untuk /field/capture itu sendiri.
    if (request.mode === 'navigate' && url.pathname === '/field/capture') {
        event.respondWith(fetch(request).catch(() => caches.match('/field/capture')));
        return;
    }

    // Aset statis /field/*: cache-first, isi ulang dari jaringan.
    event.respondWith(
        caches.match(request).then((cached) => cached || fetch(request).then((response) => {
            const copy = response.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
            return response;
        }))
    );
});
