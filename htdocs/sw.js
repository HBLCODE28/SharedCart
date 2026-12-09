'use strict';

const CACHE_NAME = 'sharedcart-shell-v41-about-page-v2';
const APP_SHELL = [
  '/index.html',
  '/about.html',
  '/about.css?v=20261209-about-page-2',
  '/about-i18n.js?v=20261209-about-page-2',
  '/about.js?v=20261209-about-page-2',
  '/style.css?v=20261209-about-page-2',
  '/app.js?v=20261209-about-page-2',
  '/recipe-ingredient-translations.js?v=20261203-1',
  '/i18n/he.js?v=20261126-4',
  '/i18n/en.js?v=20261126-4',
  '/i18n/zh.js?v=20261126-4',
  '/i18n/hi.js?v=20261126-4',
  '/i18n/es.js?v=20261126-4',
  '/i18n/fr.js?v=20261126-4',
  '/i18n/ar.js?v=20261126-4',
  '/i18n/bn.js?v=20261126-4',
  '/i18n/pt.js?v=20261126-4',
  '/i18n/ru.js?v=20261126-4',
  '/i18n/ur.js?v=20261126-4',
  '/favicon.svg',
  '/img/tabler-icons.svg',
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
  const data = event.data ? event.data.json() : {};
  event.waitUntil(self.registration.showNotification(data.title || 'SharedCart', { body: data.body || '', icon: '/favicon.svg', data: { url: data.url || '/index.html' } }));
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(clients.openWindow(event.notification.data?.url || '/index.html'));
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
    }).catch(() => caches.match(request).then(response => response || caches.match('/index.html'))));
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
