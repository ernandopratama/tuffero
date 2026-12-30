<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import ChatEmptyState from '../../components/ChatEmptyState.vue';
import AppModal from '../../components/ui/AppModal.vue';
import DotSpinner from '../../components/ui/DotSpinner.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import { useAuthStore } from '../../stores/auth';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { EMOJIS, insertEmoji, shrinkPhoto } from '../../utils/chatExtras';
import { throwDart } from '../../utils/dartSend';
import { formatDate, timeAgo } from '../../utils/datetime';
import { ORDER_STATUS, ORDER_STATUS_TONE, rupiah } from '../../utils/orderLabels';

// Chat Pelanggan (D-283): Customer Service dan Super Admin membalas chat dari website. Pelanggan hanya melihat "CS Tuffero".
// Membuka percakapan dicatat di audit log, jadi daftar sengaja tanpa cuplikan isi. Tanpa server realtime: isi diambil berkala.
const THREAD_MS = 3000;
const LIST_MS = 10000;
const TABS = [
    { value: 'waiting', label: 'Menunggu' },
    { value: 'answered', label: 'Dibalas' },
    { value: 'closed', label: 'Selesai' },
];
// Perihal yang dipilih pelanggan sebelum chat (D-293).
const TOPICS = { refund: 'Refund / Retur', order: 'Status Pesanan', payment: 'Pembayaran / Pembatalan', product: 'Tanya Produk', other: 'Lainnya' };
const SYSTEM = {
    connected: 'Pelanggan terhubung dengan CS',
    ended_customer: 'Chat diakhiri pelanggan',
    ended_staff: 'Chat diakhiri CS',
    ended_idle: 'Berakhir karena 3 hari tanpa pesan',
};

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const { rows, meta, page, search, filter, loading, error, load } = useDataTable('/admin/support-chats', { filters: { status: 'waiting', topic: '' }, perPage: 25 });
const counts = computed(() => meta.value.counts || {});
// Loader daftar hanya saat saringan atau pencarian berganti, bukan tiap penyegaran otomatis.
const listReady = ref(false);
watch(loading, (value) => { if (!value) listReady.value = true; });
watch([() => filter.status, () => filter.topic, search], () => { listReady.value = false; });

const chat = ref(null);
const messages = ref([]);
const threadError = ref('');
const actionError = ref('');
const draft = ref('');
const orderNumber = ref('');
const busy = ref(false);
const showInfo = ref(false);
const log = ref(null);
const input = ref(null);
const seat = ref(null);
const fileInput = ref(null);
const photo = ref(null);
const photoUrl = ref('');
const picker = ref(false);
const closeDialog = ref(null);
const declineDialog = ref(null);
const declineReason = ref('');
// Bantuan CS (D-295): pesanan pelanggan dan balasan yang cocok. Tidak ada yang terkirim tanpa ditekan CS.
const NO_HELP = { proven: true, orders: [], replies: [] };
const help = ref(NO_HELP);
// Panel Rincian: satu alat bantu tampil pada satu waktu, supaya CS tidak perlu menggulir jauh.
const TOOLS = [
    { value: 'replies', label: 'Balasan', icon: 'chat' },
    { value: 'orders', label: 'Pesanan', icon: 'receipt' },
    { value: 'products', label: 'Produk', icon: 'box' },
];
const infoScroll = ref(null);
const toolbox = ref(null);
// Di tablet, tombol di dasar panel bisa berada di bawah layar: halaman digeser secukupnya saat panel dibuka. Di HP halaman terkunci dan muat.
watch(showInfo, (open) => {
    if (!open || !window.matchMedia('(min-width: 48rem) and (max-width: 79.999rem)').matches) return;
    const smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    document.getElementById('chat-info')?.parentElement.scrollIntoView({ block: 'end', behavior: smooth ? 'smooth' : 'auto' });
});
// Scrollbar berdetak sekali bila isi menjadi lebih panjang; tata letak tidak bergeser.
function pulseIfLonger(before) {
    const el = infoScroll.value;
    if (el && el.scrollHeight > before + 1) el.animate([{ offset: 0.35, '--info-thumb': 'var(--color-accent)' }], { duration: 800, easing: 'ease-out' });
}
// Baris tab tidak berpindah saat ganti tab: tinggi minimum toolbox menahan posisi gulir, dan isi baru mulai dari awal.
async function openTool(value) {
    const el = infoScroll.value;
    const top = el.scrollTop + toolbox.value.getBoundingClientRect().top - el.getBoundingClientRect().top;
    let before = el.scrollHeight;
    tool.value = value;
    await nextTick();
    if (el.scrollTop > top) el.scrollTop = top;
    pulseIfLonger(before);
    if (value !== 'products' || catalog.value) return;
    before = el.scrollHeight;
    await loadCatalog();
    await nextTick();
    pulseIfLonger(before);
}
const REPLY_ICON = { greet: 'chat', askOrder: 'search', status: 'box', waybill: 'truck', payment: 'wallet' };
const tool = ref('replies');
const toolIndex = computed(() => TOOLS.findIndex((item) => item.value === tool.value));
const contacts = computed(() => (chat.value?.contact || '').split(' · ').filter(Boolean));
// Tanda centang singkat di tombol yang baru berhasil: di bawah 1280 px isi chat tertutup panel ini.
const done = ref('');
let doneTimer;
function flash(key) {
    done.value = key;
    clearTimeout(doneTimer);
    doneTimer = setTimeout(() => { done.value = ''; }, 1600);
}
async function copyContact(value) {
    try {
        await navigator.clipboard.writeText(value);
        flash(value);
    } catch {
        actionError.value = 'Tidak bisa menyalin. Pilih teksnya lalu salin manual.';
    }
}
const sendCard = async (path, body, key) => { if (await act(path, body)) flash(key); };
const openId = computed(() => String(route.query.chat || ''));
const isOpen = computed(() => chat.value?.status === 'open');
// Jam saja di bawah gelembung; tanggalnya sudah ada di pemisah hari.
const clock = new Intl.DateTimeFormat('id-ID', { timeStyle: 'short' });
const isRead = (m) => (chat.value?.customer_read_id || 0) >= m.id;

// Pemisah tanggal: diisi pada pesan pertama tiap hari (zona waktu perangkat, sama seperti jam pesan).
const dayLabel = new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const days = computed(() => {
    const today = new Date().toDateString();
    const yesterday = new Date(Date.now() - 86400000).toDateString();
    let previous = '';
    return Object.fromEntries(messages.value.map((m) => {
        const date = new Date(m.created_at);
        const day = date.toDateString();
        if (day === previous) return [m.id, ''];
        previous = day;
        return [m.id, day === today ? 'Hari ini' : day === yesterday ? 'Kemarin' : dayLabel.format(date)];
    }));
});

