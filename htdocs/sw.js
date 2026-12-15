'use strict';

const CACHE_NAME = 'sharedcart-shell-v74-conversion-i18n';
const APP_SHELL = [
  '/',
  '/about.html',
  '/about.css?v=20261213-about-cta-1',
  '/about-i18n.js?v=20261210-seo-1',
  '/about.js?v=20261210-seo-1',
  '/style.css?v=20261215-item-type-1',
  '/app.js?v=20261215-conversion-i18n-2',
  '/recipe-ingredient-translations.js?v=20261203-1',
  '/i18n/he.js?v=20261215-item-type-1',
  '/i18n/en.js?v=20261215-item-type-1',
  '/i18n/zh.js?v=20261215-item-type-1',
  '/i18n/hi.js?v=20261215-item-type-1',
  '/i18n/es.js?v=20261215-item-type-1',
  '/i18n/fr.js?v=20261215-item-type-1',
  '/i18n/ar.js?v=20261215-item-type-1',
  '/i18n/bn.js?v=20261215-item-type-1',
  '/i18n/pt.js?v=20261215-item-type-1',
  '/i18n/ru.js?v=20261215-item-type-1',
  '/i18n/ur.js?v=20261215-item-type-1',
  '/favicon.svg',
  '/img/tabler-icons.svg?v=20261215-conversion-i18n-2',
  '/vendor/jquery-3.7.1.min.js?v=3.7.1-full-1',
  '/vendor/qrcode.min.js?v=1.0.0',
  '/vendor/jsQR.js?v=1.4.0'
];

self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE_NAME).then(cache => cache.addAll(APP_SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key.startsWith('sharedcart-shell-') && key !== CACHE_NAME).map(key => caches.delete(key)))).then(() => self.clients.claim()));
});

self.addEventListener('push', event => {
  let data = {};
  if (event.data) {
    try { data = event.data.json() || {}; } catch (err) { data = { body: event.data.text() }; }
  }
  const title = data.title || 'SharedCart';
  const options = {
    body: data.body || '',
    icon: '/favicon.svg',
    badge: '/favicon.svg',
    tag: data.tag || ('sharedcart-' + Date.now()),
    renotify: true,
    data: { url: data.url || '/' }
  };
  event.waitUntil(self.registration.showNotification(title, options));
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  const targetUrl = event.notification.data?.url || '/';
  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(windowClients => {
      for (const client of windowClients) {
        if (client.url.startsWith(self.location.origin) && 'focus' in client) {
          return client.focus();
        }
      }
      return clients.openWindow(targetUrl);
    })
  );
});

self.addEventListener('fetch', event => {
  const request = event.request;
  const url = new URL(request.url);
  if (request.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/api/') || url.pathname.includes('admin')) return;

  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).then(response => {
      const copy = response.clone();
      caches.open(CACHE_NAME).then(cache => cache.put(request, copy));
      return response;
    }).catch(() => caches.match(request).then(response => response || caches.match('/'))));
    return;
  }

  if (url.pathname === '/app.js' || url.pathname.startsWith('/i18n/')) {
    event.respondWith(fetch(request).then(response => {
      if (response.ok) {
        const copy = response.clone();
        caches.open(CACHE_NAME).then(cache => cache.put(request, copy));
      }
      return response;
    }).catch(() => caches.match(request)));
    return;
  }

  event.respondWith(caches.match(request).then(response => response || fetch(request).then(networkResponse => {
    if (networkResponse.ok) {
      const copy = networkResponse.clone();
      caches.open(CACHE_NAME).then(cache => cache.put(request, copy));
    }
    return networkResponse;
  })));
});
