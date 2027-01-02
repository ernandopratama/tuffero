import { courierInitials, courierLogo, etdText } from './couriers';
import api from './api';
import { buildLabel, printLabel, saveLabel } from './returnLabel';
import { inApp } from './nativeApp';
import { addressPicker, mix } from './addressPicker';
import { guestCaptcha, phoneOtp } from './phoneOtp';
import { reviewForm } from './reviewForm';
import { pageData } from './site';
import { copyText } from './copy';
import { openSupportChat } from './supportChat';
import { clearStoredVouchers, voucherPicker } from './voucherPicker';

// Null = harga disembunyikan server (D-305).
export const rupiah = (n) => (n === null ? 'Rp•••.•••' : `Rp${Number(n).toLocaleString('id-ID')}`);
const productName = (item) => (item.variant_name === 'Standar' ? item.product_name : `${item.product_name} ${item.variant_name}`);

export const cartPage = () => mix(voucherPicker(), {
    cart: null,
    loading: true,
    failed: false,
    busy: false,
    words: {},
    voucherBase: null,

    init() {
        this.words = pageData('tf-cart-data');
        this.load();
    },
    get hasVouchers() { return this.vouchersLoaded && this.vouchers.length > 0; },
    get voucherCountText() { return this.fill(this.words.voucherCount, this.vouchers.length); },
    // Kosong: member diajak mengklaim, tamu diajak masuk dulu (klaim butuh akun, D-072). Sebelum selesai dimuat: teks lama.
    get voucherHint() {
        if (!this.vouchersLoaded) return this.words.voucherHint;
        return this.words.customer ? this.words.voucherEmptyMember : this.words.voucherEmptyGuest;
    },
    get voucherBarText() {
        if (!this.hasVoucher) return this.words.voucherOpen;
        return this.words.voucherAppliedBar.replace('{n}', this.applied.length).replace('{amount}', rupiah(this.voucherTotal));
    },
    // Daftar dan pilihan tersimpan diperiksa ulang tiap subtotal berubah, karena kelayakan voucher bergantung padanya.
    async loadVouchers() {
        this.voucherBase = this.cart?.subtotal ?? null;
        await this.loadVoucherList();
        await this.restoreVouchers();
    },
    rupiah,
    productName,
    photoUrl(item) { return encodeURI(item.photo); },
    insufficient(item) { return this.words.insufficient.replace('{n}', item.available); },
    removeLabel(item) { return this.words.removeLabel.replace('{name}', productName(item)); },
    // Total bar = subtotal produk tercentang dikurangi voucher yang dipilih (diskon dari server lewat voucherPicker); ongkir dihitung di checkout.
    get payable() { return Math.max(0, (this.cart?.subtotal ?? 0) - this.voucherTotal); },
    get payableText() { return rupiah(this.cart?.subtotal === null ? null : this.payable); },
    // Hemat = diskon produk + voucher.
    get totalSaving() { return (this.cart?.saving ?? 0) + this.voucherTotal; },
    get hasSaving() { return this.totalSaving > 0; },
    get savingText() { return rupiah(this.totalSaving); },
    hasOff(item) { return item.normal > item.price; },
    offText(item) { return '-' + Math.round((1 - item.price / item.normal) * 100) + '%'; },
    get ready() { return !this.loading && !this.failed; },
    get empty() { return this.ready && !this.cart.items.length; },
    get filled() { return this.ready && this.cart.items.length > 0; },
    // Centang menentukan produk yang dihitung di total dan dibeli saat checkout (disimpan di session lewat PUT /cart/selection); Hapus (n) menghapus yang tercentang.
    selectSeq: 0,
    get active() { return this.cart.items.filter((item) => item.issue !== 'unavailable'); },
    get gone() { return this.cart.items.filter((item) => item.issue === 'unavailable'); },
    get selectedItems() { return this.active.filter((item) => item.selected); },
    get allSelected() { return this.active.length > 0 && this.selectedItems.length === this.active.length; },
    isSelected(item) { return !!item.selected; },
    toggle(item) { return this.select(this.selectedItems.map((i) => i.sku).filter((sku) => sku !== item.sku).concat(item.selected ? [] : [item.sku])); },
    toggleAll() { return this.select(this.allSelected ? [] : this.active.map((item) => item.sku)); },
    // Total langsung dihitung di browser supaya terasa instan; respons server (sumber kebenaran) menggantikannya.
    select(skus) {
        const wanted = new Set(skus);
        this.updateError = '';
        this.cart.items.forEach((item) => { item.selected = item.issue !== 'unavailable' && wanted.has(item.sku); });
        const picked = this.cart.items.filter((item) => item.selected);
        if (this.cart.subtotal !== null) this.cart.subtotal = picked.reduce((sum, item) => sum + item.line_total, 0);
        this.cart.saving = picked.reduce((sum, item) => sum + Math.max(0, item.normal - item.price) * item.quantity, 0);
        this.cart.can_checkout = picked.length > 0 && picked.every((item) => !item.issue);
        const seq = ++this.selectSeq;
        return api.put('/cart/selection', { skus: picked.map((item) => item.sku) })
            .then(({ data }) => { if (seq === this.selectSeq) this.apply(data); })
            .catch(() => { this.updateError = this.words.updateFailed; this.load(); });
    },
    fill(text, n) { return text.replace('{n}', n); },
    hasVariant(item) { return item.variant_name && item.variant_name !== 'Standar'; },
    variantText(item) { return this.words.variant.replace('{name}', item.variant_name); },
    selectLabel(item) { return this.words.selectLabel.replace('{name}', productName(item)); },
    get countText() { return this.fill(this.words.count, this.cart.items.length); },
    get selectAllText() { return this.fill(this.words.selectAll, this.active.length); },
    get removeSelectedText() { return this.fill(this.words.removeSelected, this.selectedItems.length); },
    get unavailableText() { return this.fill(this.words.unavailableTitle, this.gone.length); },
    get totalText() { return this.fill(this.words.total, this.selectedItems.length); },
    get checkoutText() { return this.fill(this.words.checkoutCount, this.selectedItems.length); },
    apply(data) {
        this.cart = data.data;
        this.$store.cart.count = data.data.count;
        // Kelayakan voucher bergantung pada subtotal, jadi daftar dimuat ulang saat subtotal berubah.
        if (data.data.subtotal !== this.voucherBase) this.loadVouchers();
    },
    async load() {
        this.loading = true;
        this.failed = false;
        try {
            const { data } = await api.get('/cart');
            this.apply(data);
        } catch {
            this.failed = true;
        } finally {
            this.loading = false;
        }
    },
    async run(request, done) {
        this.busy = true;
        try {
            const { data } = await request();
            this.apply(data);
            if (done) this.$store.toast.show(done);
        } catch {
            this.$store.toast.show(this.words.updateFailed, 'error');
        } finally {
            this.busy = false;
        }
    },
    setQuantity(item, quantity) { return this.run(() => api.patch(`/cart/items/${encodeURIComponent(item.sku)}`, { quantity })); },
    inc(item) { return this.setQuantity(item, item.quantity + 1); },
    dec(item) { return this.setQuantity(item, item.quantity - 1); },
    removing: '',
    isRemoving(item) { return this.removing === item.sku; },
    // Baris baru hilang setelah animasi buang sampah (400ms) selesai, kecuali pengguna memilih kurangi gerak.
    async remove(item) {
        this.removing = item.sku;
        const wait = new Promise((done) => setTimeout(done, matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 400));
        await this.run(async () => {
            const response = await api.delete(`/cart/items/${encodeURIComponent(item.sku)}`);
            await wait;
            return response;
        }, this.words.removed);
        this.removing = '';
    },
    // Satu permintaan per produk lewat API hapus yang sudah ada; tiap respons langsung dipakai agar keranjang tidak basi bila salah satu gagal.
    async removeMany(items) {
        this.busy = true;
        try {
            for (const item of [...items]) {
                const { data } = await api.delete(`/cart/items/${encodeURIComponent(item.sku)}`);
                this.apply(data);
            }
            this.$store.toast.show(this.words.removed);
        } catch {
            this.$store.toast.show(this.words.updateFailed, 'error');
        } finally {
            this.busy = false;
        }
    },
});

const ADDRESS_FIELDS = ['street', 'district', 'city', 'province', 'postal_code'];
const CONTACT_FIELDS = ['customer_name', 'customer_email', 'customer_phone'];
// Nomor boleh diketik 0812..., 62812..., +62812..., atau 812... (server menyeragamkan ke +628...). Tampil sebagai 0812-3456-7890, bentuk yang dikenal semua usia.
const phoneDigits = (phone) => String(phone || '').replace(/\D/g, '').replace(/^(62|0)/, '');
const prettyPhone = (phone) => { const d = phoneDigits(phone); return d ? `0${d}`.replace(/^(\d{4})(\d{4})(\d+)$/, '$1-$2-$3') : ''; };
const contactFrom = (address) => ({ customer_name: address.recipient_name, customer_phone: prettyPhone(address.phone) });
// Tinggi kotak Alamat lengkap mengikuti isinya; CSS field-sizing menangani browser baru, ini untuk yang belum mendukungnya.
const fitArea = (el) => {
    if (!el || CSS.supports?.('field-sizing', 'content')) return;
    el.style.height = 'auto';
    el.style.height = `${el.scrollHeight}px`;
};

// Posisi truk (0 sampai 1) per status paket Biteship. Status bermasalah tidak maju: tertahan di titik terakhir, kembali ke gudang bila dikembalikan.
const CARRIER_ROUTE = { confirmed: 0.08, allocated: 0.18, picking_up: 0.3, picked: 0.5, in_transit: 0.65, dropping_off: 0.85, delivered: 1, on_hold: 0.55, courier_not_found: 0.08, cancelled: 0, return_in_transit: 0.5, returned: 0, rejected: 0, disposed: 0 };
// Paket tidak akan sampai ke pelanggan: tahap 4 berhenti.
const FAILED_CARRIER = ['cancelled', 'return_in_transit', 'returned', 'rejected', 'disposed'];
const PROBLEM_CARRIER = ['on_hold', 'courier_not_found', 'cancelled', 'return_in_transit', 'returned', 'rejected', 'disposed'];