const lastId = computed(() => messages.value.at(-1)?.id || 0);

const iconChip = 'grid size-8 shrink-0 place-items-center rounded-full bg-accent-tint-15 text-primary';
const initial = (name) => (name || '?').trim().charAt(0).toUpperCase();
const select = (id) => router.replace({ query: id ? { chat: id } : {} });
const scrollToEnd = () => nextTick(() => { if (log.value) log.value.scrollTop = log.value.scrollHeight; });

async function openThread() {
    const id = openId.value;
    chat.value = null;
    help.value = NO_HELP;
    messages.value = [];
    threadError.value = '';
    actionError.value = '';
    draft.value = '';
    dropPhoto();
    picker.value = false;
    orderNumber.value = '';
    declineReason.value = '';
    productSearch.value = '';
    showInfo.value = false;
    if (!id) return;
    try {
        const { data } = await api.get(`/admin/support-chats/${id}`);
        if (id !== openId.value) return;
        chat.value = data.data.chat;
        messages.value = data.data.messages;
        tool.value = chat.value.topic === 'product' ? 'products' : 'replies';
        if (tool.value === 'products') loadCatalog();
        scrollToEnd();
        loadHelp();
        load();
    } catch (e) {
        if (id === openId.value) threadError.value = apiError(e).message;
    }
}

async function loadHelp() {
    const id = openId.value;
    try {
        const { data } = await api.get(`/admin/support-chats/${id}/suggestions`);
        if (id === openId.value) help.value = data.data;
    } catch { /* bantuan saja: chat tetap bisa dibalas, dan dimuat lagi saat ada pesan baru */ }
}

// Kirim produk (D-296): katalog publik dimuat sekali saat alat Produk dibuka, lalu disaring di browser.
const catalog = ref(null);
const productSearch = ref('');
async function loadCatalog() {
    if (catalog.value) return;
    try {
        const { data } = await api.get('/catalog');
        catalog.value = data.data.products.flatMap((p) => p.variants.map((v) => ({ ...v, title: p.variants.length > 1 ? `${p.name} ${v.name}` : p.name, photo: p.images[0]?.url })));
    } catch (e) {
        actionError.value = apiError(e).message;
    }
}
const foundProducts = computed(() => {
    const words = productSearch.value.toLowerCase().split(/\s+/).filter(Boolean);
    return (catalog.value || []).filter((p) => words.every((word) => `${p.title} ${p.sku}`.toLowerCase().includes(word))).slice(0, 6);
});

async function refresh() {
    const id = openId.value;
    if (!chat.value || document.hidden) return;
    const { data } = await api.get(`/admin/support-chats/${id}/messages`, { params: { after: lastId.value } });
    if (id !== openId.value || !chat.value) return;
    chat.value = data.data.chat;
    const fresh = data.data.messages.filter((m) => m.id > lastId.value);
    if (!fresh.length) return;
    // Staf yang sedang membaca ke atas tidak ditarik ke bawah.
    const nearEnd = log.value && log.value.scrollHeight - log.value.scrollTop - log.value.clientHeight < 120;
    messages.value = [...messages.value.filter((m) => !fresh.some((n) => n.replaces === m.id)), ...fresh];
    loadHelp();
    if (nearEnd || fresh.at(-1).sender === 'staff') scrollToEnd();
}

async function act(path, body = {}) {
    if (busy.value) return false;
    busy.value = true;
    actionError.value = '';
    try {
        await api.post(`/admin/support-chats/${chat.value.id}/${path}`, body);
        await refresh().catch(() => {});
        load();
        window.dispatchEvent(new Event('tf-refresh-notifications'));
        return true;
    } catch (e) {
        const { message, fields } = apiError(e);
        const first = Object.values(fields)[0]?.[0];
        actionError.value = first === 'closed' ? 'Chat ini sudah berakhir.' : first || message;
        return false;
    } finally {
        busy.value = false;
    }
}

function dropPhoto() {
    if (photoUrl.value) URL.revokeObjectURL(photoUrl.value);
    photo.value = null;
    photoUrl.value = '';
}
async function choosePhoto(event) {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file) return;
    actionError.value = '';
    try {
        const small = await shrinkPhoto(file);
        dropPhoto();
        photo.value = small;
        photoUrl.value = URL.createObjectURL(small);
    } catch {
        actionError.value = 'Foto harus JPG atau PNG.';
    }
}
const addEmoji = (emoji) => { draft.value = insertEmoji(input.value, draft.value, emoji); input.value?.focus(); };

// Template balasan cepat: muncul saat kolom hanya berisi "/kata". Diambil ulang tiap menu dibuka supaya ubahan terbaru ikut.
const templates = ref([]);
const active = ref(0);
const slashClosed = ref(false);
const slash = computed(() => (!slashClosed.value && /^\/[^\n]*$/.test(draft.value) ? draft.value.slice(1).toLowerCase() : null));
const matches = computed(() => (slash.value === null ? [] : templates.value.filter((t) => `${t.title} ${t.text}`.toLowerCase().includes(slash.value))));
watch(() => slash.value !== null, async (open) => {
    if (!open) return;
    templates.value = [];
    const id = openId.value;
    try {
        const { data } = await api.get(`/admin/support-chats/${id}/templates`);
        if (id === openId.value) templates.value = data.data.items;
    } catch (e) {
        actionError.value = apiError(e).message;
    }
});
watch(draft, (value) => { active.value = 0; if (!value.startsWith('/')) slashClosed.value = false; });

function useTemplate(item) {
    draft.value = item.text.slice(0, 1000);
    input.value?.focus();
}
function onKey(event) {
    if (slash.value === null || event.isComposing) return;
    if (event.key === 'Escape') slashClosed.value = true;
    else if (!matches.value.length) { if (event.key !== 'Enter') return; }
    else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        active.value = (active.value + (event.key === 'ArrowDown' ? 1 : matches.value.length - 1)) % matches.value.length;
        nextTick(() => document.getElementById(`quick-${active.value}`)?.scrollIntoView({ block: 'nearest' }));
    } else if (event.key === 'Enter' || event.key === 'Tab') useTemplate(matches.value[active.value]);
    else return;
    event.preventDefault();
    event.stopPropagation();
}

