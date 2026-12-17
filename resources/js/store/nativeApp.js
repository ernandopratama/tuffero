// Jembatan aplikasi toko Android dan iPhone tahap A (D-224). Kode ini berjalan di halaman toko biasa dan hanya aktif bila
// halaman dimuat di dalam aplikasi Capacitor (window.Capacitor disuntikkan aplikasi). Plugin native dipanggil lewat
// window.Capacitor.Plugins, jadi toko tidak memuat paket Capacitor apa pun.
import api from './api';

const INSTALLATION_KEY = 'tf-app-installation';
// Path yang boleh dibuka dari notifikasi atau tautan langsung (sama dengan AppPushService::PATHS dan AppLinksController::PATHS).
const OPENABLE = /^\/(?:$|produk|kategori\/|promo|voucher|keranjang|checkout|pesanan\/|cek-pesanan|akun|masuk|daftar)/;

const cap = () => window.Capacitor;
const plugin = (name) => cap()?.Plugins?.[name];

export const inApp = () => Boolean(cap()?.isNativePlatform?.());
export const appPlatform = () => (inApp() ? cap().getPlatform() : 'web');

export const installationId = () => {
    let id = localStorage.getItem(INSTALLATION_KEY);
    if (!id) {
        id = crypto.randomUUID();
        localStorage.setItem(INSTALLATION_KEY, id);
    }
    return id;
};

// Header untuk /auth/logout: server menghapus token push HP ini dari akun yang keluar.
export const logoutHeaders = () => (inApp() ? { 'X-Tuffero-Installation': installationId() } : {});

// Hanya path toko dari daftar izin; URL lain (host lain, //host, javascript:) diabaikan.
const safePath = (value) => {
    try {
        const url = new URL(String(value ?? ''), window.location.origin);
        if (url.origin !== window.location.origin || !OPENABLE.test(url.pathname)) return null;
        return url.pathname + url.search;
    } catch {
        return null;
    }
};

const open = (value) => {
    const path = safePath(value);
    if (path && path !== window.location.pathname + window.location.search) window.location.assign(path);
};

let config = {};

// Masuk dengan Google atau Apple lewat SDK di HP. Google menolak OAuth di WebView, jadi tidak lewat /auth/google.
export const nativeSignIn = async (provider) => {
    const login = plugin('SocialLogin');
    if (!login) throw new Error('unavailable');
    await login.initialize(provider === 'google'
        ? { google: { webClientId: config.googleWeb, iOSClientId: config.googleIos, iOSServerClientId: config.googleWeb, mode: 'online' } }
        : { apple: { clientId: 'com.tuffero.app' } });

    const { data } = await api.post('/auth/app/nonce');
    const nonce = data.data.nonce;
    const res = await login.login({ provider, options: provider === 'google' ? { nonce } : { scopes: ['email', 'name'], nonce } });
    const result = res?.result ?? {};
    if (!result.idToken) throw new Error('cancelled');

    const name = [result.profile?.givenName, result.profile?.familyName].filter(Boolean).join(' ');
    const body = provider === 'google'
        ? { id_token: result.idToken }
        : { id_token: result.idToken, authorization_code: result.authorizationCode ?? null, name: name || null };
    const { data: done } = await api.post(`/auth/app/${provider}`, body);
    window.location.assign(done.data?.redirect || '/');
};

const messaging = () => plugin('FirebaseMessaging');

// Kirim Firebase Installation ID (FID) ke server sebagai `token`. Dipanggil tiap aplikasi dibuka (member, izin sudah diberikan),
// jadi FID yang berganti ikut terbarui.
const registerToken = async (token, extra = {}) => {
    if (!token) return null;
    const { data } = await api.put('/app/devices', {
        installation_id: installationId(),
        platform: appPlatform(),
        token,
        app_version: navigator.userAgent.match(/TufferoApp\/([\w.+-]+)/)?.[1] ?? null,
        locale: config.locale === 'en' ? 'en' : 'id',
        ...extra,
    });
    return data.data;
};

export const pushPermission = async () => (await messaging()?.checkPermissions())?.receive ?? 'denied';

