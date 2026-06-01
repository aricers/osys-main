// Use the icon version to force a hard cache reset whenever the logo changes!
const CACHE_NAME = 'kai-dental-v1778048658';

// Static assets to cache immediately on install
const urlsToCache = [
  '/osys/',
  '/osys/index.php',
  '/osys/manifest.json?v=1778048658',
  '/osys/images/logo-192.png?v=1778048658',
  '/osys/images/logo-512.png?v=1778048658',
  '/osys/images/company_logo_1778048658.png?v=1778048658',
  '/osys/images/logo.ico?v=1778048658'
];

// Install Event - Cache Static Assets
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then(cache => {
        console.log('Opened cache v1778048658');
        return Promise.allSettled(urlsToCache.map(url => cache.add(url)));
      })
  );
  self.skipWaiting();
});

// Activate Event - Clean up old caches
self.addEventListener('activate', event => {
  const cacheWhitelist = [CACHE_NAME];
  event.waitUntil(
    caches.keys().then(cacheNames => {
      return Promise.all(
        cacheNames.map(cacheName => {
          if (cacheWhitelist.indexOf(cacheName) === -1) {
            return caches.delete(cacheName);
          }
        })
      );
    })
  );
  self.clients.claim();
});

// Fetch Event - Network First Strategy (Best for dynamic PHP apps)
self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET') return;

  event.respondWith(
    fetch(event.request)
      .then(response => {
        if (response && response.status === 200 && response.type === 'basic') {
          const responseClone = response.clone();
          caches.open(CACHE_NAME).then(cache => {
            cache.put(event.request, responseClone);
          });
        }
        return response;
      })
      .catch(() => {
        return caches.match(event.request);
      })
  );
});