export const checkoutPage = () => mix(addressPicker('co'), voucherPicker(), phoneOtp(), guestCaptcha(), {
        cart: null,
        loading: true,
        loadFailed: false,
        form: { customer_name: '', customer_email: '', customer_phone: '', street: '', district: '', city: '', province: '', postal_code: '' },
        errors: {},
        formError: '',
        // D-161: batas pesanan belum dibayar tercapai; pesannya punya tautan sendiri di halaman.
        unpaidLimit: false,
        submitting: false,
        // Tombol bayar di ringkasan sudah terlihat: bilah bayar menempel (HP dan tablet) disembunyikan.
        submitInView: false,
        rates: [],
        ratesLoading: false,
        ratesFailed: false,
        selected: null,
        ratesRequest: 0,
        // Sama untuk semua percobaan di halaman ini: kirim ganda tidak membuat pesanan ganda.
        idempotencyKey: Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join(''),
        isCustomer: false,
        addresses: [],
        addressId: '',
        saveAddress: false,
        saveLabel: '',
        words: {},
        // Ongkir baru dicek setelah pelanggan menyimpan alamat (D-075): satu panggilan Biteship per alamat, bukan per ketikan.
        addressConfirmed: false,
        // Modal "alamat sudah benar?" tampil bersama loading selimut sementara tarif ongkir dimuat; tampilan baru muncul setelah pelanggan setuju dan tarif siap.
        confirming: false,
        accepting: false,
        confirmPromise: null,
        confirmToken: 0,

        init() {
            this.words = pageData('tf-checkout-data');
            this.saveLabel = this.words.saveLabelDefault;
            this.initAddressPicker();
            this.cartReady = this.loadCart();
            this.loadAccount();
            this.watchSubmitInView();
            // Dialog konfirmasi alamat ada di body (di luar .tf): selama terbuka, halaman di belakangnya inert supaya fokus keyboard dan pembaca layar tidak keluar dari dialog.
            this.$watch('confirming', (open) => document.querySelector('.tf')?.toggleAttribute('inert', open));
            this.$watch('form.street', () => this.$nextTick(() => fitArea(document.getElementById('co-street'))));
        },
        fitArea,
        // Nomor dirapikan saat kolom ditinggalkan, hanya bila sudah lengkap; ketikan yang belum lengkap dibiarkan apa adanya.
        tidyPhone() {
            if (/^8\d{8,11}$/.test(phoneDigits(this.form.customer_phone))) this.form.customer_phone = prettyPhone(this.form.customer_phone);
        },
        // Selama peta mencari alamat, tombol lanjut dikunci supaya titik yang setengah jadi tidak ikut terkirim.
        get mapBusy() { return !this.addressConfirmed && this.pinFinding; },
        get confirmPinText() { return this.pinAddress || this.words.map.confirmPinSet; },
        get lockSubmit() { return this.submitting || this.mapBusy; },
        rupiah,
        productName,
        get ready() { return !this.loading && !this.loadFailed; },
        // Hanya produk yang dicentang di keranjang yang ikut checkout.
        get lines() { return (this.cart?.items ?? []).filter((item) => item.selected); },
        get empty() { return this.ready && !this.lines.length; },
        get blocked() { return this.ready && this.lines.length > 0 && !this.cart.can_checkout; },
        get canFill() { return this.ready && this.lines.length > 0 && this.cart.can_checkout; },
        get fee() { return this.selected?.fee ?? null; },
        get hasSaving() { return (this.cart?.saving ?? 0) > 0; },
        get savingText() { return rupiah(this.cart.saving); },
        // Potongan gratis ongkir tidak pernah melebihi ongkir yang dipilih; server menghitung ulang saat pesanan dibuat.
        get shipDiscount() { return Math.min(this.shippingDiscount, this.fee ?? 0); },
        get total() { return (this.cart?.subtotal ?? 0) - this.discount + (this.fee ?? 0) - this.shipDiscount; },
        voucherContext() { return this.selected ? { shipping_fee: this.selected.fee, province: this.form.province } : {}; },
        get feeText() { return this.fee === null ? this.words.shippingPending : rupiah(this.fee); },
        get subtotalText() { return rupiah(this.cart?.subtotal ?? 0); },
        get totalText() { return rupiah(this.total); },
        get leadText() { return this.isCustomer ? this.words.leadSignedIn : this.words.lead; },
        get submitText() {
            if (this.submitting) return this.words.submitting;
            return this.fee === null ? this.words.submit : `${this.words.submit} (${this.totalText})`;
        },
        // Teks bantu di atas tombol bayar: langkah berikutnya yang belum selesai. Tombol tetap aktif; submit() menjelaskan dan mengarahkan ke langkahnya.
        get submitHint() {
            if (!this.addressConfirmed) return this.words.hint.address;
            if (!this.phoneOk) return this.words.otp.needed;
            if (!this.selected) return this.words.hint.courier;
            return '';
        },
        // Tamu: setelah alamat dibenarkan, tombol bayar tidak bisa dipakai sebelum kurir (dan verifikasi WhatsApp bila OTP menyala) selesai. Ditekan saat belum siap, tombol berubah abu-abu bergaris merah 2 detik (submitFlash). Server tetap memeriksa semuanya.
        // Sebelum alamat dibenarkan, tombol bayar justru langkahnya: memeriksa isian lalu membuka konfirmasi alamat dan ongkir.
        submitFlash: false,
        get submitBlocked() { return !this.isCustomer && this.addressConfirmed && (!this.phoneOk || !this.selected); },
        get submitClass() { return this.submitFlash ? 'is-blocked' : ''; },
        flashSubmit() {
            this.submitFlash = true;
            clearTimeout(this.submitFlashTimer);
            this.submitFlashTimer = setTimeout(() => { this.submitFlash = false; }, 2000);
        },
        // Tombol simpan alamat sudah digabung ke tombol bayar, jadi bilah bayar menempel juga tampil sebelum alamat dibenarkan.
        get barOn() { return !this.submitInView; },
        get barClass() { return this.barOn ? 'is-on' : ''; },
        get barLabel() { return this.fee === null ? this.words.barNoShipping : this.words.grandTotal; },
        get barButtonText() { return this.submitting ? this.words.submitting : this.words.submitShort; },
        // Tampilan FigCraft 04: kartu alamat, kartu kurir, daftar item, ringkasan tagihan.
        get itemsCount() { return this.lines.length; },
        get itemsTitle() { return this.words.itemsTitle.replace(':count', this.itemsCount); },
        get productsTotalText() { return this.words.productsTotal.replace(':count', this.itemsCount); },
        get shippingText() { return this.selected ? `${this.words.shippingTotal} (${this.selected.label})` : this.words.shippingTotal; },
        get phoneText() { return prettyPhone(this.form.customer_phone); },
        get addressBadge() { return this.addresses.find((a) => a.id === this.addressId)?.label || this.words.addressSaved; },
        get courierTileClass() { return { 'is-set': !!this.selected, 'is-error': !!this.errors.courier }; },
        hasVariant(item) { return item.variant_name && item.variant_name !== 'Standar'; },
        variantText(item) { return this.words.variant.replace(':name', item.variant_name); },
        qtyText(item) { return this.words.qty.replace(':count', item.quantity); },
        eachText(item) { return this.words.each.replace(':price', rupiah(item.price)); },
        photoUrl(item) { return encodeURI(item.photo); },
        // Modal 04b: pilihan baru dipakai hanya setelah Terapkan, Batal mengembalikan pilihan lama.
        draft: null,
        openShipping() {
            if (!this.phoneOk) return;
            if (this.ratesFailed && !this.ratesLoading) this.retryRates();
            this.draft = this.selected;
            this.$refs.shipDialog.showModal();
        },
        isDraft(rate) { return this.draft?.courier === rate.courier && this.draft?.service === rate.service; },
        pickDraft(rate) { this.draft = rate; },
        applyShipping() {
            if (this.draft) this.pickRate(this.draft);
            this.closeShipping();
            this.$nextTick(() => document.getElementById('co-courier')?.focus());
        },
        closeShipping() { this.$refs.shipDialog.close(); },
        clearDraft() { this.draft = null; },
        shippingBackdrop(event) { if (event.target === this.$refs.shipDialog) this.closeShipping(); },
        backToEdit() {
            this.editAddress();
            this.$nextTick(() => document.getElementById('co-ship')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        },
        get canSaveAddress() { return this.isCustomer && !this.addressId && this.addresses.length < 10; },
        get hasRates() { return this.rates.length > 0; },
        // Hanya urutan tampilan: termurah dulu. Pilihan, ongkir, dan hitungan server tidak berubah.
        get sortedRates() { return [...this.rates].sort((a, b) => a.fee - b.fee); },
        isCheapest(rate) { return this.rates.length > 1 && rate.fee === Math.min(...this.rates.map((r) => r.fee)); },
        watchSubmitInView() {
            let frame = 0;
            const check = () => {
                frame = 0;
                const button = document.querySelector('.tf-co-submit');
                const box = button?.getBoundingClientRect();
                this.submitInView = !!box && box.top < window.innerHeight && box.bottom > 0;
            };
            const schedule = () => { if (!frame) frame = requestAnimationFrame(check); };
            window.addEventListener('scroll', schedule, { passive: true });
            window.addEventListener('resize', schedule);
            this.$watch('addressConfirmed', () => this.$nextTick(schedule));
            schedule();
        },
        get courierHint() { return !this.addressConfirmed; },
        get noRates() { return this.addressConfirmed && !this.ratesLoading && !this.ratesFailed && !this.rates.length; },
        get addressSummary() {
            const f = this.form;
            return [f.street, `${f.district}, ${f.city}`, `${f.province} ${f.postal_code}`];
        },
        // Pemeriksaan ringan sebelum memanggil ongkir; server tetap memvalidasi ulang saat pesanan dibuat.
        confirmAddress() {
            if (this.confirming || this.mapBusy) return;
            const f = this.form;
            const errors = {};
            // Semua isian wajib diperiksa sebelum ongkir. Titik rumah opsional sejak peta tidak tampil di checkout (D-221): dikirim bila ada (GPS atau alamat akun).
            if (!f.customer_name.trim()) errors.customer_name = 'name_required';
            // Email tamu opsional; bila diisi harus berformat email.
            if (!this.isCustomer && f.customer_email.trim() !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.customer_email.trim())) errors.customer_email = 'email_invalid';
            if (!/^8\d{8,11}$/.test(phoneDigits(f.customer_phone))) errors.customer_phone = 'phone_invalid';
            if (!f.street.trim()) errors.street = 'street_required';
            if (!f.province.trim()) errors.province = 'province_required';
            if (!f.district.trim()) errors.district = 'district_required';
            if (!f.city.trim()) errors.city = 'city_required';
            if (!/^\d{5}$/.test(f.postal_code)) errors.postal_code = 'postal_invalid';
            Object.entries(errors).forEach(([key, code]) => { this.errors[key] = this.words.errors[code]; });
            if (Object.keys(errors).length) {
                this.goToError();
                return;
            }
            this.combo = '';
            this.formError = '';
            this.confirming = true;
            this.accepting = false;
            this.confirmPromise = this.loadRates(f.postal_code);
            this.confirmToken = this.ratesRequest;
            this.$nextTick(() => document.getElementById('co-confirm-yes')?.focus());
        },
        // Pelanggan membenarkan alamat: lanjut ke tampilan kurir begitu tarif selesai dimuat.
        async acceptAddress() {
            if (!this.confirming || this.accepting) return;
            this.accepting = true;
            const token = this.confirmToken;
            await this.confirmPromise;
            if (!this.confirming || token !== this.ratesRequest) return;
            this.confirming = false;
            this.accepting = false;
            this.addressConfirmed = true;
            // Voucher yang dipilih sebelum nomor dan alamat diisi (mis. dari keranjang) diperiksa ulang sekarang, supaya batas per nomor
            // dan per alamat (D-147) ketahuan sebelum membayar, bukan saat tombol bayar ditekan.
            if (this.applied.length) this.restoreVouchers();
            this.$nextTick(() => document.getElementById('co-courier')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
            this.probeOtp();
        },
        onEscape() { if (this.confirming) this.editAddress(); },
        get confirmChecking() { return this.ratesLoading; },
        get confirmDone() { return !this.ratesLoading && !this.ratesFailed; },
        get confirmFailed() { return !this.ratesLoading && this.ratesFailed; },
        editAddress() {
            this.confirming = false;
            this.accepting = false;
            this.addressConfirmed = false;
            this.ratesRequest += 1;
            this.rates = [];
            this.selected = null;
            this.ratesFailed = false;
            this.ratesLoading = false;
            this.resetOtp();
            this.$nextTick(() => document.getElementById('co-street')?.focus());
        },
        retryRates() { return this.loadRates(this.form.postal_code); },
        rateKey(rate) { return `${rate.courier}-${rate.service}`; },
        isSelected(rate) { return this.selected?.courier === rate.courier && this.selected?.service === rate.service; },
        pickRate(rate) {
            this.selected = rate;
            delete this.errors.courier;
            delete this.errors.service;
            this.formError = this.errors.cart || this.errors.shipping || '';
            // Potongan gratis ongkir bergantung pada ongkir dan provinsi: periksa ulang voucher yang dipakai.
            if (this.applied.some((item) => this.isShippingVoucher(item))) this.restoreVouchers();
        },
        courierLogo(rate) { return courierLogo(rate.courier); },
        courierInitials(rate) { return courierInitials(rate.courier); },
        etdText(rate) { return etdText(rate, this.words.etd); },
        rateClass(rate) { return this.isSelected(rate) ? 'is-selected' : ''; },
        addressLabel(address) { return `${address.label} · ${address.street}`; },
        lineLabel(item) { return `${item.quantity} × ${productName(item)}`; },
        // Satu cara untuk galat browser dan server: galat pertama menurut urutan di layar (kolom aria-invalid, atau pesan
        // data-tf-error yang menunjuk id untuk difokuskan) digulir ke tengah layar supaya tidak tertutup header atau bilah bawah, lalu difokuskan.
        goToError() {
            this.$nextTick(() => {
                const target = document.querySelector('.tf-checkout [aria-invalid="true"], .tf-checkout [data-tf-error]');
                if (!target) return;
                target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                (target.dataset.tfError ? document.getElementById(target.dataset.tfError) : target)?.focus({ preventScroll: true });
            });
        },
        clearError(key) { delete this.errors[key]; },
        invalid(key) { return !!this.errors[key]; },
        errorFor(key) { return this.errors[key]; },
        fieldClass(key) { return this.errors[key] ? 'is-error' : ''; },

        async loadCart() {
            this.loading = true;
            this.loadFailed = false;
            try {
                const { data } = await api.get('/cart');
                this.cart = data.data;
                this.restoreVouchers();
            } catch {
                this.loadFailed = true;
            } finally {
                this.loading = false;
            }
        },
        async loadRates(code) {
            this.selected = null;
            this.rates = [];
            this.ratesFailed = false;
            if (!/^\d{5}$/.test(code)) return;
            const request = ++this.ratesRequest;
            this.ratesLoading = true;
            try {
                // Keranjang kosong: server menolak ongkir dengan 422 (alamat utama memuat tarif otomatis), jadi jangan panggil.
                await this.cartReady;
                if (request !== this.ratesRequest || !this.lines.length) return;
                const { data } = await api.post('/shipping/rates', { postal_code: code });
                if (request === this.ratesRequest) this.rates = data.data.rates;
            } catch {
                if (request === this.ratesRequest) this.ratesFailed = true;
            } finally {
                if (request === this.ratesRequest) this.ratesLoading = false;
            }
        },
        async submit() {
            if (this.submitting || this.mapBusy) return;
            if (!this.addressConfirmed) {
                this.formError = '';
                this.confirmAddress();
                return;
            }
            if (this.submitBlocked) this.flashSubmit();
            if (!this.phoneOk) {
                this.formError = this.words.otp.needed;
                document.getElementById('co-otp')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            if (!this.selected) {
                this.errors.courier = this.words.hint.courier;
                document.getElementById('co-courier')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            this.submitting = true;
            this.errors = {};
            this.formError = '';
            this.unpaidLimit = false;
            const form = this.form;
            try {
                // Member: kontak pemesan diambil server dari akun; nama dan nomor di formulir hanya untuk label pengiriman.
                const contact = this.isCustomer ? {} : { customer_name: form.customer_name, customer_email: form.customer_email, customer_phone: form.customer_phone };
                const recipient = this.isCustomer ? { recipient_name: form.customer_name, phone: form.customer_phone } : {};
                const captcha = await this.takeGuestCaptcha();
                const { data } = await api.post('/checkout', {
                    ...contact,
                    address: {
                        street: form.street, district: form.district, city: form.city, province: form.province, postal_code: form.postal_code,
                        ...recipient,
                        ...this.pinPayload(),
                    },
                    courier: this.selected?.courier ?? '',
                    service: this.selected?.service ?? '',
                    voucher_codes: this.appliedCodes,
                    ...(captcha ? { captcha_token: captcha } : {}),
                }, { 'Idempotency-Key': this.idempotencyKey });
                const { public_ref: ref, token } = data.data;
                clearStoredVouchers();
                await this.storeAddress();
                window.location.href = `/pesanan/${ref}${token ? `#t=${token}` : ''}`;
            } catch (e) {
                this.submitting = false;
                this.resetGuestCaptcha();
                const status = e.response?.status;
                // Pemesanan dikunci saat halaman ini masih terbuka (D-304): muat ulang menampilkan penjelasannya.
                if (e.response?.data?.message === 'orders_locked') { window.location.reload(); return; }
                if (status === 422) {
                    const fields = e.response.data.errors || {};
                    // Akun belum lengkap (email atau WhatsApp belum terverifikasi): lengkapi di halaman Akun.
                    if (fields.account?.[0] === 'account_incomplete') {
                        window.location.href = '/akun';
                        return;
                    }
                    if (fields.orders?.[0] === 'unpaid_limit_reached') {
                        this.unpaidLimit = true;
                        // Dikirim dari bilah bayar menempel (HP): bawa pesan ke layar.
                        this.$nextTick(() => document.getElementById('co-unpaid')?.scrollIntoView({ behavior: 'smooth', block: 'center' }));
                        return;
                    }
                    this.errors = Object.fromEntries(Object.entries(fields).map(([key, [value]]) => [key.replace('address.', ''), this.words.errors[value] || value]));
                    // Penerima member (address.recipient_name, address.phone) memakai kolom nama dan nomor di formulir.
                    if (this.errors.recipient_name) this.errors.customer_name = this.errors.recipient_name;
                    if (this.errors.phone) this.errors.customer_phone = this.errors.phone;
                    this.formError = this.errors.cart || this.errors.shipping || this.errors.courier || this.errors.voucher_code || this.errors.orders || this.errors.captcha || '';
                    // Titik ditolak server (mis. di luar Indonesia): tanpa peta pembeli tidak bisa menggesernya, jadi titik dihapus dan pesanan boleh lanjut tanpa titik.
                    if (this.errors.latitude || this.errors.longitude) {
                        this.resetPin();
                        this.errors.latitude = this.words.map.gpsInvalid;
                        delete this.errors.longitude;
                    }
                    // Alamat, data pemesan, atau titik ditolak server: buka lagi isiannya supaya pesan galat terlihat.
                    if ([...ADDRESS_FIELDS, ...CONTACT_FIELDS, 'latitude'].some((key) => this.errors[key])) this.addressConfirmed = false;
                    // Voucher ditolak server: lepas supaya pelanggan bisa memilih ulang tanpa terjebak.
                    if (fields.voucher_code?.[0] === 'voucher_used') this.voucherNotice = this.usedNoticeText(this.appliedCodes);
                    if (this.errors.voucher_code) this.clearVouchers();
                    this.goToError();
                } else {
                    this.formError = status === 429 ? this.words.tooMany : this.words.failed;
                    this.goToError();
                }
            }
        },
        // Pelanggan yang masuk: isi yang masih kosong dari profil dan alamat utama. Yang sudah diketik tidak ditimpa. Server tetap memvalidasi semuanya.
        fillEmpty(values) {
            Object.entries(values).forEach(([key, value]) => { if (!this.form[key] && value) this.form[key] = value; });
        },
        // Alamat tersimpan dipilih lewat modal (ala Shopee): pilihan baru dipakai hanya setelah "Gunakan alamat ini"; "Isi alamat lain" membuka formulir manual.
        addrDraft: '',
        get hasSaved() { return this.isCustomer && this.addresses.length > 0; },
        get savedCountText() { return this.words.savedCount.replace(':count', this.addresses.length); },
        openAddresses() {
            this.addrDraft = this.addresses.some((a) => a.id === this.addressId) ? this.addressId : (this.addresses[0]?.id ?? '');
            this.$refs.addrDialog.showModal();
        },
        closeAddresses() { this.$refs.addrDialog.close(); },
        clearAddrDraft() { this.addrDraft = ''; },
        addrBackdrop(event) { if (event.target === this.$refs.addrDialog) this.closeAddresses(); },
        isAddrDraft(address) { return this.addrDraft === address.id; },
        pickAddrDraft(address) { this.addrDraft = address.id; },
        addrWho(address) { return `${address.recipient_name} · ${prettyPhone(address.phone)}`; },
        addrLines(address) { return [address.street, `${address.district}, ${address.city}`, `${address.province} ${address.postal_code}`]; },
        applyAddress() {
            const id = this.addrDraft;
            this.closeAddresses();
            if (id !== '') this.selectAddress(id);
        },
        manualAddress() {
            this.closeAddresses();
            this.selectAddress('');
            this.$nextTick(() => document.getElementById('co-street')?.focus());
        },
        // Id kosong = alamat baru: formulir dikosongkan dan alamatnya disimpan ke akun (bisa dimatikan) setelah pesanan dibuat.
        selectAddress(id) {
            this.addressId = id;
            this.saveAddress = id === '';
            const address = this.addresses.find((a) => a.id === id);
            ADDRESS_FIELDS.forEach((key) => { this.form[key] = address ? address[key] : ''; delete this.errors[key]; });
            if (address) Object.assign(this.form, contactFrom(address));
            this.auto = {};
            this.editAddress();
            this.useSaved(address);
        },
        // Alamat dari akun sudah pernah disimpan pelanggan: titiknya dipakai dan ongkir langsung dimuat tanpa klik tambahan (D-077).
        useSaved(address) {
            if (!address) {
                this.resetPin();
                return;
            }
            this.usePin(address.latitude, address.longitude);
            this.addressConfirmed = true;
            this.loadRates(this.form.postal_code);
        },
        async loadAccount() {
            if (!this.words.customer) return;
            this.isCustomer = true;
            // Alamat baru dari member disimpan otomatis setelah pesanan dibuat; kotaknya bisa dimatikan.
            this.saveAddress = true;
            try {
                const [profile, saved] = await Promise.all([api.get('/account/profile'), api.get('/account/addresses')]);
                this.addresses = saved.data.data.items;
                const main = this.addresses[0];
                this.fillEmpty({ ...(main ? contactFrom(main) : {}), customer_email: profile.data.data.email });
                this.fillEmpty({ customer_name: profile.data.data.name, customer_phone: prettyPhone(profile.data.data.phone) });
                if (main && ADDRESS_FIELDS.every((key) => !this.form[key])) {
                    this.addressId = main.id;
                    ADDRESS_FIELDS.forEach((key) => { this.form[key] = main[key]; });
                    this.useSaved(main);
                }
            } catch { /* Gagal memuat bukan halangan: formulir tetap bisa diisi manual. */ }
        },
        // Pesanan sudah dibuat, jadi gagal menyimpan alamat tidak boleh menghalangi pelanggan.
        async storeAddress() {
            if (!this.isCustomer || this.addressId || !this.saveAddress) return;
            // Alamat yang sama persis sudah tersimpan: tidak ditambah lagi, supaya pesanan berikutnya tidak menumpuk duplikat.
            const f = this.form;
            if (this.addresses.some((a) => a.recipient_name === f.customer_name && phoneDigits(a.phone) === phoneDigits(f.customer_phone) && ADDRESS_FIELDS.every((key) => a[key] === f[key]))) return;
            try {
                await api.post('/account/addresses', {
                    label: this.saveLabel || this.words.saveLabelDefault,
                    recipient_name: this.form.customer_name,
                    phone: this.form.customer_phone,
                    ...Object.fromEntries(ADDRESS_FIELDS.map((key) => [key, this.form[key]])),
                    ...this.pinPayload(),
                });
            } catch { /* lihat komentar di atas */ }
        },
});

// snap.js dimuat hanya saat pelanggan menekan Bayar, bukan di setiap halaman.
let snapLoading = null;
const loadSnap = ({ snapJs, clientKey }) => {
    if (window.snap) return Promise.resolve();
    snapLoading ??= new Promise((resolve, reject) => {
        const script = Object.assign(document.createElement('script'), { src: snapJs, onload: resolve, onerror: () => { snapLoading = null; reject(new Error('snap.js')); } });
        script.dataset.clientKey = clientKey;
        document.head.appendChild(script);
    });
    return snapLoading;
};

const STEP_INDEX = { pending_payment: 1, paid: 2, processing: 2, shipped: 3, completed: 4 };
// Langkah atas (Keranjang, Pembayaran, Pengiriman, Selesai) dan tahap kartu status (FigCraft 05/06).
const FLOW_INDEX = { pending_payment: 1, paid: 2, processing: 2, shipped: 2, completed: 3 };
const STAGE_INDEX = { paid: 1, processing: 1, shipped: 2, completed: 4 };
const VIEW = { awaiting_approval: 'review', rejected: 'closed', pending_payment: 'pay', expired: 'expired', paid: 'progress', processing: 'progress', shipped: 'progress', completed: 'done', cancelled: 'closed', refunded: 'closed' };
// Tahap pengajuan retur/refund -> lencana di halaman retur; tahap yang tidak disebut = 'process'.
const RETURN_BADGE = { claimReview: 'review', review: 'review', decide: 'review', evidence: 'action', ready: 'action', issued: 'action', sendSelf: 'action', expired: 'action', resent: 'done', voucher: 'done', refunded: 'done', rejected: 'rejected', closed: 'closed' };
const waLink = (phone) => { const digits = String(phone || '').replace(/\D/g, '').replace(/^0/, '62'); return digits ? `https://wa.me/${digits}` : ''; };
const locale = () => (document.documentElement.lang === 'en' ? 'en-GB' : 'id-ID');
// Toko di Malang: waktu ditampilkan dalam WIB apa pun zona waktu perangkat.
const wib = (value, options) => `${new Date(value).toLocaleString(locale(), { timeZone: 'Asia/Jakarta', ...options })} WIB`;

export const orderPage = () => mix(reviewForm(), {
    ref: '',
    // '' = rincian pesanan; 'returns' / 'reviews' = halaman /retur dan /penilaian (D-252).
    section: '',
    order: null,
    loading: true,
    notFound: false,
    failed: false,
    copied: false,
    // Riwayat per hub/kota dari kurir lewat Biteship (hanya saat paket sudah dikirim dan punya resi); '' | loading | ready | failed.
    hubEvents: [],
    hubState: '',
    proofUrls: [],
    now: Date.now(),
    // Selisih jam server terhadap jam perangkat (dari header Date), supaya batas bayar tidak salah di perangkat dengan jam meleset.
    skew: 0,
    reason: '',
    reasonCode: '',
    contact: '',
    channel: 'whatsapp',
    cancelBusy: false,
    cancelError: '',
    cancelNowBusy: false,
    cancelNowError: '',
    changeMethodBusy: false,
    changeMethodError: '',
    cancelDone: null,
    words: {},
    payConfig: null,
    payBusy: false,
    // Panel Snap tampil di dalam halaman; tetap terlihat setelah pending agar instruksi VA/QRIS tidak hilang.
    embedded: false,
    payError: '',
    // Galat dari jendela Snap hanya mengganti tampilan (11c); status pesanan tetap dibaca dari server.
    payFailed: false,
    checking: false,
    stillPending: false,
    // Tombol "Saya sudah membayar" dan pemeriksaan berkala hanya aktif setelah pembeli membuka pembayaran (diingat per pesanan selama sesi browser).
    payStarted: false,
    syncing: null,
    lastSync: 0,
    // Tamu wajib menyimpan tautan bertoken sebelum membayar. linkSaved diingat per pesanan di perangkat ini (localStorage); linkCopied membuka tombol X di modal.
    linkSaved: false,
    linkCopied: false,
    linkCopyFailed: false,

    init() {
        const data = pageData('tf-order-data');
        this.ref = data.ref;
        this.section = data.section || '';
        try { this.linkSaved = localStorage.getItem(`tf-link-saved-${this.ref}`) === '1'; } catch { /* storage diblokir: modal tampil lagi di kunjungan berikutnya */ }
        this.words = data.words;
        this.payConfig = data.pay;
        try { this.payStarted = sessionStorage.getItem(`tf-pay-${this.ref}`) === '1'; } catch { /* sessionStorage diblokir: tombol muncul lagi setelah Bayar ditekan */ }
        this.load();
        setInterval(() => { this.now = Date.now(); }, 1000);
        // Setiap 10 detik selama panel bayar terbuka dan tab terlihat; server membatasi panggilan ke Midtrans (cooldown 5 detik).
        setInterval(() => { this.autoCheck(); }, 10000);
        // Selama dicek admin: muat ulang tiap 30 detik supaya tombol Bayar muncul sendiri setelah disetujui.
        setInterval(() => { if (this.view === 'review' && !document.hidden) this.load(); }, 30000);
    },
    rupiah,
    productName,
    // Token ada di fragmen URL, jadi tidak terkirim ke server lewat log atau Referer. API menerimanya lewat header.
    headers() {
        const t = window.location.hash.startsWith('#t=') ? window.location.hash.slice(3) : '';
        return t ? { 'X-Order-Token': t } : {};
    },
    // Dibuka dari tautan pesan (D-272): data pribadi disamarkan dan tindakan dimatikan oleh server.
    get isLimited() { return this.shown && !!this.order.limited; },
    get shown() { return !this.loading && !this.notFound && !this.failed && !!this.order; },
    get hasDiscount() { return (this.order?.discount_total ?? 0) > 0; },
    get discountText() { return '-' + rupiah(this.order.discount_total); },
    get hasShippingDiscount() { return (this.order?.shipping_discount ?? 0) > 0; },
    get shippingDiscountText() { return '-' + rupiah(this.order.shipping_discount); },
    get stepIndex() { return STEP_INDEX[this.order?.status] ?? -1; },
    get statusText() { return this.words.status[this.order?.status] || [this.order?.status, '']; },
    // Pesanan Dikirim: badge dan kalimat pembuka mengikuti status paket Biteship (this.carrier), bukan hanya status pesanan.
    // Pengajuan batal masih berjalan: pesanan ditahan, jadi hero menampilkan itu dan bukan status kurir.
    get cancelOpen() { return ['submitted', 'validated'].includes(this.order?.cancellation?.status); },
    get statusTitle() { return this.cancelOpen ? this.words.cancelHold.badge : (this.carrier ? this.track.carrier[this.carrier] : this.statusText[0]); },
    get statusNote() { return this.cancelOpen ? this.words.cancelHold.note : (this.carrier ? this.track.carrierMessage[this.carrier].replace(':courier', this.courierText) : this.statusText[1]); },
    get isPending() { return this.order?.status === 'pending_payment'; },
    get showCancel() { return !!(this.order?.cancellation || this.order?.can_cancel); },
    get clock() {
        const expires = this.order?.expires_at;
        const s = expires ? Math.max(0, Math.floor((new Date(expires) - (this.now + this.skew)) / 1000)) : 0;
        return [Math.floor(s / 3600), Math.floor(s / 60) % 60, s % 60].map((part) => String(part).padStart(2, '0')).join(':');
    },
    get addressLines() {
        const a = this.order?.shipping_address;
        return a ? [`${a.recipient} (${a.phone})`, a.street, `${a.district}, ${a.city}`, `${a.province} ${a.postal_code}`] : [];
    },
    get courierText() { return this.order ? `${this.order.shipping_courier.toUpperCase()} ${this.order.shipping_service.toUpperCase()}` : ''; },
    get cancelStatus() { return this.words.cancelStatus[this.order?.cancellation?.status]; },
    stepClass(i) { return { 'is-done': i < this.stepIndex, 'is-now': i === this.stepIndex }; },
    stepCurrent(i) { return i === this.stepIndex ? 'step' : null; },
    stepNumber(i) { return i + 1; },
    lineLabel(item) { return `${item.quantity} × ${productName(item)}`; },
    setChannel(value) { this.channel = value; },
    get reasonCount() { return `${this.reason.length}/500`; },
    // Kontak balasan diisi dari data pesanan sesuai kanal; server tetap mencocokkannya.
    prefillContact() { this.contact = (this.channel === 'email' ? this.order?.customer_email : this.order?.customer_phone) || ''; },
    openCancel() { this.cancelError = ''; this.prefillContact(); this.$refs.cancelDialog.showModal(); },
    closeCancel() { this.$refs.cancelDialog.close(); },
    cancelBackdrop(event) { if (event.target === this.$refs.cancelDialog) this.closeCancel(); },
    closeDone() { this.$refs.doneDialog?.close(); },
    get isMemberOrder() { return this.order?.is_guest === false; },
    chatFromDone() {
        const { chat } = this.cancelDone.contact;
        this.closeDone();
        openSupportChat(chat, { topic: 'payment' });
    },
    doneBackdrop(event) { if (event.target === this.$refs.doneDialog) this.closeDone(); },
    // Pesanan belum dibayar: batal langsung tanpa persetujuan (D-138).
    // Tombol Bayar: tidak saat panel Snap terbuka atau pembatalan sedang diproses.
    get canPayNow() { return !this.embedded && !this.order?.cancel_pending; },
    openChangeMethod() { this.changeMethodError = ''; this.$refs.changeMethodDialog.showModal(); },
    closeChangeMethod() { this.$refs.changeMethodDialog.close(); },
    changeMethodBackdrop(event) { if (event.target === this.$refs.changeMethodDialog) this.closeChangeMethod(); },
    openCancelNow() { this.cancelNowError = ''; this.$refs.cancelNowDialog.showModal(); },
    closeCancelNow() { this.$refs.cancelNowDialog.close(); },
    cancelNowBackdrop(event) { if (event.target === this.$refs.cancelNowDialog) this.closeCancelNow(); },
    // Waktu bayar habis menurut jam server: halaman langsung berganti ke "kedaluwarsa" tanpa menunggu penjadwal menutup pesanan.
    get timeUp() { return this.order?.status === 'pending_payment' && !!this.order.expires_at && new Date(this.order.expires_at) <= this.now + this.skew; },
    get view() {
        if (!this.shown) return '';
        if (this.section) return 'sub';
        const view = this.timeUp ? 'expired' : (VIEW[this.order.status] ?? 'closed');
        return view === 'pay' && this.payFailed ? 'payFailed' : view;
    },
    get hasFlow() { return ['pay', 'payFailed', 'progress', 'done'].includes(this.view); },
    // Langkah pemesanan hanya di halaman pembayaran; halaman status (progress, selesai) sudah punya kartu tahap sendiri.
    get showFlow() { return this.hasFlow && this.view !== 'progress' && this.view !== 'done'; },
    get flowIndex() { return FLOW_INDEX[this.order?.status] ?? -1; },
    flowClass(i) { return { 'is-done': i < this.flowIndex, 'is-now': i === this.flowIndex }; },
    flowCurrent(i) { return i === this.flowIndex ? 'step' : null; },
    get stageIndex() { return STAGE_INDEX[this.order?.status] ?? 0; },
    // Tahap 3 (kurir) menampilkan status Biteship saat ada; tahap lain tetap.
    get stages() {
        const stage = this.carrier && this.words.carrierStage?.[this.carrier];
        const end = FAILED_CARRIER.includes(this.carrier) && this.words.carrierEnd;
        return stage ? this.words.stages.map((item, i) => (i === 2 ? stage : i === 3 && end ? end : item)) : this.words.stages;
    },
    stageClass(i) { return { 'is-done': i < this.stageIndex, 'is-now': i === this.stageIndex, 'is-issue': i === this.stageIndex && PROBLEM_CARRIER.includes(this.carrier) }; },
    stageCurrent(i) { return i === this.stageIndex ? 'step' : null; },
    stageTag(i) {
        const state = i < this.stageIndex ? 'done' : i === this.stageIndex ? 'now' : FAILED_CARRIER.includes(this.carrier) ? 'stopped' : 'next';
        return `${this.words.stageLabel.replace(':n', i + 1)} · ${this.words.stageState[state]}`;
    },
    get payEyebrow() { return this.words.payEyebrow.replace(':number', this.order.order_number); },
    // Menunggu persetujuan Admin Toko (D-132): tenggat cek = batas tahan stok (expires_at).
    get reviewDueText() { return this.words.reviewDue.replace(':date', wib(this.order.expires_at, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' })); },
    get payBeforeText() { return this.words.payBefore.replace(':date', wib(this.order.expires_at, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' })); },
    get howSteps() { return this.words.how.map((step) => step.replace(':amount', rupiah(this.order.total))); },
    get productsText() { return this.words.products.replace(':count', this.order.items.length); },
    get shippingWithText() { return this.words.shippingWith.replace(':courier', this.courierText); },
    get expiredText() { return this.words.expiredText.replace(':number', this.order.order_number); },
    get failedText() {
        return this.words.failedText.replace(':number', this.order.order_number).replace(':time', wib(this.order.expires_at, { hour: '2-digit', minute: '2-digit' }));
    },
    get headingText() { return this.cancelOpen ? this.words.cancelHold.heading : ((this.carrier && this.words.carrierHeading?.[this.carrier]) || this.words.heading[this.order.status] || this.statusTitle); },
    get thanksText() { return this.cancelOpen ? '' : this.words.thanks.replace(':name', this.order.customer_name); },
    chatAboutCancel() { openSupportChat(this.order.cancellation.contact.chat, { topic: 'payment' }); },
    get contactEmail() { return this.order?.cancellation?.contact?.email || ''; },
    get hasContact() { return !!this.order?.cancellation?.contact; },
    // Retur/refund dimulai dari chat (D-293): perihal dan pesanannya langsung terisi, CS yang mengirim form.
    askRefund() {
        const o = this.order;
        window.addEventListener('support-chat:asked', ({ detail }) => { if (detail === o.order_number && o.refund_state === 'open') o.refund_state = 'waiting'; }, { once: true });
        openSupportChat('', { topic: 'refund', order: o.order_number, contact: o.customer_email, name: o.customer_name });
    },
    // Tombol form yang sudah dibuka CS: URL hanya membawa nomor pesanan; email diisi otomatis lewat rememberRefundContact.
    get canRefund() { return ['open', 'waiting', 'opened'].includes(this.order?.refund_state); },
    get refundUrl() { return this.order ? `/ajukan-refund?order=${encodeURIComponent(this.order.order_number)}` : '/ajukan-refund'; },
    // Email pemesan dititipkan lewat tab ini, bukan URL, supaya data pribadi tidak masuk riwayat dan log server.
    rememberRefundContact() {
        try { sessionStorage.setItem('tf-refund-contact', JSON.stringify({ order: this.order.order_number, contact: this.order.customer_email })); } catch { /* penyimpanan diblokir: kontak diisi manual */ }
    },
    get doneTitleText() { return this.words.doneTitle.replace(':name', this.order.customer_name); },
    get createdText() { return wib(this.order.created_at, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }); },
    // Baris alamat tanpa nama dan nomor penerima (sudah tampil di recipientText).
    get streetLines() { return this.addressLines.slice(1); },
    get recipientText() { const a = this.order.shipping_address; return a ? `${a.recipient} (${a.phone})` : ''; },
    get itemsCountText() { return this.words.itemsCount.replace(':count', this.order.items.length); },
    get itemsBadgeText() { return this.words.itemsBadge.replace(':count', this.order.items.length); },
    get checkText() { return this.checking ? this.words.checking : this.words.paidCheck; },
    get copyText() { return this.copied ? this.words.copied : this.words.copy; },
    // Kartu Lacak Paket (FigCraft 05, disesuaikan untuk J&T dan SiCepat): data dari status pesanan kita, tanpa posisi live atau profil driver.
    get track() { return this.words.track; },
    get trackStatus() { return ["paid", "processing", "shipped", "completed"].includes(this.order.status) ? this.order.status : "paid"; },
    // Status paket dari Biteship (webhook) menentukan chip, jalur, dan pesan selama pesanan Dikirim. Status yang belum dikenal jatuh ke tampilan status pesanan.
    get carrier() {
        const status = this.order.status === 'shipped' ? this.order.shipment?.status : null;
        return status && this.track.carrier?.[status] ? status : null;
    },
    get trackChip() { return this.carrier ? this.track.carrier[this.carrier] : this.track.chip[this.trackStatus]; },
    // Pesan status memakai kejadian terbaru dari kurir bila ada, mis. "Paket tiba di hub Surabaya".
    get trackMessage() {
        if (this.hubEvents.length) return this.hubEvents[0].note;
        return (this.carrier ? this.track.carrierMessage[this.carrier] : this.track.message[this.trackStatus]).replace(":courier", this.courierText);
    },
    get routeStyle() {
        const shipped = CARRIER_ROUTE[this.carrier] ?? { picking_up: 0.25, picked: 0.45, dropping_off: 0.85 }[this.hubEvents[0]?.status] ?? 0.55;
        return "--route:" + { paid: 0, processing: 0, shipped, completed: 1 }[this.trackStatus];
    },
    // Riwayat Biteship berbahasa Inggris: terjemahkan yang dikenal, sisanya tampil apa adanya.
    hubNote(note, courier = this.courierText) {
        const known = this.track.hubNotes?.[note];
        if (known) return known;
        const confirmed = this.track.hubConfirmed && note.match(/^Courier order is confirmed\. .+ has been notified to pick up\. Pickup Number: (\S+)$/);
        return confirmed ? this.track.hubConfirmed.replace(':courier', courier).replace(':number', confirmed[1]) : note;
    },
    hubRows(events, courier) {
        return events.map((event, i) => ({ ...event, note: this.hubNote(event.note, courier), latest: i === 0, time: wib(event.at, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) }));
    },
    get hasHub() { return this.hubEvents.length > 0; },
    get hubLoading() { return this.hubState === 'loading'; },
    get hubFailed() { return this.hubState === 'failed'; },
    // Pengajuan refund (D-245) dan barang retur (D-239). Kalimatnya mengikuti tahap refund lebih dulu, baru status paketnya.
    get returnCards() {
        const words = this.words.returns;
        const returns = this.order?.returns ?? [];
        return returns.map((item) => {
            const printable = item.label_ready && !!item.expires_at;
            const review = item.has_shipment ? 'review' : 'claimReview';
            const paid = { resend: 'resent', voucher: 'voucher' }[item.refund_method] ?? 'refunded';
            // Resi yang terbit saat diajukan (D-294): yang ditampilkan perjalanan paketnya, bukan "menunggu persetujuan".
            const open = item.early_label ? (item.received_condition === 'good' ? 'decide' : undefined) : review;
            const stage = { submitted: open, awaiting_evidence: item.needs_evidence ? 'evidence' : open, under_review: open, refunded: paid, rejected: 'rejected', cancelled: 'closed' }[item.refund_status]
                ?? (!item.has_shipment ? 'approved' : item.status === 'self_sent' && !item.received_condition ? 'sendSelf' : item.received_condition === 'good' ? 'checked' : item.received_condition || item.status === 'delivered' ? 'arrived' : printable ? 'ready' : item.status === 'expired' ? 'expired' : !item.waybill_id ? 'preparing' : item.expires_at ? 'issued' : 'transit');
            const date = item.expires_at ? wib(item.expires_at, { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }) : '';

            const estimated = item.detail?.amounts?.approved === false && item.detail.amounts.total !== undefined;
            return { ...item, estimated, printable, tracked: item.has_shipment && item.status !== 'self_sent', moving: !!item.waybill_id && !item.received_condition, sendByText: item.send_by ? wib(item.send_by, { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }) : '', heading: item.customer_choice === 'refund' ? words.kindRefund : words.kindReturn, badge: RETURN_BADGE[stage] ?? 'process', badgeText: words.badges[RETURN_BADGE[stage] ?? 'process'], steps: this.returnSteps(item, paid), rows: this.returnRows(item), payoutRows: this.payoutRows(item.detail?.payout, item.detail?.amounts?.total), openDetail: returns.length === 1, evidence: (item.detail?.evidence ?? []).map((file, i) => ({ ...file, label: (file.video ? words.openVideo : words.openPhoto).replace(':n', i + 1) })), lines: item.lines.map((line) => ({ ...line, name: productName({ product_name: line.product_name_snapshot, variant_name: line.variant_name_snapshot }) })), text: words.stages[stage].replace(':date', date), feeText: !item.has_shipment ? '' : item.payer === 'store' ? words.byStore : words.deducted.replace(':fee', rupiah(item.fee)) };
        });
    },
    // Riwayat paket retur per nomor pengajuan: dimuat langsung selama paket belum diperiksa gudang (D-284), selain itu saat "Lacak paket" dibuka. Di luar returnCards supaya kartu tidak dirender ulang.
    returnTracks: {},
    returnTrackState(item) { return this.returnTracks[item.refund_number]?.state; },
    returnTrackEvents(item) { return this.returnTracks[item.refund_number]?.events ?? []; },
    returnPosition(item) { return this.returnTrackEvents(item)[0] ?? null; },
    returnDriver(item) { return this.returnTracks[item.refund_number]?.driver ?? null; },
    returnDriverWa(item) { return waLink(this.returnDriver(item)?.phone); },
    toggleReturnTrack(item, event) { if (event.target.open) this.loadReturnTrack(item); },
    async loadReturnTrack(item) {
        const number = item.refund_number;
        if (['loading', 'ready'].includes(this.returnTrackState(item))) return;
        this.returnTracks[number] = { state: 'loading' };
        try {
            const { data } = await api.get(`/orders/${this.ref}/returns/${number}/tracking`, this.headers());
            this.returnTracks[number] = { state: data.data.available ? 'ready' : 'failed', events: this.hubRows(data.data.events, item.courier_label), driver: data.data.driver };
        } catch {
            this.returnTracks[number] = { state: 'failed' };
        }
    },
    copyReturnWaybill(item, event) { return this.copyNumber(item.waybill_id, event.currentTarget.previousElementSibling); },
    // Bukti yang sedang dibuka di dialog. Dikosongkan saat ditutup supaya video berhenti.
    proof: null,
    openProof(file) { this.proof = file; this.$refs.proofDialog.showModal(); },
    closeProof() { this.$refs.proofDialog.close(); },
    clearProof() { this.proof = null; },
    proofBackdrop(event) { if (event.target === this.$refs.proofDialog) this.closeProof(); },
    // Langkah pengajuan. Barang yang wajib kembali punya langkah sendiri; ditolak dan ditutup berhenti di langkah terakhirnya.
    returnSteps(item, paid) {
        const words = this.words.returns.steps;
        const day = (value) => (value ? wib(value, { day: 'numeric', month: 'short' }).replace(' WIB', '') : '');
        const status = item.refund_status;
        const steps = [{ label: words.filed, at: item.filed_at, done: true }];
        if (status === 'rejected') steps.push({ label: words.rejected, at: item.decided_at, stop: true });
        else {
            const approved = ['approved', 'refunded'].includes(status) || !!item.decided_at;
            const goods = item.goods_received_at || (item.needs_goods_back && !['refunded', 'cancelled'].includes(status)) ? { label: words.received, at: item.goods_received_at, done: !!item.goods_received_at } : null;
            // Resi otomatis (D-294): barang tiba lebih dulu, baru diputuskan.
            const goodsFirst = goods && (item.early_label || (goods.done && item.decided_at && new Date(goods.at) < new Date(item.decided_at)));
            if (goodsFirst) steps.push(goods);
            if (approved || status !== 'cancelled') steps.push({ label: words.approved, at: item.decided_at, done: approved });
            if (status === 'cancelled') steps.push({ label: words.closed, stop: true });
            else {
                if (goods && !goodsFirst) steps.push(goods);
                steps.push({ label: status === 'refunded' ? words[paid] : words.finish, at: item.completed_at, done: status === 'refunded' });
            }
        }
        const current = steps.findIndex((step) => !step.done && !step.stop);

        return steps.map((step, i) => ({ ...step, key: i, day: day(step.at), current: i === current, css: { 'is-done': !!step.done, 'is-stop': !!step.stop, 'is-now': i === current }, aria: i === current ? 'step' : null }));
    },
    // Keterangan dana kembali (D-290) untuk kartu pengajuan dan pesanan yang dibatalkan. `total` = perkiraan selama belum disetujui.
    payoutRows(payout, total) {
        if (!payout) return [];
        const words = this.words.payout;
        const rows = [
            [words.status, words.state[payout.state]],
            [payout.state === 'review' ? words.totalEstimate : words.total, rupiah(payout.state === 'review' ? total ?? payout.total : payout.total)],
            [words.toLabel, words.to[payout.to]],
            [words.arrivalLabel, words.arrival[payout.arrival]],
        ];
        if (payout.at) rows.push([words.atLabel, wib(payout.at, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })]);

        return rows.map(([label, value]) => ({ label, value }));
    },
    get cancelPayoutRows() { return this.payoutRows(this.order?.cancellation?.payout); },
    // Isi pengajuan; null dari server bila halaman dibuka lewat tautan pesan (D-272).
    returnRows(item) {
        const words = this.words.returns;
        const { detail } = item;
        if (!detail) return [];
        const choice = item.customer_choice === 'resend' ? ({ wrong_item: 'exchange', missing_item: 'missing' }[detail.reason_type] ?? 'resend') : item.customer_choice;
        const rows = [
            [words.filed, wib(item.filed_at, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })],
            [words.reason, words.reasons[detail.reason_type]],
            [words.choice, words.choices[choice]],
        ];
        if (detail.amounts) {
            const { approved, goods, shipping, return_fee: fee, total } = detail.amounts;
            rows.push([approved ? words.goods : words.requested, rupiah(goods)]);
            if (shipping) rows.push([words.shippingBack, rupiah(shipping)]);
            if (fee) rows.push([words.returnFee, `-${rupiah(fee)}`]);
            if (total !== undefined) rows.push([approved ? words.total : words.totalEstimate, rupiah(total), true]);
        }

        return rows.map(([label, value, strong]) => ({ label, value, strong: !!strong }));
    },
    labelBusy: false,
    label: null,
    async withLabel(item, action) {
        if (this.labelBusy) return;
        this.labelBusy = true;
        try {
            const { data } = await api.get(`/orders/${this.ref}/returns/${item.refund_number}/label`, this.headers());
            this.label = await buildLabel(data.data, this.words.returns.label);
            // Aplikasi toko (WebView) mengabaikan unduhan dan cetak: cukup tampilkan resi dan petunjuknya.
            if (!inApp()) await action(this.label);
        } catch {
            this.$store.toast.show(this.words.returns.failed, 'error');
        } finally {
            this.labelBusy = false;
        }
    },
    downloadReturn(item) { return this.withLabel(item, saveLabel); },
    printReturn(item) { return this.withLabel(item, printLabel); },
    openLabel() { this.$nextTick(() => this.$refs.labelDialog?.showModal()); },
    dismissLabel() { this.$refs.labelDialog.close(); },
    labelBackdrop(event) { if (event.target === this.$refs.labelDialog) this.dismissLabel(); },
    closeLabel() { URL.revokeObjectURL(this.label?.url); this.label = null; },
    get labelHint() { return inApp() ? this.words.returns.appHint : this.words.returns.labelHint; },
    get canSaveLabel() { return !inApp(); },
    get canShareLabel() { return !!this.label && !!navigator.canShare?.({ files: [this.label.file] }); },
    // Dipanggil langsung dari ketukan: Safari menolak navigator.share tanpa gerakan pengguna. Batal membagikan bukan galat.
    shareLabel() { navigator.share({ files: [this.label.file] }).catch(() => {}); },
    // Foto bukti terima kurir (D-236). Lewat fetch, bukan <img src>, supaya token di fragmen URL ikut sebagai header.
    proofAlt(i) { return (this.words.proofAlt || '').replace(':n', i + 1); },
    async loadProofs() {
        const count = this.order?.delivery_proof_count || 0;
        if (this.proofUrls.length === count) return;
        const urls = await Promise.all(Array.from({ length: count }, (_, i) => fetch(`/api/v1/orders/${this.ref}/delivery-proofs/${i}`, { credentials: 'same-origin', headers: this.headers() })
            .then((r) => (r.ok ? r.blob() : null)).then((b) => (b ? URL.createObjectURL(b) : null)).catch(() => null)));
        this.proofUrls.forEach((u) => URL.revokeObjectURL(u));
        this.proofUrls = urls.filter(Boolean);
    },
    async loadHub() {
        if (this.order?.status !== 'shipped' || !this.order.shipment?.waybill_id || this.hubState === 'loading') return;
        this.hubState = 'loading';
        try {
            const { data } = await api.get(`/orders/${this.ref}/tracking`, this.headers());
            this.hubEvents = this.hubRows(data.data.events);
            this.order.driver = data.data.driver;
            this.hubState = data.data.available ? 'ready' : 'failed';
        } catch {
            this.hubState = 'failed';
        }
    },
    get routeClass() { return "is-" + this.trackStatus + (PROBLEM_CARRIER.includes(this.carrier) ? " is-issue" : ""); },
    get destinationText() { return this.order.shipping_address?.city || ""; },
    get waybill() { return this.order.shipment?.waybill_id || ""; },
    get driverName() { return this.order.driver?.name || ""; },
    get driverPhone() { return this.order.driver?.phone || ""; },
    get driverWaUrl() { return waLink(this.driverPhone); },
    get courierLogoUrl() { return courierLogo(this.order.shipping_courier); },
    get courierInitials() { return courierInitials(this.order.shipping_courier); },
    get trackUpdatedText() {
        const synced = this.carrier && this.order.shipment?.updated_at;
        if (synced) return this.track.updated.replace(":time", wib(synced, { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" }));
        const times = Object.values(this.order.timeline || {});
        return times.length ? this.track.updated.replace(":time", wib(times[times.length - 1], { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" })) : "";
    },
    get trackEvents() {
        const keys = ["paid", "processing", "shipped", "completed"];
        const reached = keys.indexOf(this.trackStatus);
        return keys.map((key, i) => {
            const at = this.order.timeline?.[key];
            return { key, label: this.track.events[key], done: i <= reached, current: i === reached, time: at ? wib(at, { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" }) : this.track.waiting };
        });
    },
    eventClass(event) { return { "is-done": event.done, "is-now": event.current }; },
    get shareUrl() { return "https://wa.me/?text=" + encodeURIComponent(this.track.shareText.replace(":number", this.order.order_number) + " " + this.trackUrl); },
    copyWaybill(event) { return this.copyNumber(this.waybill, event.currentTarget.previousElementSibling); },
    async copyNumber(number, source) {
        const done = await copyText(number, source);
        this.$store.toast.show(done ? this.track.waybillCopied : this.words.link.copySelected, done ? 'success' : 'info');
    },
    hasVariant(item) { return item.variant_name && item.variant_name !== 'Standar'; },
    qtyEach(item) { return `${item.quantity} × ${rupiah(item.unit_price)}`; },
    photoUrl(item) { return encodeURI(item.photo); },
    // Hanya memuat ulang status dari server; menekan tombol ini tidak menandai pesanan lunas (BR-11).
    // Tanya status ke Midtrans lewat server lalu muat ulang pesanan. Server hanya melunasi bila Midtrans sendiri menyatakan lunas (BR-11).
    // Satu panggilan sekaligus, dan tanpa klik pembeli (force) paling cepat tiap 4 detik: callback Snap bisa menyala berkali-kali.
    syncPayment(force = false) {
        if (this.syncing) return this.syncing;
        if (!force && Date.now() - this.lastSync < 4000) return Promise.resolve();
        this.lastSync = Date.now();
        this.syncing = (async () => {
            try { await api.post(`/orders/${this.ref}/payment/sync`, {}, this.headers()); } catch { /* gagal: status tetap dimuat dari server */ }
            await this.load();
        })().finally(() => { this.syncing = null; });
        return this.syncing;
    },
    async autoCheck() {
        // Setelah waktu habis masih dicek 2 menit (pembayaran di detik terakhir bisa terlambat sampai), lalu berhenti.
        if (!this.payStarted || this.order?.status !== 'pending_payment' || document.hidden || this.checking || this.payBusy) return;
        if (this.timeUp && new Date(this.order.expires_at) < this.now + this.skew - 120000) return;
        await this.syncPayment();
    },
    async checkPaid() {
        this.checking = true;
        this.stillPending = false;
        await this.syncPayment(true);
        this.checking = false;
        this.stillPending = this.order?.status === 'pending_payment';
    },
    retryPay() {
        this.payFailed = false;
        return this.pay();
    },

    // Ulasan produk setelah pesanan selesai: satu per barang (form di reviewForm.js), server memeriksa status pesanan.
    get reviewItems() { return (this.order?.items || []).filter((item) => item.can_review || item.review); },
    get pendingReviewCount() { return this.reviewItems.filter((item) => !item.review).length; },
    // Halaman retur/penilaian (D-252). Token tamu (#t=) ikut supaya halaman tujuan tetap bisa membuka pesanan.
    get tokenHash() { return this.hasToken ? window.location.hash : ''; },
    get orderHref() { return `/pesanan/${this.ref}${this.tokenHash}`; },
    subHref(path) { return `/pesanan/${this.ref}/${path}${this.tokenHash}`; },
    get subTitle() { return this.words.sections[this.section === 'returns' ? 'returnsTitle' : 'reviewsTitle']; },
    get returnsCountText() { return this.words.sections.returnsCount.replace(':count', this.returnCards.length); },
    get reviewsStatusText() { return this.pendingReviewCount ? this.words.sections.reviewsPending.replace(':count', this.pendingReviewCount) : this.words.sections.reviewsDone; },
    get manyPendingReviews() { return this.pendingReviewCount > 1; },
    reviewTarget(sku) { return { ref: this.ref, sku, headers: this.headers() }; },
    reviewSaved() { return this.load(); },

    async load() {
        // Muat ulang (setelah Snap ditutup atau cek status) tidak mengosongkan halaman.
        this.loading = !this.order;
        this.failed = false;
        this.notFound = false;
        try {
            const { data, headers } = await api.get(`/orders/${this.ref}`, this.headers());
            if (headers?.date) this.skew = new Date(headers.date).getTime() - Date.now();
            this.order = data.data;
            this.prefillAuto(this.order.items || []);
            // Halaman retur/penilaian (D-252) tidak menampilkan lacak paket dan foto bukti terima.
            if (!this.section) {
                this.loadHub();
                this.loadProofs();
            }
        } catch (e) {
            if (e.response?.status === 404) this.notFound = true;
            else this.failed = true;
        } finally {
            this.loading = false;
        }
    },
    async requestCancellation() {
        this.cancelBusy = true;
        this.cancelError = '';
        try {
            const { data } = await api.post(`/orders/${this.ref}/cancellation`, { order_number: this.order.order_number, contact: this.contact, reason_code: this.reasonCode, reason: this.reason }, this.headers());
            this.cancelDone = data.data;
            this.reason = '';
            this.reasonCode = '';
            this.$refs.cancelDialog?.close();
            await this.load();
            // Modal "pengajuan diterima": pelanggan memilih sendiri lanjut ke CS atau kembali (tidak ada pop-up otomatis).
            await this.$nextTick();
            this.$refs.doneDialog?.showModal();
        } catch (e) {
            const errors = e.response?.data?.errors || {};
            const key = (errors.order || errors.reason_code || errors.reason)?.[0];
            this.cancelError = this.words.cancelErrors[key] || (e.response?.status === 429 ? this.words.tooMany : this.words.cancelFailed);
            // Galat ada di bawah formulir panjang: gulir ke sana supaya terlihat di HP.
            this.$nextTick(() => this.$refs.cancelDialog?.querySelector('.tf-cx-error')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }));
        } finally {
            this.cancelBusy = false;
        }
    },
    async cancelNow() {
        this.cancelNowBusy = true;
        this.cancelNowError = '';
        try {
            await api.post(`/orders/${this.ref}/cancel`, {}, this.headers());
            this.$refs.cancelNowDialog?.close();
            await this.load();
        } catch (e) {
            const key = e.response?.data?.errors?.order?.[0];
            this.cancelNowError = this.words.cancelNowErrors[key] || (e.response?.status === 429 ? this.words.tooMany : this.words.cancelNowFailed);
            // Status bisa sudah berubah (mis. baru dibayar): muat ulang supaya halaman mengikuti server.
            if (key) await this.load();
        } finally {
            this.cancelNowBusy = false;
        }
    },
    // Ganti metode: server menutup kode bayar lama, lalu jendela bayar dibuka lagi untuk pesanan yang sama.
    async changeMethod() {
        this.changeMethodBusy = true;
        this.changeMethodError = '';
        try {
            await api.post(`/orders/${this.ref}/payment/reset`, {}, this.headers());
            this.$refs.changeMethodDialog?.close();
            // snap.js menolak embed kedua selama panel lama masih tercatat terbuka.
            try { window.snap?.hide(); } catch { /* panel sudah tertutup */ }
            this.embedded = false;
            await this.load();
            await this.pay();
        } catch (e) {
            const key = e.response?.data?.errors?.order?.[0];
            const words = this.words.changeMethod;
            this.changeMethodError = words.errors[key] || (e.response?.status === 429 ? this.words.tooMany : words.failed);
            if (key) await this.load();
        } finally {
            this.changeMethodBusy = false;
        }
    },
    get gatewayName() { return this.order?.payment_gateway_name || ''; },
    // Hasil popup bukan bukti bayar (BR-11): status selalu dimuat ulang dari server, yang diperbarui notifikasi gateway.
    async pay() {
        if (this.payBusy || !this.payConfig) return;
        this.payBusy = true;
        this.payError = '';
        try {
            const { data } = await api.post(`/orders/${this.ref}/payment`, {}, this.headers());
            const doku = data.data.gateway === 'doku';
            if (!doku) await loadSnap(this.payConfig);
            const done = () => { this.payBusy = false; this.syncPayment(); };
            const failed = () => { this.payFailed = true; done(); };
            this.embedded = true;
            this.payStarted = true;
            try { sessionStorage.setItem(`tf-pay-${this.ref}`, '1'); } catch { /* abaikan */ }
            await this.$nextTick();
            if (doku) {
                // Halaman bayar DOKU ditanam di kotak yang sama dengan Snap. Tidak ada callback: status datang dari pemeriksaan berkala dan tombol "Saya sudah membayar".
                // clipboard-write untuk tombol salin nomor VA di dalam halaman DOKU.
                const frame = Object.assign(document.createElement('iframe'), { src: data.data.payment_url, title: 'DOKU', allow: 'clipboard-write; payment' });
                document.getElementById('snap-container').replaceChildren(frame);
            } else {
                window.snap.embed(data.data.snap_token, { embedId: 'snap-container', onSuccess: done, onPending: done, onError: failed, onClose: done });
            }
            this.payBusy = false;
            document.getElementById('snap-container')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (e) {
            this.payBusy = false;
            // 422 = pesanan sudah tidak bisa dibayar (waktu habis atau sudah ditutup): mencoba lagi tidak membantu.
            this.payError = e.response?.status === 422 ? this.words.payExpired : this.words.payFailed;
            if (e.response?.status === 422) this.load();
        }
    },
    // Tanpa token (dibuka lewat Cek Pesanan) alamat halaman ini hanya berlaku di sesi ini, jadi yang disalin tautan Cek Pesanan berisi nomor pesanan (D-262).
    get lookupUrl() { return `${window.location.origin}/cek-pesanan?lang=${document.documentElement.lang === 'en' ? 'en' : 'id'}&no=${encodeURIComponent(this.order.order_number)}`; },
    get trackUrl() { return this.hasToken ? window.location.href : this.lookupUrl; },
    // Member membuka halaman ini dengan akunnya sendiri, jadi alamatnya tetap berlaku untuknya.
    get linkUrl() { return this.order?.is_guest ? this.trackUrl : window.location.href; },
    get linkWaUrl() { return 'https://wa.me/?text=' + encodeURIComponent(this.words.link.waText.replace(':number', this.order.order_number) + ' ' + this.linkUrl); },
    get hasToken() { return window.location.hash.startsWith('#t=') && window.location.hash.length > 3; },
    get needsLinkSave() { return this.view === 'pay' && !!this.order?.is_guest && this.hasToken && !this.linkSaved; },
    // Modal juga dipakai saat tombol salin di halaman gagal: tautannya tampil dan terpilih untuk disalin manual.
    manualUrl: '',
    get showLinkDialog() { return this.needsLinkSave || !!this.manualUrl; },
    get linkFieldUrl() { return this.manualUrl || this.linkUrl; },
    get linkLocked() { return this.needsLinkSave && !this.linkCopied && !this.linkCopyFailed; },
    get linkStatus() { return this.linkCopied ? this.words.link.saved : (this.linkLocked ? this.words.link.locked : ''); },
    get linkNextText() { return this.needsLinkSave ? this.words.link.next : this.words.link.close; },
    get linkCopyText() { return this.linkCopied ? this.words.link.copied : this.words.link.copy; },
    openLink() {
        this.linkCopied = false;
        this.linkCopyFailed = !!this.manualUrl;
        this.$nextTick(() => {
            const d = this.$refs.linkDialog;
            if (!d || d.open) return;
            d.showModal();
            if (this.manualUrl) this.$refs.linkField.select();
            else d.querySelector('h2').focus();
        });
    },
    // Sebelum membayar, tamu menyimpan tautannya dulu (WhatsApp atau salin). Bila penyalinan gagal, tombol Lanjut tetap aktif supaya tidak terjebak.
    closeLink() {
        if (this.linkLocked) return;
        this.$refs.linkDialog?.close();
        if (this.manualUrl) { this.manualUrl = ''; return; }
        try { localStorage.setItem(`tf-link-saved-${this.ref}`, '1'); } catch { /* abaikan */ }
        this.linkSaved = true;
    },
    markLinkCopied() { this.linkCopied = true; this.linkCopyFailed = false; },
    async copyLinkField() {
        this.linkCopyFailed = false;
        if (await copyText(this.linkFieldUrl, this.$refs.linkField)) this.markLinkCopied();
        else this.linkCopyFailed = true;
    },
    async copyOrShow(url) {
        if (await copyText(url)) {
            this.$store.toast.show(this.words.copied);
            return true;
        }
        this.manualUrl = url;
        return false;
    },
    async copyLink() { if (await this.copyOrShow(this.linkUrl)) this.copied = true; },
    copyTrack() { return this.copyOrShow(this.trackUrl); },
});

// D-264: form penilaian dari tautan bertanda tangan; datanya sudah ada di halaman, tanpa memuat pesanan.
export const reviewPage = () => mix(reviewForm(), {
    ref: '',
    items: [],
    words: {},
    init() {
        const data = pageData('tf-review-data');
        this.ref = data.ref;
        this.items = data.items;
        this.words = data.words;
        this.prefillAuto(this.items);
    },
    get reviewItems() { return this.items; },
    get pendingReviewCount() { return this.items.filter((item) => !item.review).length; },
    get manyPendingReviews() { return this.pendingReviewCount > 1; },
    reviewTarget(sku) { return { ref: this.ref, sku, headers: {} }; },
    reviewSaved() { window.location.reload(); },
});

export const lookupPage = () => ({
    form: { order_number: '', contact: '' },
    busy: false,
    notFound: false,
    error: '',
    words: {},

    init() {
        this.words = pageData('tf-lookup-data');
        // Tautan pesan resi membawa ?no=; dipotong sepanjang maxlength kolomnya.
        this.form.order_number = (new URLSearchParams(window.location.search).get('no') || '').slice(0, 20);
    },
    async submit() {
        if (this.busy) return;
        this.busy = true;
        this.notFound = false;
        this.error = '';
        try {
            const { data } = await api.post('/orders/lookup', this.form);
            window.location.href = `/pesanan/${data.data.public_ref}${data.data.section ? `/${data.data.section}` : ''}`;
        } catch (e) {
            const status = e.response?.status;
            this.busy = false;
            if (status === 404) this.notFound = true;
            else this.error = status === 429 ? this.words.tooMany : this.words.failed;
        }
    },
});
