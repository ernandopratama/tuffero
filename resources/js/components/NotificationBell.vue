<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import api from '../utils/api';
import { audioReady, chimeKindOf, playAlarm, playChime, primeAudio, unheard } from '../utils/chime';
import { timeAgo } from '../utils/datetime';
import AdminIcon from './AdminIcon.vue';

// Lonceng notifikasi bilah atas. Polling 30 detik, juga saat tab di belakang supaya pesanan baru tetap berbunyi.
// Nada ringan dan goyangan lonceng hanya muncul bila ada notifikasi belum dibaca yang baru (bukan saat halaman pertama dimuat).
const POLL_MS = 10000;
// Halaman tujuan per jenis. Pesanan: Gudang tidak punya halaman Pesanan, jadi dibawa ke Pengemasan.
// Refund dan retur langsung ke halaman rinciannya (label = nomor refund); selain itu ke daftar dengan pencarian.
const KINDS = {
    order: { label: 'pesanan', route: (auth) => (auth.can('orders.view') ? 'AdminOrders' : 'AdminFulfillment') },
    voucher: { label: 'voucher', route: () => 'AdminVouchers' },
    content: { label: 'konten promo', route: () => 'AdminContents' },
    video: { label: 'video', route: () => 'AdminGallery' },
    cancellation: { label: 'pembatalan', route: () => 'AdminCancellations' },
    // Labelnya ID percakapan: tanpa nama pelanggan di notifikasi (D-283).
    chat: { label: 'chat pelanggan', route: () => 'AdminSupportChats', query: 'chat' },
    complaint: { label: 'laporan pelanggan', route: () => 'AdminComplaints' },
    refund: { label: 'refund', route: () => 'AdminRefunds', detail: 'AdminRefundDetail' },
    refund_return: { label: 'barang retur', route: () => 'AdminRefundReturns', detail: 'AdminRefundReturnDetail' },
    stock: { label: 'stok', route: () => 'AdminStock' },
    security: { label: 'keamanan', route: () => 'AdminProfile' },
    system: { label: 'kesehatan sistem', route: () => 'AdminSystem' },
    access: { label: 'role dan izin', route: () => 'AdminRoles' },
    audit: { label: 'audit log', route: () => 'AdminAudit' },
    approval: { label: 'persetujuan', route: () => 'AdminApprovals' },
    privacy: { label: 'permintaan data', route: () => 'AdminPrivacyRequests' },
    draft: { label: 'draf konten', route: () => 'AdminMarketingDrafts' },
    studio: { label: 'studio video', route: () => 'AdminStudioVideo' },
    akc: { label: 'cerita AKC', route: () => 'AdminAkcStories' },
    akc_research: { label: 'riset AKC', route: () => 'AdminAkcResearch' },
    customer_block: { label: 'blokir pelanggan', route: () => 'AdminCustomerBlocks' },
};

const REFUND_NUMBER = /^RF\d{4}-\d{6}$/;
const target = (kind, label) => (kind.detail && REFUND_NUMBER.test(label || '') ? { name: kind.detail, params: { number: label } } : { name: kind.route(auth), query: { [kind.query || 'cari']: label } });

// Ikon petak di kiri tiap notifikasi, supaya jenisnya terbaca sekilas tanpa membaca judul.
const ICONS = {
    order: 'receipt', voucher: 'ticket', content: 'megaphone', video: 'video', cancellation: 'x', complaint: 'alert', chat: 'chat', refund: 'wallet', refund_return: 'box',
    stock: 'box', security: 'shield', system: 'alert', access: 'users', audit: 'document', approval: 'check',
    privacy: 'eye', draft: 'edit', studio: 'video', akc: 'sparkles', akc_research: 'search', customer_block: 'user',
};
// Warna petak per kelompok jenis (bukan per jenis), supaya mata cepat memilah: uang, toko, tim, kreatif, peringatan.
const TONES_BY_KIND = {
    order: 'shop', stock: 'shop', refund_return: 'shop', complaint: 'shop', chat: 'shop', voucher: 'money', refund: 'money', cancellation: 'money',
    security: 'alert', system: 'alert',
    access: 'team', audit: 'team', approval: 'team', privacy: 'team', customer_block: 'team',
    content: 'creative', video: 'creative', draft: 'creative', studio: 'creative', akc: 'creative', akc_research: 'creative',
};
const toneOf = (item) => TONES_BY_KIND[item.kind] || 'shop';

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();
const items = ref([]);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const unread = ref(0);
const open = ref(false);
const ringing = ref(false);
const announce = ref('');
const sound = ref(true);
// Volume nada 0-100, disimpan per perangkat. Mute terpisah supaya volume terakhir tidak hilang.
const volume = ref(60);
const soundOpen = ref(false);
const wrap = ref(null);
const button = ref(null);