// Foto dan teks yang ditulis bersamaan menjadi dua pesan: foto dulu, lalu teksnya.
async function reply() {
    const body = draft.value.trim();
    if (!body && !photo.value) return;
    picker.value = false;
    let sent = false;
    if (photo.value) {
        const form = new FormData();
        form.append('photo', photo.value);
        if (!(await act('reply', form))) return;
        dropPhoto();
        sent = true;
    }
    if (body && (await act('reply', { body }))) {
        draft.value = '';
        sent = true;
    }
    if (sent) throwDart(seat.value, 'Terkirim');
    nextTick(() => input.value?.focus());
}
function onEnter(event) {
    if (event.defaultPrevented || event.shiftKey || event.isComposing) return;
    event.preventDefault();
    reply();
}
const linkOrder = async () => { if (await act('order', { order_number: orderNumber.value.trim() })) { orderNumber.value = ''; loadHelp(); } };
function useReply(item) {
    draft.value = item.text;
    // Di bawah 1280 px rincian menutupi kolom balasan.
    if (!window.matchMedia('(min-width: 80rem)').matches) showInfo.value = false;
    nextTick(() => input.value?.focus());
}
async function decline() {
    if (await act('refund-decline', { reason: declineReason.value.trim() })) {
        declineReason.value = '';
        declineDialog.value.close();
    }
}
const endChat = async () => { await act('close'); closeDialog.value.close(); };

let threadTimer;
let listTimer;
const loop = async () => { await refresh().catch(() => {}); threadTimer = setTimeout(loop, THREAD_MS); };
onMounted(() => {
    loop();
    listTimer = setInterval(() => { if (!document.hidden) load(); }, LIST_MS);
});
onBeforeUnmount(() => { dropPhoto(); clearTimeout(doneTimer); clearTimeout(threadTimer); clearInterval(listTimer); threadTimer = null; });
watch(openId, openThread, { immediate: true });
// Di HP halaman dikunci selama chat terbuka (lihat gaya di bawah), jadi mulai dari paling atas dulu.
watch(openId, (id) => {
    if (id && window.matchMedia('(max-width: 47.999rem)').matches) window.scrollTo({ top: 0, behavior: 'instant' });
}, { flush: 'post' });

