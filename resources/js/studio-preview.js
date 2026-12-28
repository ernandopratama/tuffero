// Halaman link preview Studio Video (5 Des 2026). Build CSP Alpine: semua logika di modul ini, atribut HTML hanya memanggil.
import Alpine from '@alpinejs/csp';
import { initZoom } from './store/zoom';

const MAX_PHOTO = 10 * 1024 * 1024;
const PHOTO_TYPES = ['image/jpeg', 'image/png'];
const dateFmt = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

const clock = (s) => {
    const t = Math.max(0, Math.floor(Number(s) || 0));
    return `${Math.floor(t / 60)}:${String(t % 60).padStart(2, '0')}`;
};

Alpine.data('studioPreview', () => {
    const data = JSON.parse(document.getElementById('sp-data')?.textContent || '{}');

    return {
        comments: [...(data.comments ?? [])].reverse(),
        max: data.max ?? 5,
        body: '',
        photo: null,
        photoUrl: '',
        photoName: '',
        pinned: false,
        now: 0,
        sending: false,
        sentNote: '',
        errors: {},
        full: false,

        get used() { return this.comments.length; },
        get left() { return Math.max(0, this.max - this.used); },
        get canComment() { return this.left > 0 && !this.full; },
        get pips() { return Array.from({ length: this.max }, (_, i) => ({ n: i, used: i < this.used })); },
        get quotaShort() { return `${this.left}/${this.max}`; },
        get quotaText() { return `${this.left} dari ${this.max} komentar tersisa`; },
        get countText() { return `${this.body.length}/1000`; },
        // Penanda detik mengikuti video sampai ditekan; setelah ditekan detiknya dikunci.
        get pinLabel() { return this.pinned ? `Di detik ${clock(this.pinAt)}` : `Tandai detik ${clock(this.now)}`; },
        pinAt: 0,

        tick() { this.now = this.$refs.video?.currentTime ?? 0; },
        togglePin() {
            this.tick();
            this.pinned = !this.pinned;
            if (this.pinned) this.pinAt = this.now;
        },
        seek(at) {
            const v = this.$refs.video;
            if (!v) return;
            v.currentTime = at;
            v.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            v.play().catch(() => {});
        },
        clock,
        seekLabel(c) { return `Putar video dari detik ${clock(c.at)}`; },
        metaText(c) {
            const when = c.created_at ? dateFmt.format(new Date(c.created_at)) : '';
            return [c.video_label, when].filter(Boolean).join(', ');
        },

        pick(e) { this.setPhoto(e.target.files?.[0]); e.target.value = ''; },
        // Tangkapan layar yang ditempel (Ctrl+V) di kolom komentar jadi lampiran.
        paste(e) {
            const file = [...(e.clipboardData?.files ?? [])].find((f) => f.type.startsWith('image/'));
            if (file) { e.preventDefault(); this.setPhoto(file); }
        },
        setPhoto(file) {
            if (!file) return;
            this.errors = { ...this.errors, photo: '' };
            if (!PHOTO_TYPES.includes(file.type)) { this.errors.photo = 'Gambar harus JPG atau PNG.'; return; }
            if (file.size > MAX_PHOTO) { this.errors.photo = 'Gambar maksimal 10 MB.'; return; }
            this.clearPhoto();
            this.photo = file;
            this.photoName = file.name || 'tangkapan-layar.png';
            this.photoUrl = URL.createObjectURL(file);
        },
        clearPhoto() {
            if (this.photoUrl) URL.revokeObjectURL(this.photoUrl);
            this.photo = null;
            this.photoUrl = '';
            this.photoName = '';
        },

        async submit() {
            if (this.sending) return;
            this.errors = {};
            this.sentNote = '';
            if (this.body.trim().length < 2) { this.errors.body = 'Tulis komentarnya dulu.'; return; }
            this.sending = true;
            const form = new FormData();
            form.append('body', this.body.trim());
            if (this.photo) form.append('photo', this.photo);
            if (this.pinned) form.append('at', String(this.pinAt));
            try {
                const res = await fetch(data.postUrl, {
                    method: 'POST',
                    body: form,
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                });
                const json = await res.json().catch(() => ({}));
                if (res.status === 201) {
                    this.comments = [json.comment, ...this.comments];
                    this.body = '';
                    this.pinned = false;
                    this.clearPhoto();
                    this.sentNote = this.left ? `Komentar terkirim. Sisa ${this.left} komentar.` : 'Komentar terkirim. Itu komentar terakhir untuk link ini.';
                    return;
                }
                const errs = json.errors ?? {};
                if (res.status === 422) {
                    this.errors = { body: errs.body?.[0] ?? '', photo: errs.photo?.[0] ?? errs.image?.[0] ?? '', form: errs.at?.[0] ?? '' };
                    // Kuota habis di server (dikirim dari tab lain): kunci form di sini juga.
                    if (/kuota/i.test(this.errors.body)) this.full = true;
                } else if (res.status === 419) {
                    this.errors = { form: 'Halaman terlalu lama terbuka. Muat ulang halaman, lalu kirim lagi.' };
                } else if (res.status === 429) {
                    this.errors = { form: 'Terlalu banyak kiriman. Tunggu satu menit, lalu coba lagi.' };
                } else if (res.status === 404) {
                    this.errors = { form: 'Link ini sudah tidak berlaku. Minta link baru ke pengirimnya.' };
                } else {
                    this.errors = { form: 'Komentar belum terkirim. Periksa koneksi, lalu coba lagi.' };
                }
            } catch {
                this.errors = { form: 'Komentar belum terkirim. Periksa koneksi, lalu coba lagi.' };
            } finally {
                this.sending = false;
            }
        },
    };
});

Alpine.start();
initZoom({ title: 'Gambar', prev: 'Gambar sebelumnya', next: 'Gambar berikutnya', count: '{n} dari {total}', close: 'Tutup', failed: 'Gambar tidak bisa ditampilkan.' });
