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
import { ORDER_STATUS, rupiah } from '../../utils/orderLabels';

// Chat Pelanggan (D-283): Customer Service dan Super Admin membalas chat dari website. Pelanggan hanya melihat "CS Tuffero".
// Membuka percakapan dicatat di audit log, jadi daftar sengaja tanpa cuplikan isi. Tanpa server realtime: isi diambil berkala.
const THREAD_MS = 3000;
const LIST_MS = 10000;
const TABS = [
    { value: 'waiting', label: 'Menunggu' },
    { value: 'answered', label: 'Dibalas' },
    { value: 'closed', label: 'Selesai' },
];
const SYSTEM = {
    connected: 'Pelanggan terhubung dengan CS',
    ended_customer: 'Chat diakhiri pelanggan',
    ended_staff: 'Chat diakhiri CS',
    ended_idle: 'Berakhir karena 3 hari tanpa pesan',
};

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const { rows, meta, page, search, filter, loading, error, load } = useDataTable('/admin/support-chats', { filters: { status: 'waiting' }, perPage: 25 });
const counts = computed(() => meta.value.counts || {});
// Loader daftar hanya saat saringan atau pencarian berganti, bukan tiap penyegaran otomatis.
const listReady = ref(false);
watch(loading, (value) => { if (!value) listReady.value = true; });
watch([() => filter.status, search], () => { listReady.value = false; });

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
    messages.value = [];
    threadError.value = '';
    actionError.value = '';
    draft.value = '';
    dropPhoto();
    picker.value = false;
    orderNumber.value = '';
    showInfo.value = false;
    if (!id) return;
    try {
        const { data } = await api.get(`/admin/support-chats/${id}`);
        if (id !== openId.value) return;
        chat.value = data.data.chat;
        messages.value = data.data.messages;
        scrollToEnd();
        load();
    } catch (e) {
        if (id === openId.value) threadError.value = apiError(e).message;
    }
}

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
    messages.value = [...messages.value, ...fresh];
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
const linkOrder = async () => { if (await act('order', { order_number: orderNumber.value.trim() })) orderNumber.value = ''; };
const endChat = async () => { await act('close'); closeDialog.value.close(); };

let threadTimer;
let listTimer;
const loop = async () => { await refresh().catch(() => {}); threadTimer = setTimeout(loop, THREAD_MS); };
onMounted(() => {
    loop();
    listTimer = setInterval(() => { if (!document.hidden) load(); }, LIST_MS);
});
onBeforeUnmount(() => { dropPhoto(); clearTimeout(threadTimer); clearInterval(listTimer); threadTimer = null; });
watch(openId, openThread, { immediate: true });

