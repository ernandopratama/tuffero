<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import LineChart from '../../components/dashboard/LineChart.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import { toast } from '../../composables/useToast';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';

// Sistem dan Server (D-213), hanya Super Admin (settings.manage). Pemakaian server dicatat `server:metrics` dari /proc di VPS
// tanpa SSH; halaman ini hanya membaca /admin/server-metrics (tiap 5 detik untuk 30 menit) dan /admin/system-health.
const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';
const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const RANGES = [
    { value: '30m', label: '30 menit' },
    { value: '24h', label: '24 jam' },
    { value: '7d', label: '7 hari' },
    { value: '30d', label: '30 hari' },
];
const STATUS = {
    ok: { text: 'Siap', chip: 'bg-success-surface text-success' },
    warn: { text: 'Periksa', chip: 'bg-accent-tint-20 text-primary' },
    bad: { text: 'Bermasalah', chip: 'bg-error-surface text-on-error-surface' },
};

const range = ref('30m');
const server = ref(null);
const loading = ref(true);
const loadError = ref('');
let timer = null;

const live = computed(() => server.value?.live ?? null);
const info = computed(() => server.value?.info ?? {});
const cores = computed(() => live.value?.cores ?? 1);
const loadMax = computed(() => {
    const top = Math.max(cores.value, ...(server.value?.series ?? []).map((p) => Math.max(p.load1 ?? 0, p.load5 ?? 0, p.load15 ?? 0)));
    return Math.ceil((top * 1.2) / 0.4) * 0.4; // kelipatan 0,4 supaya garis bantu jatuh di 0,1 yang rapi
});

const bytes = (n) => {
    if (n === null || n === undefined) return '-';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    let v = n;
    while (v >= 1024 && i < units.length - 1) { v /= 1024; i += 1; }
    return `${v.toLocaleString('id-ID', { maximumFractionDigits: i > 2 ? 1 : 0 })} ${units[i]}`;
};
const pct = (v) => (v === null || v === undefined ? '-' : `${Number(v).toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`);
const uptime = (s) => {
    if (!s) return '-';
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    return d ? `${d} hari ${h} jam` : `${h} jam ${Math.floor((s % 3600) / 60)} menit`;
};
const tone = (v) => (v >= 90 ? 'bad' : v >= 80 ? 'warn' : 'ok');
// Warna cincin persen: emas biasa, warna status hanya bila Periksa/Bermasalah (selalu bersama lencana bertulisan).
const RING = { ok: 'text-accent', warn: 'text-warning', bad: 'text-error' };

const tiles = computed(() => [
    { label: 'CPU', value: pct(live.value?.cpu), ring: live.value?.cpu, hint: `${cores.value} inti`, status: live.value ? tone(live.value.cpu) : null },
    { label: 'Memori', value: pct(live.value?.memory), ring: live.value?.memory, hint: `dari ${bytes(live.value?.memory_total)}`, status: live.value ? tone(live.value.memory) : null },
    { label: 'Disk', value: pct(live.value?.disk), ring: live.value?.disk, hint: `dari ${bytes(live.value?.disk_total)}`, status: live.value?.disk != null ? tone(live.value.disk) : null },
    { label: 'Load 1 menit', value: live.value ? live.value.load1.toLocaleString('id-ID') : '-', icon: 'chart', hint: live.value ? `5 mnt ${live.value.load5.toLocaleString('id-ID')} · 15 mnt ${live.value.load15.toLocaleString('id-ID')}` : '', status: null },
    { label: 'Pengunjung online', value: (info.value.online_visitors ?? 0).toLocaleString('id-ID'), icon: 'users', hint: '5 menit terakhir', status: null },
    { label: 'Server menyala', value: uptime(live.value?.uptime), icon: 'clock', hint: live.value?.swap != null ? `Swap ${pct(live.value.swap)}` : 'Tanpa swap', status: null },
]);

async function loadServer(silent = false) {
    if (!silent) loading.value = true;
    try {
        const { data } = await api.get('/admin/server-metrics', { params: { range: range.value } });
        server.value = data.data;
        loadError.value = '';
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

// 30 menit dibaca ulang tiap 5 detik (tampilan langsung); rentang panjang tiap menit. Berhenti saat tab tersembunyi.
function schedule() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        if (!document.hidden) await loadServer(true);
        schedule();
    }, range.value === '30m' ? 5000 : 60000);
}
watch(range, () => { loadServer(); schedule(); });

const checks = ref([]);
const checkedAt = ref('');
const healthError = ref('');
const healthBusy = ref(false);

async function loadHealth(manual = false) {
    healthBusy.value = true;
    healthError.value = '';
    try {
        const { data } = await api.get('/admin/system-health');
        checks.value = data.data.checks;
        checkedAt.value = data.data.generated_at;
        if (manual === true) {
            const bad = checks.value.filter((c) => c.status === 'bad').length;
            const warn = checks.value.filter((c) => c.status === 'warn').length;
            if (bad) toast.error(`Pemeriksaan selesai: ${bad} bermasalah${warn ? `, ${warn} perlu dicek` : ''}.`);
            else if (warn) toast.info(`Pemeriksaan selesai: ${warn} perlu dicek.`);
            else toast.success('Pemeriksaan selesai. Semua siap.');
        }
    } catch (e) {
        healthError.value = apiError(e).message;
        if (manual === true) toast.error(healthError.value);
    } finally {
        healthBusy.value = false;
    }
}

