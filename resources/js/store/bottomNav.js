import { requestSignOut } from './header';

// Navbar bawah smartphone. Tab "Menu cepat" membuka panel bottom sheet; latar halaman dibuat inert dan tidak bisa digulir selama terbuka.
export default () => ({
    open: false,
    signOutFailed: false,

    init() {
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && this.open) this.close(true); });
        window.matchMedia('(min-width: 768px)').addEventListener('change', (e) => { if (e.matches) this.set(false); });
        // Kembali lewat tombol Back (bfcache): halaman dipulihkan apa adanya, jadi menu ditutup.
        window.addEventListener('pageshow', (e) => { if (e.persisted) { this.set(false); this.leaving = false; } });
    },

    leaving: false,
    // Tautan navbar bawah: tautan ke halaman yang sedang dibuka tidak memuat ulang halaman, dan tekan kedua selama
    // halaman sedang berpindah diabaikan. Klik dengan tombol pengubah (tab baru) dibiarkan.
    go(e) {
        if (e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const to = new URL(e.currentTarget.href, location.href);
        if (this.leaving || (to.pathname === location.pathname && to.search === location.search)) {
            e.preventDefault();
            this.set(false);
            return;
        }
        this.leaving = true;
        // Navigasi dibatalkan (mis. koneksi putus): tautan bisa ditekan lagi.
        setTimeout(() => { this.leaving = false; }, 8000);
    },

    set(open) {
        this.open = open;
        document.documentElement.classList.toggle('tf-menu-open', open);
        document.querySelectorAll('.tf > header, .tf > main, .tf > footer').forEach((el) => { el.inert = open; });
    },
    // Fokus ke panel, bukan ke kolom cari, agar keyboard HP tidak langsung muncul.
    toggle() {
        this.set(!this.open);
        if (this.open) this.$nextTick(() => this.$refs.panel.focus({ preventScroll: true }));
    },
    close(refocus = false) {
        this.set(false);
        if (refocus === true) this.$refs.fab.focus();
    },
    openChat() {
        this.set(false);
        document.querySelector('.cs-launcher')?.click();
    },
    async signOut() {
        this.signOutFailed = false;
        this.signOutFailed = !(await requestSignOut());
    },
});
