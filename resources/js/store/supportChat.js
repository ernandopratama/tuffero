import api from './api';
import { EMOJIS, insertEmoji, shrinkPhoto } from '../utils/chatExtras';
import { playChime, primeAudio } from '../utils/chime';
import { throwDart } from '../utils/dartSend';
import { rupiah } from './shop';
import { pageData } from './site';

// Chat dengan CS (manusia), D-283. Percakapannya ada di server: member dikenali dari akun, tamu dari cookie HttpOnly.
// Browser hanya mengingat jendelanya terbuka atau diperkecil, tidak pernah isi chat.
const WINDOW_KEY = 'tuffero.cs-window'; // open | min | closed
const POLL_OPEN = 3000;
const POLL_IDLE = 5000;
const NOTICE_MS = 3000;
const HOLD_MS = 2000;
const DONE_MS = 700; // "Chat diakhiri" sempat terbaca sebelum jendela tertutup
const PICK_LIMIT = 5; // pesanan terbaru yang ditawarkan untuk disematkan
const PHONE = window.matchMedia('(max-width: 767px)');

// Jendela yang terbuka. Indeks 0 paling kanan; yang baru masuk di kirinya. Bila yang kanan ditutup, yang kiri bergeser ke kanan.
export const chatWindows = () => ({
    list: [],
    active: false, // ada percakapan CS yang masih berjalan
    show(name) { if (!this.list.includes(name)) this.list = PHONE.matches ? [name] : [...this.list, name]; },
    hide(name) { this.list = this.list.filter((item) => item !== name); },
    has(name) { return this.list.includes(name); },
});

// Dipakai tombol di jendela AI dan di halaman pesanan, pembatalan, dan refund. `draft` mengisi kolom pesan, tidak langsung terkirim.
// `ask` = perihal yang sudah pasti (D-293): { topic, order, contact, name }. `order` meminta refund/retur pesanan itu ke CS.
export const openSupportChat = (draft = '', ask = {}) => window.dispatchEvent(new CustomEvent('support-chat:open', { detail: { draft, ask } }));