const press = 'transition-[transform,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const sendBtn = `grid size-11 shrink-0 place-items-center rounded-full border border-secondary hover:bg-accent-tint-15 ${press}`;
const field = 'block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md focus:outline-2 focus:outline-primary';
const ghostBtn = `inline-flex min-h-11 items-center justify-center gap-2 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md" :class="{ 'max-md:hidden': openId }">
    <PageHeader title="Chat Pelanggan" description="Balas chat pelanggan dari website. Pelanggan melihat pengirim sebagai CS Tuffero, tanpa nama staf." />
    <TableToolbar v-model="search" placeholder="Cari nama atau nomor pesanan" />
  </div>

  <div class="chat-grid mt-space-md grid overflow-hidden rounded-3xl border border-border bg-surface md:h-[calc(100dvh-19.5rem)] md:min-h-[440px] xl:h-[calc(100dvh-18.5rem)] md:grid-cols-[280px_minmax(0,1fr)] md:grid-rows-[minmax(0,1fr)] lg:grid-cols-[320px_minmax(0,1fr)]" :class="[chat && showInfo ? 'xl:grid-cols-[320px_minmax(0,1fr)_320px]' : 'xl:grid-cols-[320px_minmax(0,1fr)_0px]', { 'is-chat-open': openId }]">
    <!-- Daftar percakapan -->
    <section :class="openId ? 'max-md:hidden' : ''" class="flex min-h-0 flex-col overflow-hidden border-border md:border-r" aria-label="Daftar percakapan">
      <div class="chat-bar flex h-[72px] shrink-0 items-center border-b px-2 lg:px-3">
        <div class="chat-track flex w-full gap-1 rounded-full p-1" role="group" aria-label="Saring menurut status">
          <button
            v-for="tab in TABS"
            :key="tab.value"
            type="button"
            :aria-pressed="filter.status === tab.value"
            :class="`chat-tab flex min-h-11 flex-auto items-center justify-center gap-1 whitespace-nowrap rounded-full px-1 text-label-sm tracking-normal lg:gap-1.5 lg:px-2 ${press}`"
            @click="filter.status = tab.value"
          >
            {{ tab.label }}
            <span class="chat-count grid h-5 min-w-5 place-items-center rounded-full px-1 tabular-nums">{{ counts[tab.value] ?? 0 }}</span>
          </button>
        </div>
      </div>
      <div class="shrink-0 border-b border-border p-2">
        <label for="chat-topic" class="sr-only">Saring menurut perihal</label>
        <select id="chat-topic" v-model="filter.topic" :class="field">
          <option value="">Semua perihal</option>
          <option v-for="(label, key) in TOPICS" :key="key" :value="key">{{ label }}</option>
        </select>
      </div>
      <ul class="min-h-0 flex-1 divide-y divide-border overflow-y-auto">
        <li v-for="row in rows" :key="row.id">
          <button type="button" :aria-current="row.id === openId ? 'true' : null" :class="`flex min-h-16 w-full items-center gap-3 px-4 py-2 text-left ${press} active:scale-100 ${row.id === openId ? 'bg-accent-tint-15' : 'hover:bg-accent-tint-15'}`" @click="select(row.id)">
            <span class="grid size-12 shrink-0 place-items-center rounded-full bg-accent text-headline-sm text-[#2B1B14]" aria-hidden="true">{{ initial(row.name) }}</span>
            <span class="min-w-0 flex-1">
              <span class="flex items-baseline gap-2">
                <span class="min-w-0 flex-1 truncate text-body-md" :class="row.unread ? 'font-semibold' : ''">{{ row.name }}</span>
                <span class="shrink-0 text-body-sm text-secondary">{{ timeAgo(row.status === 'open' && row.waiting_since ? row.waiting_since : row.last_message_at) }}</span>
              </span>
              <span class="flex items-center gap-2">
                <span class="min-w-0 flex-1 truncate text-body-sm text-secondary">{{ [row.order_number || (row.is_member ? 'Member' : 'Tamu'), TOPICS[row.topic]].filter(Boolean).join(', ') }}</span>
                <StatusBadge v-if="row.refund_requested_at" class="shrink-0" tone="warn">Minta form</StatusBadge>
                <span v-if="row.unread" class="grid h-5 min-w-5 shrink-0 place-items-center rounded-full bg-error px-1.5 text-label-sm tabular-nums text-surface"><span class="sr-only">Belum dibaca: </span>{{ row.unread }}</span>
              </span>
            </span>
          </button>
        </li>
        <li v-if="error" class="p-4 text-center text-body-sm"><p role="alert" class="text-error">{{ error }}</p><button type="button" class="mt-3" :class="ghostBtn" @click="load">Coba lagi</button></li>
        <li v-else-if="!listReady && !rows.length" class="grid place-items-center p-10"><DotSpinner label="Memuat percakapan" /></li>
        <li v-else-if="!rows.length"><ChatEmptyState small :title="filter.status === 'waiting' ? 'Tidak ada chat menunggu' : 'Belum ada percakapan'" :text="filter.status === 'waiting' ? 'Semua pesan pelanggan sudah dibalas.' : 'Percakapan akan muncul di sini.'" /></li>
      </ul>
      <div v-if="meta.last_page > 1" class="flex shrink-0 items-center justify-between gap-2 border-t border-border p-2 text-body-sm">
        <button type="button" :disabled="page <= 1" :class="ghostBtn" @click="page--">Sebelumnya</button>
        <span class="tabular-nums">{{ page }}/{{ meta.last_page }}</span>
        <button type="button" :disabled="page >= meta.last_page" :class="ghostBtn" @click="page++">Berikutnya</button>
      </div>
    </section>

    <!-- Di bawah 1280 px rincian bergeser dari kanan menutupi isi pesan; mulai 1280 px menjadi kolom ketiga. -->
    <div class="flex min-h-0 scroll-mb-4 flex-col max-xl:relative max-xl:overflow-clip max-md:h-[calc(100dvh-12rem)] max-md:min-h-[420px] xl:contents" :class="{ 'max-md:hidden': !openId }">
    <section class="flex min-h-0 flex-col overflow-hidden max-xl:flex-1" aria-label="Isi percakapan">
      <div v-if="!chat" class="grid flex-1 place-items-center p-8 text-center text-body-md text-secondary">
        <ChatEmptyState v-if="!openId" title="Belum ada percakapan dipilih" text="Pilih percakapan di daftar untuk membaca dan membalas." />
        <DotSpinner v-else-if="!threadError" label="Memuat percakapan" />
        <div v-else><p role="alert" class="text-error">{{ threadError }}</p><button type="button" class="mt-3" :class="ghostBtn" @click="select('')">Kembali ke daftar</button></div>
      </div>
      <template v-else>
        <header class="chat-bar chat-head flex h-[72px] shrink-0 items-center gap-2 border-b px-3">
          <button type="button" class="md:hidden" :class="`grid size-11 shrink-0 place-items-center rounded-full hover:bg-accent-tint-15 ${press}`" aria-label="Kembali ke daftar" @click="select('')"><AdminIcon name="chevron-left" :size="20" /></button>
          <span class="grid size-12 shrink-0 place-items-center rounded-full bg-accent text-headline-sm text-[#2B1B14] max-sm:hidden" aria-hidden="true">{{ initial(chat.name) }}</span>
          <div class="min-w-0 flex-1 px-1">
            <h2 class="truncate text-label-md">{{ chat.name }}</h2>
            <p class="truncate text-body-sm text-secondary">{{ chat.is_member ? 'Member' : 'Tamu' }}{{ chat.order ? `, ${chat.order.order_number}` : '' }}</p>
          </div>
          <StatusBadge class="max-sm:hidden" :tone="!isOpen ? 'neutral' : chat.waiting_since ? 'warn' : 'ok'">{{ !isOpen ? 'Selesai' : chat.waiting_since ? 'Menunggu balasan' : 'Sudah dibalas' }}</StatusBadge>
          <button type="button" class="chat-burger" :class="`grid size-11 shrink-0 place-items-center rounded-full ${press}`" :aria-label="showInfo ? 'Tutup tindakan' : 'Tindakan'" :title="showInfo ? 'Tutup tindakan' : 'Tindakan'" :aria-expanded="showInfo" aria-controls="chat-info" @click="showInfo = !showInfo">
            <span aria-hidden="true"><i></i><i></i><i></i></span>
          </button>
        </header>

        <div ref="log" class="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain p-4" :class="{ 'under-info': showInfo }" role="log" aria-live="polite" aria-label="Pesan" tabindex="0">
          <template v-for="m in messages" :key="m.id">
            <div v-if="days[m.id]" class="tf-day flex items-center gap-3 py-2" role="separator" :aria-label="days[m.id]">
              <span class="tf-day-line h-px flex-1" aria-hidden="true"></span>
              <span class="tf-day-pill rounded-full px-3.5 py-1 text-label-sm">{{ days[m.id] }}</span>
              <span class="tf-day-line h-px flex-1" aria-hidden="true"></span>
            </div>
            <p v-if="m.sender === 'system'" class="py-1 text-center text-body-sm text-secondary">{{ SYSTEM[m.type] || m.body || m.type }}, {{ formatDate(m.created_at) }}</p>
            <div v-else class="flex flex-col" :class="m.sender === 'staff' ? 'items-end' : 'items-start'">
              <p v-if="m.type === 'text' || m.type === 'topic'" class="max-w-[85%] whitespace-pre-wrap break-words rounded-3xl px-4 py-2 text-body-md" :class="m.sender === 'staff' ? 'tf-bubble-staff rounded-br-md' : 'tf-bubble-them rounded-bl-md'">{{ m.body }}</p>
              <img v-else-if="m.photo" v-zoom :src="m.photo" alt="foto chat" class="block max-h-64 max-w-[70%] rounded-3xl border border-border object-cover">
              <p v-else class="max-w-[85%] rounded-2xl border border-border px-4 py-2 text-body-md">{{ m.type === 'refund_form' ? `Kartu: Isi form refund (${m.body})` : ['order', 'product'].includes(m.type) ? `Kartu: ${m.body}` : 'Kartu: Lanjut ke WhatsApp CS' }}</p>
              <p class="mt-1.5 flex items-center gap-1.5 px-1 text-label-sm font-normal text-secondary">
                <template v-if="m.sender === 'staff' && m.staff"><span>{{ m.staff }}</span><span aria-hidden="true">•</span></template>
                <time :datetime="m.created_at" class="tabular-nums">{{ clock.format(new Date(m.created_at)) }}</time>
                <template v-if="m.sender === 'staff'">
                  <svg class="h-3 w-4 shrink-0" :class="{ 'tf-read': isRead(m) }" viewBox="0 0 18 12" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M1 6.5l3.2 3.2L11 2.5" /><path v-if="isRead(m)" d="M8.5 9.2l.5.5L16.5 2.5" />
                  </svg>
                  <span class="sr-only">{{ isRead(m) ? 'Dibaca pelanggan' : 'Terkirim' }}</span>
                </template>
              </p>
            </div>
          </template>
        </div>

        <p v-if="actionError" role="alert" class="shrink-0 px-4 pt-2 text-body-sm text-error">{{ actionError }}</p>
        <div v-if="isOpen && photo" class="flex shrink-0 items-center gap-3 border-t border-border px-3 pt-3 text-body-sm" :class="{ 'under-info': showInfo }">
          <img v-zoom :src="photoUrl" alt="foto yang akan dikirim" class="size-14 rounded-2xl object-cover">
          <span class="flex-1">Foto siap dikirim</span>
          <button type="button" :class="ghostBtn" @click="dropPhoto">Batalkan</button>
        </div>
        <form v-if="isOpen" class="sc-compose sc-admin relative flex shrink-0 items-end gap-2 border-t border-border p-3" :class="{ 'under-info': showInfo }" @submit.prevent="reply" @keydown.esc="picker = false">
          <input ref="fileInput" type="file" accept="image/jpeg,image/png" hidden @change="choosePhoto">
          <button type="button" class="sc-tool" aria-label="Emoji" title="Emoji" :aria-expanded="picker" @click="picker = !picker">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10" /><path d="M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01" /></svg>
          </button>
          <button type="button" class="sc-tool" aria-label="Kirim foto" title="Kirim foto" @click="fileInput.click()"><AdminIcon name="image" :size="22" /></button>
          <div class="sc-field">
            <textarea ref="input" v-model="draft" rows="1" maxlength="1000" aria-label="Tulis balasan" placeholder="Tulis balasan, / untuk template" class="block max-h-28 min-h-11 w-full resize-none rounded-[22px] border border-transparent bg-background py-2.5 px-4 text-body-md [field-sizing:content] focus:outline-2 focus:outline-primary" @keydown="onKey" @keydown.enter="onEnter" aria-controls="quick-replies" :aria-activedescendant="matches.length ? `quick-${active}` : null"></textarea>
          </div>
          <div v-if="slash !== null" class="absolute inset-x-3 bottom-full z-20 mb-2 overflow-hidden rounded-2xl border border-border bg-surface shadow-card">
            <ul id="quick-replies" role="listbox" aria-label="Template balasan" class="max-h-64 overflow-y-auto p-1">
              <li v-for="(item, i) in matches" :id="`quick-${i}`" :key="item.id" role="option" :aria-selected="i === active" class="min-h-11 cursor-pointer rounded-xl px-3 py-2" :class="i === active ? 'bg-accent-tint-15' : ''" @mousemove="active = i" @mousedown.prevent="useTemplate(item)">
                <span class="block text-label-md">{{ item.title }}</span>
                <span class="block truncate text-body-sm text-secondary">{{ item.text }}</span>
              </li>
              <li v-if="!matches.length" class="px-3 py-3 text-body-sm text-secondary">Tidak ada template yang cocok.</li>
            </ul>
            <RouterLink v-if="auth.can('templates.manage')" :to="{ name: 'AdminReplyTemplates' }" class="flex min-h-11 items-center gap-2 border-t border-border px-4 text-label-md hover:bg-accent-tint-15"><AdminIcon name="edit" :size="16" />Tambah atau ubah template</RouterLink>
          </div>
          <div v-if="picker" class="sc-emojis">
            <button v-for="e in EMOJIS" :key="e" type="button" @click="addEmoji(e)">{{ e }}</button>
          </div>
          <span ref="seat" class="dt-seat"><button type="submit" class="dt-btn" :class="{ 'is-ready': draft.trim() || photo }" :disabled="busy || (!draft.trim() && !photo)"><span class="dt-label">Kirim</span></button></span>
        </form>
        <p v-else class="shrink-0 border-t border-border p-4 text-center text-body-sm text-secondary">Chat ini sudah berakhir. Bila pelanggan menulis lagi, percakapan baru muncul di daftar Menunggu.</p>
      </template>
    </section>

    <aside v-if="chat" id="chat-info" class="chat-info min-h-0 min-w-0 overflow-hidden border-border max-xl:absolute max-xl:inset-x-0 max-xl:bottom-0 max-xl:top-[72px] max-xl:z-10 xl:border-l" :class="{ 'is-closed': !showInfo }" aria-label="Rincian dan tindakan">
      <div class="flex h-full flex-col xl:w-[320px]">
        <div class="chat-bar flex h-[72px] shrink-0 items-center justify-between gap-2 border-b px-4 max-xl:hidden">
          <h3 class="text-label-md">Rincian</h3>
          <button type="button" :class="`grid size-11 place-items-center rounded-full hover:bg-white/10 ${press}`" aria-label="Tutup rincian" @click="showInfo = false"><AdminIcon name="x" :size="18" /></button>
        </div>

        <div ref="infoScroll" class="info-scroll min-h-0 flex-1 overflow-y-auto overscroll-contain">
          <section class="px-4 pb-3 pt-4" aria-label="Pelanggan">
            <div class="flex items-center gap-3">
              <span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-accent text-headline-sm text-[#2B1B14]" aria-hidden="true">{{ initial(chat.name) }}</span>
              <div class="min-w-0 flex-1">
                <p class="break-words text-label-md">{{ chat.name }}</p>
                <p class="text-body-sm text-secondary">{{ chat.is_member ? 'Member' : 'Tamu' }}<template v-if="chat.topic">, <span class="sr-only">perihal </span>{{ TOPICS[chat.topic] }}</template></p>
              </div>
            </div>
            <ul v-if="contacts.length" class="mt-3">
              <li v-for="value in contacts" :key="value" class="flex items-center gap-2 text-body-sm">
                <AdminIcon :name="value.includes('@') ? 'mail' : 'phone'" :size="16" class="text-secondary" />
                <span class="min-w-0 flex-1 break-all">{{ value }}</span>
                <button type="button" :class="`-mr-2 grid size-11 shrink-0 place-items-center rounded-full hover:bg-accent-tint-15 ${press} ${done === value ? 'text-success' : 'text-secondary'}`" :aria-label="done === value ? 'Tersalin' : `Salin ${value}`" title="Salin" @click="copyContact(value)"><AdminIcon :name="done === value ? 'check' : 'copy'" :size="16" /></button>
              </li>
            </ul>
          </section>

          <section v-if="chat.order" class="mx-4 mb-4 rounded-2xl p-3" :class="chat.refund_requested_at ? 'bg-warning/15' : 'bg-background'" aria-label="Pesanan tersambung">
            <div class="flex items-start gap-3">
              <span :class="iconChip" aria-hidden="true"><AdminIcon name="receipt" :size="16" /></span>
              <div class="min-w-0 flex-1">
                <RouterLink :to="{ name: 'AdminOrders', query: { cari: chat.order.order_number } }" class="break-all text-label-md underline underline-offset-2">{{ chat.order.order_number }}</RouterLink>
                <p class="mt-1 flex flex-wrap items-center gap-2 text-body-sm"><StatusBadge size="sm" :tone="ORDER_STATUS_TONE[chat.order.status]">{{ ORDER_STATUS[chat.order.status] || chat.order.status }}</StatusBadge><span class="tabular-nums">{{ rupiah(chat.order.total) }}</span></p>
              </div>
            </div>
            <template v-if="isOpen && auth.can('refunds.process')">
              <p class="mt-3 text-body-sm">{{ chat.refund_requested_at ? `Minta refund atau retur ${formatDate(chat.refund_requested_at)}. Boleh diajukan?` : 'Kirim form bila pesanan ini boleh refund atau retur. Form terbuka 3 hari.' }}</p>
              <button type="button" :disabled="busy" class="mt-2 w-full" :class="chat.refund_requested_at ? `inline-flex min-h-11 items-center justify-center gap-2 rounded-full bg-primary px-4 text-label-md text-surface hover:bg-primary/90 ${press}` : ghostBtn" @click="sendCard('refund-form', {}, 'form')"><AdminIcon :name="done === 'form' ? 'check' : 'undo'" :size="16" />{{ done === 'form' ? 'Form terkirim' : 'Boleh, kirim form' }}</button>
              <button v-if="chat.refund_requested_at" type="button" :disabled="busy" class="mt-2 w-full" :class="ghostBtn" @click="declineDialog.showModal()"><AdminIcon name="ban" :size="16" />Tidak bisa diajukan</button>
            </template>
          </section>

          <div ref="toolbox" :class="{ 'min-h-full': isOpen }">
          <template v-if="isOpen">
            <div class="tool-bar sticky top-0 z-10 border-y border-border px-4 py-2">
              <div class="tool-track relative grid grid-cols-3 rounded-full bg-background p-1" role="group" aria-label="Alat bantu">
                <span class="tool-pill absolute inset-y-1 left-1 rounded-full bg-accent" :style="{ transform: `translateX(${toolIndex * 100}%)` }" aria-hidden="true"></span>
                <button v-for="item in TOOLS" :key="item.value" type="button" :aria-pressed="tool === item.value" :class="`relative flex min-h-11 items-center justify-center gap-1.5 rounded-full text-label-sm tracking-normal ${press} ${tool === item.value ? 'text-[#2B1B14]' : 'text-secondary'}`" @click="openTool(item.value)"><AdminIcon :name="item.icon" :size="16" />{{ item.label }}</button>
              </div>
            </div>

            <section v-if="tool === 'replies'" class="tool-body px-4 py-3" aria-label="Saran balasan">
              <p class="text-body-sm text-secondary">Pilih untuk mengisi kolom balasan, lalu ubah bila perlu.</p>
              <ul class="-mx-2 mt-1">
                <li v-for="item in help.replies" :key="item.key">
                  <button type="button" :class="`flex w-full items-start gap-3 rounded-2xl p-2 text-left hover:bg-accent-tint-15 ${press}`" @click="useReply(item)">
                    <span :class="iconChip" aria-hidden="true"><AdminIcon :name="REPLY_ICON[item.key]" :size="16" /></span>
                    <span class="min-w-0 flex-1"><span class="block text-label-md">{{ item.title }}</span><span class="line-clamp-2 text-body-sm text-secondary">{{ item.text }}</span></span>
                    <AdminIcon name="edit" :size="16" class="mt-2 text-secondary" />
                  </button>
                </li>
              </ul>
              <p v-if="!help.replies.length" class="mt-2 text-body-sm">Belum ada saran untuk chat ini. Ketik / di kolom balasan untuk membuka template.</p>
            </section>

            <section v-else-if="tool === 'orders'" class="tool-body px-4 py-3" aria-label="Pesanan pelanggan">
              <p v-if="help.orders.length" class="flex gap-2 text-body-sm" :class="help.proven ? 'text-secondary' : ''"><AdminIcon v-if="!help.proven" name="shield" :size="16" class="mt-0.5" /><span>{{ help.proven ? (chat.is_member ? 'Dari akun, serta email dan HP terverifikasinya.' : 'Dari kontak yang ditulis pelanggan.') : 'Kontak tamu belum terbukti miliknya. Minta ia menyebut salah satu nomor pesanannya dulu, dan jangan sebutkan nomor di bawah ini.' }}</span></p>
              <p v-else class="text-body-sm text-secondary">Tidak ada pesanan dengan akun atau kontak ini.</p>
              <ul class="divide-y divide-border">
                <li v-for="o in help.orders" :key="o.order_number" class="flex items-center gap-3 py-3 text-body-sm">
                  <div class="min-w-0 flex-1">
                    <RouterLink :to="{ name: 'AdminOrders', query: { cari: o.order_number } }" class="break-all text-label-md underline underline-offset-2">{{ o.order_number }}</RouterLink>
                    <span class="line-clamp-2">{{ o.items }}</span>
                    <span class="mt-1 flex flex-wrap items-center gap-2"><StatusBadge size="sm" :tone="ORDER_STATUS_TONE[o.status]">{{ ORDER_STATUS[o.status] || o.status }}</StatusBadge><span class="tabular-nums">{{ rupiah(o.total) }}</span></span>
                  </div>
                  <button v-if="help.proven" type="button" :disabled="busy" :class="[sendBtn, { 'text-success': done === o.order_number }]" :aria-label="done === o.order_number ? 'Terkirim' : `Kirim pesanan ${o.order_number} ke chat`" title="Kirim ke chat" @click="sendCard('order-card', { order_number: o.order_number }, o.order_number)"><AdminIcon :name="done === o.order_number ? 'check' : 'send'" :size="18" /></button>
                </li>
              </ul>
            </section>

            <section v-else class="tool-body px-4 py-3" aria-label="Kirim produk">
              <div class="relative">
                <AdminIcon name="search" :size="18" class="absolute left-3.5 top-3.5 text-secondary" />
                <input v-model="productSearch" type="search" maxlength="100" placeholder="Cari nama atau SKU" autocomplete="off" aria-label="Cari produk" aria-describedby="chat-product-hint" class="block min-h-11 w-full rounded-full border border-secondary bg-surface py-2 pl-10 pr-3 text-body-md focus:outline-2 focus:outline-primary">
              </div>
              <p id="chat-product-hint" class="mt-2 text-body-sm text-secondary">Harga umum. Kartu menampilkan harga yang berlaku bagi pelanggan.</p>
              <div v-if="!catalog" class="grid place-items-center p-6"><DotSpinner label="Memuat produk" /></div>
              <p v-else-if="!foundProducts.length" role="status" class="mt-3 text-body-sm">Tidak ada produk tayang yang cocok.</p>
              <ul v-else class="divide-y divide-border">
                <li v-for="p in foundProducts" :key="p.sku" class="flex items-center gap-3 py-3 text-body-sm">
                  <img v-if="p.photo" :src="encodeURI(p.photo)" alt="" width="48" height="48" loading="lazy" class="size-12 shrink-0 rounded-xl object-cover">
                  <span v-else class="grid size-12 shrink-0 place-items-center rounded-xl bg-background text-secondary" aria-hidden="true"><AdminIcon name="box" /></span>
                  <div class="min-w-0 flex-1"><span class="line-clamp-2 text-label-md">{{ p.title }}</span><span class="block tabular-nums">{{ rupiah(p.price) }}<span v-if="!p.in_stock" class="text-error">, stok habis</span></span></div>
                  <button type="button" :disabled="busy" :class="[sendBtn, { 'text-success': done === p.sku }]" :aria-label="done === p.sku ? 'Terkirim' : `Kirim ${p.title} ke chat`" title="Kirim ke chat" @click="sendCard('product-card', { sku: p.sku }, p.sku)"><AdminIcon :name="done === p.sku ? 'check' : 'send'" :size="18" /></button>
                </li>
              </ul>
            </section>
          </template>

          <form v-if="!chat.order && (!isOpen || tool === 'orders')" class="border-t border-border px-4 py-3" @submit.prevent="linkOrder">
            <label for="chat-order" class="text-label-md">Sambungkan pesanan</label>
            <div class="mt-1 flex gap-2">
              <input id="chat-order" v-model="orderNumber" type="text" required maxlength="20" placeholder="TF2612-000123" autocomplete="off" :class="field" class="min-w-0 flex-1" aria-describedby="chat-order-hint">
              <button type="submit" :disabled="busy" :class="sendBtn" aria-label="Sambungkan" title="Sambungkan"><AdminIcon name="arrow-right" :size="18" /></button>
            </div>
            <p id="chat-order-hint" class="mt-1 text-body-sm text-secondary">Hanya tersambung bila cocok dengan akun atau kontak pelanggan ini.</p>
          </form>
          </div>
        </div>

        <div v-if="isOpen" class="shrink-0 border-t border-border py-3"><div class="mx-auto grid max-w-[17.5rem] grid-cols-2 gap-2">
          <button type="button" :disabled="busy" :class="[ghostBtn, '!px-2']" aria-label="Ajak ke WhatsApp CS" @click="sendCard('whatsapp', {}, 'wa')"><AdminIcon :name="done === 'wa' ? 'check' : 'phone'" :size="16" />{{ done === 'wa' ? 'Terkirim' : 'WhatsApp' }}</button>
          <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center justify-center gap-2 rounded-full border border-error/40 px-2 text-label-md text-error hover:bg-error/10 ${press}`" @click="closeDialog.showModal()"><AdminIcon name="x" :size="16" />Akhiri chat</button>
        </div></div>
      </div>
    </aside>
    </div>
  </div>

  <AppModal ref="closeDialog" variant="delete" icon="x" size="md" title="Akhiri chat" :subtitle="chat?.name" :guard="false">
    <p class="text-body-md">Pelanggan diberi tahu bahwa chat berakhir dan tidak bisa lagi membaca riwayatnya. Staf tetap bisa membacanya sampai dihapus otomatis setelah 75 hari.</p>
    <template #footer>
      <button type="button" :class="ghostBtn" @click="closeDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="endChat">Akhiri chat</button>
    </template>
  </AppModal>

  <AppModal ref="declineDialog" icon="receipt" size="md" title="Tidak bisa diajukan" :subtitle="chat?.order?.order_number">
    <form id="chat-decline" @submit.prevent="decline">
      <label for="chat-decline-reason" class="text-label-md">Alasan untuk pelanggan</label>
      <textarea id="chat-decline-reason" v-model="declineReason" rows="4" required minlength="5" maxlength="500" class="mt-1" :class="field" aria-describedby="chat-decline-hint"></textarea>
      <p id="chat-decline-hint" class="mt-1 text-body-sm text-secondary">Alasan ini dikirim ke chat pelanggan. Pelanggan masih bisa meminta lagi selama batas klaimnya belum lewat.</p>
      <p v-if="actionError" role="alert" class="mt-2 text-body-sm text-error">{{ actionError }}</p>
    </form>
    <template #footer>
      <button type="button" :class="ghostBtn" @click="declineDialog.close()">Batal</button>
      <button type="submit" form="chat-decline" :disabled="busy" :class="`inline-flex min-h-11 items-center rounded-full bg-primary px-4 text-label-md text-surface hover:bg-primary/90 ${press}`">Kirim alasan</button>
    </template>
  </AppModal>