const press = 'transition-[transform,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md focus:outline-2 focus:outline-primary';
const ghostBtn = `inline-flex min-h-11 items-center justify-center gap-2 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md" :class="{ 'max-md:hidden': openId }">
    <PageHeader title="Chat Pelanggan" description="Balas chat pelanggan dari website. Pelanggan melihat pengirim sebagai CS Tuffero, tanpa nama staf." />
    <TableToolbar v-model="search" placeholder="Cari nama atau nomor pesanan" />
  </div>

  <div class="chat-grid mt-space-md grid overflow-hidden rounded-3xl border border-border bg-surface md:h-[calc(100dvh-19.5rem)] md:min-h-[440px] xl:h-[calc(100dvh-17rem)] md:grid-cols-[280px_minmax(0,1fr)] md:grid-rows-[minmax(0,1fr)] lg:grid-cols-[320px_minmax(0,1fr)]" :class="chat && showInfo ? 'xl:grid-cols-[320px_minmax(0,1fr)_300px]' : 'xl:grid-cols-[320px_minmax(0,1fr)_0px]'">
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
                <span class="min-w-0 flex-1 truncate text-body-sm text-secondary">{{ row.order_number || (row.is_member ? 'Member' : 'Tamu') }}</span>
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

    <!-- Di bawah 1280 px rincian menggantikan isi pesan di tempat yang sama; mulai 1280 px menjadi kolom ketiga. -->
    <div class="flex min-h-0 flex-col max-md:h-[calc(100dvh-13.5rem)] max-md:min-h-[420px] xl:contents" :class="{ 'max-md:hidden': !openId }">
    <section :class="showInfo ? 'max-xl:shrink-0' : 'max-xl:flex-1'" class="flex min-h-0 flex-col overflow-hidden" aria-label="Isi percakapan">
      <div v-if="!chat" class="grid flex-1 place-items-center p-8 text-center text-body-md text-secondary">
        <ChatEmptyState v-if="!openId" title="Belum ada percakapan dipilih" text="Pilih percakapan di daftar untuk membaca dan membalas." />
        <DotSpinner v-else-if="!threadError" label="Memuat percakapan" />
        <div v-else><p role="alert" class="text-error">{{ threadError }}</p><button type="button" class="mt-3" :class="ghostBtn" @click="select('')">Kembali ke daftar</button></div>
      </div>
      <template v-else>
        <header class="chat-bar flex h-[72px] shrink-0 items-center gap-2 border-b px-3">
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

        <div ref="log" class="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain p-4" :class="{ 'max-xl:hidden': showInfo }" role="log" aria-live="polite" aria-label="Pesan" tabindex="0">
          <template v-for="m in messages" :key="m.id">
            <div v-if="days[m.id]" class="tf-day flex items-center gap-3 py-2" role="separator" :aria-label="days[m.id]">
              <span class="tf-day-line h-px flex-1" aria-hidden="true"></span>
              <span class="tf-day-pill rounded-full px-3.5 py-1 text-label-sm">{{ days[m.id] }}</span>
              <span class="tf-day-line h-px flex-1" aria-hidden="true"></span>
            </div>
            <p v-if="m.sender === 'system'" class="py-1 text-center text-body-sm text-secondary">{{ SYSTEM[m.type] || m.type }}, {{ formatDate(m.created_at) }}</p>
            <div v-else class="flex flex-col" :class="m.sender === 'staff' ? 'items-end' : 'items-start'">
              <p v-if="m.type === 'text'" class="max-w-[85%] whitespace-pre-wrap break-words rounded-3xl px-4 py-2 text-body-md" :class="m.sender === 'staff' ? 'tf-bubble-staff rounded-br-md' : 'tf-bubble-them rounded-bl-md'">{{ m.body }}</p>
              <a v-else-if="m.photo" :href="m.photo" target="_blank" rel="noopener" class="block max-w-[70%] overflow-hidden rounded-3xl border border-border"><img :src="m.photo" alt="Foto" class="block max-h-64 w-full object-cover"></a>
              <p v-else class="max-w-[85%] rounded-2xl border border-border px-4 py-2 text-body-md">{{ m.type === 'refund_form' ? `Kartu: Isi form refund (${m.body})` : 'Kartu: Lanjut ke WhatsApp CS' }}</p>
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
        <div v-if="isOpen && photo" class="flex shrink-0 items-center gap-3 border-t border-border px-3 pt-3 text-body-sm" :class="{ 'max-xl:hidden': showInfo }">
          <img :src="photoUrl" alt="" class="size-14 rounded-2xl object-cover">
          <span class="flex-1">Foto siap dikirim</span>
          <button type="button" :class="ghostBtn" @click="dropPhoto">Batalkan</button>
        </div>
        <form v-if="isOpen" class="sc-compose sc-admin relative flex shrink-0 items-end gap-2 border-t border-border p-3" :class="{ 'max-xl:hidden': showInfo }" @submit.prevent="reply" @keydown.esc="picker = false">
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

    <aside v-if="chat" id="chat-info" class="chat-info min-h-0 min-w-0 overflow-hidden border-border max-xl:flex-1 max-xl:border-t xl:border-l" :class="{ 'is-closed': !showInfo }" aria-label="Rincian dan tindakan">
      <div class="h-full overflow-y-auto xl:w-[300px]">
        <div class="chat-bar sticky top-0 z-10 flex h-[72px] items-center justify-between gap-2 border-b px-4 max-xl:hidden">
          <h3 class="text-label-md">Rincian</h3>
          <button type="button" :class="`grid size-11 place-items-center rounded-full hover:bg-white/10 ${press}`" aria-label="Tutup rincian" @click="showInfo = false"><AdminIcon name="x" :size="18" /></button>
        </div>

        <div class="space-y-3 p-3">
          <div class="flex flex-col items-center gap-1 rounded-3xl bg-background px-4 py-5 text-center">
            <span class="grid size-16 place-items-center rounded-full bg-accent text-headline-sm text-[#2B1B14]" aria-hidden="true">{{ initial(chat.name) }}</span>
            <p class="mt-1 max-w-full break-words text-label-md">{{ chat.name }}</p>
            <StatusBadge :tone="chat.is_member ? 'ok' : 'neutral'">{{ chat.is_member ? 'Member' : 'Tamu' }}</StatusBadge>
          </div>

          <dl class="divide-y divide-border rounded-3xl border border-border text-body-sm">
            <div class="flex gap-3 p-3">
              <span :class="iconChip" aria-hidden="true"><AdminIcon name="user" :size="16" /></span>
              <div class="min-w-0"><dt class="text-secondary">Kontak</dt><dd class="break-words">{{ chat.contact || '-' }}</dd></div>
            </div>
            <div class="flex gap-3 p-3">
              <span :class="iconChip" aria-hidden="true"><AdminIcon name="clock" :size="16" /></span>
              <div class="min-w-0"><dt class="text-secondary">Mulai chat</dt><dd>{{ formatDate(chat.created_at) }}</dd></div>
            </div>
            <div v-if="chat.order" class="flex gap-3 p-3">
              <span :class="iconChip" aria-hidden="true"><AdminIcon name="receipt" :size="16" /></span>
              <div class="min-w-0"><dt class="text-secondary">Pesanan</dt><dd><RouterLink :to="{ name: 'AdminOrders', query: { cari: chat.order.order_number } }" class="font-mono underline underline-offset-2">{{ chat.order.order_number }}</RouterLink><span class="block">{{ ORDER_STATUS[chat.order.status] || chat.order.status }}, {{ rupiah(chat.order.total) }}</span></dd></div>
            </div>
            <div v-if="chat.complaint" class="flex gap-3 p-3">
              <span :class="iconChip" aria-hidden="true"><AdminIcon name="alert" :size="16" /></span>
              <div class="min-w-0"><dt class="text-secondary">Laporan</dt><dd><RouterLink :to="{ name: 'AdminComplaints', query: { cari: chat.complaint.complaint_number } }" class="font-mono underline underline-offset-2">{{ chat.complaint.complaint_number }}</RouterLink><span class="block">{{ chat.complaint.status === 'waiting' ? 'Menunggu CS' : 'Form dibuka' }}</span></dd></div>
            </div>
          </dl>

          <form v-if="!chat.order" class="rounded-3xl border border-border p-3" @submit.prevent="linkOrder">
            <label for="chat-order" class="text-label-md">Sambungkan pesanan</label>
            <input id="chat-order" v-model="orderNumber" type="text" required maxlength="20" placeholder="TF2612-000123" autocomplete="off" class="mt-1" :class="field" aria-describedby="chat-order-hint">
            <p id="chat-order-hint" class="mt-1 text-body-sm text-secondary">Hanya tersambung bila cocok dengan akun atau kontak pelanggan ini.</p>
            <button type="submit" :disabled="busy" class="mt-2 w-full" :class="ghostBtn">Sambungkan</button>
          </form>

          <div v-if="isOpen" class="space-y-2">
            <template v-if="auth.can('refunds.process') && chat.order">
              <button v-if="chat.complaint" type="button" :disabled="busy" class="w-full" :class="ghostBtn" @click="act('refund-form')">Kirim form refund</button>
              <RouterLink v-else :to="{ name: 'AdminComplaints', query: { pesanan: chat.order.order_number } }" class="w-full" :class="ghostBtn">Catat laporan masalah</RouterLink>
            </template>
            <button type="button" :disabled="busy" class="w-full" :class="ghostBtn" @click="act('whatsapp')"><AdminIcon name="chat" :size="16" class="mr-2" />Ajak ke WhatsApp CS</button>
            <button type="button" :disabled="busy" :class="`inline-flex min-h-11 w-full items-center justify-center rounded-full border border-error/40 px-4 text-label-md text-error hover:bg-error/10 ${press}`" @click="closeDialog.showModal()">Akhiri chat</button>
            <p class="flex gap-2 rounded-2xl bg-background p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Bukti refund (foto dan video) tetap lewat form refund, walaupun foto bisa dikirim di chat.</p>
          </div>
        </div>
      </div>
    </aside>
    </div>
  </div>

  <AppModal ref="closeDialog" variant="delete" icon="x" size="md" title="Akhiri chat" :subtitle="chat?.name" :guard="false">
    <p class="text-body-md">Pelanggan diberi tahu bahwa chat berakhir. Riwayatnya tetap bisa dibaca dan dihapus otomatis setelah 75 hari.</p>
    <template #footer>
      <button type="button" :class="ghostBtn" @click="closeDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="endChat">Akhiri chat</button>
    </template>
  </AppModal>
</template>

<style scoped>
/* Rincian dibuka dan ditutup: di layar lebar kolomnya melebar, di bawah 1280 px panelnya meluncur masuk. */
.chat-grid { transition: grid-template-columns 250ms cubic-bezier(0.32, 0.72, 0, 1); }
@media (min-width: 80rem) {
  .chat-info { transition: visibility 250ms; }
  .chat-info.is-closed { visibility: hidden; border-left-width: 0; }
}
@media (max-width: 79.999rem) {
  .chat-info { animation: info-in 240ms cubic-bezier(0.23, 1, 0.32, 1); }
  .chat-info.is-closed { display: none; }
}
@keyframes info-in { from { opacity: 0; translate: 24px 0; } }
@media (prefers-reduced-motion: reduce) { .chat-grid, .chat-info { transition: none; animation: none; } }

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
