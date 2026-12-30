import { openSupportChat } from './supportChat';
import { addressPicker, mix } from './addressPicker';
import api from './api';
import { installState, onInstallChange, promptInstall } from '../pwaInstall';
import { loadTurnstile } from './phoneOtp';
import { reviewForm } from './reviewForm';
import { pageData } from './site';
import { rupiah } from './shop';

const orderLabel = (words, order) => words.status[order.status]?.[0] || order.status;
const orderDate = (order) => new Date(order.created_at).toLocaleDateString(document.documentElement.lang === 'id' ? 'id-ID' : 'en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
const signInPath = '/masuk';

const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// Verifikasi nomor WhatsApp member di /akun: kode 6 digit lewat /account/phone/*. Widget dan timer di luar data Alpine.
const phoneVerify = () => {
    let widget = null;
    let timer = null;

    return {
        phoneInput: '',
        phoneSent: false,
        phoneCode: '',
        phoneBusy: false,
        phoneVerifying: false,
        phoneError: '',
        phoneResendIn: 0,
        phoneToken: '',

        get phoneNeedsVerify() { return !!this.profile && !this.profile.phone_verified; },
        get phoneDigits() { return this.phoneInput.replace(/\D/g, '').replace(/^(62|0)/, ''); },
        get phoneFull() { return `+62${this.phoneDigits}`; },
        get phoneCanSend() { return !this.phoneBusy && this.phoneResendIn === 0 && this.phoneDigits.length >= 8; },
        get phoneSendText() {
            if (this.phoneResendIn > 0) return this.words.whatsapp.resendIn.replace(':s', this.phoneResendIn);
            return this.phoneSent ? this.words.whatsapp.resend : this.words.whatsapp.send;
        },
        get phoneSentText() { return this.words.whatsapp.sentTo.replace(':phone', this.phoneFull); },
        get phoneBusyText() { return this.phoneVerifying ? this.words.whatsapp.checking : this.words.whatsapp.sending; },
        get phoneFieldClass() { return this.phoneError && !this.phoneSent ? 'is-error' : ''; },
        get phoneCellsClass() { return this.phoneError ? 'is-error' : ''; },
        get phoneCells() { return [0, 1, 2, 3, 4, 5]; },
        phoneCellText(i) { return this.phoneCode[i] || ''; },
        phoneCellClass(i) { return { 'is-next': this.phoneCode.length === i || (this.phoneCode.length === 6 && i === 5) }; },

        // Nomor yang sudah tersimpan tapi belum terverifikasi ditawarkan sebagai isian awal.
        prefillPhone() { if (this.profile?.phone && !this.phoneInput) this.phoneInput = this.profile.phone.replace(/^\+?62/, ''); },
        onPhoneInput(e) { this.phoneInput = e.target.value.replace(/[^\d\s-]/g, '').slice(0, 16); e.target.value = this.phoneInput; this.phoneError = ''; },
        onCodeInput(e) {
            this.phoneCode = e.target.value.replace(/\D/g, '').slice(0, 6);
            e.target.value = this.phoneCode;
            this.phoneError = '';
            if (this.phoneCode.length === 6) this.verifyPhone();
        },
        async pasteCode() {
            if (this.phoneBusy) return;
            let digits = '';
            try {
                digits = (await navigator.clipboard.readText()).replace(/\D/g, '').slice(0, 6);
            } catch {
                this.phoneError = this.words.whatsapp.pasteFailed;
                document.getElementById('ac-code')?.focus();
                return;
            }
            if (!digits) { this.phoneError = this.words.whatsapp.pasteEmpty; return; }
            this.phoneError = '';
            this.phoneCode = digits;
            if (digits.length === 6) this.verifyPhone(); else document.getElementById('ac-code')?.focus();
        },
        phoneMessage(e) {
            const code = Object.values(e.response?.data?.errors ?? {})[0]?.[0];
            return this.words.whatsapp.errors[code] || (e.response?.status === 429 ? this.words.tooMany : this.words.failed);
        },
        countdown(seconds) {
            clearInterval(timer);
            this.phoneResendIn = seconds;
            if (seconds <= 0) return;
            timer = setInterval(() => {
                this.phoneResendIn = Math.max(0, this.phoneResendIn - 1);
                if (this.phoneResendIn === 0) clearInterval(timer);
            }, 1000);
        },
        async renderCaptcha() {
            const el = document.getElementById('ac-turnstile');
            if (!this.words.siteKey || widget !== null || !el) return;
            try { await loadTurnstile(); } catch { return; /* server menolak tanpa token dan pesannya tampil */ }
            if (widget !== null || !el.isConnected) return;
            widget = window.turnstile.render(el, {
                sitekey: this.words.siteKey,
                appearance: 'interaction-only',
                callback: (token) => { this.phoneToken = token; },
                'expired-callback': () => { this.phoneToken = ''; },
            });
        },
        // Token (interaction-only) siap beberapa detik setelah kartu tampil; menunggu sampai 5 detik, lalu widget direset karena token sekali pakai.
        async takeCaptcha() {
            if (!this.words.siteKey) return null;
            for (let i = 0; i < 50 && !this.phoneToken; i++) await new Promise((r) => setTimeout(r, 100));
            const token = this.phoneToken || null;
            this.phoneToken = '';
            if (widget !== null) window.turnstile?.reset(widget);
            return token;
        },
        async sendPhone() {
            if (!this.phoneCanSend) return;
            this.phoneBusy = true;
            this.phoneVerifying = false;
            this.phoneError = '';
            try {
                const captcha_token = await this.takeCaptcha();
                const { data } = await api.post('/account/phone/send', { phone: this.phoneFull, resend: this.phoneSent, captcha_token });
                this.phoneSent = true;
                this.countdown(data.data.resend_in ?? 60);
                this.$nextTick(() => document.getElementById('ac-code')?.focus());
            } catch (e) {
                if (e.response?.status === 401) { window.location.assign(signInPath); return; }
                this.phoneError = this.phoneMessage(e);
            } finally {
                this.phoneBusy = false;
            }
        },
        async verifyPhone() {
            if (this.phoneBusy || this.phoneCode.length !== 6) return;
            this.phoneBusy = true;
            this.phoneVerifying = true;
            this.phoneError = '';
            try {
                const { data } = await api.post('/account/phone/verify', { phone: this.phoneFull, code: this.phoneCode });
                clearInterval(timer);
                this.phoneResendIn = 0;
                this.profile = { ...this.profile, phone: data.data.phone, phone_verified: true, completion: data.data.completion };
                this.$store.toast.show(this.words.whatsapp.verified);
            } catch (e) {
                if (e.response?.status === 401) { window.location.assign(signInPath); return; }
                this.phoneError = this.phoneMessage(e);
                this.phoneCode = '';
                this.$nextTick(() => document.getElementById('ac-code')?.focus());
            } finally {
                this.phoneBusy = false;
                this.phoneVerifying = false;
            }
        },
    };
};

export const accountPage = () => mix(phoneVerify(), {
    words: {},
    prompted: false,
    profile: null,
    loadFailed: false,
    name: '',
    nameError: '',
    nameStatus: '',
    nameFailed: '',
    savingName: false,
    pw: { current_password: '', password: '', password_confirmation: '' },
    pwErrors: {},
    pwStatus: '',
    pwFailed: '',
    savingPw: false,
    lastOrder: null,
    ordersLoaded: false,
    mainAddress: null,
    addressesLoaded: false,

    init() {
        this.words = pageData('tf-account-data');
        this.load();
        // Pesanan dan alamat tidak boleh menghalangi profil: bila gagal, tautan ke halamannya tetap tampil.
        api.get('/account/orders?page=1').then(({ data }) => { this.lastOrder = data.data.items[0] || null; this.ordersLoaded = true; }).catch(() => {});
        api.get('/account/addresses').then(({ data }) => { this.mainAddress = data.data.items[0] || null; this.addressesLoaded = true; }).catch(() => {});
    },
    rupiah,
    orderDate,
    get heading() { return this.profile ? this.words.hello.replace('{name}', this.profile.name) : this.words.title; },
    // Dua huruf awal nama untuk avatar; kosong sebelum profil termuat (CSS menampilkan ikon).
    get initials() { return (this.profile?.name || '').trim().split(/\s+/).slice(0, 2).map((w) => Array.from(w)[0] || '').join('').toUpperCase(); },
    get loadingProfile() { return !this.profile && !this.loadFailed; },
    get ready() { return !!this.profile && !this.loadFailed; },
    get lastLabel() { return this.lastOrder ? orderLabel(this.words, this.lastOrder) : ''; },
    get lastClass() { return this.lastOrder ? `is-st-${this.lastOrder.status}` : ''; },
    get lastHref() { return this.lastOrder ? `/pesanan/${this.lastOrder.public_ref}` : '#'; },
    get lastCount() { return this.lastOrder ? this.words.itemCount.replace('{n}', this.lastOrder.item_count) : ''; },
    // Tahap yang sudah dicapai (0 = belum dibayar). Batal, kedaluwarsa, dan refund tidak punya garis perjalanan.
    get railStep() { return { pending_payment: 0, paid: 1, processing: 2, shipped: 3, completed: 4 }[this.lastOrder?.status] ?? -1; },
    get hasRail() { return this.railStep >= 0; },
    get railClass() { return { 'is-complete': this.railStep === 4 }; },
    stepClass(n) { return { 'is-done': n <= this.railStep }; },
    get showNoOrders() { return !this.lastOrder && this.ordersLoaded; },
    get showNoAddress() { return !this.mainAddress && this.addressesLoaded; },
    get addressText() { return this.mainAddress ? `${this.mainAddress.label} · ${this.mainAddress.street}, ${this.mainAddress.city}` : ''; },
    get emailState() { return this.profile?.email_verified ? this.words.verified : this.words.unverified; },
    get phoneState() { return this.profile?.phone_verified ? this.words.verified : this.words.unverified; },
    get hasPassword() { return this.profile?.has_password !== false; },
    get phoneText() { return this.profile?.phone || this.words.noPhone; },
    message(code) { return this.words.errors[code] || this.words.failed; },
    // Session berakhir di tengah jalan: kembali ke halaman masuk.
    failure(e) {
        const status = e.response?.status;
        if (status === 401) { window.location.assign(signInPath); return ''; }
        return status === 429 ? this.words.tooMany : this.words.failed;
    },
    async load() {
        this.loadFailed = false;
        try {
            const { data } = await api.get('/account/profile');
            this.profile = data.data;
            this.name = data.data.name;
            this.prefillPhone();
            // Kartu dan popup dipasang x-if setelah tick ini.
            this.$nextTick(() => this.$nextTick(() => { this.renderCaptcha(); this.maybePrompt(); }));
        } catch (e) {
            if (this.failure(e)) this.loadFailed = true;
        }
    },
    // Kelengkapan akun (email, WhatsApp, alamat) dihitung server dan dikirim bersama profil.
    get completion() { return this.profile?.completion || { email: true, phone: true, address: true, complete: true }; },
    get emailDone() { return this.completion.email; },
    get phoneDone() { return this.completion.phone; },
    get addressDone() { return this.completion.address; },
    get emailTodo() { return !this.completion.email; },
    get phoneTodo() { return !this.completion.phone; },
    get addressTodo() { return !this.completion.address; },
    get doneCount() { return [this.completion.email, this.completion.phone, this.completion.address].filter(Boolean).length; },
    get progressText() { return this.words.complete.progress.replace(':done', this.doneCount).replace(':total', 3); },
    get emailNote() { return this.completion.email ? this.words.complete.email.done : this.words.complete.email.todo; },
    get phoneNote() { return this.completion.phone ? this.words.complete.phone.done : this.words.complete.phone.todo; },
    get addressNote() { return this.completion.address ? this.words.complete.address.done : this.words.complete.address.todo; },
    get segments() { return [0, 1, 2]; },
    segClass(i) { return { 'is-done': i < this.doneCount }; },
    // Popup hanya sekali setelah masuk (penanda dari server) dan hanya bila masih ada yang kurang.
    maybePrompt() {
        if (this.prompted || !this.words.prompt || this.completion.complete) return;
        this.prompted = true;
        this.$refs.completeDialog?.showModal();
    },
    closeComplete() { this.$refs.completeDialog?.close(); },
    completeBackdrop(event) { if (event.target === this.$refs.completeDialog) this.closeComplete(); },
    // Menutup popup lalu membawa pelanggan ke kartu WhatsApp dan langsung ke isian nomor.
    goPhone() {
        this.closeComplete();
        document.getElementById('ac-s-whatsapp')?.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth', block: 'center' });
        setTimeout(() => document.getElementById(this.phoneSent ? 'ac-code' : 'ac-phone')?.focus({ preventScroll: true }), reducedMotion() ? 0 : 350);
    },
    async saveName() {
        if (this.savingName) return;
        this.savingName = true;
        this.nameError = '';
        this.nameStatus = '';
        this.nameFailed = '';
        try {
            const { data } = await api.patch('/account/profile', { name: this.name });
            this.profile = data.data;
            this.name = data.data.name;
            this.$root.dispatchEvent(new CustomEvent('tf-name-changed', { bubbles: true, detail: data.data.name }));
            this.$store.toast.show(this.words.saved);
        } catch (e) {
            if (e.response?.status === 422) this.nameError = this.message(e.response.data.errors?.name?.[0]);
            else this.nameFailed = this.failure(e);
        } finally {
            this.savingName = false;
        }
    },
    pwError(key) { return this.pwErrors[key]; },
    pwClass(key) { return this.pwErrors[key] ? 'is-error' : ''; },
    async savePassword() {
        if (this.savingPw) return;
        this.savingPw = true;
        this.pwErrors = {};
        this.pwStatus = '';
        this.pwFailed = '';
        try {
            await api.put('/account/profile/password', this.pw);
            Object.assign(this.pw, { current_password: '', password: '', password_confirmation: '' });
            this.$store.toast.show(this.words.passwordSaved);
        } catch (e) {
            if (e.response?.status === 422) {
                this.pwErrors = Object.fromEntries(Object.entries(e.response.data.errors || {}).map(([field, [code]]) => [field, this.message(code)]));
            } else {
                this.pwFailed = this.failure(e);
            }
        } finally {
            this.savingPw = false;
        }
    },
});

export const accountOrdersPage = () => ({
    words: {},
    items: [],
    meta: null,
    filter: 'all',
    request: 0,
    loading: true,
    failed: false,
    busy: '',
    notice: null,

    init() {
        this.words = pageData('tf-orders-data');
        this.load();
    },
    rupiah,
    get isEmpty() { return !this.loading && !this.failed && !this.items.length; },
    get noOrders() { return this.isEmpty && this.filter === 'all'; },
    get noMatch() { return this.isEmpty && this.filter !== 'all'; },
    get showTabs() { return !this.noOrders; },
    pressed(key) { return this.filter === key ? 'true' : 'false'; },
    setFilter(key) { if (key !== this.filter) { this.filter = key; this.meta = null; this.load(); } },
    showAll() { this.setFilter('all'); },
    get hasItems() { return !this.loading && !this.failed && this.items.length > 0; },
    get showPages() { return !!this.meta && this.meta.last_page > 1; },
    get pageText() { return this.meta ? `${this.meta.current_page} / ${this.meta.last_page}` : ''; },
    href(order) { return `/pesanan/${order.public_ref}`; },
    orderDate,
    isDead(order) { return ['cancelled', 'expired', 'rejected', 'refunded'].includes(order.status); },
    // Kartu pesanan yang batal atau kedaluwarsa diringkas: satu barang saja.
    previewOf(order) { return this.isDead(order) ? order.preview.slice(0, 1) : order.preview; },
    moreCount(order) { return order.more_count + order.preview.length - this.previewOf(order).length; },
    moreText(order) { return this.words.more.replace('{n}', this.moreCount(order)); },
    qtyText(item) { return `×${item.quantity}`; },
    totalText(order) { return this.words.total.replace('{n}', order.item_count); },
    primaryText(order) {
        const key = { pending_payment: 'pay', paid: 'view', processing: 'view', awaiting_approval: 'view', shipped: 'track' }[order.status];
        return key ? this.words[key] : '';
    },
    primaryClass(order) { return ['pending_payment', 'shipped'].includes(order.status) ? 'is-rate' : ''; },
    showClosed(order) { return order.refund_state === 'closed' && !order.refund_badge; },
    hasActions(order) { return !!(this.primaryText(order) || order.can_review || order.can_reorder || this.canRefund(order) || this.showClosed(order)); },
    badgeText(order) { return this.words.refundBadge[order.refund_badge]; },
    badgeClass(order) { return order.refund_badge === 'process' ? '' : `is-${order.refund_badge}`; },
    badgeHref(order) { return `${this.href(order)}/retur`; },
    isBusy(order) { return this.busy === order.public_ref; },
    buyLabel(order) { return this.isBusy(order) ? this.words.reordering : this.words.buyAgain; },
    hasNotice(order) { return this.notice?.ref === order.public_ref; },
    addAgain(order) { return this.reorder(order, false); },
    buyAgain(order) { return this.reorder(order, true); },
    // Server yang memilih barang, jumlah, dan stok. Ada yang dilewati atau dikurangi: tetap di halaman supaya pesannya terbaca.
    async reorder(order, openCart) {
        this.busy = order.public_ref;
        this.notice = null;
        try {
            const { data } = await api.post(`/account/orders/${order.public_ref}/reorder`);
            this.$store.cart.sync(data.data);
            const { added, total, issues } = data.data.reorder;
            if (openCart && !issues.length) { window.location.assign(this.words.cart); return; }
            const details = issues.map((issue) => `${issue.name}: ${this.words.issues[issue.reason]}`).join('; ');
            const summary = this.words.addedSome.replace('{added}', added).replace('{total}', total);
            this.notice = { ref: order.public_ref, text: details ? `${summary}. ${details}.` : summary, cart: added > 0, failed: !added };
        } catch (e) {
            if (e.response?.status === 401) { window.location.assign(signInPath); return; }
            this.notice = { ref: order.public_ref, text: this.words.reorderFailed, cart: false, failed: true };
        } finally {
            this.busy = '';
        }
    },
    label(order) { return orderLabel(this.words, order); },
    // Pengajuan batal: `open` (diproses) memakai badge sendiri dan menggantikan status; `rejected` ditampilkan di samping status.
    statusClass(order) { return `is-st-${order.status}`; },
    showStatus(order) { return order.cancellation !== 'open'; },
    cancelClass(order) { return order.cancellation === 'open' ? 'is-cancel-open' : 'is-cancel-rejected'; },
    cancelLabel(order) { return this.words.cancel[order.cancellation] || ''; },
    // Retur / Refund (D-250, D-293): server menentukan open, waiting, opened, claimed, atau closed. Mulai dari chat; form setelah dibuka CS.
    canRefund(order) { return this.canAsk(order) || this.formOpen(order); },
    canAsk(order) { return ['open', 'waiting'].includes(order.refund_state); },
    formOpen(order) { return order.refund_state === 'opened'; },
    askRefund(order) {
        window.addEventListener('support-chat:asked', ({ detail }) => { if (detail === order.order_number && order.refund_state === 'open') order.refund_state = 'waiting'; }, { once: true });
        openSupportChat('', { topic: 'refund', order: order.order_number, contact: order.refund_contact });
    },
    refundLabel(order) { return this.words.refund?.[order.refund_state] || ''; },
    refundHref(order) { return `/ajukan-refund?order=${encodeURIComponent(order.order_number)}`; },
    // Email pemesan dititipkan lewat tab ini, bukan URL (sama seperti rincian pesanan), supaya form langsung ke langkah 2.
    rememberRefund(order) {
        try { sessionStorage.setItem('tf-refund-contact', JSON.stringify({ order: order.order_number, contact: order.refund_contact })); } catch { /* penyimpanan diblokir: kontak diisi manual */ }
    },
    retry() { return this.load(this.meta?.current_page || 1); },
    prev() { return this.load(this.meta.current_page - 1); },
    next() { return this.load(this.meta.current_page + 1); },
    async load(page = 1) {
        // Ganti tab dengan cepat: hanya jawaban permintaan terakhir yang dipakai.
        const request = ++this.request;
        this.loading = true;
        this.failed = false;
        this.notice = null;
        try {
            const { data } = await api.get(`/account/orders?page=${page}&filter=${this.filter}`);
            if (request !== this.request) return;
            this.items = data.data.items;
            this.meta = data.data.meta;
        } catch (e) {
            if (e.response?.status === 401) { window.location.assign(signInPath); return; }
            if (request === this.request) this.failed = true;
        } finally {
            if (request === this.request) this.loading = false;
        }
    },
});

// Penilaian Saya: tab Belum dinilai (form ulasan dari reviewForm.js) dan Sudah dinilai (hanya ulasan yang tayang).
export const accountReviewsPage = () => mix(reviewForm(), {
    words: {},
    tab: 'pending',
    items: [],
    meta: null,
    loading: true,
    failed: false,
    savedNote: '',

    init() {
        this.words = pageData('tf-reviews-data');
        this.load();
    },
    get tabs() { return ['pending', 'done'].map((key) => ({ key, label: this.words.tabs[key] })); },
    tabClass(entry) { return entry.key === this.tab ? 'is-on' : ''; },
    tabCurrent(entry) { return entry.key === this.tab ? 'true' : 'false'; },
    setTab(key) { if (key !== this.tab) { this.tab = key; this.savedNote = ''; this.load(); } },
    get isEmpty() { return !this.loading && !this.failed && !this.items.length; },
    get hasItems() { return !this.loading && !this.failed && this.items.length > 0; },
    get isEmptyPending() { return this.isEmpty && this.tab === 'pending'; },
    get isEmptyDone() { return this.isEmpty && this.tab === 'done'; },
    get showPages() { return !!this.meta && this.meta.last_page > 1; },
    get pageText() { return this.meta ? `${this.meta.current_page} / ${this.meta.last_page}` : ''; },
    itemName(item) { return item.variant_name && item.variant_name !== item.product_name ? `${item.product_name} ${item.variant_name}` : item.product_name; },
    orderText(item) { return this.words.order.replace('{n}', item.order_number); },
    formKey(item) { return `${item.ref}|${item.sku}`; },
    rateWord(item) { return this.words.rateWords[this.rateOf(this.formKey(item))]; },
    ratedCount(group) { return group.items.filter((item) => this.rateOf(this.formKey(item))).length; },
    progressText(group) { return this.words.progress.replace('{n}', this.ratedCount(group)).replace('{total}', group.items.length); },
    progressStyle(group) { return `transform: scaleX(${this.ratedCount(group) / group.items.length})`; },
    // Satu kartu per pesanan; server mengirim barang satu pesanan berurutan dan tidak memecahnya antar halaman.
    get groups() {
        return [...new Set(this.items.map((item) => item.ref))].map((ref) => ({ ref, items: this.items.filter((item) => item.ref === ref) }));
    },
    reviewTarget(key) { const [ref, sku] = key.split('|'); return { ref, sku, headers: {} }; },
    async reviewSaved() {
        this.savedNote = this.words.saved;
        await this.load(this.meta?.current_page || 1);
    },
    retry() { return this.load(this.meta?.current_page || 1); },
    prev() { return this.load(this.meta.current_page - 1); },
    next() { return this.load(this.meta.current_page + 1); },
    async load(page = 1) {
        this.loading = true;
        this.failed = false;
        try {
            const { data } = await api.get(`/account/reviews?status=${this.tab}&page=${page}`);
            this.items = data.data.items;
            this.prefillAuto(this.items);
            this.meta = data.data.meta;
            // Halaman terakhir bisa kosong setelah barang terakhirnya dinilai.
            if (!this.items.length && page > 1) return this.load(page - 1);
        } catch (e) {
            if (e.response?.status === 401) { window.location.assign(signInPath); return; }
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },
});

const blank = () => ({ label: '', recipient_name: '', phone: '', street: '', district: '', city: '', province: '', postal_code: '', is_default: false });

export const addressesPage = () => mix(addressPicker('ad'), {
    words: {},
    max: 10,
    items: [],
    loading: true,
    loadFailed: false,
    editing: null, // null = form tertutup, 0 = alamat baru, angka lain = id alamat.
    form: blank(),
    errors: {},
    busy: false,
    failed: '',
    status: '',

    init() {
        this.words = pageData('tf-addresses-data');
        this.initAddressPicker();
        this.load();
    },
    get initialLoading() { return this.loading && !this.items.length; },
    get ready() { return !this.initialLoading && !this.loadFailed; },
    get isEditing() { return this.editing !== null; },
    get formTitle() { return this.editing ? this.words.editTitle : this.words.addTitle; },
    get showEmpty() { return !this.isEditing && !this.items.length; },
    get showList() { return this.items.length > 0; },
    get canAdd() { return !this.isEditing && this.items.length < this.max; },
    get atLimit() { return !this.isEditing && this.items.length >= this.max; },
    get listFailed() { return !!this.failed && !this.isEditing; },
    get formFailed() { return !!this.failed && this.isEditing; },
    lines(a) { return [`${a.recipient_name} (${a.phone})`, a.street, `${a.district}, ${a.city}`, `${a.province} ${a.postal_code}`]; },
    invalid(key) { return !!this.errors[key]; },
    errorFor(key) { return this.errors[key]; },
    fieldClass(key) { return this.errors[key] ? 'is-error' : ''; },
    message(code) { return this.words.errors[code] || this.words.checkoutErrors[code] || this.words.failed; },
    failure(e) {
        if (e.response?.status === 401) { window.location.assign(signInPath); return ''; }
        return e.response?.status === 429 ? this.words.tooMany : this.words.failed;
    },
    async load() {
        this.loading = true;
        this.loadFailed = false;
        try {
            this.items = (await api.get('/account/addresses')).data.data.items;
        } catch (e) {
            if (this.failure(e)) this.loadFailed = true;
        } finally {
            this.loading = false;
        }
    },
    openForm(address = null) {
        this.form = { ...blank(), ...(address ? { ...address, phone: address.phone.replace(/^\+62/, '') } : {}) };
        this.errors = {};
        this.failed = '';
        this.status = '';
        this.editing = address ? address.id : 0;
        // Peta form sebelumnya dilepas; titik tersimpan dipakai apa adanya (D-077).
        this.unmountMap();
        Object.assign(this, { auto: {}, combo: '', mapFailed: false, pinState: '' });
        this.usePin(address?.latitude, address?.longitude);
        // Form baru dipasang x-if setelah tick ini.
        setTimeout(() => document.querySelector('#ad-label')?.focus());
    },
    openNew() { this.openForm(); },
    closeForm() {
        this.editing = null;
        this.unmountMap();
    },
    async save() {
        if (this.busy) return;
        this.busy = true;
        this.errors = {};
        this.failed = '';
        try {
            const { id, ...fields } = this.form;
            const body = { ...fields, ...this.pinPayload() };
            if (this.editing) await api.patch(`/account/addresses/${this.editing}`, body);
            else await api.post('/account/addresses', body);
            this.closeForm();
            this.$store.toast.show(this.words.saved);
            await this.load();
        } catch (e) {
            if (e.response?.status === 422) {
                const fields = e.response.data.errors || {};
                this.errors = Object.fromEntries(Object.entries(fields).map(([key, [code]]) => [key, this.message(code)]));
                this.failed = this.errors.address || '';
                setTimeout(() => document.querySelector('.tf-account-section form [aria-invalid="true"]')?.focus());
            } else {
                this.failed = this.failure(e);
            }
        } finally {
            this.busy = false;
        }
    },
    // Aksi di kartu: gagal ditampilkan di atas daftar, daftar tetap seperti semula.
    async act(request, done) {
        if (this.busy) return;
        this.busy = true;
        this.failed = '';
        this.status = '';
        try {
            await request();
            this.$store.toast.show(done);
            await this.load();
        } catch (e) {
            this.failed = this.failure(e);
        } finally {
            this.busy = false;
        }
    },
    makeDefault(a) { return this.act(() => api.post(`/account/addresses/${a.id}/default`), this.words.saved); },
    remove(a) {
        if (window.confirm(this.words.confirmDelete.replace('{label}', a.label))) this.act(() => api.delete(`/account/addresses/${a.id}`), this.words.deleted);
    },
});

// Kartu Data pribadi di /akun (D-186): minta salinan data atau hapus akun, lihat riwayat, unduh salinan yang siap.
export const privacyCard = () => ({
    words: {},
    items: [],
    busy: false,
    status: '',
    failed: '',

    init() {
        this.words = JSON.parse(this.$el.dataset.words || '{}');
        this.load();
    },

    async load() {
        try {
            const { data } = await api.get('/account/privacy-requests');
            this.items = data.data.items.map((item) => ({
                ...item,
                typeText: this.words.types[item.type],
                statusText: this.words.statuses[item.status],
                date: new Date(item.created_at).toLocaleDateString(document.documentElement.lang || 'id'),
                href: `/api/v1/account/privacy-requests/${item.id}/download`,
                untilText: item.export_expires_at ? `${this.words.until} ${new Date(item.export_expires_at).toLocaleDateString(document.documentElement.lang || 'id')}` : '',
            }));
        } catch {
            this.items = [];
        }
    },

    get hasItems() {
        return this.items.length > 0;
    },

    requestExport() {
        this.send('export');
    },

    requestErase() {
        if (window.confirm(this.words.eraseConfirm)) this.send('erase');
    },

    async send(type) {
        this.busy = true;
        this.status = '';
        this.failed = '';
        try {
            await api.post('/account/privacy-requests', { type });
            this.status = this.words.sent;
            await this.load();
        } catch (e) {
            this.failed = e.response?.status === 422 ? this.words.pending : this.words.failed;
        } finally {
            this.busy = false;
        }
    },
});

// Kartu Aplikasi Tuffero di /akun (D-144). Kartu hanya dirender bila aplikasi toko menyala; manifest ada di layout untuk pelanggan yang sudah masuk.
export const installApp = () => ({
    state: installState(),
    busy: false,

    init() {
        onInstallChange(() => { this.state = installState(); });
    },

    async install() {
        this.busy = true;
        try {
            await promptInstall();
        } finally {
            this.busy = false;
            this.state = installState();
        }
    },
});
