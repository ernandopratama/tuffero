import api from './api';
import { rupiah } from './shop';
import { pageData } from './site';
import { copyText } from './copy';
import { applyStoredVoucher } from './voucherPicker';
import { card } from './voucherText';

// Bagian tiket yang sama di halaman Voucher dan Voucher Saya (partials/voucher-ticket.blade.php).
const ticket = {
    // Kunci pemesanan (D-304): tiket tetap terbaca penuh, hanya potongan kanannya belum bisa disobek.
    soonClass: '',
    title(item) { return card.title(this.words, item); },
    description(item) { return item.description || ''; },
    terms(item) { return card.terms(this.words, item); },
    copyLabel(item) { return this.words.copyCode.replace('{code}', item.code); },
    async copyCode(item, event) {
        const done = await copyText(item.code, event.currentTarget.firstElementChild);
        this.$store.toast.show(done ? this.words.codeCopied : this.words.codeCopyFailed, done ? 'success' : 'info');
    },
};

export const vouchersPage = () => ({
    ...ticket,
    words: {},
    items: [],
    loading: true,
    failed: false,
    isCustomer: false,
    notice: '',
    error: '',

    init() {
        this.words = pageData('tf-vouchers-data');
        this.soonClass = this.words.locked ? 'is-soon' : '';
        this.isCustomer = this.words.customer;
        this.load();
    },
    get isEmpty() { return !this.loading && !this.failed && !this.items.length; },
    get hasItems() { return !this.loading && !this.failed && this.items.length > 0; },
    get showSignIn() { return !this.words.locked && !this.loading && !this.isCustomer && this.items.length > 0; },
    get showHint() { return this.hasItems && !this.showSignIn && !this.words.locked; },
    cardClass(item) { return [item.claimed || item.exhausted ? 'is-off' : this.soonClass, item.kind === 'shipping' ? 'is-shipping' : ''].join(' '); },
    canTear(item) { return !this.words.locked && !item.claimed && !item.exhausted; },
    stubText(item) { return item.claimed ? this.words.claimed : item.exhausted ? this.words.exhausted : this.words.soon; },
    tearLabel(item) { return `${this.words.claim}: ${this.title(item)}`; },
    async load() {
        this.loading = true;
        this.failed = false;
        try {
            const { data } = await api.get('/vouchers/claimable' + (this.words.campaign ? '?campaign=' + encodeURIComponent(this.words.campaign) : ''));
            this.items = data.data.vouchers;
        } catch {
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },
    async onTorn(item, event) {
        const { landed, reset } = event.detail;
        if (!this.isCustomer) {
            window.location.assign(this.words.signIn);
            return;
        }
        this.error = '';
        this.notice = '';
        try {
            await api.post('/account/vouchers/' + encodeURIComponent(item.code) + '/claim');
            await landed;
            item.claimed = true;
            this.$store.toast.show(this.words.claimedNotice);
        } catch (e) {
            const code = e.response?.data?.errors?.voucher_code?.[0];
            this.error = this.words.errors[code] || this.words.claimFailed;
            await landed;
            if (code === 'voucher_exhausted') item.exhausted = true;
            else reset();
        }
    },
});

export const accountVouchersPage = () => ({
    ...ticket,
    words: {},
    items: [],
    tab: 'available',
    error: '',
    loading: true,
    failed: false,

    init() {
        this.words = pageData('tf-account-vouchers-data');
        this.soonClass = this.words.locked ? 'is-soon' : '';
        this.load();
    },
    get tabs() {
        return ['available', 'used', 'expired'].map((key) => ({ key, label: this.words.tabs[key] + ' (' + this.items.filter((item) => item.status === key).length + ')' }));
    },
    get shown() { return this.items.filter((item) => item.status === this.tab); },
    get isEmpty() { return !this.loading && !this.failed && !this.shown.length; },
    get hasItems() { return !this.loading && !this.failed && this.shown.length > 0; },
    get hasUsable() { return this.hasItems && this.tab === 'available'; },
    canTear(item) { return !this.words.locked && item.status === 'available'; },
    stubText(item) { return item.status === 'available' ? this.words.soon : this.words.tabs[item.status]; },
    tearLabel(item) { return `${this.words.use}: ${this.title(item)}`; },
    async onTorn(item, event) {
        const { landed, reset } = event.detail;
        this.error = '';
        try {
            await applyStoredVoucher(item.code);
            await landed;
            window.location.assign(this.words.cart);
        } catch (e) {
            const code = e.response?.data?.errors?.voucher_code?.[0];
            this.error = code === 'voucher_min_subtotal' ? this.words.needMin.replace('{amount}', rupiah(item.min_subtotal)) : (this.words.errors[code] || this.words.useFailed);
            await landed;
            reset();
        }
    },
    setTab(key) { this.tab = key; this.error = ''; },
    tabClass(entry) { return entry.key === this.tab ? 'is-on' : ''; },
    tabCurrent(entry) { return entry.key === this.tab ? 'true' : 'false'; },
    cardClass(item) { return [item.status === 'available' ? this.soonClass : 'is-off', item.kind === 'shipping' ? 'is-shipping' : ''].join(' '); },
    async load() {
        this.loading = true;
        this.failed = false;
        try {
            const { data } = await api.get('/account/vouchers');
            this.items = data.data.items;
        } catch (e) {
            if (e.response?.status === 401) { window.location.assign(this.words.signIn); return; }
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },
});
