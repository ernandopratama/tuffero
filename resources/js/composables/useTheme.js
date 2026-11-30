// Tema admin (D-171): tanpa pilihan tersimpan mengikuti perangkat. Gelap hanya untuk halaman /admin;
// /login, Lupa kata sandi, dan halaman cetak selalu terang. Logika yang sama ada di skrip <head> admin.blade.php (cegah kedip).
import { computed, ref, watch } from 'vue';

const KEY = 'tf_admin_theme';
const PRINT_PAGES = /^\/admin\/(label|label-massal|daftar-ambil)(\/|$)/;

const read = () => {
    try {
        const value = localStorage.getItem(KEY);
        return value === 'dark' || value === 'light' ? value : null;
    } catch {
        return null;
    }
};

const media = window.matchMedia('(prefers-color-scheme: dark)');
const systemDark = ref(media.matches);
media.addEventListener('change', (e) => { systemDark.value = e.matches; });

const choice = ref(read());
const path = ref(window.location.pathname);
const isDark = computed(() => (choice.value ? choice.value === 'dark' : systemDark.value));

function apply() {
    const dark = isDark.value && /^\/admin(\/|$)/.test(path.value) && !PRINT_PAGES.test(path.value);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
}
watch([isDark, path], apply, { immediate: true });

function setChoice(value) {
    choice.value = value;
    try {
        if (value) localStorage.setItem(KEY, value);
        else localStorage.removeItem(KEY);
    } catch { /* penyimpanan tidak tersedia: pilihan hanya berlaku selama halaman terbuka */ }
}

export const bindTheme = (router) => router.afterEach((to) => { path.value = to.path; });

export function useTheme() {
    return {
        isDark,
        followsDevice: computed(() => choice.value === null),
        setDark: (dark) => setChoice(dark ? 'dark' : 'light'),
        followDevice: () => setChoice(null),
    };
}
