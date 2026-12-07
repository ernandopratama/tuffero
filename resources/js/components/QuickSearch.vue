<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { CANCELLATION_STATUS, ORDER_STATUS, ORDER_STATUS_TONE, REFUND_STATUS, REFUND_STATUS_TONE, TONE_CLASS } from '../utils/orderLabels';
import { useAuthStore } from '../stores/auth';
import AdminIcon from './AdminIcon.vue';

// Pencarian cepat CS sebagai command palette: satu kolom untuk nomor, nama, email, HP, atau resi. Hasil hanya nomor, nama,
// dan status; memilih hasil membuka halaman daftar yang sudah terfilter (?cari=). Dibuka lewat tombol, Ctrl/Cmd + K, atau "/".
// Tanpa animasi buka/tutup: palette dipakai berkali-kali sehari, jadi harus terasa instan.
const auth = useAuthStore();
const router = useRouter();
const dialog = ref(null);
const input = ref(null);
const list = ref(null);
const query = ref('');
const groups = ref([]);
const loading = ref(false);
const error = ref('');
const searched = ref(false);
const scope = ref('all');
const active = ref(0);
let timer = null;
let seq = 0;

const KINDS = {
    orders: { icon: 'box', labels: ORDER_STATUS, tones: ORDER_STATUS_TONE },
    refunds: { icon: 'wallet', labels: REFUND_STATUS, tones: REFUND_STATUS_TONE },
    cancellations: { icon: 'undo', labels: CANCELLATION_STATUS, tones: { submitted: 'warn', validated: 'info', approved: 'ok', rejected: 'bad', refunded: 'neutral' } },
};
const HINTS = [
    { icon: 'receipt', text: 'Nomor pesanan, refund, atau pembatalan' },
    { icon: 'user', text: 'Nama atau email pelanggan' },
    { icon: 'chat', text: 'Nomor HP, boleh 08 atau 62' },
    { icon: 'truck', text: 'Nomor resi pengiriman' },
];

const text = computed(() => query.value.trim());
const tooShort = computed(() => text.value.length > 0 && text.value.length < 3);
const total = computed(() => groups.value.reduce((sum, group) => sum + group.rows.length, 0));
const shown = computed(() => (scope.value === 'all' ? groups.value : groups.value.filter((group) => group.key === scope.value)));
// Daftar datar untuk navigasi panah; indeks sama dengan urutan tampil.
const flat = computed(() => shown.value.flatMap((group) => group.rows.map((row) => ({ group, row }))));
const optionId = (index) => `qs-option-${index}`;
const indexOf = (group, row) => flat.value.findIndex((item) => item.row === row && item.group === group);

const statusLabel = (group, status) => KINDS[group.key]?.labels[status] ?? status;
const statusTone = (group, status) => TONE_CLASS[KINDS[group.key]?.tones[status] ?? 'neutral'];

// Bagian teks yang cocok dengan kata kunci ditebalkan; dipecah jadi potongan supaya tetap aman tanpa v-html.
function parts(value) {
    const source = String(value ?? '');
    const needle = text.value.toLowerCase();
    const at = needle ? source.toLowerCase().indexOf(needle) : -1;
    if (at < 0) return [{ text: source, hit: false }];
    return [
        { text: source.slice(0, at), hit: false },
        { text: source.slice(at, at + needle.length), hit: true },
        { text: source.slice(at + needle.length), hit: false },
    ].filter((part) => part.text);
}

// Riwayat "Terakhir dibuka" per akun di perangkat ini. Hanya nomor dokumen, bukan kata kunci, supaya nama dan HP
// pelanggan tidak tersimpan di browser.
const recentKey = computed(() => `tf-quick-search:${auth.user?.id ?? 'anon'}`);
const recent = ref([]);
const loadRecent = () => {
    try {
        recent.value = JSON.parse(localStorage.getItem(recentKey.value) || '[]').slice(0, 5);
    } catch {
        recent.value = [];
    }
};
const saveRecent = (items) => {
    recent.value = items.slice(0, 5);
    try {
        localStorage.setItem(recentKey.value, JSON.stringify(recent.value));
    } catch {
        // penyimpanan penuh atau diblokir: riwayat cukup hilang
    }
};
const allowedRecent = computed(() => recent.value.filter((item) => KINDS[item.key]));