</template>

<style scoped>
/* Rincian dibuka dan ditutup: di layar lebar kolomnya melebar, di bawah 1280 px panelnya bergeser dari kanan dan kembali ke kanan. */
.chat-grid { transition: grid-template-columns 250ms cubic-bezier(0.32, 0.72, 0, 1); }
@media (min-width: 80rem) {
  .chat-info { transition: visibility 250ms; }
  .chat-info.is-closed { visibility: hidden; border-left-width: 0; }
}
@media (max-width: 79.999rem) {
  .chat-info { background: var(--color-surface); transition: transform 380ms cubic-bezier(0.32, 0.72, 0, 1), visibility 0s; }
  .chat-info.is-closed { visibility: hidden; transform: translateX(100%); transition: transform 300ms cubic-bezier(0.32, 0.72, 0, 1), visibility 0s 300ms; }
  /* Isi pesan tetap tampak selama panel bergeser, lalu keluar dari urutan Tab dan pembaca layar. */
  .under-info { visibility: hidden; transition: visibility 0s 380ms; }
}
/* Ruang scrollbar selalu disediakan, jadi lebar isi tidak berubah saat scrollbar muncul. */
.info-scroll { --info-thumb: color-mix(in srgb, var(--color-secondary) 45%, transparent); scrollbar-width: thin; scrollbar-color: var(--info-thumb) transparent; scrollbar-gutter: stable; overflow-anchor: none; }
.tool-body { transition: opacity 180ms ease-out; }
@starting-style { .tool-body { opacity: 0; } }
/* Warna panel itu sendiri; di tema gelap .bg-surface bersarang menjadi lebih terang. */
.tool-bar { background: var(--color-surface); }
/* Lebar satu tab: isi jalur (dikurangi padding 4 px di dua sisi) dibagi tiga. */
.tool-pill { width: calc((100% - 0.5rem) / 3); transition: transform 200ms cubic-bezier(0.23, 1, 0.32, 1); }
@media (prefers-reduced-motion: reduce) { .chat-grid, .chat-info, .chat-info.is-closed, .under-info, .tool-pill { transition: none; } }

