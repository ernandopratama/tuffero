import { copyText } from './copy';
import api from './api';
import { pageData } from './site';
import { shrinkPhoto } from './reviewForm';

const SHRINK_ABOVE = 5 * 1024 * 1024;

const rupiah = (n) => `Rp${Number(n).toLocaleString('id-ID')}`;
const fill = (text, values) => Object.entries(values).reduce((out, [key, value]) => out.replace(`{${key}}`, value), text);

// Form ajukan refund atau retur (D-031, D-246), tanpa akun: kepemilikan dibuktikan nomor pesanan dan email atau HP.
// Tiga langkah: cari pesanan, pilih barang dan masalah, lalu konfirmasi dengan tombol hubungi CS. Harga, jumlah, dan batas waktu
// dihitung ulang server; angka di layar hanya perkiraan. Foto dan video bukti diunggah
// satu per satu setelah pengajuan tersimpan (D-244), jadi unggahan yang gagal tidak menggagalkan pengajuan.
export const refundPage = () => ({
    words: {},
    locale: 'id-ID',
    step: 'verify',
    form: { order_number: '', contact: '' },
    order: null,
    lines: [],
    reason: '',
    // Penyelesaian yang diminta (D-246) dan pernyataan paham cara membungkus barang rusak yang dikirim balik.
    choice: '',
    packingAck: false,
    packingCheck: false,
    description: '',
    terms: false,
    busy: false,
    notFound: false,
    error: '',
    done: null,
    copied: false,
    key: null,
    // Kurir pengembalian (D-239). `quoteKey` mencatat barang dan masalah yang dihitung; bila berubah, tarif lama tidak dipakai lagi.
    quote: null,
    quoteKey: '',
    courier: '',
    quoteBusy: false,
    quoteError: '',
    // Bukti (D-244): { id, file, url (pratinjau foto), name, size, error, sent }.
    files: [],
    fileError: '',
    uploading: '',

    init() {
        this.words = pageData('tf-refund-data');
        this.locale = document.documentElement.lang === 'en' ? 'en-GB' : 'id-ID';
        // Dari tombol di halaman pesanan selesai: nomor pesanan di URL, hanya bila bentuknya wajar.
        const number = new URLSearchParams(window.location.search).get('order') ?? '';
        if (/^[A-Za-z0-9-]{1,20}$/.test(number)) this.form.order_number = number.toUpperCase();
        // Email titipan dari tombol itu: dipakai sekali, dan hanya untuk pesanan yang sama.
        try {
            const saved = JSON.parse(sessionStorage.getItem('tf-refund-contact'));
            sessionStorage.removeItem('tf-refund-contact');
            if (saved?.order === this.form.order_number) this.form.contact = saved.contact;
        } catch { /* penyimpanan diblokir: kontak diisi manual */ }
        // Pemilik sudah terbukti di halaman pesanan: langsung ke langkah 2. Bila gagal, langkah 1 tetap tampil dengan isian dan galatnya.
        if (this.form.order_number && this.form.contact) this.find();
        // HP: aturan singkat dilipat supaya form langsung terlihat; tablet dan desktop tetap terbuka.
        if (this.$refs.rules && window.matchMedia('(max-width: 767px)').matches) this.$refs.rules.open = false;
        // Ganti jenis masalah: pilihan penyelesaian dan pernyataan membungkus diulang; barang rusak yang dikirim balik membuka petunjuknya.
        this.$watch('reason', () => {
            this.choice = this.choiceOptions.length === 1 ? this.choiceOptions[0].value : '';
            this.packingAck = false;
            if (this.needsPacking) this.openPacking();
        });
    },

    stepClass(key) {
        const order = ['verify', 'form', 'done'];
        const now = order.indexOf(this.step);
        const at = order.indexOf(key);
        return at === now ? 'is-on' : at < now ? 'is-done' : '';
    },

    get orderLine() { return fill(this.words.orderLine, { n: this.order?.order_number ?? '' }); },
    get received() { return !!this.order?.received_at; },
    get windows() { return this.order?.windows; },
    // Retur produk utuh 3 hari kalender (D-097), jenis lain 7 hari (D-043).
    windowFor(reason) { return this.windows?.[reason === 'return_unopened' ? 'return' : 'claim']; },
    get windowOpen() { return !!this.windowFor(this.reason)?.open; },
    get deadlineText() {
        if (!this.windows || !this.reason) return '';
        const win = this.windowFor(this.reason);
        const date = new Date(win.closes_at).toLocaleString(this.locale, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });

        return fill(win.open ? this.words.windowOpen : this.words.windowClosed, { date });
    },
    get anyAvailable() { return this.lines.some((line) => line.available > 0); },
    get selected() { return this.lines.filter((line) => line.qty > 0); },
    // Nilai refund = yang dibayar untuk barang itu (setelah bagian potongan voucher), dibulatkan ke bawah seperti di server.
    get total() { return this.selected.reduce((sum, line) => sum + this.lineValue(line), 0); },
    get hasDiscount() { return !!this.order?.has_discount; },
    get needsReturn() { return !!this.order?.return_reasons?.includes(this.reason); },
    get returnKey() { return JSON.stringify([this.reason, this.selected.map((line) => [line.id, line.qty])]); },
    get quoted() { return !!this.quote && this.quoteKey === this.returnKey; },
    get quoteDisabled() { return this.quoteBusy || !this.selected.length || !this.windowOpen; },
    get rateOptions() {
        return (this.quoted ? this.quote.rates : []).map((rate) => ({ ...rate, key: `${rate.courier}:${rate.service}`, price: rupiah(rate.fee), note: rate.allowed ? '' : this.words.return.tooHigh }));
    },
    get noRates() { return this.quoted && !this.quote.rates.some((rate) => rate.allowed); },
    get rate() { return this.rateOptions.find((rate) => rate.key === this.courier && rate.allowed) ?? null; },
    // Retur produk utuh ditanggung pelanggan dan dipotong dari dana; jenis lain ditanggung Tuffero (D-270).
    get payerNote() { return this.reason === 'return_unopened' ? this.words.return.byCustomer : this.words.return.byStore; },
    get sendsBack() { return !!this.order?.send_back_reasons?.includes(this.reason); },
    // Bagian ongkir awal sebanding nilai barang (D-270), rumus yang sama dengan RefundService::shippingShare.
    get shippingBack() {
        const s = this.order?.shipping;
        if (!s || this.choice !== 'refund' || s.goods < 1) return 0;
        return Math.min(Math.floor((s.paid * Math.min(this.total, s.goods)) / s.goods), s.left);
    },
    get shippingBackText() { return rupiah(this.shippingBack); },
    get hasBreakdown() { return this.returnFee > 0 || this.shippingBack > 0; },
    get returnFee() { return this.needsReturn && this.rate && this.quote.payer === 'customer' ? this.rate.fee : 0; },
    get returnFeeText() { return `-${rupiah(this.returnFee)}`; },
    get itemsText() { return rupiah(this.total); },
    get totalText() { return rupiah(this.total + this.shippingBack - this.returnFee); },
    get descriptionCount() { return `${this.description.length}/1000`; },
    get canSubmit() {
        return !this.busy && this.selected.length > 0 && !!this.reason && !!this.choice && this.windowOpen && this.description.trim().length >= 10 && this.terms
            && this.files.length > 0 && (!this.needsReturn || !!this.rate) && (!this.needsPacking || this.packingAck);
    },
    get submitDisabled() { return !this.canSubmit; },
    get reasonOptions() {
        const allowed = this.order?.reasons ?? [];
        return Object.entries(this.words.reasons).filter(([value]) => allowed.includes(value)).map(([value, label]) => ({ value, label, closed: !!this.windows && !this.windowFor(value).open }));
    },
    // Kirim ulang berarti tukar ke produk yang benar untuk salah kirim, dan kirim kekurangannya untuk barang kurang.
    get choiceOptions() {
        const names = { ...this.words.choices, resend: this.reason === 'wrong_item' ? this.words.choices.exchange : this.reason === 'missing_item' ? this.words.choices.missing : this.words.choices.resend };
        return (this.order?.choices?.[this.reason] ?? []).map((value) => ({ value, label: names[value] }));
    },
    get needsPacking() { return this.needsReturn && !!this.order?.packing_reasons?.includes(this.reason); },

    openPacking() { this.packingCheck = this.packingAck; this.$nextTick(() => this.$refs.packingDialog?.showModal()); },
    closePacking() { this.$refs.packingDialog.close(); },
    packingBackdrop(event) { if (event.target === this.$refs.packingDialog) this.closePacking(); },
    confirmPacking() {
        if (!this.packingCheck) return;
        this.packingAck = true;
        this.closePacking();
    },
    // Ditutup tanpa menyetujui petunjuk: jenis masalah dikosongkan supaya pelanggan memilih lagi dengan sadar.
    packingClosed() { if (!this.packingAck) this.reason = ''; },

    availableText(line) { return line.available > 0 ? fill(this.words.available, { n: line.available, m: line.ordered }) : this.words.unavailable; },
    unitText(line) { return rupiah(line.unit_price); },
    lineValue(line) { return Math.max(1, Math.floor((line.paid_total * line.qty) / line.ordered)); },
    toggle(line) { line.qty = line.qty > 0 ? 0 : 1; },
    // Tombol kurang berhenti di 1; membatalkan barang lewat kotak centangnya.
    dec(line) { if (line.qty > 1) line.qty -= 1; },
    inc(line) { if (line.qty < line.available) line.qty += 1; },

    get canAddFile() { return this.files.length < this.words.evidence.max; },
    get sentCount() { return this.files.filter((item) => item.sent).length; },
    get unsent() { return this.files.filter((item) => !item.sent); },
    get hasUnsent() { return this.unsent.length > 0; },
    get unsentText() { return fill(this.words.evidence.unsent, { n: this.unsent.length }); },
    get fileCount() { return fill(this.words.evidence.count, { n: this.files.length, max: this.words.evidence.max }); },
    get doneText() { return this.sentCount && !this.hasUnsent ? fill(this.words.evidence.done, { n: this.sentCount }) : this.words.doneText; },
    get submitText() { return this.uploading || (this.busy ? this.words.evidence.sending : this.words.submit); },
    removeLabel(item) { return fill(this.words.evidence.remove, { name: item.name }); },

    // Pemeriksaan di browser hanya untuk pesan cepat; server memeriksa isi, ukuran, dan jumlah berkas lagi.
    async addFiles(event) {
        const picked = Array.from(event.target.files || []);
        event.target.value = '';
        this.fileError = '';
        for (let file of picked) {
            if (!this.canAddFile) { this.fileError = this.words.evidence.errors.evidence_max; break; }
            const photo = ['image/jpeg', 'image/png'].includes(file.type);
            if (!photo && !['video/mp4', 'video/quicktime'].includes(file.type)) { this.fileError = this.words.evidence.errors.evidence_type; continue; }
            if (photo && file.size > SHRINK_ABOVE) file = await shrinkPhoto(file);
            if (file.size > this.words.evidence.maxBytes) { this.fileError = this.words.evidence.errors.evidence_size; continue; }
            this.files.push({ id: crypto.randomUUID(), file, url: photo ? URL.createObjectURL(file) : '', name: file.name, size: `${Math.max(0.1, file.size / 1048576).toLocaleString(this.locale, { maximumFractionDigits: 1 })} MB`, error: '', sent: false });
        }
    },
    removeFile(item) {
        if (item.url) URL.revokeObjectURL(item.url);
        this.files = this.files.filter((other) => other.id !== item.id);
        this.fileError = '';
    },
    clearFiles() {
        this.files.forEach((item) => { if (item.url) URL.revokeObjectURL(item.url); });
        this.files = [];
        this.fileError = '';
    },

    // Yang sudah terkirim dilewati, jadi tombol coba lagi hanya mengirim sisanya.
    async upload(refund) {
        const queue = [...this.unsent];
        for (const [i, item] of queue.entries()) {
            this.uploading = fill(this.words.evidence.progress, { n: i + 1, total: queue.length });
            item.error = '';
            const body = new FormData();
            body.append('file', item.file);
            try {
                const { data } = await api.post(`/refunds/${refund.public_ref}/evidence`, body);
                item.sent = true;
                refund.contact_urls = data.data.contact_urls;
            } catch (e) {
                const status = e.response?.status;
                const code = status === 413 ? 'evidence_size' : e.response?.data?.errors?.file?.[0];
                item.error = this.words.evidence.errors[code] || (status === 429 ? this.words.tooMany : this.words.evidence.errors.failed);
            }
        }
        this.uploading = '';
    },
    async retryUpload() {
        if (this.busy) return;
        this.busy = true;
        await this.upload(this.done);
        this.busy = false;
    },

    async loadRates() {
        if (this.quoteDisabled) return;
        const key = this.returnKey;
        this.quoteBusy = true;
        this.quoteError = '';
        this.courier = '';
        try {
            const { data } = await api.post('/refunds/return-rates', { ...this.form, reason_type: this.reason, items: this.selected.map((line) => ({ id: line.id, quantity: line.qty })) });
            this.quote = data.data;
            this.quoteKey = key;
        } catch (e) {
            this.quote = null;
            this.quoteError = e.response?.status === 429 ? this.words.tooMany : this.words.return.failed;
        } finally {
            this.quoteBusy = false;
        }
    },

    async find() {
        if (this.busy) return;
        this.busy = true;
        this.notFound = false;
        this.error = '';
        try {
            const { data } = await api.post('/refunds/lookup', this.form);
            this.order = data.data;
            this.lines = data.data.items.map((item) => ({ ...item, qty: 0 }));
            this.reason = '';
            this.quote = null;
            this.courier = '';
            this.step = 'form';
        } catch (e) {
            const status = e.response?.status;
            if (status === 422) this.notFound = true;
            else this.error = status === 429 ? this.words.tooMany : this.words.failed;
        } finally {
            this.busy = false;
        }
    },

    change() {
        this.step = 'verify';
        this.clearFiles();
        this.order = null;
        this.lines = [];
        this.error = '';
        this.key = null;
    },

    async submit() {
        if (!this.canSubmit) return;
        this.busy = true;
        this.error = '';
        // Satu kunci per pengajuan: klik ganda atau coba ulang setelah jaringan putus tidak membuat dua pengajuan.
        this.key ??= crypto.randomUUID();
        try {
            const { data } = await api.post('/refunds', {
                ...this.form,
                reason_type: this.reason,
                description: this.description,
                terms: this.terms,
                customer_choice: this.choice,
                evidence_count: this.files.length,
                packing_ack: this.packingAck,
                items: this.selected.map((line) => ({ id: line.id, quantity: line.qty })),
                ...(this.needsReturn ? { return_courier: this.rate.courier, return_service: this.rate.service, return_fee: this.rate.fee } : {}),
            }, { 'Idempotency-Key': this.key });
            await this.upload(data.data);
            this.done = data.data;
            this.step = 'done';
            this.key = null;
            window.scrollTo({ top: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        } catch (e) {
            const errors = e.response?.data?.errors ?? {};
            const code = [errors.order?.[0], errors.items?.[0], errors.description?.[0], errors.terms?.[0], errors.reason_type?.[0], errors.customer_choice?.[0], errors.evidence_count?.[0], errors.packing_ack?.[0], errors.return?.[0]].find(Boolean);
            // Tarif kurir berubah sejak dilihat: pelanggan melihat dan memilih lagi.
            if (errors.return) { this.quote = null; this.courier = ''; }
            this.error = this.words.errors[code] || (e.response?.status === 429 ? this.words.tooMany : this.words.failed);
        } finally {
            this.busy = false;
        }
    },

    // Tautannya dibuka browser; pilihan hanya dicatat supaya CS tahu jalur balasannya. Gagal mencatat tidak menghalangi pelanggan.
    pickContact(channel) { api.patch(`/refunds/${this.done.public_ref}/contact`, { contact_preference: channel }).catch(() => {}); },

    async copyNumber() {
        if (!await copyText(this.done.refund_number)) { this.$store.toast.show(this.done.refund_number, 'info'); return; }
        this.copied = true;
        this.$store.toast.show(this.words.copied);
    },

    another() {
        this.done = null;
        this.copied = false;
        this.reason = '';
        this.choice = '';
        this.packingAck = false;
        this.description = '';
        this.terms = false;
        this.clearFiles();
        this.find();
    },
});