function open() {
    query.value = '';
    groups.value = [];
    error.value = '';
    searched.value = false;
    scope.value = 'all';
    active.value = 0;
    loadRecent();
    dialog.value.showModal();
    nextTick(() => input.value?.focus());
}

const close = () => dialog.value?.close();

watch(query, () => {
    clearTimeout(timer);
    error.value = '';
    if (text.value.length < 3) {
        seq++;
        groups.value = [];
        searched.value = false;
        loading.value = false;
        return;
    }
    loading.value = true;
    timer = setTimeout(() => run(text.value), 250);
});

watch([shown, scope], () => { active.value = 0; });

async function run(value) {
    const mine = ++seq;
    loading.value = true;
    try {
        const { data } = await api.get('/admin/quick-search', { params: { q: value } });
        if (mine !== seq) return; // jawaban lama dari ketikan sebelumnya dibuang
        groups.value = data.data.groups;
        searched.value = true;
        if (scope.value !== 'all' && !groups.value.some((group) => group.key === scope.value)) scope.value = 'all';
    } catch (e) {
        if (mine === seq) error.value = apiError(e).message;
    } finally {
        if (mine === seq) loading.value = false;
    }
}

function go(group, row) {
    saveRecent([{ key: group.key, label: group.label, route: group.route, title: row.title, search: row.search }, ...recent.value.filter((item) => item.search !== row.search)]);
    close();
    router.push({ name: group.route, query: { cari: row.search } });
}

function openRecent(item) {
    close();
    router.push({ name: item.route, query: { cari: item.search } });
}

function seeAll(group) {
    close();
    router.push({ name: group.route, query: { cari: text.value } });
}

function move(step) {
    if (!flat.value.length) return;
    active.value = (active.value + step + flat.value.length) % flat.value.length;
    nextTick(() => document.getElementById(optionId(active.value))?.scrollIntoView({ block: 'nearest' }));
}

function onInputKeydown(e) {
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        move(1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        move(-1);
    } else if (e.key === 'Enter' && flat.value[active.value]) {
        e.preventDefault();
        go(flat.value[active.value].group, flat.value[active.value].row);
    }
}

// Ctrl/Cmd + K membuka atau menutup palette dari mana saja; "/" membuka bila sedang tidak mengetik di kolom lain.
function onGlobalKeydown(e) {
    if (!auth.can('search.quick')) return;
    const typing = e.target instanceof HTMLElement && (e.target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName));
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        if (dialog.value?.open) close();
        else if (!document.querySelector('dialog[open]')) open();
    } else if (e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey && !document.querySelector('dialog[open]')) {
        e.preventDefault();
        open();
    }
}

// Klik latar menutup, tapi hanya bila tombol mouse juga ditekan di latar (seleksi teks yang keluar dialog tidak menutup).
let downOnBackdrop = false;
const onDown = (e) => { downOnBackdrop = e.target === dialog.value; };
const onBackdrop = (e) => { if (e.target === dialog.value && downOnBackdrop) close(); };

const mac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
const modKey = mac ? '⌘' : 'Ctrl';

onMounted(() => document.addEventListener('keydown', onGlobalKeydown));
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onGlobalKeydown);
    clearTimeout(timer);
});

const press = 'transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]';
const kbd = 'inline-flex h-6 min-w-6 items-center justify-center rounded-md border border-border bg-surface px-1.5 font-sans text-label-sm text-secondary shadow-[0_1px_0_0_var(--color-border)]';
</script>

