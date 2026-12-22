/**
 * Service Worker Terpadu - Manajemen-PHP PWA
 * Cache hanya aset statis; halaman dan respons dinamis tetap memerlukan server.
 */

const SW_BASE = self.location.pathname.includes('/dashboard/') ? './' : './dashboard/';
const CACHE_NAME = 'manajemen-pwa-v2';
const CACHE_PREFIX = 'manajemen-pwa-';
const OFFLINE_URL = SW_BASE + 'offline.html';
const PRECACHE_ASSETS = [
  OFFLINE_URL,
  SW_BASE + 'offline-storage.js',
  SW_BASE + 'Modul-ujian/icons/icon-192.png',
  SW_BASE + 'Modul-ujian/icons/icon.svg',
  SW_BASE + 'presensi/icons/icon-192.png',
  SW_BASE + 'presensi/icons/icon.svg',
  SW_BASE + 'perpustakaan/icons/icon-192.png',
  SW_BASE + 'perpustakaan/icons/icon.svg',
  'https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap',
  'https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4',
  'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.5.1/css/all.min.css',
  'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js'
];
const STATIC_EXTENSIONS = /\.(?:css|js|mjs|svg|png|jpe?g|gif|webp|ico|woff2?|ttf|otf|eot)$/i;
const STATIC_HOSTS = new Set([
  'cdn.jsdelivr.net',
  'cdnjs.cloudflare.com',
  'fonts.googleapis.com',
  'fonts.gstatic.com',
  'unpkg.com'
]);

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) =>
      Promise.allSettled(PRECACHE_ASSETS.map((url) => cache.add(url)))
    )
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((cacheNames) => Promise.all(
        cacheNames
          .filter((cacheName) => cacheName.startsWith(CACHE_PREFIX) && cacheName !== CACHE_NAME)
          .map((cacheName) => caches.delete(cacheName))
      ))
      .then(() => self.clients.claim())
  );
});

function isCacheableStaticAsset(url) {
  if (url.origin === self.location.origin) {
    if (/\/uploads(?:\/|$)/i.test(url.pathname)) return false;
    return STATIC_EXTENSIONS.test(url.pathname) ||
      /\/(?:Modul-ujian|presensi|perpustakaan)\/manifest\.json$/i.test(url.pathname);
  }
  return STATIC_HOSTS.has(url.hostname) && STATIC_EXTENSIONS.test(url.pathname);
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);
  if (req.mode === 'navigate' || req.destination === 'document') {
    event.respondWith(
      fetch(req).catch(async () => {
        const cachedOfflinePage = await caches.match(OFFLINE_URL);
        if (cachedOfflinePage) return cachedOfflinePage;
        return new Response('Koneksi terputus. Sambungkan kembali untuk memuat halaman.', {
          status: 503,
          headers: { 'Content-Type': 'text/plain; charset=utf-8' }
        });
      })
    );
    return;
  }

  if (!isCacheableStaticAsset(url)) return;

  event.respondWith(
    caches.match(req).then((cachedResponse) => {
      const networkResponse = fetch(req).then((response) => {
        const cacheControl = response.headers.get('Cache-Control') || '';
        const isStaticResponse = response.status === 200 &&
          !/\b(?:private|no-store)\b/i.test(cacheControl) &&
          !response.headers.has('Set-Cookie') &&
          (response.type === 'basic' || response.type === 'cors' || response.type === 'opaque');
        if (isStaticResponse) {
          const responseToCache = response.clone();
          return caches.open(CACHE_NAME)
            .then((cache) => cache.put(req, responseToCache))
            .catch((error) => {
              console.warn('Static asset could not be cached:', error);
            })
            .then(() => response);
        }
        return response;
      }).catch(() => null);

      return cachedResponse || networkResponse.then((response) => response || new Response('', {
        status: 503,
        statusText: 'Offline'
      }));
    })
  );
});

self.addEventListener('push', (event) => {
  let data = {
    title: 'Manajemen-PHP',
    body: 'Anda memiliki pemberitahuan baru.',
    url: SW_BASE + 'index.php'
  };
  if (event.data) {
    try {
      data = Object.assign(data, event.data.json());
    } catch (error) {
      data.body = event.data.text() || data.body;
    }
  }
  event.waitUntil(
    self.registration.showNotification(data.title, {
      body: data.body,
      icon: SW_BASE + 'presensi/icons/icon-192.png',
      badge: SW_BASE + 'presensi/icons/icon-192.png',
      data: { url: data.url || (SW_BASE + 'index.php') }
    })
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const scopeUrl = new URL(self.registration.scope);
  let resolvedUrl;
  try {
    resolvedUrl = new URL(
      (event.notification.data && event.notification.data.url) || 'index.php',
      scopeUrl
    );
  } catch (e) {
    resolvedUrl = new URL('index.php', scopeUrl);
  }
  // Tolak URL eksternal pada payload push: hanya origin service worker yang boleh dibuka.
  if (resolvedUrl.origin !== scopeUrl.origin) {
    resolvedUrl = new URL('index.php', scopeUrl);
  }
  const targetUrl = resolvedUrl.href;
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if (client.url === targetUrl && 'focus' in client) return client.focus();
      }
      if (clients.openWindow) return clients.openWindow(targetUrl);
    })
  );
});