export const supportChat = () => ({
    c: {},
    member: false,
    known: false, // pengunjung ini punya percakapan di server
    loaded: false,
    status: 'none', // none | open | closed
    needsTopic: true,
    topic: '',
    orderNumber: '',
    orderContact: '',
    orders: null, // pesanan member yang bisa disematkan; null = belum dimuat
    ordersLoading: false,
    otherOrder: false, // member menulis nomor pesanan sendiri
    messages: [],
    usedForms: [], // ID kartu form refund yang sudah diisi pelanggan
    seenId: 0,
    unread: 0,
    bubble: false,
    ending: false, // konfirmasi akhiri chat terbuka
    noticeShown: true,
    noticeTimer: null,
    holding: false,
    held: false,
    holdTimer: null,
    tip: false,
    tipTimer: null,
    toast: '',
    toastTimer: null,
    draft: '',
    emojis: EMOJIS,
    picker: false,
    photo: null,
    photoUrl: '',
    name: '',
    contact: '',
    busy: false,
    error: '',
    timer: null,

    init() {
        const data = pageData('tf-support-chat-data');
        this.c = data.words;
        this.member = data.member;
        this.known = data.known;
        window.addEventListener('support-chat:open', (event) => this.open(event.detail.draft, event.detail.ask));
        document.addEventListener('visibilitychange', () => { if (!document.hidden) this.poll(); });
        window.visualViewport?.addEventListener('resize', () => this.fitViewport());
        window.visualViewport?.addEventListener('scroll', () => this.fitViewport());
        // Layar mengecil ke ukuran HP: hanya jendela yang terakhir dibuka yang tersisa.
        PHONE.addEventListener('change', () => { const w = this.$store.chatWindows; if (PHONE.matches) w.list = w.list.slice(-1); this.fitViewport(); });
        this.$watch('visible', (on) => { this.schedule(); if (on) { this.flashNotice(); this.toast = ''; } });
        // Browser baru mengizinkan suara setelah ada sentuhan; disiapkan sekali di sentuhan pertama.
        window.addEventListener('pointerdown', () => primeAudio(), { once: true });
        if (!this.known) return;
        const saved = this.savedWindow();
        this.bubble = saved !== 'closed';
        // Di HP jendela menutupi seluruh layar, jadi pindah halaman tidak membukanya lagi; gelembungnya tetap ada.
        if (saved === 'open' && !PHONE.matches) this.$store.chatWindows.show('cs');
        this.poll();
    },

    get visible() { return this.$store.chatWindows.has('cs'); },
    get windowStyle() { return { '--i': Math.max(0, this.$store.chatWindows.list.indexOf('cs')) }; },
    // Tamu mengisi nama dan kontak di setiap chat baru, juga setelah chat sebelumnya berakhir.
    get needsForm() { return !this.member && (this.status === 'closed' || (this.status === 'none' && !this.known)); },
    get isLoading() { return this.known && !this.loaded; },
    get choosing() { return this.needsTopic && !this.isLoading; },
    get canWrite() { return !this.needsTopic; },
    get asksOrder() { return this.topic === 'refund' || (this.member && !!this.topic && this.topic !== 'product'); },
    get asksName() { return !!this.topic && this.needsForm; },
    // Untuk refund hanya pesanan yang masih bisa diajukan; perihal lain menawarkan pesanan terbaru.
    get pickable() {
        const list = this.orders || [];
        return (this.topic === 'refund' ? list.filter((o) => ['open', 'waiting', 'opened'].includes(o.refund_state)) : list).slice(0, PICK_LIMIT);
    },
    get showsPicker() { return this.member && this.asksOrder && this.pickable.length > 0; },
    get noRefundable() { return this.member && this.topic === 'refund' && this.orders !== null && !this.pickable.length; },
    get showsNumber() { return this.asksOrder && !this.ordersLoading && (!this.showsPicker || this.otherOrder); },
    topicClass(key) { return { 'is-on': this.topic === key }; },
    topicShown(key) { return !this.topic || this.topic === key; },
    // Menekan perihal yang sudah terpilih membuka lagi semua pilihan.
    chooseTopic(key) {
        this.topic = this.topic === key ? '' : key;
        this.orderNumber = '';
        this.orderContact = '';
        this.otherOrder = false;
        this.error = '';
        this.loadOrders();
    },
    async loadOrders() {
        if (!this.member || !this.asksOrder || this.orders || this.ordersLoading) return;
        this.ordersLoading = true;
        try {
            const { data } = await api.get('/account/orders?page=1');
            this.orders = data.data.items;
        } catch { this.orders = null; /* gagal dimuat: nomor pesanan bisa ditulis sendiri */ }
        this.ordersLoading = false;
    },
    isPicked(o) { return !this.otherOrder && this.orderNumber === o.order_number; },
    pickOrder(o) {
        this.orderNumber = this.isPicked(o) ? '' : o.order_number;
        this.otherOrder = false;
        this.error = '';
    },
    pickOther() {
        this.otherOrder = !this.otherOrder;
        this.orderNumber = '';
        if (this.otherOrder) this.$nextTick(() => this.$refs.log?.querySelector('.sc-number input')?.focus());
    },
    pickClass(o) { return { 'is-on': this.isPicked(o) }; },
    get otherClass() { return { 'is-on': this.otherOrder }; },
    orderPhoto(o) { return o.preview[0]?.photo || ''; },
    orderTitle(o) { return (o.preview[0]?.name || o.order_number) + (o.more_count + o.preview.length > 1 ? ` +${o.more_count + o.preview.length - 1}` : ''); },
    orderMeta(o) { return `${this.c.orderStatus[o.status] || o.status}, ${rupiah(o.total)}`; },
    get noticeExpanded() { return this.noticeShown ? 'true' : 'false'; },
    get holdClass() { return { 'is-holding': this.holding, 'is-done': this.held }; },
    get quitClass() { return { 'is-open': this.ending }; },
    get closeLabel() { return this.canEnd ? this.c.endChat : this.c.close; },
    get holdText() { return this.held ? this.c.holdDone : (this.holding ? this.c.holdGoing : this.c.holdEnd); },
    get isSeen() { const last = this.messages[this.messages.length - 1]; return last?.sender === 'customer' && this.seenId >= last.id; },
    get tipClass() { return this.tip ? 'is-open' : ''; },
    get canEnd() { return this.status === 'open'; },
    get canSend() { return !this.busy && (this.draft.trim() !== '' || this.photo !== null); },
    get sendClass() { return this.canSend ? 'is-ready' : ''; },
    get startLabel() { return this.busy ? this.c.starting : this.c.start; },
    get bubbleShown() { return !this.visible && (this.unread > 0 || (this.bubble && this.known)); },
    get bubbleLabel() { return this.unread ? this.c.bubbleNew.replace(':n', this.unread) : this.c.bubble; },
    get badge() { return this.unread > 99 ? '99+' : this.unread; },
    // Tanda terakhir hanya di bawah pesan pelanggan yang paling baru.
    get receipt() {
        const last = this.messages[this.messages.length - 1];
        if (last?.sender !== 'customer') return '';
        return this.seenId >= last.id ? this.c.seen : this.c.sent;
    },
    isMine(m) { return m.sender === 'customer' && m.type !== 'photo'; },
    isSystem(m) { return m.sender === 'system' && !this.isCard(m); },
    isCard(m) { return m.type === 'refund_update' || (m.sender === 'staff' && m.type !== 'text' && m.type !== 'photo'); },
    isReply(m) { return m.sender === 'staff' && m.type === 'text'; },
    isPhoto(m) { return m.type === 'photo'; },
    photoClass(m) { return m.sender === 'customer' ? 'is-mine' : ''; },
    systemText(m) { return this.c.system[m.type] ?? m.body; },
    isUsed(m) { return this.usedForms.includes(m.id); },
    isUsable(m) { return !this.isUsed(m) && !!m.url; },
    cardWords(m) { return this.c.cards[this.isUsed(m) ? 'refund_form_used' : (m.product && !m.product.in_stock ? 'product_out' : m.type)]; },
    cardText(m) { return this.cardWords(m)?.text ?? m.body; },
    cardButton(m) { return this.cardWords(m)?.button ?? ''; },
    productPrice(m) { return rupiah(m.product.price); },
    productNormal(m) { return m.product.normal > m.product.price ? rupiah(m.product.normal) : ''; },
    cardTarget(m) { return m.type === 'whatsapp' ? '_blank' : null; },

    // Kartu form refund: kontak dititipkan sekali pakai (dibaca refund.js), jadi form langsung ke langkah 3. Chat diperkecil supaya form tidak tertutup.
    followCard(m) {
        if (m.type !== 'refund_form') return;
        this.remember('min');
        try { sessionStorage.setItem('tf-refund-contact', JSON.stringify({ order: m.body, contact: m.contact })); } catch { /* penyimpanan diblokir: kontak diisi manual */ }
    },

    savedWindow() { try { return sessionStorage.getItem(WINDOW_KEY) || 'min'; } catch { return 'min'; } },
    remember(state) { try { sessionStorage.setItem(WINDOW_KEY, state); } catch { /* penyimpanan diblokir: jendela mulai diperkecil di halaman berikutnya */ } },

    async open(draft = '', ask = {}) {
        if (draft && !this.draft.trim()) this.draft = draft;
        this.error = '';
        if (ask.topic) {
            this.topic = ask.topic;
            this.orderNumber = ask.order || '';
            this.orderContact = ask.contact || '';
            this.otherOrder = !!ask.order;
            this.loadOrders();
            this.name = ask.name || this.name;
            this.contact = ask.contact || this.contact;
        }
        this.$store.chatWindows.show('cs');
        this.bubble = true;
        this.remember('open');
        this.fitViewport();
        this.scrollToEnd();
        this.focusFirst();
        await this.poll();
        this.markRead();
        // Perihalnya sudah pasti dan pengunjung sudah dikenal, atau tamu datang dari halaman pesanannya: langsung tersambung.
        const known = !this.needsForm || (ask.order && ask.name && ask.contact);
        if (ask.topic && known && !this.isLoading && (ask.order || this.needsTopic)) await this.start();
    },
    minimize() { this.leave('min'); },
    // Chat yang masih berjalan ditutup dengan mengakhirinya (konfirmasi tahan 2 detik); menyembunyikan sementara lewat tombol perkecil.
    close() {
        if (this.canEnd) this.askEnd();
        else this.leave('closed');
    },
    leave(state) {
        if (!this.visible) return;
        this.closeEnd();
        this.bubble = state === 'min';
        this.remember(state);
        this.$store.chatWindows.hide('cs');
        this.$nextTick(() => {
            const target = this.bubbleShown ? this.$refs.bubble : document.querySelector('.cs-launcher');
            if (!this.$store.chatWindows.list.length || this.bubbleShown) target?.focus({ preventScroll: true });
        });
    },
    onEscape() {
        if (this.picker) { this.picker = false; this.$refs.input?.focus(); return; }
        if (this.ending) { this.cancelEnd(); return; }
        this.minimize();
    },
    focusFirst() {
        this.$nextTick(() => {
            const touch = window.matchMedia('(max-width: 1023px), (pointer: coarse)').matches;
            (touch || this.needsTopic ? this.$refs.win : this.$refs.input)?.focus({ preventScroll: true });
        });
    },

    schedule() {
        clearTimeout(this.timer);
        if (!this.known || (this.status === 'closed' && !this.visible)) return;
        this.timer = setTimeout(() => this.poll(), this.visible ? POLL_OPEN : POLL_IDLE);
    },
    get lastId() { return this.messages.length ? this.messages[this.messages.length - 1].id : 0; },
    async poll() {
        clearTimeout(this.timer);
        // Tab tersembunyi tetap diperiksa, supaya suara balasan CS terdengar.
        if (!this.known) return;
        try {
            const { data } = await api.get(`/support-chat?after=${this.lastId}`);
            this.apply(data.data);
        } catch { /* koneksi putus atau batas permintaan: dicoba lagi pada putaran berikutnya */ }
        this.schedule();
    },
    apply(state) {
        this.status = state.status;
        this.needsTopic = state.needs_topic;
        const loadedBefore = this.loaded;
        this.seenId = state.seen_id;
        this.usedForms = state.used_forms;
        this.unread = state.unread;
        this.loaded = true;
        this.known = state.status !== 'none';
        this.$store.chatWindows.active = state.status === 'open';
        if (state.status !== 'open' && !this.held) this.closeEnd();
        // Chat yang diakhiri (juga dari tab lain atau oleh CS) hilang dari jendela.
        if (this.messages.some((m) => m.id < state.from_id)) this.messages = this.messages.filter((m) => m.id >= state.from_id);
        const fresh = state.messages.filter((m) => m.id > this.lastId);
        if (fresh.length) {
            this.messages = [...this.messages.filter((m) => !fresh.some((n) => n.replaces === m.id)), ...fresh];
            this.scrollToEnd();
            const reply = fresh.filter((m) => m.sender === 'staff' || m.type === 'refund_update').pop();
            if (reply && loadedBefore) this.notify(reply);
        }
        if (this.visible) this.markRead();
    },
    notify(message) {
        primeAudio().then(() => playChime(60));
        if (this.visible) return;
        this.bubble = true;
        this.toast = ['text', 'refund_update'].includes(message.type) ? message.body : (message.type === 'photo' ? this.c.photo : this.c.newReply);
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toast = ''; }, 6000);
    },
    // Keterangan penyimpanan tampil 3 detik setiap jendela dibuka; tetap tampil selama form tamu diisi.
    flashNotice() {
        clearTimeout(this.noticeTimer);
        this.noticeShown = true;
        if (!this.needsForm) this.noticeTimer = setTimeout(() => { this.noticeShown = false; }, NOTICE_MS);
    },
    toggleNotice() { clearTimeout(this.noticeTimer); this.noticeShown = !this.noticeShown; },
    toggleTip() {
        clearTimeout(this.tipTimer);
        this.tip = !this.tip;
        if (this.tip) this.tipTimer = setTimeout(() => this.hideTip(), 2000);
    },
    hideTip() { clearTimeout(this.tipTimer); this.tip = false; },
    async markRead() {
        if (!this.visible || !this.unread || document.hidden) return;
        this.unread = 0;
        await api.post('/support-chat/read', { last_id: this.lastId }).catch(() => {});
    },

    failText(e) {
        if (e.response?.status === 429) return this.c.errors.tooMany;
        const code = Object.values(e.response?.data?.errors || {})[0]?.[0];
        return this.c.errors[code] || this.c.errors.failed;
    },
    async start() {
        if (this.busy) return;
        if (!this.topic) { this.error = this.c.errors.topic_required; return; }
        if (this.needsForm && !this.name.trim()) { this.error = this.c.errors.name_required; return; }
        if (this.needsForm && !this.contact.trim()) { this.error = this.c.errors.contact_required; return; }
        this.busy = true;
        this.error = '';
        try {
            const { data } = await api.post('/support-chat', {
                topic: this.topic,
                order_number: this.asksOrder ? this.orderNumber.trim() : '',
                order_contact: this.orderContact,
                ...(this.needsForm ? { name: this.name.trim(), contact: this.contact.trim() } : {}),
                after: this.lastId,
            });
            this.apply(data.data);
            // Tombol retur/refund di halaman pesanan ikut berubah menjadi menunggu CS.
            if (this.topic === 'refund' && this.orderNumber) window.dispatchEvent(new CustomEvent('support-chat:asked', { detail: this.orderNumber.trim().toUpperCase() }));
            this.topic = '';
            this.orderNumber = '';
            this.orderContact = '';
            this.orders = null;
            this.otherOrder = false;
            this.name = '';
            this.contact = '';
            this.flashNotice();
            this.schedule();
            this.$nextTick(() => this.$refs.input?.focus({ preventScroll: true }));
        } catch (e) {
            this.error = this.failText(e);
        } finally {
            this.busy = false;
        }
    },
    togglePicker() { this.picker = !this.picker; },
    closePicker() { this.picker = false; },
    addEmoji(emoji) { this.draft = insertEmoji(this.$refs.input, this.draft, emoji); this.$refs.input?.focus({ preventScroll: true }); },
    pickPhoto() { this.$refs.file.click(); },
    async choosePhoto(event) {
        const file = event.target.files[0];
        event.target.value = '';
        if (!file) return;
        this.error = '';
        try {
            this.dropPhoto();
            this.photo = await shrinkPhoto(file);
            this.photoUrl = URL.createObjectURL(this.photo);
        } catch {
            this.error = this.c.errors.photo_invalid;
        }
    },
    dropPhoto() {
        if (this.photoUrl) URL.revokeObjectURL(this.photoUrl);
        this.photo = null;
        this.photoUrl = '';
    },
    // Foto dan teks yang ditulis bersamaan menjadi dua pesan: foto dulu, lalu teksnya.
    async send() {
        const body = this.draft.trim();
        if ((!body && !this.photo) || this.busy) return;
        this.busy = true;
        this.picker = false;
        this.error = '';
        try {
            if (this.photo) {
                const form = new FormData();
                form.append('photo', this.photo);
                form.append('after', this.lastId);
                const { data } = await api.post('/support-chat/messages', form);
                this.dropPhoto();
                this.apply(data.data);
            }
            if (body) {
                const { data } = await api.post('/support-chat/messages', { body, after: this.lastId });
                this.draft = '';
                this.apply(data.data);
            }
            this.schedule();
            throwDart(this.$refs.seat, this.c.sentShort);
        } catch (e) {
            this.error = this.failText(e);
            // Chat bisa baru saja diakhiri CS: keadaan terbaru menampilkan form lagi, dan tulisannya tetap tersimpan.
            this.poll();
        } finally {
            this.busy = false;
        }
    },
    onEnter(event) {
        if (event.shiftKey || event.isComposing) return;
        event.preventDefault();
        this.send();
    },
    // Kartu membesar dari tombol "x" ke tengah jendela, jadi jaraknya diukur setiap dibuka.
    askEnd() {
        const { quit, close, win } = this.$refs;
        const from = close.getBoundingClientRect();
        const box = win.getBoundingClientRect();
        quit.style.setProperty('--dx', `${from.left + from.width / 2 - box.left - box.width / 2}px`);
        quit.style.setProperty('--dy', `${from.top + from.height / 2 - box.top - box.height / 2}px`);
        // Kartu dipindah ke tombol "x" tanpa transisi dulu, supaya gerakannya berangkat dari sana.
        const card = quit.firstElementChild;
        card.style.transition = 'none';
        card.getBoundingClientRect();
        card.style.transition = '';
        this.picker = false;
        this.ending = true;
        this.$nextTick(() => this.$refs.hold.focus({ preventScroll: true }));
    },
    closeEnd() { this.holdCancel(); this.ending = false; },
    cancelEnd() {
        if (this.held) return;
        this.closeEnd();
        this.$nextTick(() => this.$refs.close.focus({ preventScroll: true }));
    },
    // Tahan 2 detik untuk mengakhiri chat; dilepas lebih awal berarti batal.
    holdStart() {
        if (this.busy || this.held || this.holding) return;
        this.holding = true;
        this.holdTimer = setTimeout(() => { this.holding = false; this.held = true; this.end(); }, HOLD_MS);
    },
    holdCancel() { clearTimeout(this.holdTimer); this.holding = false; },
    holdKey(event) {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault();
        if (!event.repeat) this.holdStart();
    },
    async end() {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        try {
            const { data } = await api.post('/support-chat/end', { after: this.lastId });
            this.apply(data.data);
            await new Promise((resolve) => { setTimeout(resolve, DONE_MS); });
            this.leave('closed');
        } catch (e) {
            this.error = this.failText(e);
        } finally {
            this.busy = false;
            this.closeEnd();
            this.held = false;
        }
    },

    scrollToEnd() { this.$nextTick(() => { const log = this.$refs.log; if (log) log.scrollTo({ top: log.scrollHeight }); }); },
    // Keyboard HP mengecilkan visual viewport saja: jendela mengikuti supaya kolom pesan tetap terlihat.
    fitViewport() {
        const viewport = window.visualViewport;
        const win = this.$refs.win;
        if (!viewport || !win) return;
        win.style.height = PHONE.matches ? `${viewport.height}px` : '';
        win.style.top = PHONE.matches ? `${viewport.offsetTop}px` : '';
        if (this.visible) this.scrollToEnd();
    },
});
