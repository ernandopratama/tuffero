import { defineStore } from 'pinia';
import api from '../utils/api';
import { disablePushOnLogout } from '../utils/webPush';

// Header, guard rute, dan checkout bisa bertanya bersamaan; cukup satu request.
let userRequest = null;
// Ada sesi atau tidak (meta dari admin.blade.php, lalu diperbarui setiap setUser). Tanpa sesi, /auth/user pasti 401, jadi tidak ditanyakan.
let sessionHint = typeof document === 'undefined' || document.querySelector('meta[name="tf-session"]') !== null;

export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        isAuthenticated: false,
    }),
    getters: {
        activeRole: (state) => state.user?.role || state.user?.roles?.[0] || null,
        permissions: (state) => state.user?.permissions || [],
        can: (state) => (permission) => state.user?.permissions?.includes(permission) === true,
        hasRole: (state) => (role) => {
            const roles = state.user?.roles || (state.user?.role ? [state.user.role] : []);
            return roles.includes(role);
        },
    },
    actions: {
        setUser(user) {
            this.user = user
                ? {
                    ...user,
                    roles: user.roles || (user.role ? [user.role] : []),
                    permissions: user.permissions || [],
                }
                : null;
            this.isAuthenticated = this.user !== null;
            sessionHint = this.isAuthenticated;
        },

        async login(credentials) {
            // Get CSRF cookie first for Sanctum SPA auth (must use same origin with credentials)
            await api.get('/sanctum/csrf-cookie', { baseURL: '/' });

            const { data } = await api.post('/auth/login', credentials);

            if (data.data.user) {
                this.setUser(data.data.user);
            }

            // null = login selesai; 'setup' atau 'challenge' = masih butuh langkah MFA.
            return data.data.mfa || null;
        },

        async startMfaSetup() {
            const { data } = await api.post('/auth/mfa/setup');
            return data.data;
        },

        async confirmMfa(code) {
            const { data } = await api.post('/auth/mfa/confirm', { code });
            this.setUser(data.data.user);
            return data.data.recovery_codes;
        },

        async sendMfaEmail() {
            await api.post('/auth/mfa/email');
        },

        async verifyMfa(payload) {
            const { data } = await api.post('/auth/mfa/verify', payload);
            this.setUser(data.data.user);
        },

        // D-285: sesi ditukar di server, jadi halaman dimuat ulang supaya tidak ada data akun sebelumnya yang tersisa.
        async impersonate(userId) {
            await api.post(`/admin/users/${userId}/impersonate`, {}, { toast: false });
            window.location.assign('/admin');
        },

        async stopImpersonating() {
            await api.post('/auth/impersonate/stop', {}, { toast: false });
            window.location.assign('/admin/pengguna');
        },

        async logout() {
            // D-202: hentikan notifikasi HP akun ini di perangkat ini, selagi sesi masih ada.
            await disablePushOnLogout();
            await api.post('/auth/logout');
            this.user = null;
            this.isAuthenticated = false;
        },

        fetchUser() {
            userRequest ??= this.loadUser().finally(() => { userRequest = null; });
            return userRequest;
        },

        async loadUser() {
            if (!sessionHint) {
                this.setUser(null);
                return false;
            }
            try {
                const response = await api.get('/auth/user');
                if (response.data.success) {
                    this.setUser(response.data.data.user);
                    return true;
                }
            } catch (error) {
                this.setUser(null);
            }

            return false;
        },
    },
});
