/*
 * Service worker Tuffero Admin (D-202), disajikan di /admin/sw dengan scope /admin/.
 * Hanya untuk Web Push: tidak ada cache dan tidak ada mode offline (semangat D-144).
 * Isi push dari server: { title, body, notification_id?, tag? }. Tidak memuat data pelanggan.
 */

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = {};
    }

    event.waitUntil(self.registration.showNotification(data.title || 'Tuffero Admin', {
        body: data.body || 'Ada notifikasi baru.',
        icon: '/images/pwa/admin-192.png?v=2',
        // Android memakai badge sebagai topeng putih di bilah status: ikon berwarna penuh jadi kotak putih.
        badge: '/images/pwa/admin-badge-96.png?v=2',
        lang: 'id',
        tag: data.tag || undefined,
        renotify: Boolean(data.tag),
        data: { id: typeof data.notification_id === 'string' ? data.notification_id : null },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const id = event.notification.data?.id;
    // Hanya id notifikasi milik akun ini yang dibawa; halaman tujuan ditentukan SPA setelah id dibaca lewat API.
    const target = new URL(id && /^[0-9a-f-]{36}$/i.test(id) ? `/admin?notif=${id}` : '/admin', self.location.origin).href;

    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const admin = windows.find((client) => new URL(client.url).pathname.startsWith('/admin'));
        if (admin) {
            // Halaman /admin (tanpa garis miring) di luar scope, jadi navigate() tidak bisa dipakai; SPA yang berpindah halaman.
            admin.postMessage({ type: 'tf-open-notification', id: target.includes('notif=') ? id : null });
            return admin.focus();
        }
        return self.clients.openWindow(target);
    })());
});