// Menandai galat log yang ada sekarang sebagai sudah ditangani. Berkas log tidak diubah; hanya galat baru yang dihitung lagi.
async function acknowledgeLog() {
    healthBusy.value = true;
    try {
        await api.post('/admin/system-health/log-ack', null, { toast: 'Galat log ditandai sudah ditangani.' });
    } catch (e) {
        healthError.value = apiError(e).message;
        toast.error(healthError.value);
    }
    await loadHealth();
}

onMounted(() => {
    loadServer();
    loadHealth();
    schedule();
});
onUnmounted(() => clearTimeout(timer));
</script>

<template>
  <PageHeader title="Sistem dan Server" description="Pemakaian server dibaca langsung di VPS tanpa SSH, disimpan 30 hari. Peringatan Bermasalah dikirim lewat email dan lonceng ke Super Admin." />

  <section :class="`mt-space-lg ${card}`" aria-labelledby="title-server">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="min-w-0">
        <h2 id="title-server" class="font-heading text-headline-sm">Server</h2>
        <p v-if="live" role="status" class="flex items-center gap-1.5 text-body-sm text-secondary">
          <i class="size-2 animate-pulse-soft rounded-full bg-success" aria-hidden="true"></i>Langsung, sampel {{ formatDate(new Date(live.at * 1000).toISOString()) }}
        </p>
      </div>
      <label class="relative block w-full sm:w-48">
        <span class="sr-only">Rentang grafik</span>
        <span class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-secondary"><AdminIcon name="clock" :size="16" /></span>
        <select v-model="range" class="h-10 w-full cursor-pointer appearance-none rounded-full border border-primary bg-surface pl-9 pr-9 text-body-sm text-primary pointer-coarse:h-11 focus:outline-2 focus:outline-offset-1 focus:outline-primary">
          <option v-for="o in RANGES" :key="o.value" :value="o.value">{{ o.label }} terakhir</option>
        </select>
        <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-secondary"><AdminIcon name="chevron-down" :size="16" /></span>
      </label>
    </div>

    <div v-if="loading && !server" role="status" aria-label="Memuat pemakaian server" class="mt-space-md grid grid-cols-2 gap-3 md:grid-cols-3">
      <div v-for="n in 6" :key="n" class="h-24 animate-pulse-soft rounded-2xl bg-secondary-tint-12"></div>
    </div>

    <div v-else-if="loadError && !server" role="alert" class="mt-space-md flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
      <AdminIcon name="alert" />
      <span class="min-w-0 flex-1">{{ loadError }}</span>
      <button type="button" :class="`min-h-11 rounded-full border border-on-error-surface px-4 text-label-md hover:bg-error/10 ${press}`" @click="loadServer()">Coba lagi</button>
    </div>

    <template v-else>
      <p v-if="loadError" role="alert" class="mt-space-sm flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />Gagal memperbarui: {{ loadError }}. Angka di bawah dari pembacaan terakhir.</p>

      <p v-if="!server.available" role="note" class="mt-space-md flex items-start gap-2 rounded-2xl bg-accent-tint-15 p-4 text-body-sm">
        <AdminIcon name="alert" :size="16" class="mt-0.5 shrink-0" />
        <span>Data server tidak tersedia di lingkungan ini. Pemakaian CPU, memori, dan disk hanya tercatat di VPS produksi, lewat perintah terjadwal <code>server:metrics</code> yang membaca /proc. Staging shared hosting dan komputer lokal tidak mendukungnya. Bila ini VPS produksi, pastikan penjadwal berjalan.</span>
      </p>

      <ul class="mt-space-md grid grid-cols-2 gap-3 md:grid-cols-3">
        <li v-for="tile in tiles" :key="tile.label" class="flex min-w-0 items-center gap-3 rounded-2xl border border-border bg-background/40 p-3 max-sm:flex-col max-sm:items-start max-sm:gap-2">
          <svg v-if="'ring' in tile" viewBox="0 0 36 36" class="size-12 shrink-0 -rotate-90 max-sm:size-10" aria-hidden="true">
            <circle cx="18" cy="18" r="15.5" fill="none" stroke="currentColor" stroke-width="3.5" class="text-border" />
            <circle cx="18" cy="18" r="15.5" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" pathLength="100" :stroke-dasharray="`${Math.max(0, Math.min(100, tile.ring ?? 0))} 100`" class="transition-[stroke-dasharray] duration-700 ease-out" :class="RING[tile.status ?? 'ok']" />
          </svg>
          <span v-else class="grid size-12 shrink-0 place-items-center rounded-full bg-accent-tint-15 max-sm:size-10" aria-hidden="true"><AdminIcon :name="tile.icon" :size="18" /></span>
          <div class="min-w-0">
            <p class="text-label-md text-secondary">{{ tile.label }}</p>
            <p class="font-heading text-headline-sm leading-tight">{{ tile.value }}</p>
            <p class="text-label-sm text-secondary">{{ tile.hint }}</p>
            <span v-if="tile.status && tile.status !== 'ok'" class="mt-1 inline-block rounded-full px-2 py-0.5 text-label-sm" :class="STATUS[tile.status].chip">{{ STATUS[tile.status].text }}</span>
          </div>
        </li>
      </ul>

      <div v-if="server.available || server.series.length" class="mt-space-md grid grid-cols-1 gap-space-md lg:grid-cols-2">
        <LineChart title="CPU" :note="`${cores} inti`" :points="server.series" :lines="[{ key: 'cpu', label: 'CPU', tone: 'accent' }]" :range="range" />
        <LineChart title="Memori" :note="bytes(live?.memory_total)" :points="server.series" :lines="[{ key: 'memory', label: 'Memori', tone: 'info' }]" :range="range" />
        <LineChart title="Disk" :note="bytes(live?.disk_total)" :points="server.series" :lines="[{ key: 'disk', label: 'Disk', tone: 'accent' }]" :range="range" />
        <LineChart
          title="Load average"
          :note="`${cores} inti`"
          :points="server.series"
          :lines="[{ key: 'load1', label: '1 menit', tone: 'accent' }, { key: 'load5', label: '5 menit', tone: 'info', dash: '5 4', area: false }, { key: 'load15', label: '15 menit', tone: 'secondary', dash: '1 4', area: false }]"
          :max="loadMax"
          unit=""
          :range="range"
        />
      </div>

      <dl class="mt-space-md grid grid-cols-1 gap-x-space-lg gap-y-2 border-t border-border pt-space-md text-body-sm sm:grid-cols-2 lg:grid-cols-3">
        <div class="flex justify-between gap-3"><dt class="text-secondary">PHP</dt><dd>{{ info.php }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-secondary">Laravel</dt><dd>{{ info.laravel }}</dd></div>
        <div class="flex min-w-0 justify-between gap-3"><dt class="shrink-0 text-secondary">Database</dt><dd class="truncate">{{ info.database }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-secondary">Ukuran database</dt><dd>{{ bytes(info.database_size) }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-secondary">Berkas unggahan (storage/app)</dt><dd>{{ bytes(info.storage?.app) }}</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-secondary">Log (storage/logs)</dt><dd>{{ bytes(info.storage?.logs) }}</dd></div>
      </dl>
    </template>
  </section>

  <section :class="`mt-space-lg ${card}`" aria-labelledby="title-system">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="min-w-0">
        <h2 id="title-system" class="font-heading text-headline-sm">Kesehatan sistem</h2>
        <p class="text-body-sm text-secondary">Database, cache, penyimpanan, disk, CPU, memori, konfigurasi, penjadwal, antrean, backup, dan galat. Semua dicek di server ini.</p>
      </div>
      <button type="button" :disabled="healthBusy" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="loadHealth(true)">
        <AdminIcon name="check" :size="16" />{{ healthBusy ? 'Memeriksa...' : 'Periksa ulang' }}
      </button>
    </div>

    <p v-if="healthError" role="alert" class="mt-space-sm flex flex-wrap items-center gap-2 text-body-sm text-error">
      <AdminIcon name="alert" :size="14" />{{ healthError }}
      <button v-if="!checks.length" type="button" :class="`min-h-11 rounded-full border border-border px-4 text-label-md text-primary hover:bg-accent-tint-15 ${press}`" @click="loadHealth(true)">Coba lagi</button>
    </p>

    <div v-if="healthBusy && !checks.length" role="status" aria-label="Memuat kesehatan sistem" class="mt-space-md space-y-2">
      <div v-for="n in 5" :key="n" class="h-10 animate-pulse-soft rounded-2xl bg-secondary-tint-12"></div>
    </div>
    <ul v-else class="mt-space-md divide-y divide-border border-t border-border">
      <li v-for="check in checks" :key="check.key" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-space-sm">
        <span class="w-36 shrink-0 text-label-md">{{ check.label }}</span>
        <span class="shrink-0 rounded-full px-2.5 py-1 text-label-md" :class="STATUS[check.status].chip">{{ STATUS[check.status].text }}</span>
        <span class="min-w-0 flex-1 basis-60 text-body-sm text-secondary">{{ check.detail }}</span>
        <button v-if="check.key === 'log_errors' && check.status !== 'ok'" type="button" :disabled="healthBusy" :class="`shrink-0 rounded-full border border-border px-3 py-1 pointer-coarse:min-h-11 text-label-md hover:bg-accent-tint-15 ${press}`" @click="acknowledgeLog">Tandai sudah ditangani</button>
      </li>
    </ul>
    <p v-if="checkedAt" class="mt-space-sm text-label-sm text-secondary">Diperiksa {{ formatDate(checkedAt) }}</p>
  </section>
</template>