<template>
  <template v-if="auth.can('search.quick')">
    <button
      type="button"
      :class="`flex size-10 shrink-0 items-center justify-center rounded-full text-secondary hover:bg-accent-tint-15 hover:text-primary ${press}`"
      aria-label="Pencarian cepat"
      aria-keyshortcuts="Control+K Meta+K /"
      :title="`Pencarian cepat (${modKey} K)`"
      @click="open"
    >
      <AdminIcon name="search" />
    </button>

    <dialog
      ref="dialog"
      aria-label="Pencarian cepat"
      class="mx-auto mb-auto mt-2 w-[calc(100%-1rem)] max-w-2xl overflow-hidden rounded-3xl border border-border bg-surface p-0 text-primary shadow-float backdrop:bg-primary/40 backdrop:backdrop-blur-[2px] sm:mt-[12vh] sm:w-[calc(100%-2rem)]"
      @mousedown="onDown"
      @click="onBackdrop"
    >
      <!-- Batas tinggi di bawah max-height bawaan dialog (100% - 2em), supaya kaki tidak terpotong di HP. -->
      <div class="flex max-h-[calc(100dvh-3rem)] flex-col sm:max-h-[76vh]">
        <!-- Kolom cari: elemen utama palette, besar dan tanpa label terpisah -->
        <div class="flex shrink-0 items-center gap-3 border-b border-border bg-background px-3 sm:px-4">
          <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-primary text-accent shadow-[inset_0_-2px_0_0_rgb(0_0_0/0.25)]" aria-hidden="true">
            <span v-if="loading" class="size-4 animate-spin rounded-full border-2 border-accent/30 border-t-accent-hover"></span>
            <AdminIcon v-else name="search" :size="18" />
          </span>
          <input
            ref="input"
            v-model="query"
            type="text"
            role="combobox"
            maxlength="60"
            autocomplete="off"
            spellcheck="false"
            enterkeyhint="search"
            aria-label="Cari pesanan, refund, atau pembatalan"
            aria-autocomplete="list"
            :aria-expanded="flat.length > 0"
            aria-controls="qs-list"
            :aria-activedescendant="flat.length ? optionId(active) : undefined"
            placeholder="Cari nomor, nama, HP, atau resi"
            class="h-16 min-w-0 flex-1 bg-transparent text-body-lg outline-none placeholder:text-secondary/75"
            @keydown="onInputKeydown"
          >
          <button v-if="query" type="button" :class="`grid size-8 pointer-coarse:size-11 shrink-0 place-items-center rounded-full text-secondary hover:bg-accent-tint-15 hover:text-primary ${press}`" aria-label="Kosongkan pencarian" @click="query = ''; input.focus()">
            <AdminIcon name="x" :size="16" />
          </button>
          <button type="button" :class="`shrink-0 max-sm:hidden ${kbd} hover:text-primary`" aria-label="Tutup" @click="close">Esc</button>
          <button type="button" :class="`min-h-11 shrink-0 rounded-full px-2 text-label-md text-secondary hover:text-primary sm:hidden ${press}`" @click="close">Batal</button>
        </div>

        <!-- Saring per jenis: hanya jenis yang ada hasilnya, jumlah di tiap pil -->
        <div v-if="groups.length > 1" class="flex shrink-0 gap-1.5 overflow-x-auto border-b border-border px-4 py-2.5 sm:px-5" role="radiogroup" aria-label="Saring jenis">
          <button
            v-for="option in [{ key: 'all', label: 'Semua', count: total }, ...groups.map((group) => ({ key: group.key, label: group.label, count: group.rows.length }))]"
            :key="option.key"
            type="button"
            role="radio"
            :aria-checked="scope === option.key"
            :class="[`inline-flex min-h-8 pointer-coarse:min-h-11 shrink-0 items-center gap-1.5 rounded-full border px-3 text-label-md ${press}`, scope === option.key ? 'border-accent bg-accent text-primary' : 'border-border text-secondary hover:border-accent hover:bg-accent-tint-12 hover:text-primary']"
            @click="scope = option.key; input.focus()"
          >
            {{ option.label }}<span class="tabular-nums opacity-70">{{ option.count }}</span>
          </button>
        </div>

        <div ref="list" class="relative min-h-0 flex-1 overflow-y-auto overscroll-contain p-2 sm:p-3">
          <!-- Galat: arah perbaikan, bukan permintaan maaf -->
          <div v-if="error" role="alert" class="m-2 flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">
            <AdminIcon name="alert" :size="16" class="shrink-0" />
            <span class="min-w-0 flex-1">{{ error }}</span>
            <button type="button" :class="`min-h-9 rounded-full border border-current px-3 text-label-md ${press}`" @click="run(text)">Coba lagi</button>
          </div>

          <!-- Hasil -->
          <div v-else-if="flat.length" id="qs-list" role="listbox" aria-label="Hasil pencarian" :class="loading && 'opacity-60 transition-opacity duration-150'">
            <section v-for="group in shown" :key="group.key" role="group" :aria-labelledby="`qs-group-${group.key}`" class="mb-2 last:mb-0">
              <header class="flex items-center gap-2 px-3 pb-1 pt-2">
                <h3 :id="`qs-group-${group.key}`" class="flex items-center gap-1.5 text-label-md text-secondary">{{ group.label }} <span class="rounded-full bg-accent-tint-15 px-1.5 text-label-sm tabular-nums">{{ group.rows.length }}</span></h3>
                <button type="button" class="ml-auto inline-flex min-h-8 pointer-coarse:min-h-11 items-center gap-1 rounded-full px-2.5 text-label-sm text-secondary hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary" @click="seeAll(group)">
                  Lihat semua di {{ group.label }}<AdminIcon name="chevron-right" :size="14" />
                </button>
              </header>
              <div
                v-for="row in group.rows"
                :id="optionId(indexOf(group, row))"
                :key="row.id"
                role="option"
                :aria-selected="active === indexOf(group, row)"
                class="flex cursor-pointer items-center gap-3 rounded-2xl px-3 py-2.5 pointer-coarse:py-3"
                :class="active === indexOf(group, row) ? 'bg-accent-tint-15 shadow-[inset_3px_0_0_0_var(--color-accent)]' : ''"
                @mousemove="active = indexOf(group, row)"
                @click="go(group, row)"
              >
                <span class="grid size-9 shrink-0 place-items-center rounded-xl" :class="active === indexOf(group, row) ? 'bg-primary text-accent' : 'bg-accent-tint-15 text-secondary'" aria-hidden="true">
                  <AdminIcon :name="KINDS[group.key]?.icon ?? 'document'" :size="16" />
                </span>
                <span class="min-w-0 flex-1">
                  <span class="block truncate text-label-md tabular-nums"><template v-for="(part, i) in parts(row.title)" :key="i"><mark v-if="part.hit" class="rounded-sm bg-accent-tint-20 text-inherit shadow-[inset_0_-2px_0_0_var(--color-accent)]">{{ part.text }}</mark><template v-else>{{ part.text }}</template></template></span>
                  <span class="block truncate text-body-sm text-secondary"><template v-for="(part, i) in parts(row.subtitle)" :key="i"><mark v-if="part.hit" class="rounded-sm bg-accent-tint-20 text-primary shadow-[inset_0_-2px_0_0_var(--color-accent)]">{{ part.text }}</mark><template v-else>{{ part.text }}</template></template></span>
                </span>
                <span class="shrink-0 rounded-full px-2.5 py-1 text-label-sm max-sm:max-w-[40%] max-sm:truncate" :class="statusTone(group, row.status)">{{ statusLabel(group, row.status) }}</span>
                <AdminIcon name="arrow-right" :size="16" class="shrink-0 text-secondary max-sm:hidden" :class="active === indexOf(group, row) ? 'opacity-100' : 'opacity-0'" aria-hidden="true" />
              </div>
            </section>
          </div>

          <!-- Tidak ada hasil: arahkan ke cara lain -->
          <div v-else-if="searched && !loading" role="status" class="px-4 py-10 text-center">
            <span class="mx-auto grid size-12 place-items-center rounded-full bg-accent-tint-15 text-secondary" aria-hidden="true"><AdminIcon name="search" :size="20" /></span>
            <p class="mt-3 text-label-md">Tidak ada yang cocok dengan “{{ text }}”</p>
            <p class="mx-auto mt-1 max-w-sm text-body-sm text-secondary">Periksa ejaan, atau cari dengan nomor HP, email, atau nomor resi pelanggan.</p>
          </div>

          <!-- Belum mengetik: riwayat dan contoh yang bisa dicari -->
          <div v-else-if="!text || tooShort">
            <p v-if="tooShort" role="status" class="px-3 pb-2 pt-1 text-body-sm text-secondary">Ketik {{ 3 - text.length }} karakter lagi.</p>
            <section v-if="allowedRecent.length && !tooShort" aria-labelledby="qs-recent" class="mb-3">
              <header class="flex items-center px-3 pb-1 pt-2">
                <h3 id="qs-recent" class="text-label-md text-secondary">Terakhir dibuka</h3>
                <button type="button" class="ml-auto min-h-8 pointer-coarse:min-h-11 rounded-full px-2.5 text-label-sm text-secondary hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary" @click="saveRecent([])">Hapus riwayat</button>
              </header>
              <ul>
                <li v-for="item in allowedRecent" :key="item.search">
                  <button type="button" class="flex w-full items-center gap-3 rounded-2xl px-3 py-2 text-left hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary pointer-coarse:py-3" @click="openRecent(item)">
                    <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-accent-tint-12 text-secondary" aria-hidden="true"><AdminIcon name="clock" :size="14" /></span>
                    <span class="min-w-0 flex-1 truncate text-label-md tabular-nums">{{ item.title }}</span>
                    <span class="shrink-0 text-body-sm text-secondary">{{ item.label }}</span>
                  </button>
                </li>
              </ul>
            </section>
            <section v-if="!tooShort" aria-labelledby="qs-hints">
              <h3 id="qs-hints" class="px-3 pb-1 pt-2 text-label-md text-secondary">Bisa dicari</h3>
              <ul class="grid gap-2 px-1 sm:grid-cols-2">
                <li v-for="hint in HINTS" :key="hint.text" class="flex items-center gap-3 rounded-2xl border border-border bg-background px-3 py-2 text-body-sm">
                  <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-primary text-accent" aria-hidden="true"><AdminIcon :name="hint.icon" :size="14" /></span>
                  {{ hint.text }}
                </li>
              </ul>
            </section>
          </div>
        </div>

        <!-- Kaki: pintasan papan ketik (desktop) dan catatan privasi -->
        <footer class="flex shrink-0 items-center gap-4 border-t border-border bg-background px-4 py-2.5 text-body-sm text-secondary max-sm:pb-[calc(0.625rem+env(safe-area-inset-bottom))] sm:px-5">
          <span class="flex items-center gap-1.5 max-sm:hidden"><kbd :class="kbd">↑</kbd><kbd :class="kbd">↓</kbd>pilih</span>
          <span class="flex items-center gap-1.5 max-sm:hidden"><kbd :class="kbd">↵</kbd>buka</span>
          <span class="flex items-center gap-1.5 max-sm:hidden"><kbd :class="kbd">{{ modKey }}</kbd><kbd :class="kbd">K</kbd>buka/tutup</span>
          <span class="ml-auto flex items-center gap-1.5 text-label-sm"><AdminIcon name="shield" :size="14" class="text-accent" />Email dan HP tidak ditampilkan</span>
        </footer>
      </div>
    </dialog>
  </template>
</template>