// FCM memakai FID (getToken usang dan ditolak setelah FID aktif di AndroidManifest/Info.plist). FID datang lewat event
// `registered` setelah register(), bukan sebagai nilai balik.
const registerFid = async (fm) => {
    let resolve;
    const fid = new Promise((r) => { resolve = r; });
    const handle = await fm.addListener('registered', (event) => resolve(event?.installationId));
    try {
        await fm.register();
        return await Promise.race([fid, new Promise((_, reject) => setTimeout(() => reject(new Error('FID timeout')), 15000))]);
    } finally {
        handle.remove();
    }
};

// Minta izin (dialog sistem) lalu daftarkan token. Android 13+ dan iOS menampilkan dialog sekali; setelah ditolak hanya lewat Pengaturan.
export const enablePush = async (extra = {}) => {
    const fm = messaging();
    if (!fm) return { state: 'failed' };
    let state = (await fm.checkPermissions()).receive;
    if (state === 'prompt' || state === 'prompt-with-rationale') state = (await fm.requestPermissions()).receive;
    if (state !== 'granted') return { state: 'denied' };
    if (appPlatform() === 'android') {
        await fm.createChannel({ id: 'orders', name: config.locale === 'en' ? 'Orders' : 'Pesanan', importance: 4 }).catch(() => {});
    }
    const saved = await registerToken(await registerFid(fm), extra);
    // Tanpa FID atau tanpa jawaban server, HP belum terdaftar: jangan tampilkan "aktif".
    if (!saved) return { state: 'failed' };
    return { state: 'granted', promo: saved.promo_opt_in ?? false };
};

// Kartu Notifikasi di /akun (hanya di aplikasi).
export const appPush = () => ({
    state: 'loading',
    promo: false,
    busy: false,

    async init() {
        if (!inApp()) { this.state = 'failed'; return; }
        const permission = await pushPermission().catch(() => 'denied');
        if (permission === 'granted') {
            const res = await enablePush().catch(() => ({ state: 'failed' }));
            this.state = res.state === 'granted' ? 'on' : res.state;
            this.promo = Boolean(res.promo);
        } else {
            this.state = permission === 'denied' ? 'denied' : 'off';
        }
    },

    async enable() {
        this.busy = true;
        const res = await enablePush().catch(() => ({ state: 'failed' }));
        this.state = res.state === 'granted' ? 'on' : res.state;
        this.promo = Boolean(res.promo);
        this.busy = false;
    },

    async togglePromo() {
        this.busy = true;
        const want = !this.promo;
        const res = await enablePush({ promo_opt_in: want }).catch(() => ({ state: 'failed' }));
        if (res.state === 'granted') this.promo = Boolean(res.promo);
        this.busy = false;
    },
});

export const initNativeApp = (appConfig) => {
    if (!inApp()) return;
    config = appConfig ?? {};
    const app = plugin('App');

    // Tombol kembali Android: halaman sebelumnya, atau keluar dari aplikasi di halaman pertama.
    app?.addListener('backButton', ({ canGoBack }) => (canGoBack ? window.history.back() : app.exitApp()));

    // Tautan langsung saat aplikasi sudah berjalan, dan sekali saat dibuka lewat tautan (aplikasi tertutup).
    app?.addListener('appUrlOpen', ({ url }) => open(url));
    if (!sessionStorage.getItem('tf-app-launch')) {
        sessionStorage.setItem('tf-app-launch', '1');
        app?.getLaunchUrl?.().then((res) => res?.url && open(res.url)).catch(() => {});
    }

    const fm = messaging();
    if (!fm) return;
    // Notifikasi diketuk: buka path dari server (sudah dibatasi daftar izin di server dan di sini).
    fm.addListener('notificationActionPerformed', (event) => open(event?.notification?.data?.path));
    if (!config.customer) return;
    // Member yang sudah mengizinkan notifikasi: FID didaftarkan ulang tiap aplikasi dibuka (bisa berganti atau pindah akun).
    pushPermission().then((p) => p === 'granted' && enablePush()).catch(() => {});
};
