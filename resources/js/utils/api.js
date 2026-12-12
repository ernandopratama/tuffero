import axios from 'axios';
import router from '../router';
import { toast } from '../composables/useToast';

const api = axios.create({
    baseURL: '/api/v1',
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'Accept': 'application/json',
        // D-207: dashboard memakai sesi dan cookie CSRF sendiri, terpisah dari toko.
        'X-Tuffero-Area': 'admin',
    },
    xsrfCookieName: 'XSRF-TOKEN-ADMIN',
    withCredentials: true, // Required for Sanctum cookie-based auth
});

// Aksi yang tidak menampilkan toast: bukan "simpan" bagi pengguna (tandai baca, usulan terjemahan, catatan, login).
const SILENT = [/^\/auth\//, /^\/admin\/notifications/, /\/translate$/, /\/comments$/];
const WRITES = ['post', 'put', 'patch', 'delete'];

// Toast sukses untuk setiap penulisan admin yang berhasil. Per permintaan: { toast: false } mematikan, { toast: 'teks' } mengganti pesan.
function notifySuccess(response) {
    const { method, url, toast: custom } = response.config;
    if (custom === false || !WRITES.includes(method) || !url.startsWith('/admin/')) return;
    if (!custom && SILENT.some((pattern) => pattern.test(url))) return;
    toast.success(custom || (method === 'delete' ? 'Data dihapus.' : 'Perubahan tersimpan.'));
}

let lastPermissionSync = 0;

// Response Interceptor
api.interceptors.response.use(
    (response) => {
        // D-186: 202 = perubahan ditahan menunggu persetujuan. Ditolak sebagai galat supaya halaman tidak memperlakukannya
        // sebagai tersimpan (data lama tetap tampil); pesannya tampil sebagai toast info dan di galat halaman.
        if (response.status === 202 && response.data?.data?.approval_pending) {
            toast.info(response.data.message);
            const pending = new Error(response.data.message);
            pending.response = response;
            pending.approvalPending = true;
            return Promise.reject(pending);
        }
        notifySuccess(response);
        return response;
    },
    (error) => {
        // Handle 401 Unauthorized globally
        // /auth/user dipanggil penjaga rute untuk memeriksa sesi; penjaga itu yang memutuskan arah. Mengalihkan di sini membuat perulangan tanpa henti.
        if (error.response && error.response.status === 401 && error.config?.url !== '/auth/user' && router.currentRoute.value.meta.requiresAuth) {
            // D-205: keluar otomatis karena batas login role; halaman masuk menjelaskan alasannya.
            const session = error.response.data?.errors?.session?.[0];
            // Kosongkan akun dulu: bila masih terisi, penjaga rute guestOnly membelokkan halaman masuk ke Ringkasan.
            import('../stores/auth').then(({ useAuthStore }) => {
                useAuthStore().setUser(null);
                router.push({ name: 'Login', query: session ? { sesi: session } : {} });
            });
        }
        // 403 di admin bisa berarti izin baru saja diubah Super Admin (D-129): muat ulang izin supaya menu ikut menyesuaikan. Paling sering tiap 30 detik.
        if (error.response?.status === 403 && error.config?.url?.startsWith('/admin/') && Date.now() - lastPermissionSync > 30000) {
            lastPermissionSync = Date.now();
            import('../stores/auth').then(({ useAuthStore }) => useAuthStore().loadUser());
        }
        return Promise.reject(error);
    }
);

export default api;
