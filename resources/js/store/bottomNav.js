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
        if (!open) this.outArmed = false;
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
    // Geser pegangan ke bawah untuk menutup: jarak > 80 px atau sentakan cepat (> 0,11 px/ms).
    // Ke atas diberi redaman agar tidak terasa membentur dinding.
    drag: null,
    dragStart(e) {
        if (!this.open || this.drag) return;
        // Tangkap pointer agar geser tetap jalan walau jari keluar dari pegangan; gagal tangkap tidak menghentikan geser.
        try { e.currentTarget.setPointerCapture(e.pointerId); } catch { /* pointer sudah dilepas */ }
        this.drag = { id: e.pointerId, from: e.clientY, at: performance.now(), dy: 0 };
        this.$refs.panel.style.transition = 'none';
    },
    dragMove(e) {
        if (!this.drag || e.pointerId !== this.drag.id) return;
        const dy = e.clientY - this.drag.from;
        this.drag.dy = dy;
        this.$refs.panel.style.transform = `translateY(${dy > 0 ? dy : -Math.sqrt(-dy) * 2}px)`;
    },
    dragEnd(e) {
        if (!this.drag || e.pointerId !== this.drag.id) return;
        const { dy, at } = this.drag;
        this.drag = null;
        const panel = this.$refs.panel;
        panel.style.transition = '';
        panel.style.transform = '';
        if (dy > 80 || dy / (performance.now() - at) > 0.11) this.close(true);
    },
    openChat() {
        this.set(false);
        document.querySelector('.cs-launcher')?.click();
    },
    // Tombol Keluar: di layar sentuh ketuk pertama hanya membuka label (3 detik), ketuk kedua keluar.
    // Mouse dan keyboard (e.detail === 0) langsung keluar, karena label sudah terbuka lewat hover/fokus.
    outArmed: false,
    outTimer: null,
    signOutTap(e) {
        clearTimeout(this.outTimer);
        if (this.outArmed || e.detail === 0 || window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
            this.outArmed = false;
            this.signOut();
            return;
        }
        this.outArmed = true;
        this.outTimer = setTimeout(() => { this.outArmed = false; }, 3000);
    },
    async signOut() {
        this.signOutFailed = false;
        this.signOutFailed = !(await requestSignOut());
    },
});