/* Baris atas panel chat: selalu gelap, di kedua tema. */
.chat-bar { background: #2b1b14; border-color: #2b1b14; color: #fffdf7; }
.chat-bar .text-secondary { color: #d9c9b8; }
.chat-bar :focus-visible { outline: 2px solid #c6a15b; outline-offset: 2px; }
.chat-track { background: rgb(255 255 255 / 0.1); }
.chat-tab { color: #e8dccd; }
.chat-tab:hover { background: rgb(255 255 255 / 0.1); }
.chat-tab[aria-pressed="true"] { background: #c6a15b; color: #2b1b14; }
.chat-count { background: rgb(255 255 255 / 0.16); }
.chat-tab[aria-pressed="true"] .chat-count { background: #2b1b14; color: #fffdf7; }
:global(html[data-theme="dark"] .chat-bar) { background: #0d0a09; border-color: #4a372c; }
/* Di HP daftar dan isi chat bergantian di tempat yang sama: kepala chat memakai zamrud supaya langsung terbedakan. */
@media (max-width: 47.999rem) {
  .chat-head, :global(html[data-theme="dark"] .chat-bar.chat-head) { background: #1A6B50; border-color: #1A6B50; color: #fff; }
  .chat-head .text-secondary { color: #e3f1ea; }
}

/* From Uiverse.io by dugepard - https://uiverse.io/dugepard/itchy-seahorse-44
   MIT License, Copyright (c) JkHuger - https://uiverse.io/JkHuger/curvy-liger-67, dugepard
   Diperkecil dari 70x50 px; keadaan "checked" mengikuti aria-expanded. */
.chat-burger span { position: relative; display: block; width: 24px; height: 17px; }
.chat-burger i { position: absolute; left: 0; width: 24px; height: 3.5px; border-radius: 1px; background: currentColor; transition: 0.4s; }
.chat-burger i:nth-child(1) { top: 0; }
.chat-burger i:nth-child(2) { top: 40%; }
.chat-burger i:nth-child(3) { top: 80%; }
.chat-burger:is(:hover, :focus-visible) i { width: 54.2857143%; }
.chat-burger[aria-expanded="true"]:is(:hover, :focus-visible) i:nth-child(1) { transform: translate(10.8px, 4.1px) rotate(35deg); border-radius: 2.4px 3.4px 3.4px 2.4px; }
.chat-burger[aria-expanded="true"]:is(:hover, :focus-visible) i:nth-child(3) { transform: translate(10.8px, -4.1px) rotate(-35deg); border-radius: 2.4px 3.4px 3.4px 2.4px; }
.chat-burger:is(:hover, :focus-visible) i:nth-child(1) { transform: translate(0, 4.1px) rotate(-35deg); border-radius: 3.4px 2.4px 2.4px 3.4px; }
.chat-burger:is(:hover, :focus-visible) i:nth-child(3) { transform: translate(0, -4.1px) rotate(35deg); border-radius: 3.4px 2.4px 2.4px 3.4px; }
.chat-burger:is(:hover, :focus-visible) i:nth-child(2) { margin-left: 11px; }
.chat-burger[aria-expanded="true"]:is(:hover, :focus-visible) i:nth-child(2) { margin-left: 0; }
@media (prefers-reduced-motion: reduce) { .chat-burger i { transition: none; } }
</style>

<style>
/* Didaftarkan sebagai warna supaya detak scrollbar panel Rincian bisa dianimasikan. */
@property --info-thumb { syntax: '<color>'; inherits: false; initial-value: transparent; }
/* Di HP, selama chat terbuka: tanggal dan status toko memberi ruang untuk pesan, dan maskot tidak menutupi tombol Kirim. */
@media (max-width: 47.999rem) { body:has(.chat-grid.is-chat-open) :is(.admin-chips, .cs-launcher) { display: none; } }
/* Halaman dikunci di HP selama chat terbuka; hanya isi chat yang bergulir. Layar pendek (mis. HP mendatar) tetap bisa digulir supaya kolom balasan terjangkau. */
@media (max-width: 47.999rem) and (min-height: 38.5rem) { html:has(.chat-grid.is-chat-open) { overflow: hidden; overscroll-behavior: none; } }
/* Gelembung chat admin: zamrud di kedua tema (senada kartu sapaan Ringkasan). */
.tf-bubble-staff { background: #1A6B50; color: #fff; }
.tf-bubble-them { background: #FFDF99; color: #2B1B14; }
.tf-day-line { background: linear-gradient(90deg, transparent, #1A6B5066); }
.tf-day-line:last-child { transform: scaleX(-1); }
.tf-day-pill { background: #1A6B50; color: #fff; }
html[data-theme='dark'] .tf-day-line { background: linear-gradient(90deg, transparent, var(--color-border)); }
html[data-theme='dark'] .tf-day-pill { border: 1px solid var(--color-border); background: var(--color-background); color: var(--color-secondary); }
.tf-read { color: #2F6FDB; }
html[data-theme='dark'] .tf-bubble-staff { background: #1A6B50; color: #fff; }
html[data-theme='dark'] .tf-bubble-them { background: #2A3042; color: #EEF1F8; }
html[data-theme='dark'] .tf-read { color: #6FB1FF; }
</style>