try {
    sound.value = localStorage.getItem('tf_notif_sound') !== 'off';
    const saved = Number.parseInt(localStorage.getItem('tf_notif_volume') ?? '', 10);
    if (Number.isFinite(saved)) volume.value = Math.min(100, Math.max(0, saved));
} catch { /* penyimpanan tidak tersedia: pakai bawaan */ }

const badge = computed(() => (unread.value > 9 ? '9+' : String(unread.value)));

// Daftar satu halaman dikelompokkan per hari (urutan server sudah terbaru dulu).
const dayKey = (date) => `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
const groups = computed(() => {
    const today = new Date();
    const yesterday = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1);
    const out = [];
    for (const item of items.value) {
        const key = dayKey(new Date(item.created_at));
        const label = key === dayKey(today) ? 'Hari ini' : key === dayKey(yesterday) ? 'Kemarin' : 'Sebelumnya';
        if (out.at(-1)?.label !== label) out.push({ label, items: [] });
        out.at(-1).items.push(item);
    }
    return out;
});
const bellLabel = computed(() => (unread.value ? `Notifikasi, ${unread.value} belum dibaca` : 'Notifikasi') + (muted.value ? ', suara mati' : blocked.value ? ', klik di mana saja untuk membunyikan nada' : ''));

let timer;
let ringTimer;
let first = true;
// Id yang sudah diumumkan di tab ini, supaya goyangan lonceng tidak berulang selama nadanya masih tertahan.
const announced = new Set();

// Setiap notifikasi baru wajib berbunyi (D-268). Yang belum dibunyikan ditahan sampai browser mengizinkan audio, juga setelah
// halaman dimuat ulang, karena catatan "sudah berbunyi" disimpan per akun di perangkat dan baru ditulis saat nada diputar.
// Catatan itu dipakai bersama semua tab, jadi cukup satu tab yang berbunyi.
let pendingChimes = [];
const HEARD_KEY = `tf_notif_heard:${auth.user?.id ?? ''}`;
let heardHere = { at: '', ids: [] };
function readHeard() {
    try {
        const saved = JSON.parse(localStorage.getItem(HEARD_KEY));
        if (Array.isArray(saved?.ids)) return saved;
    } catch { /* penyimpanan tidak tersedia: pakai catatan tab ini */ }
    return heardHere;
}

function markHeard(list) {
    const heard = readHeard();
    heardHere = {
        at: list.reduce((at, item) => (item.created_at > at ? item.created_at : at), heard.at || ''),
        ids: [...list.map((item) => item.id), ...heard.ids].slice(0, 200),
    };
    try { localStorage.setItem(HEARD_KEY, JSON.stringify(heardHere)); } catch { /* abaikan */ }
}

const muted = computed(() => !sound.value || volume.value <= 0);
// Nada tertahan karena browser menunggu klik pertama: lonceng memberi tanda.
const blocked = ref(false);

function flushChimes() {
    const list = unheard(pendingChimes, readHeard());
    if (list.length && !muted.value && !audioReady()) {
        blocked.value = true;
        return;
    }
    blocked.value = false;
    pendingChimes = [];
    if (!list.length) return;
    markHeard(list);
    if (muted.value) return;
    // Beberapa jenis sekaligus: tiap nada diputar bergantian, peringatan (20 detik) paling akhir.
    const kinds = [...new Set(list.map(chimeKindOf))].sort((a, b) => (a === 'alert') - (b === 'alert'));
    let start = 0;
    for (const kind of kinds) {
        if (kind === 'alert') {
            silenceAlarm();
            stopAlarm = playAlarm(volume.value, start);
        } else start += playChime(volume.value, kind, start) + 0.2;
    }
}

// Alarm sistem (D-258): selama ada masalah server atau sistem yang belum dibaca, nada peringatan diputar penuh satu
// kali, lalu diulang tiap 4 menit. Berhenti saat semuanya dibaca atau suara disenyapkan. Jenis lain hanya sekali.
const ALARM_EVERY_MS = 4 * 60 * 1000;
const unreadAlerts = ref(0);
let alarmDueAt = 0;
let stopAlarm = null;
let alarmTimer;

function silenceAlarm() {
    stopAlarm?.();
    stopAlarm = null;
}

function tryAlarm() {
    if (!unreadAlerts.value || !sound.value || Date.now() < alarmDueAt) return;
    const stop = playAlarm(volume.value);
    // Audio belum siap (belum ada interaksi): coba lagi pada pemeriksaan berikutnya.
    if (!stop) return;
    silenceAlarm();
    stopAlarm = stop;
    alarmDueAt = Date.now() + ALARM_EVERY_MS;
}

function updateAlarm(count) {
    const before = unreadAlerts.value;
    unreadAlerts.value = count;
    if (!count) {
        // Hanya saat alarm sistem baru saja selesai, supaya nada sekali (perangkat baru) tidak ikut terpotong.
        if (before) silenceAlarm();
        alarmDueAt = 0;
        return;
    }
    if (count > before) alarmDueAt = 0;
    tryAlarm();
}

// Judul dibuat server; notifikasi lama (sebelum ada judul) disusun dari field aslinya.
const titleOf = (item) => item.title || `${item.by} menyebut Anda di ${KINDS[item.kind]?.label || 'catatan'} ${item.label}`;

async function load(page = meta.value.current_page) {
    let recent;
    let alerts;
    try {
        const { data } = await api.get('/admin/notifications', { params: { page } });
        items.value = data.data.items;
        meta.value = data.data.meta;
        unread.value = data.data.unread_count;
        recent = data.data.recent_unread ?? [];
        alerts = data.data.unread_alerts ?? 0;
    } catch {
        return; // jaringan atau sesi bermasalah: pertahankan data terakhir, coba lagi pada polling berikutnya
    }
    let fresh = unheard(recent, readHeard());
    // Halaman baru dibuka: cukup satu nada untuk yang menumpuk selama admin tertutup, bukan satu per jenis.
    if (first && fresh.length) {
        markHeard(fresh.slice(1));
        fresh = fresh.slice(0, 1);
    }
    first = false;
    if (fresh.some((item) => !announced.has(item.id))) {
        if (fresh.some((item) => item.kind === 'system' && !announced.has(item.id))) alarmDueAt = 0;
        fresh.forEach((item) => announced.add(item.id));
        announce.value = meta.value.current_page === 1 && items.value[0] ? `Notifikasi baru: ${titleOf(items.value[0])}` : 'Notifikasi baru';
        ringing.value = true;
        clearTimeout(ringTimer);
        ringTimer = setTimeout(() => { ringing.value = false; }, 800);
    }
    // Masalah sistem dibunyikan oleh alarm di bawah, bukan lewat nada sekali.
    pendingChimes = fresh.filter((item) => item.kind !== 'system');
    if (pendingChimes.length) {
        // Tanda "tertahan" tampil dulu: tanpa klik pertama, browser tidak pernah menyelesaikan primeAudio.
        blocked.value = !muted.value && !audioReady();
        primeAudio().then(flushChimes);
    } else blocked.value = false;
    updateAlarm(alerts);
}

function toggle() {
    open.value = !open.value;
    if (open.value) load(1);
}

function close(refocus = false) {
    open.value = false;
    silencePreview();
    if (refocus) button.value?.focus();
}

async function openItem(item) {
    close();
    const kind = KINDS[item.kind];
    if (!item.read_at) {
        item.read_at = new Date().toISOString();
        unread.value = Math.max(0, unread.value - 1);
        // Peringatan yang dibaca: hentikan nadanya, lalu muat ulang supaya alarm tidak diulang bila tidak ada masalah lain.
        if (chimeKindOf(item) === 'alert') silenceAlarm();
        api.post(`/admin/notifications/${item.id}/read`).then(() => { if (chimeKindOf(item) === 'alert') load(); }).catch(() => load());
    }
    if (kind) router.push(target(kind, item.label));
}

async function readAll() {
    silenceAlarm();
    try {
        await api.post('/admin/notifications/read');
        await load();
    } catch { /* gagal: tombol bisa ditekan lagi */ }
}

const soundIcon = computed(() => (!sound.value || volume.value === 0 ? 'volume-off' : 'volume'));

async function toggleSound() {
    sound.value = !sound.value;
    // Menyalakan dari volume 0: kembalikan ke volume bawaan supaya nadanya terdengar.
    if (sound.value && volume.value === 0) volume.value = 60;
    try {
        localStorage.setItem('tf_notif_sound', sound.value ? 'on' : 'off');
        localStorage.setItem('tf_notif_volume', String(volume.value));
    } catch { /* abaikan */ }
    if (sound.value) { await primeAudio(); playChime(volume.value); } else { flushChimes(); silenceAlarm(); silencePreview(); }
}

// Nada per jenis notifikasi (7 Des 2026). Peringatan untuk perangkat baru dan sistem bermasalah, tidak bisa diganti staf.
const SHOW_TONE_PREVIEW = import.meta.env.DEV;
const TONES = [
    { kind: 'default', label: 'Bawaan' },
    { kind: 'order', label: 'Pesanan masuk' },
    { kind: 'order_update', label: 'Pesanan lainnya' },
    { kind: 'cancellation', label: 'Pembatalan' },
    { kind: 'stock', label: 'Stok' },
    { kind: 'akc', label: 'Alur Kisah Cerita' },
    { kind: 'team', label: 'Tim dan akun' },
    { kind: 'studio', label: 'Studio Video' },
    { kind: 'alert', label: 'Peringatan' },
];

// Contoh peringatan panjang (20 detik): berhenti saat contoh lain diputar, panel ditutup, atau suara disenyapkan.
let stopPreview = null;
function silencePreview() {
    stopPreview?.();
    stopPreview = null;
}

async function previewTone(kind) {
    await primeAudio();
    silencePreview();
    if (kind === 'alert') stopPreview = playAlarm(volume.value);
    else playChime(volume.value, kind);
}

// Contoh nada diputar saat geseran dilepas (change), bukan tiap langkah (input), supaya tidak bertumpuk.
async function previewVolume() {
    sound.value = volume.value > 0;
    try {
        localStorage.setItem('tf_notif_volume', String(volume.value));
        localStorage.setItem('tf_notif_sound', sound.value ? 'on' : 'off');
    } catch { /* abaikan */ }
    await primeAudio();
    playChime(volume.value);
}

const onKeydown = (e) => { if (e.key === 'Escape' && open.value) { e.stopImmediatePropagation(); close(true); } };
const onPointerDown = (e) => { if (open.value && wrap.value && !wrap.value.contains(e.target)) close(); };
const onVisible = () => { if (document.visibilityState === 'visible') load(); };

// Notifikasi HP diklik (D-202): service worker membuka /admin?notif=<id> atau mengirim pesan ke tab yang sudah terbuka.
// Id dibaca lewat API milik akun ini, lalu dibawa ke halaman yang sama dengan klik di lonceng.
const UUID = /^[0-9a-f-]{36}$/i;
async function openFromPush(id) {
    if (!UUID.test(id || '')) return;
    try {
        const { data } = await api.post(`/admin/notifications/${id}/read`);
        const kind = KINDS[data.data?.kind];
        if (kind) await router.replace(target(kind, data.data.label));
    } catch { /* notifikasi sudah dihapus atau bukan milik akun ini: tetap di halaman sekarang */ }
    load();
}
const onWorkerMessage = (event) => { if (event.data?.type === 'tf-open-notification') openFromPush(event.data.id); };

onMounted(() => {
    if (route.query.notif) openFromPush(String(route.query.notif));
    else load();
    navigator.serviceWorker?.addEventListener('message', onWorkerMessage);
    timer = setInterval(() => load(), POLL_MS);
    alarmTimer = setInterval(tryAlarm, 15000);
    document.addEventListener('visibilitychange', onVisible);
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('pointerdown', onPointerDown);
    // Siapkan audio pada setiap interaksi (aturan autoplay browser); browser HP bisa menghentikannya lagi setelah layar terkunci.
    document.addEventListener('pointerup', primeThenPlay);
    document.addEventListener('keydown', primeThenPlay);
});

// Nada dan alarm yang tertahan berbunyi begitu audio diizinkan browser.
const primeThenPlay = () => (audioReady() && !pendingChimes.length ? Promise.resolve() : primeAudio()).then(() => { flushChimes(); tryAlarm(); });

onBeforeUnmount(() => {
    clearInterval(timer);
    clearInterval(alarmTimer);
    silenceAlarm();
    silencePreview();
    document.removeEventListener('pointerup', primeThenPlay);
    document.removeEventListener('keydown', primeThenPlay);
    clearTimeout(ringTimer);
    document.removeEventListener('visibilitychange', onVisible);
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('pointerdown', onPointerDown);
    navigator.serviceWorker?.removeEventListener('message', onWorkerMessage);
});
</script>

<template>
  <!-- Di bawah 768 px panel mengikuti lebar bilah atas, bukan posisi tombol lonceng. -->
  <div ref="wrap" class="md:relative">
    <button
      ref="button"
      type="button"
      class="relative flex size-10 items-center justify-center rounded-full text-secondary transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]"
      :aria-expanded="open"
      aria-controls="notification-panel"
      :aria-label="bellLabel"
      @click="toggle"
    >
      <AdminIcon name="bell" :class="ringing ? 'motion-safe:animate-ring' : ''" />
      <span v-if="unread" class="absolute -right-0.5 -top-0.5 flex h-5 min-w-5 animate-pop items-center justify-center rounded-full bg-error px-1 text-label-sm text-surface ring-2 ring-surface" aria-hidden="true">{{ badge }}</span>
      <span v-if="muted || blocked" class="absolute -bottom-0.5 -right-0.5 flex size-5 items-center justify-center rounded-full bg-surface text-error ring-1 ring-border" aria-hidden="true"><AdminIcon name="volume-off" :size="12" /></span>
    </button>
    <!-- Browser melarang suara sebelum ada klik di halaman; nada yang tertahan diputar pada klik pertama. -->
    <p v-if="blocked && !open" class="pointer-events-none absolute right-0 top-full z-40 mt-2 w-max max-w-[calc(100vw-1.5rem)] rounded-full bg-primary px-3 py-1.5 text-label-sm text-surface shadow-float max-md:right-3" aria-hidden="true">Klik di mana saja untuk menyalakan suara</p>
    <span class="sr-only" role="status" aria-live="polite">{{ announce }}</span>

    <!-- Panel muncul dari pojok lonceng (scale + fade 200 ms), tutup lebih cepat (120 ms). -->
    <Transition
      enter-active-class="transition-[opacity,transform] duration-200 ease-out-strong"
      enter-from-class="opacity-0 motion-safe:scale-[0.96] motion-safe:-translate-y-1"
      leave-active-class="transition-[opacity,transform] duration-[120ms] ease-out"
      leave-to-class="opacity-0 motion-safe:scale-[0.98]"
    >
      <section
        v-if="open"
        id="notification-panel"
        aria-label="Notifikasi"
        class="absolute right-0 top-full z-50 mt-3 flex max-h-[min(42rem,calc(100dvh-6rem))] w-[min(26rem,calc(100vw-1.5rem))] origin-top-right flex-col overflow-hidden rounded-[1.75rem] border border-border bg-surface shadow-float max-md:inset-x-0 max-md:w-auto"
      >
        <header class="shrink-0 bg-background px-5 pb-3 pt-4">
          <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-2xl bg-primary text-accent shadow-[inset_0_-2px_0_0_rgb(0_0_0/0.25)]" aria-hidden="true"><AdminIcon name="bell" :size="18" /></span>
            <h2 class="min-w-0 flex-1 font-heading text-headline-sm">Notifikasi</h2>
            <button
              v-if="unread"
              type="button"
              class="inline-flex h-9 min-w-9 items-center justify-center gap-1.5 rounded-full px-3 text-label-md text-secondary transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong pointer-coarse:h-11 pointer-coarse:min-w-11 hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97] max-[440px]:px-2.5"
              aria-label="Tandai semua dibaca"
              @click="readAll"
            >
              <AdminIcon name="check" :size="16" />
              <span class="max-[440px]:sr-only">Tandai dibaca</span>
            </button>
            <button
              type="button"
              class="flex size-9 shrink-0 items-center justify-center rounded-full text-secondary transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong pointer-coarse:size-11 hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97]"
              :class="soundOpen ? 'bg-accent-tint-15 text-primary' : ''"
              :aria-expanded="soundOpen"
              aria-controls="notification-sound"
              :aria-label="`Pengaturan suara notifikasi, ${sound && volume ? `volume ${volume} persen` : 'senyap'}`"
              @click="soundOpen = !soundOpen"
            >
              <AdminIcon :name="soundIcon" :size="18" />
            </button>
          </div>
          <p class="mt-0.5 pl-[3.25rem] text-label-sm text-secondary">
            <template v-if="unread"><span class="font-semibold text-primary">{{ unread }} belum dibaca</span> dari {{ meta.total }}</template>
            <template v-else-if="meta.total">Semua sudah dibaca</template>
            <template v-else>Kotak masuk kosong</template>
          </p>

          <Transition
            enter-active-class="transition-[opacity,transform] duration-200 ease-out-strong"
            enter-from-class="opacity-0 motion-safe:-translate-y-1"
            leave-active-class="transition-opacity duration-100 ease-out"
            leave-to-class="opacity-0"
          >
            <div v-if="soundOpen" id="notification-sound" class="mt-3 rounded-2xl border border-border bg-surface p-2">
              <div class="flex items-center gap-1.5">
                <button
                  type="button"
                  class="flex size-9 shrink-0 items-center justify-center rounded-full bg-surface text-primary shadow-sm transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong pointer-coarse:size-11 hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97]"
                  :aria-pressed="!sound"
                  :aria-label="sound ? 'Senyapkan nada notifikasi' : 'Nyalakan nada notifikasi'"
                  @click="toggleSound"
                >
                  <AdminIcon :name="soundIcon" :size="18" />
                </button>
                <label for="notification-volume" class="sr-only">Volume nada notifikasi</label>
                <input
                  id="notification-volume"
                  v-model.number="volume"
                  type="range"
                  min="0"
                  max="100"
                  step="5"
                  class="h-9 min-w-0 flex-1 cursor-pointer accent-accent pointer-coarse:h-11 disabled:cursor-not-allowed disabled:opacity-40"
                  :disabled="!sound"
                  :aria-valuetext="`${volume} persen`"
                  @change="previewVolume"
                />
                <span class="w-14 shrink-0 pr-1 text-right text-label-sm tabular-nums text-secondary" aria-hidden="true">{{ sound ? `${volume}%` : 'Senyap' }}</span>
              </div>
              <!-- Contoh nada hanya di lokal (Vite dev server); server dev dan production memakai hasil build, jadi tersembunyi. -->
              <div v-if="SHOW_TONE_PREVIEW" class="mt-1.5 flex flex-wrap items-center gap-1.5" role="group" aria-label="Dengar contoh nada">
                <button
                  v-for="tone in TONES"
                  :key="tone.kind"
                  type="button"
                  :disabled="!sound"
                  class="inline-flex h-8 items-center gap-1.5 rounded-full bg-surface px-3 text-label-sm text-secondary transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong pointer-coarse:h-11 hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-40 disabled:active:scale-100"
                  :aria-label="`Dengar nada ${tone.label}`"
                  @click="previewTone(tone.kind)"
                >
                  <AdminIcon name="play" :size="12" />{{ tone.label }}
                </button>
              </div>
            </div>
          </Transition>
        </header>

        <div v-if="!items.length" class="flex flex-col items-center px-6 pb-10 pt-6 text-center">
          <span class="flex size-14 items-center justify-center rounded-2xl bg-primary text-accent" aria-hidden="true">
            <AdminIcon name="bell" :size="24" />
          </span>
          <p class="mt-3 text-label-md">Belum ada notifikasi</p>
          <p class="mt-1 max-w-[16rem] text-body-sm text-secondary">Kabar pesanan, stok, dan persetujuan akan muncul di sini.</p>
        </div>

        <div v-else class="min-h-0 flex-1 overflow-y-auto overscroll-contain [scrollbar-width:thin] border-t border-border pb-1">
          <section v-for="group in groups" :key="group.label" :aria-label="group.label">
            <h3 class="sticky top-0 z-10 bg-[var(--color-surface)] px-5 pb-1.5 pt-3 text-label-sm text-secondary">{{ group.label }}</h3>
            <ul class="divide-y divide-border/70">
              <li v-for="item in group.items" :key="item.id">
                <button
                  type="button"
                  class="nf-row relative flex w-full items-start gap-3.5 px-5 py-3.5 text-left transition-colors duration-150 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
                  :class="item.read_at ? '' : 'nf-unread'"
                  @click="openItem(item)"
                >
                  <span class="nf-tile flex size-10 shrink-0 items-center justify-center rounded-xl" :data-tone="toneOf(item)" aria-hidden="true">
                    <AdminIcon :name="ICONS[item.kind] || 'bell'" :size="18" />
                  </span>
                  <span class="min-w-0 flex-1">
                    <span class="block break-words text-body-sm" :class="item.read_at ? 'text-secondary' : 'font-semibold text-primary'">{{ titleOf(item) }}</span>
                    <span v-if="item.excerpt" class="mt-0.5 block break-words text-body-sm text-secondary" :class="item.kind === 'system' ? '' : 'line-clamp-2'">{{ item.excerpt }}</span>
                    <time class="mt-1.5 block text-label-sm tabular-nums text-secondary" :datetime="item.created_at">{{ timeAgo(item.created_at) }}</time>
                  </span>
                  <span v-if="!item.read_at" class="sr-only">Belum dibaca</span>
                </button>
              </li>
            </ul>
          </section>
        </div>

        <footer v-if="meta.last_page > 1" class="flex shrink-0 items-center justify-between gap-2 border-t border-border bg-background px-3 py-2">
          <button type="button" :disabled="meta.current_page <= 1" class="flex size-9 items-center justify-center rounded-full text-secondary transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong pointer-coarse:size-11 hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-40 disabled:hover:bg-transparent disabled:active:scale-100" aria-label="Halaman sebelumnya" @click="load(meta.current_page - 1)">
            <AdminIcon name="chevron-left" :size="16" />
          </button>
          <span class="text-label-sm tabular-nums text-secondary">Halaman <span class="mx-0.5 inline-flex min-w-6 justify-center rounded-full bg-primary px-1.5 text-accent">{{ meta.current_page }}</span> dari {{ meta.last_page }}</span>
          <button type="button" :disabled="meta.current_page >= meta.last_page" class="flex size-9 items-center justify-center rounded-full text-secondary transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong pointer-coarse:size-11 hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-40 disabled:hover:bg-transparent disabled:active:scale-100" aria-label="Halaman berikutnya" @click="load(meta.current_page + 1)">
            <AdminIcon name="chevron-right" :size="16" />
          </button>
        </footer>
      </section>
    </Transition>
  </div>
</template>

<style>
/* Selama panel terbuka, bilah atas naik di atas maskot chat (170) dan peringatan tinjau (900), tetap di bawah toast (1000). */
#admin-topbar:has(#notification-panel) { z-index: 950; }
@media (max-width: 767px) {
    /* Sisakan ruang navbar bawah; di HP lanskap yang pendek panel boleh menutupinya supaya daftar tetap terbaca. */
    #notification-panel { max-height: calc(100dvh - 11rem - env(safe-area-inset-bottom)); }
    body:has(#notification-panel) :is(.cs-launcher, .review-alert) { visibility: hidden; }
}
@media (max-width: 767px) and (max-height: 500px) { #notification-panel { max-height: calc(100dvh - 6rem); } }
/* Palet khusus panel notifikasi (7 Des 2026): turunan hangat dari palet Tuffero, tidak dipakai di tempat lain. */
#notification-panel {
    --nf-unread-bar: #A9843F;
    --nf-unread-bg: #FCF8F1;
    --nf-hover: #F7EFE2;
    --nf-shop-bg: #F6E7C8;     --nf-shop-fg: #7A5200;
    --nf-money-bg: #E3EDDC;    --nf-money-fg: #3D6B3A;
    --nf-team-bg: #E2EAF0;     --nf-team-fg: #2F5573;
    --nf-creative-bg: #F2E1E6; --nf-creative-fg: #7A3B52;
    --nf-alert-bg: #FBE0DC;    --nf-alert-fg: #A1261C;
    --nf-read-bg: #F4EEE6;     --nf-read-fg: #8A6E60;
}
html[data-theme='dark'] #notification-panel {
    --nf-unread-bar: #C6A15B;
    --nf-unread-bg: rgb(255 255 255 / 0.03);
    --nf-hover: rgb(255 255 255 / 0.06);
    --nf-shop-bg: #3D3020;     --nf-shop-fg: #E6C170;
    --nf-money-bg: #22331F;    --nf-money-fg: #9CCB98;
    --nf-team-bg: #1F2E3A;     --nf-team-fg: #9DBFDA;
    --nf-creative-bg: #3E2430; --nf-creative-fg: #E2A7BB;
    --nf-alert-bg: #46221F;    --nf-alert-fg: #F2A29B;
    --nf-read-bg: #2E2E2E;     --nf-read-fg: #A8A8A8;
}
#notification-panel .nf-unread { background-color: var(--nf-unread-bg); }
#notification-panel .nf-unread::before {
    content: '';
    position: absolute;
    inset-block: 0.875rem;
    left: 0;
    width: 3px;
    border-radius: 0 3px 3px 0;
    background: var(--nf-unread-bar);
}
@media (hover: hover) and (pointer: fine) {
    #notification-panel .nf-row:hover { background-color: var(--nf-hover); }
}
#notification-panel .nf-row:active { background-color: var(--nf-hover); }
#notification-panel .nf-tile { background: var(--nf-read-bg); color: var(--nf-read-fg); }
#notification-panel .nf-tile[data-tone='shop'] { background: var(--nf-shop-bg); color: var(--nf-shop-fg); }
#notification-panel .nf-tile[data-tone='money'] { background: var(--nf-money-bg); color: var(--nf-money-fg); }
#notification-panel .nf-tile[data-tone='team'] { background: var(--nf-team-bg); color: var(--nf-team-fg); }
#notification-panel .nf-tile[data-tone='creative'] { background: var(--nf-creative-bg); color: var(--nf-creative-fg); }
#notification-panel .nf-tile[data-tone='alert'] { background: var(--nf-alert-bg); color: var(--nf-alert-fg); }
</style>
