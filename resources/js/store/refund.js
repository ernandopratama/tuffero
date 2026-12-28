import { copyText } from './copy';
import { openSupportChat } from './supportChat';
import api from './api';
import { courierInitials, courierLogo } from './couriers';
import { pageData } from './site';
import { shrinkPhoto } from './reviewForm';

const SHRINK_ABOVE = 5 * 1024 * 1024;

const rupiah = (n) => `Rp${Number(n).toLocaleString('id-ID')}`;
const fill = (text, values) => Object.entries(values).reduce((out, [key, value]) => out.replace(`{${key}}`, value), text);

// Form refund atau retur (D-031, D-246, D-282), tanpa akun: kepemilikan dibuktikan nomor pesanan dan email atau HP.
// Empat langkah: cari pesanan, lapor ke CS, pilih barang dan masalah setelah CS membuka form, lalu konfirmasi. Harga, jumlah, dan batas waktu
// dihitung ulang server; perkiraan nilai refund juga dari server (D-280), tidak dihitung di sini. Foto dan video bukti diunggah
// satu per satu setelah pengajuan tersimpan (D-244), jadi unggahan yang gagal tidak menggagalkan pengajuan.
export const refundPage = () => ({
    words: {},
    locale: 'id-ID',
    step: 'verify',
    form: { order_number: '', contact: '' },
    order: null,
    lines: [],
    // Laporan ke CS (D-282); laporannya sendiri ada di order.complaint.
    reportReason: '',
    message: '',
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
    // Perkiraan dana kembali dari server (D-280). `estimateKey` mencatat pilihan yang dihitung, seperti `quoteKey` di bawah.
    estimate: null,
    estimateKey: '',
    estimateBusy: false,
    estimateError: '',
    estimateTimer: 0,
    // Kurir pengembalian (D-239). `quoteKey` mencatat barang dan masalah yang dihitung; bila berubah, tarif lama tidak dipakai lagi.
    quote: null,
    quoteKey: '',
    courier: '',
    quoteBusy: false,
    quoteError: '',
    quotes: {}, // tarif per pilihan, supaya pilihan yang sama tidak meminta ulang (kuota Biteship).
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
        // Pemilik sudah terbukti di halaman pesanan: langsung ke langkah berikutnya. Bila gagal, langkah 1 tetap tampil dengan isian dan galatnya.
        if (this.form.order_number && this.form.contact) this.find();
        // HP: aturan singkat dilipat supaya form langsung terlihat; tablet dan desktop tetap terbuka.
        if (this.$refs.rules && window.matchMedia('(max-width: 767px)').matches) this.$refs.rules.open = false;
        // Ganti jenis masalah: pilihan penyelesaian dan pernyataan membungkus diulang; barang rusak yang dikirim balik membuka petunjuknya.
        this.$watch('reason', () => {
            this.choice = this.choiceOptions.length === 1 ? this.choiceOptions[0].value : '';
            this.packingAck = false;
            if (this.needsPacking) this.openPacking();
        });
        this.$watch('returnKey', () => { this.queueEstimate(); this.queueRates(); });
    },

    stepClass(key) {
        const order = ['verify', 'report', 'form', 'done'];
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
    // Di form hanya batas yang lewat saat melapor yang perlu tampil; sisa waktu isi form ada di openUntilText.
    get deadlineText() { return this.windowFor(this.reason)?.open ? '' : this.deadlineFor(this.reason); },
    get reportDeadline() { return this.deadlineFor(this.reportReason); },
    deadlineFor(reason) {
        if (!this.windows || !reason) return '';
        const win = this.windowFor(reason);

        return fill(win.open ? this.words.windowOpen : this.words.windowClosed, { date: this.dateText(win.closes_at) });
    },
    dateText(value) { return new Date(value).toLocaleString(this.locale, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }); },

    get complaint() { return this.order?.complaint; },
    get waiting() { return this.complaint?.status === 'waiting'; },
    get canReport() { return this.received && !this.waiting && this.anyAvailable; },
    get allClaimed() { return this.received && !this.waiting && !this.anyAvailable; },
    get reportNote() { return fill(this.words.report[this.complaint?.status] ?? '', { n: this.complaint?.number }); },
    get openUntilText() { return this.complaint ? fill(this.words.report.openUntil, { n: this.complaint.number, date: this.dateText(this.complaint.expires_at) }) : ''; },
    get messageCount() { return `${this.message.length}/1000`; },
    get reportDisabled() { return this.busy || !this.windowFor(this.reportReason)?.open || !this.reportReason || this.message.trim().length < 10; },
    get reportText() { return this.busy ? this.words.report.sending : this.words.report.submit; },
    get anyAvailable() { return this.lines.some((line) => line.available > 0); },
    get selected() { return this.lines.filter((line) => line.qty > 0); },
    get hasDiscount() { return !!this.order?.has_discount; },
    get needsReturn() { return !!this.order?.return_reasons?.includes(this.reason); },
    get returnKey() { return JSON.stringify([this.reason, this.selected.map((line) => [line.id, line.qty])]); },
    get quoted() { return !!this.quote && this.quoteKey === this.returnKey; },
    get quoteStatus() { return this.quoteBusy ? this.words.return.loading : ''; },
    get rateOptions() {
        return (this.quoted ? this.quote.rates : []).map((rate) => ({
            ...rate,
            key: `${rate.courier}:${rate.service}`,
            name: rate.courier_name || rate.label,
            logo: courierLogo(rate.courier),
            initials: courierInitials(rate.courier),
            nearby: fill(this.words.return.nearby, { courier: rate.courier_name || rate.label }),
            note: rate.allowed ? '' : this.words.return.tooHigh,
        }));
    },
    get noRates() { return this.quoted && !this.quote.rates.some((rate) => rate.allowed); },
    get rate() { return this.rateOptions.find((rate) => rate.key === this.courier && rate.allowed) ?? null; },
    // Retur produk utuh ditanggung pelanggan dan dipotong dari dana; jenis lain ditanggung Tuffero (D-270).
    get payerNote() { return this.reason === 'return_unopened' ? this.words.return.byCustomer : this.words.return.byStore; },
    get sendsBack() { return !!this.order?.send_back_reasons?.includes(this.reason); },
    get canEstimate() { return this.selected.length > 0 && this.windowOpen; },
    get estimated() { return !!this.estimate && this.estimateKey === this.returnKey; },
    // Ongkir pengembalian yang dipotong hanya diketahui setelah kurir dipilih; totalnya ikut dari server.
    get deducted() { return this.needsReturn && !!this.rate && this.quote.payer === 'customer'; },
    get awaitsFee() { return this.needsReturn && this.reason === 'return_unopened' && !this.deducted; },
    get shippingBack() { return this.estimated ? this.estimate.shipping : 0; },
    get shippingBackText() { return rupiah(this.shippingBack); },
    get returnFeeText() { return this.deducted ? `-${rupiah(this.rate.fee)}` : ''; },
    get itemsText() { return this.estimated ? rupiah(this.estimate.items) : ''; },
    get wantsMoney() { return this.choice === 'refund'; },
    get hasBreakdown() { return this.wantsMoney && this.estimated && (this.deducted || this.shippingBack > 0); },
    get totalText() { return this.estimated ? rupiah(this.deducted ? this.rate.total : this.estimate.total) : '-'; },
    // Nominal di kartu "Dana dikembalikan", atau alasan nominalnya belum ada.
    get moneyText() {
        const words = this.words.choiceMoney;
        if (!this.selected.length) return words.pick;
        if (this.estimateBusy) return words.busy;
        return this.estimated ? fill(words.amount, { total: this.totalText }) : words.unknown;
    },
    get moneyDetail() {
        if (!this.estimated || this.estimateBusy) return '';
        const words = this.words.choiceMoney;
        const parts = [fill(words.items, { items: this.itemsText })];
        if (this.shippingBack) parts.push(fill(words.shipping, { shipping: this.shippingBackText }));
        if (this.deducted) parts.push(fill(words.fee, { fee: rupiah(this.rate.fee) }));

        return parts.join(' ') + (this.awaitsFee ? `. ${words.beforeFee}` : '');
    },
    get methodText() {
        const words = this.words.choiceMoney;
        if (!this.estimated) return words.formula;
        const name = words.methods[this.estimate.method];

        return name ? fill(words.original, { method: name }) : words.transfer;
    },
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
        return (this.order?.choices?.[this.reason] ?? []).map((value) => {
            const text = value === 'refund' ? this.methodText : this.words.choiceText[value === 'resend' && this.reason === 'wrong_item' ? 'exchange' : value === 'resend' && this.reason === 'missing_item' ? 'missing' : value];

            return { value, label: names[value], amount: value === 'refund' ? this.moneyText : this.words.choiceMoney.none, detail: value === 'refund' ? this.moneyDetail : '', text: `${text} ${this.sendsBack ? this.words.choiceAfterReturn : this.words.choiceAfterReview}` };
        });
    },
    get needsPacking() { return this.needsReturn && !!this.order?.packing_reasons?.includes(this.reason); },

    get packingDescribe() { return this.packingCheck ? 'rf-pack-after' : 'rf-pack-after rf-pack-need'; },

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

    // Ditunda sebentar supaya menekan tombol jumlah berkali-kali hanya menghitung pilihan terakhir.
    queueEstimate() {
        clearTimeout(this.estimateTimer);
        this.estimateError = '';
        this.estimateBusy = this.canEstimate && !this.estimated;
        if (this.estimateBusy) this.estimateTimer = setTimeout(() => this.loadEstimate(), 300);
    },
    async loadEstimate() {
        const key = this.returnKey;
        this.estimateBusy = true;
        this.estimateError = '';
        try {
            const { data } = await api.post('/refunds/estimate', this.selection());
            if (key !== this.returnKey) return;
            this.estimate = data.data;
            this.estimateKey = key;
        } catch (e) {
            if (key !== this.returnKey) return;
            this.estimateError = e.response?.status === 429 ? this.words.tooMany : this.words.choiceMoney.failed;
        }
        this.estimateBusy = false;
    },
    selection() { return { ...this.form, reason_type: this.reason, items: this.selected.map((line) => ({ id: line.id, quantity: line.qty })) }; },

    // Tarif dimuat sendiri saat barang dan masalah sudah dipilih. Jeda lebih panjang daripada perkiraan dana: tiap permintaan memakai
    // kuota Biteship dan dibatasi server (order-lookup dan shipping-rates).
    queueRates() {
        clearTimeout(this.quoteTimer);
        this.quoteError = '';
        this.quoteBusy = false;
        if (!this.needsReturn || !this.canEstimate) return;
        if (this.quotes[this.returnKey]) return this.useQuote(this.returnKey);
        this.quoteBusy = true;
        this.courier = '';
        this.quoteTimer = setTimeout(() => this.loadRates(), 900);
    },
    useQuote(key) {
        this.quote = this.quotes[key];
        this.quoteKey = key;
        // Termurah dulu dari server; pelanggan boleh menggantinya (D-284).
        const cheapest = this.rateOptions.find((rate) => rate.allowed);
        this.courier = cheapest ? cheapest.key : '';
    },
    async loadRates() {
        const key = this.returnKey;
        this.quoteBusy = true;
        this.quoteError = '';
        this.courier = '';
        try {
            const { data } = await api.post('/refunds/return-rates', this.selection());
            this.quotes[key] = data.data; // disimpan walau sudah basi: kuotanya terlanjur terpakai.
            if (key !== this.returnKey) return;
            this.useQuote(key);
        } catch (e) {
            if (key !== this.returnKey) return;
            this.quote = null;
            this.quoteError = e.response?.status === 429 ? this.words.tooMany : this.words.return.failed;
        }
        this.quoteBusy = false;
    },
    resetRates() {
        clearTimeout(this.quoteTimer);
        this.quotes = {};
        this.quote = null;
        this.courier = '';
        this.quoteBusy = false;
        this.quoteError = '';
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
            this.estimate = null;
            this.resetRates();
            this.copied = false;
            this.step = this.complaint?.status === 'opened' ? 'form' : 'report';
        } catch (e) {
            const status = e.response?.status;
            if (status === 422) { this.notFound = true; this.step = 'verify'; }
            else this.error = status === 429 ? this.words.tooMany : this.words.failed;
        } finally {
            this.busy = false;
        }
    },

    // Laporan ke CS (D-282). Bila laporan sebelumnya masih berjalan, server mengembalikan laporan itu.
    async report() {
        if (this.reportDisabled) return;
        this.busy = true;
        this.error = '';
        try {
            const { data } = await api.post('/complaints', { ...this.form, reason_type: this.reportReason, message: this.message });
            this.order.complaint = data.data;
            this.message = '';
            this.reportReason = '';
            if (data.data.status === 'opened') this.step = 'form';
            window.scrollTo({ top: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        } catch (e) {
            const errors = e.response?.data?.errors ?? {};
            const code = [errors.order?.[0], errors.reason_type?.[0], errors.message?.[0]].find(Boolean);
            this.error = this.words.errors[code] || (e.response?.status === 429 ? this.words.tooMany : this.words.failed);
        } finally {
            this.busy = false;
        }
    },
    copyComplaint() { return this.copy(this.complaint.number); },

    change() {
        this.step = 'verify';
        this.clearFiles();
        this.order = null;
        this.lines = [];
        this.error = '';
        this.message = '';
        this.reportReason = '';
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
            if (errors.return) { this.resetRates(); this.queueRates(); }
            this.error = this.words.errors[code] || (e.response?.status === 429 ? this.words.tooMany : this.words.failed);
        } finally {
            this.busy = false;
        }
    },

    // Tautannya dibuka browser; pilihan hanya dicatat supaya CS tahu jalur balasannya. Gagal mencatat tidak menghalangi pelanggan.
    pickContact(channel) { api.patch(`/refunds/${this.done.public_ref}/contact`, { contact_preference: channel }).catch(() => {}); },

    // Chat CS (D-283) terbuka dengan pesan berisi nomornya; pelanggan sendiri yang mengirim.
    chatAbout(item) { openSupportChat(item.contact_urls.chat); },
    copyNumber() { return this.copy(this.done.refund_number); },
    async copy(number) {
        if (!await copyText(number)) { this.$store.toast.show(number, 'info'); return; }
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
