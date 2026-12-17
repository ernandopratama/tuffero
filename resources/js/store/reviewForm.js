import api from './api';

// Form ulasan produk (bintang, teks, maksimal 3 foto), dipakai halaman pesanan dan Penilaian Saya lewat mix().
// Halaman pemakai menyediakan words.review, reviewTarget(key) => { ref, sku, headers } dan reviewSaved(key). Kunci form
// bawaan = SKU (halaman satu pesanan); Penilaian Saya menimpa formKey karena SKU yang sama bisa ada di beberapa pesanan.
// Pemeriksaan di browser hanya untuk pesan cepat; server tetap memeriksa isi berkas, ukuran, dan jumlah foto.
const MAX_PHOTOS = 3;
const MAX_BYTES = 5 * 1024 * 1024;
const TYPES = ['image/jpeg', 'image/png'];

export const reviewForm = () => ({
    drafts: {},
    reviewBusy: '',
    reviewError: '',
    reviewErrorSku: '',
    formKey(item) { return item.sku; },
    rateOf(sku) { return this.drafts[sku]?.rating || 0; },
    bodyOf(sku) { return this.drafts[sku]?.body || ''; },
    photosOf(sku) { return this.drafts[sku]?.photos || []; },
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
    addPhotos(sku, event) {
        const picked = Array.from(event.target.files || []);
        event.target.value = '';
        this.fail('', '');
        const photos = [...this.photosOf(sku)];
        for (const file of picked) {
            if (photos.length >= MAX_PHOTOS) { this.fail(sku, this.words.review.photoMax); break; }
            if (!TYPES.includes(file.type)) { this.fail(sku, this.words.review.photoType); continue; }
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
        const target = this.reviewTarget(sku);
        const form = new FormData();
        form.append('sku', target.sku);
        form.append('rating', String(this.rateOf(sku)));
        form.append('body', this.bodyOf(sku));
        this.photosOf(sku).forEach((photo) => form.append('photos[]', photo.file));
        this.reviewBusy = sku;
        this.fail('', '');
        try {
            await api.post(`/orders/${target.ref}/reviews`, form, target.headers);
            this.photosOf(sku).forEach((photo) => URL.revokeObjectURL(photo.url));
            this.setDraft(sku, { photos: [] });
            await this.reviewSaved(sku);
        } catch (e) {
            const status = e.response?.status;
            const photoError = Object.keys(e.response?.data?.errors || {}).some((key) => key.startsWith('photos') || key === 'image');
            this.fail(sku, status === 429 ? this.words.review.tooMany : status === 413 ? this.words.review.photoSize : photoError ? this.words.review.photoInvalid : this.words.review.failed);
        } finally {
            this.reviewBusy = '';
        }
    },
});
