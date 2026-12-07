// Web Push aplikasi Tuffero Admin (D-202). Service worker /admin/sw.js hanya menangani push, tanpa cache.
import api from './api';

const SW_URL = '/admin/sw.js';
const SCOPE = '/admin/';

const ios = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
const standalone = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;

export const pushSupported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

/** iPhone/iPad hanya mendukung push di aplikasi yang sudah dipasang ke Layar Utama (iOS 16.4 ke atas). */
export const needsIosInstall = () => ios() && !standalone();

function keyBytes(base64) {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
}

async function registration() {
    return (await navigator.serviceWorker.getRegistration(SCOPE)) || null;
}

export async function currentSubscription() {
    if (!pushSupported()) return null;
    const reg = await registration();
    return reg ? reg.pushManager.getSubscription() : null;
}

/** Minta izin (harus dari klik pengguna), daftarkan service worker, lalu simpan langganan ke server. */
export async function enablePush(publicKey) {
    const permission = await Notification.requestPermission();
    if (permission !== 'granted') return permission;

    const reg = await navigator.serviceWorker.register(SW_URL, { scope: SCOPE });
    await navigator.serviceWorker.ready;
    let subscription = await reg.pushManager.getSubscription();
    // Kunci VAPID server berganti: langganan lama tidak berlaku lagi.
    if (subscription && subscription.options?.applicationServerKey) {
        const current = new Uint8Array(subscription.options.applicationServerKey);
        const wanted = keyBytes(publicKey);
        if (current.length !== wanted.length || current.some((b, i) => b !== wanted[i])) {
            await subscription.unsubscribe();
            subscription = null;
        }
    }
    subscription ||= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(publicKey) });
    await api.post('/admin/push/subscriptions', subscription.toJSON(), { toast: false });
    return 'granted';
}

export async function disablePush() {
    const subscription = await currentSubscription();
    if (!subscription) return;
    await api.delete('/admin/push/subscriptions', { data: { endpoint: subscription.endpoint }, toast: false });
    await subscription.unsubscribe();
}

/** Saat keluar: HP bisa dipakai staf lain, jadi notifikasi akun ini berhenti di perangkat ini. Gagal tidak menghalangi keluar. */
export async function disablePushOnLogout() {
    try {
        await disablePush();
    } catch {
        // Abaikan: server tetap tidak mengirim ke akun nonaktif, dan langganan tak terpakai dibersihkan 90 hari.
    }
}
