import api from './api';

// Form ulasan produk (bintang, teks, maksimal 3 foto), dipakai halaman pesanan dan Penilaian Saya lewat mix().
// Halaman pemakai menyediakan words.review, reviewTarget(key) => { ref, sku, headers } dan reviewSaved(key). Kunci form
// bawaan = SKU (halaman satu pesanan); Penilaian Saya menimpa formKey karena SKU yang sama bisa ada di beberapa pesanan.
// Pemeriksaan di browser hanya untuk pesan cepat; server tetap memeriksa isi berkas, ukuran, dan jumlah foto.
const MAX_PHOTOS = 3;
const MAX_BYTES = 5 * 1024 * 1024;
const TYPES = ['image/jpeg', 'image/png'];
const MAX_SIDE = 2048;

// Perkecil foto ke sisi terpanjang 2048 px sebagai JPEG; bila gagal (browser lama, gambar rusak) berkas asli dikembalikan.
export async function shrinkPhoto(file) {
    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.85));
        return blob ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        return file;
    }
}

export const reviewForm = () => ({
    drafts: {},
    reviewBusy: '',
    photoMenu: '',
    reviewError: '',
    reviewErrorSku: '',
    formKey(item) { return item.sku; },
    // Bintang otomatis yang belum dikonfirmasi (auto_rating) mengisi form; isian pelanggan yang sedang berjalan tidak ditimpa.
    prefillAuto(items) {
        items.filter((item) => item.auto_rating && !this.drafts[this.formKey(item)]).forEach((item) => this.setDraft(this.formKey(item), { rating: item.auto_rating }));
    },
    rateOf(sku) { return this.drafts[sku]?.rating || 0; },
    bodyOf(sku) { return this.drafts[sku]?.body || ''; },
    photosOf(sku) { return this.drafts[sku]?.photos || []; },
    photoMenuOpen(sku) { return this.photoMenu === sku; },
    togglePhotoMenu(sku) { this.photoMenu = this.photoMenu === sku ? '' : sku; },
    // Tiap form hanya menutup menunya sendiri: @click.outside form lain ikut terpicu saat tombol form ini diketuk.
    closePhotoMenu(sku) { if (this.photoMenu === sku) this.photoMenu = ''; },
    canAddPhoto(sku) { return this.photosOf(sku).length < MAX_PHOTOS; },
    photoCountText(sku) { return this.words.review.photoCount.replace(':n', this.photosOf(sku).length).replace(':max', MAX_PHOTOS); },
    starOn(sku, n) { return n <= this.rateOf(sku); },
    rateIs(sku, n) { return this.rateOf(sku) === n; },
    starName(sku) { return `rv-rate-${String(sku).replace(/[^\w-]/g, '_')}`; },
    starId(sku, n) { return `${this.starName(sku)}-${n}`; },
    starLabel(n) { return this.words.review.star.replace(':n', n); },
    errorFor(sku) { return this.reviewErrorSku === sku ? this.reviewError : ''; },
    setDraft(sku, patch) { this.drafts = { ...this.drafts, [sku]: { ...this.drafts[sku], ...patch } }; },
    fail(sku, message) { this.reviewErrorSku = sku; this.reviewError = message; },
    setRate(sku, n) { this.setDraft(sku, { rating: n }); this.fail('', ''); },
    setBody(sku, event) { this.setDraft(sku, { body: event.target.value }); },
    async addPhotos(sku, event) {
        const picked = Array.from(event.target.files || []);
        event.target.value = '';
        this.closePhotoMenu(sku);
        this.fail('', '');
        const photos = [...this.photosOf(sku)];
        for (let file of picked) {
            if (photos.length >= MAX_PHOTOS) { this.fail(sku, this.words.review.photoMax); break; }
            if (!TYPES.includes(file.type)) { this.fail(sku, this.words.review.photoType); continue; }
            // Foto kamera HP sering di atas 5 MB: kecilkan dulu di browser, baru tolak bila tetap terlalu besar.
            if (file.size > MAX_BYTES) file = await shrinkPhoto(file);
            if (file.size > MAX_BYTES) { this.fail(sku, this.words.review.photoSize); continue; }
            photos.push({ file, url: URL.createObjectURL(file) });
        }
        this.setDraft(sku, { photos });
    },
    removePhoto(sku, index) {
        const photos = [...this.photosOf(sku)];
        const [gone] = photos.splice(index, 1);
        if (gone) URL.revokeObjectURL(gone.url);
        this.setDraft(sku, { photos });
    },
    async sendReview(sku) {
        if (!this.rateOf(sku)) { this.fail(sku, this.words.review.pick); return; }
        this.reviewBusy = sku;
        this.fail('', '');
        try {
            if (await this.postReview(sku)) await this.reviewSaved(sku);
        } finally {
            this.reviewBusy = '';
        }
    },
    // Satu tombol untuk semua barang yang belum dinilai dalam satu pesanan. Barang tanpa bintang dilewati;
    // dikirim berurutan (satu ulasan per permintaan, sama seperti tombol per barang) dan berhenti di galat pertama.
    async sendAllReviews(items = this.reviewItems, busy = 'all') {
        const keys = items.filter((item) => !item.review).map((item) => this.formKey(item));
        const rated = keys.filter((key) => this.rateOf(key));
        if (!rated.length) { this.fail(keys[0] || '', this.words.review.pick); return; }
        this.reviewBusy = busy;
        this.fail('', '');
        let sent = 0;
        try {
            for (const key of rated) {
                if (!(await this.postReview(key))) break;
                sent++;
            }
            if (sent) await this.reviewSaved(rated[0]);
        } finally {
            this.reviewBusy = '';
        }
    },
    async postReview(sku) {
        const target = this.reviewTarget(sku);
        const form = new FormData();
        form.append('sku', target.sku);
        form.append('rating', String(this.rateOf(sku)));
        form.append('body', this.bodyOf(sku));
        this.photosOf(sku).forEach((photo) => form.append('photos[]', photo.file));
        try {
            await api.post(`/orders/${target.ref}/reviews`, form, target.headers);
            this.photosOf(sku).forEach((photo) => URL.revokeObjectURL(photo.url));
            this.setDraft(sku, { photos: [] });
            return true;
        } catch (e) {
            const status = e.response?.status;
            const photoError = Object.keys(e.response?.data?.errors || {}).some((key) => key.startsWith('photos') || key === 'image');
            this.fail(sku, status === 429 ? this.words.review.tooMany : status === 413 ? this.words.review.photoSize : photoError ? this.words.review.photoInvalid : this.words.review.failed);
            return false;
        }
    },
});
