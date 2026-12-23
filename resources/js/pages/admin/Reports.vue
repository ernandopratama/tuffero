<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../../stores/auth';
import AdminIcon from '../../components/AdminIcon.vue';
import MetricsCard from '../../components/dashboard/MetricsCard.vue';
import ReportAiBox from '../../components/dashboard/ReportAiBox.vue';
import RankChange from '../../components/dashboard/RankChange.vue';
import DownloadButton from '../../components/ui/DownloadButton.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';

// Laporan (reports.view_summary, reports.view). Rupiah hanya dikirim server bila akun memegang reports.view.
const rupiah = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 });
const STATUS = { live: 'Berjalan', upcoming: 'Akan datang', ended: 'Berakhir', inactive: 'Nonaktif' };
const CONTENT = { banner: 'Banner', text: 'Teks promo', video: 'Video' };

const auth = useAuthStore();
const data = ref(null);
const loading = ref(true);
const error = ref('');

// Periode tampil: tanpa parameter server memakai bulan ini sampai hari ini, per hari. Semua bagian berbasis waktu dan unduhan
// rekap mengikuti periode yang sudah diterapkan (data.period), bukan isian yang belum diterapkan.
const GROUPS = [
    { value: 'day', label: 'Per hari' },
    { value: 'week', label: 'Per minggu' },
    { value: 'month', label: 'Per bulan' },
    { value: 'year', label: 'Per tahun' },
];
const filter = ref({ from: '', to: '', group: 'day' });
const filterError = ref('');
const reloading = ref(false);
const period = computed(() => data.value?.period ?? null);
const periodParams = computed(() => (period.value ? { from: period.value.from, to: period.value.to, group: period.value.group } : {}));
const dateFmt = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
const dateText = computed(() => {
    if (!period.value) return '';
    const from = dateFmt.format(new Date(`${period.value.from}T00:00:00Z`));
    const to = dateFmt.format(new Date(`${period.value.to}T00:00:00Z`));
    return from === to ? from : `${from} – ${to}`;
});
// Satu hari tampil per jam di Ringkasan; tabel tetap satu baris per hari.
const periodText = computed(() => (period.value ? `${dateText.value}, per ${tab.value.key === 'ringkasan' ? data.value.metrics.by : period.value.name}` : ''));

async function load(params) {
    const first = !data.value;
    if (first) loading.value = true;
    else reloading.value = true;
    error.value = '';
    filterError.value = '';
    try {
        const { data: body } = await api.get('/admin/reports', { params });
        data.value = body.data;
        filter.value = { from: body.data.period.from, to: body.data.period.to, group: body.data.period.group };
    } catch (e) {
        if (first) error.value = apiError(e).message;
        else {
            const err = apiError(e);
            filterError.value = Object.values(err.fields).flat()[0] || err.message;
        }
    } finally {
        loading.value = false;
        reloading.value = false;
    }
}

const applyFilter = () => load({ ...filter.value });

// Pintasan periode (tanggal Jakarta). Satu hari ditampilkan per jam di Metrik utama.
const jakartaDay = (back = 0) => new Date(Date.now() + 7 * 3600_000 - back * 86400_000).toISOString().slice(0, 10);
const PRESETS = [
    { label: 'Hari ini', range: () => [jakartaDay(), jakartaDay()] },
    { label: 'Kemarin', range: () => [jakartaDay(1), jakartaDay(1)] },
    { label: '7 hari', range: () => [jakartaDay(6), jakartaDay()] },
    { label: '30 hari', range: () => [jakartaDay(29), jakartaDay()] },
    { label: 'Bulan ini', range: () => [`${jakartaDay().slice(0, 8)}01`, jakartaDay()] },
];
const presetOn = (preset) => {
    const [from, to] = preset.range();
    return period.value?.group === 'day' && period.value.from === from && period.value.to === to;
};
const applyPreset = (preset) => {
    const [from, to] = preset.range();
    load({ from, to, group: 'day' });
};

// Tab laporan disimpan di alamat (?tab=) supaya muat ulang dan tautan membuka tab yang sama. Tab tanpa izin tidak ditampilkan.
const route = useRoute();
const router = useRouter();
const tabs = computed(() => [
    { key: 'ringkasan', label: 'Ringkasan', period: true },
    { key: 'produk', label: 'Produk', period: true },
    { key: 'pemasaran', label: 'Pemasaran' },
    ...(data.value?.money ? [{ key: 'retur', label: 'Retur & batal', period: true }] : []),
    ...(auth.can('reports.export') ? [{ key: 'finance', label: 'Ekspor finance' }] : []),
]);
const tab = computed(() => tabs.value.find((t) => t.key === route.query.tab) ?? tabs.value[0]);
const openTab = (key) => router.replace({ query: { ...route.query, tab: key } });
async function tabKeys(event) {
    const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
    if (!step) return;
    event.preventDefault();
    const list = tabs.value;
    const next = list[(list.indexOf(tab.value) + step + list.length) % list.length];
    await openTab(next.key);
    await nextTick();
    document.getElementById(`report-tab-${next.key}`)?.focus();
}

const liveCampaigns = computed(() => data.value.campaigns.filter((c) => c.status === 'live'));

// Ekspor penjualan untuk finance (reports.export): ringkasan dulu, lalu unduh lewat axios supaya sesi dan CSRF sama dengan halaman lain.
const today = new Date().toISOString().slice(0, 10);
const exportRange = ref({ from: today.slice(0, 8) + '01', to: today });
const exportInfo = ref(null);
const exporting = ref(false);
const exportError = ref('');

async function previewExport() {
    exportError.value = '';
    exportInfo.value = null;
    try {
        exportInfo.value = (await api.get('/admin/reports/sales-export/summary', { params: exportRange.value })).data.data;
    } catch (e) {
        exportError.value = apiError(e).message;
    }
}

async function downloadExport() {
    exporting.value = true;
    exportError.value = '';
    try {
        const response = await api.get('/admin/reports/sales-export', { params: exportRange.value, responseType: 'blob' });
        saveBlob(response.data, `penjualan-finance-${exportRange.value.from}-sd-${exportRange.value.to}.xlsx`);
    } catch (e) {
        exportError.value = e.response?.data instanceof Blob ? 'Gagal mengunduh. Periksa tanggal dan coba lagi.' : apiError(e).message;
    } finally {
        exporting.value = false;
    }
}

function saveBlob(blob, name) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

// Rekap Laporan sebagai xlsx (reports.view): angka yang sama dengan tabel atau grafik di layar. Satu status per jenis.
const reportExporting = ref({});
const reportExportError = ref({});

async function downloadReport(kind, name) {
    reportExporting.value = { ...reportExporting.value, [kind]: true };
    reportExportError.value = { ...reportExportError.value, [kind]: '' };
    try {
        const p = periodParams.value;
        const response = await api.get(`/admin/reports/${kind}-export`, { params: p, responseType: 'blob' });
        saveBlob(response.data, `${name}-${p.group}-${p.from}-sd-${p.to}.xlsx`);
    } catch (e) {
        const message = e.response?.data instanceof Blob ? 'Gagal mengunduh. Coba lagi sebentar lagi.' : apiError(e).message;
        reportExportError.value = { ...reportExportError.value, [kind]: message };
    } finally {
        reportExporting.value = { ...reportExporting.value, [kind]: false };
    }
}

onMounted(() => load());

const card = 'rounded-card border border-border bg-surface p-6 shadow-card';
const th = 'px-3 py-2 text-left text-label-md font-medium text-secondary';
const td = 'px-3 py-2 text-body-sm';
// Kolom Periode tetap terlihat saat tabel rekap digulir ke samping di layar sempit.
const stickyCol = 'sticky left-0 z-[1] bg-surface';
</script>

<template>
  <PageHeader title="Laporan" description="Penjualan, voucher, kampanye, dan konten. Data pribadi pelanggan tidak ditampilkan." />

  <div v-if="loading" class="mt-space-md h-96 animate-pulse-soft rounded-card bg-secondary-tint-12" role="status" aria-label="Memuat laporan"></div>

  <div v-else-if="error" role="alert" :class="`${card} mt-space-md`">
    <h2 class="font-heading text-headline-sm">Laporan belum bisa dimuat</h2>
    <p class="mt-1 text-secondary">{{ error }}</p>
    <button type="button" class="mt-4 inline-flex h-10 items-center rounded-full bg-accent px-5 text-label-md hover:bg-accent-hover" @click="load()">Coba lagi</button>
  </div>

  <div v-else class="mt-space-md grid grid-cols-1 gap-4">
    <!-- Selalu di tengah: di HP deretan turun ke baris kedua, bukan digulir. -->
    <div class="flex flex-wrap justify-center gap-2 md:gap-3" role="tablist" aria-label="Bagian laporan" @keydown="tabKeys">
      <button
        v-for="t in tabs"
        :id="`report-tab-${t.key}`"
        :key="t.key"
        type="button"
        role="tab"
        :aria-selected="tab.key === t.key"
        aria-controls="report-panel"
        :tabindex="tab.key === t.key ? 0 : -1"
        class="min-h-11 shrink-0 cursor-pointer whitespace-nowrap rounded-full border px-4 text-label-md transition-[background-color,color,scale] duration-150 ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]"
        :class="tab.key === t.key ? 'border-accent bg-accent text-primary shadow-sm' : 'border-secondary/35 bg-surface text-secondary hover:bg-accent-tint-15 hover:text-primary'"
        @click="openTab(t.key)"
      >{{ t.label }}</button>
    </div>

    <section v-if="tab.period" :class="`${card} @container`" aria-labelledby="period-title">
      <div class="flex flex-col gap-1 @3xl:flex-row @3xl:items-baseline @3xl:justify-between @3xl:gap-6">
        <h2 id="period-title" class="font-heading text-headline-sm">Periode laporan</h2>
        <p class="text-body-sm" aria-live="polite">Menampilkan <span class="font-semibold">{{ periodText }}</span></p>
      </div>

      <!-- Dua kelompok dengan label sejajar: berdampingan bila kartu lebar, bersusun dan tetap rata bila sempit. -->
      <div class="mt-4 grid grid-cols-1 gap-4 @5xl:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] @5xl:gap-8">
        <div role="group" aria-labelledby="preset-label">
          <span id="preset-label" class="block text-label-md text-secondary">Pilihan cepat</span>
          <div class="mt-1 grid grid-cols-6 gap-2 @xl:grid-cols-5">
            <button
              v-for="(preset, i) in PRESETS"
              :key="preset.label"
              type="button"
              class="h-10 cursor-pointer whitespace-nowrap rounded-full border px-2 text-label-md transition-colors duration-[160ms] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:cursor-not-allowed disabled:opacity-60 @xl:col-span-1"
              :class="[i < 3 ? 'col-span-2' : 'col-span-3', presetOn(preset) ? 'border-primary bg-accent-tint-15' : 'border-border text-secondary hover:border-secondary hover:text-primary']"
              :aria-pressed="presetOn(preset)"
              :disabled="reloading"
              @click="applyPreset(preset)"
            >{{ preset.label }}</button>
          </div>
        </div>

        <form class="grid grid-cols-2 items-end gap-x-2 gap-y-3 @xl:grid-cols-4" @submit.prevent="applyFilter">
          <label class="col-span-2 min-w-0 text-label-md text-secondary @sm:col-span-1">Dari<input v-model="filter.from" type="date" required :max="filter.to || undefined" class="mt-1 block h-10 w-full min-w-0 rounded-full border border-border bg-surface px-3 text-body-sm" /></label>
          <label class="col-span-2 min-w-0 text-label-md text-secondary @sm:col-span-1">Sampai<input v-model="filter.to" type="date" required :min="filter.from || undefined" class="mt-1 block h-10 w-full min-w-0 rounded-full border border-border bg-surface px-3 text-body-sm" /></label>
          <label class="min-w-0 text-label-md text-secondary">Kelompok
            <select v-model="filter.group" class="mt-1 block h-10 w-full min-w-0 rounded-full border border-border bg-surface px-3 text-body-sm pr-8">
              <option v-for="g in GROUPS" :key="g.value" :value="g.value">{{ g.label }}</option>
            </select>
          </label>
          <button type="submit" class="inline-flex h-10 w-full cursor-pointer items-center justify-center rounded-full bg-primary px-5 text-label-md text-background transition-[transform,translate,scale,opacity] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-60" :disabled="reloading">{{ reloading ? 'Memuat...' : 'Terapkan' }}</button>
        </form>
      </div>

      <p v-if="filterError" role="alert" class="mt-3 text-body-sm text-error">{{ filterError }}</p>
      <p class="mt-3 text-body-sm text-secondary">Berlaku untuk tab Ringkasan, Produk, dan Retur &amp; batal, termasuk berkas unduhannya. Waktu Jakarta; paling panjang 366 hari, per hari 92 hari.</p>
    </section>

    <div id="report-panel" role="tabpanel" :aria-labelledby="`report-tab-${tab.key}`" class="grid min-w-0 grid-cols-1 gap-4 transition-opacity duration-150" :class="{ 'opacity-60': reloading && tab.period }" :aria-busy="reloading">
      <div v-if="tab.key === 'ringkasan'" class="grid grid-cols-1 items-start gap-4 xl:grid-cols-[minmax(0,1fr)_19rem]">
        <MetricsCard :metrics="data.metrics" :period-text="periodText" :updated-at="data.generated_at">
          <template v-if="data.money" #action>
            <DownloadButton label="Unduh pendapatan" :loading="reportExporting.revenue" :hint="`Pendapatan per ${period.name}, format xlsx`" @click="downloadReport('revenue', 'pendapatan')" />
          </template>
          <template v-if="reportExportError.revenue" #error>{{ reportExportError.revenue }}</template>
        </MetricsCard>

        <aside class="grid min-w-0 grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-1">
          <section :class="card" aria-labelledby="rank-title">
            <h2 id="rank-title" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="star" :size="18" />Peringkat produk</h2>
            <p class="mt-1 text-body-sm text-secondary">{{ data.money ? 'Menurut pendapatan' : 'Menurut jumlah terjual' }}, naik turun dari periode sebelumnya</p>
            <p v-if="!data.top_products.length" class="mt-3 text-body-sm text-secondary">Belum ada penjualan di periode ini.</p>
            <ol v-else class="mt-3 grid gap-2">
              <li v-for="(row, i) in data.top_products.slice(0, 5)" :key="row.name" class="flex min-h-11 items-center gap-3 rounded-xl bg-background px-3 py-2 text-body-sm">
                <span class="grid size-6 shrink-0 place-items-center rounded-full text-label-md tabular-nums" :class="i === 0 ? 'bg-accent text-primary' : 'bg-secondary-tint-12 text-secondary'">{{ i + 1 }}</span>
                <span class="min-w-0 flex-1"><span class="line-clamp-2 break-words">{{ row.name }}</span><span class="block text-secondary">{{ row.qty }} terjual</span></span>
                <RankChange :change="row.rank_change" />
              </li>
            </ol>
            <button v-if="data.top_products.length" type="button" class="mt-2 inline-flex min-h-11 items-center gap-1 text-label-md underline underline-offset-4" @click="openTab('produk')">Lihat semua produk</button>
          </section>

          <section :class="card" aria-labelledby="live-title">
            <h2 id="live-title" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="megaphone" :size="18" />Yang berlangsung</h2>
            <p v-if="!liveCampaigns.length" class="mt-3 text-body-sm text-secondary">Tidak ada kampanye yang berjalan sekarang.</p>
            <ul v-else class="mt-3 grid gap-2">
              <li v-for="row in liveCampaigns" :key="row.title + row.starts_at" class="rounded-xl bg-accent-tint-15 px-3 py-2 text-body-sm">
                <span class="break-words font-semibold">{{ row.title }}</span>
                <span v-if="row.is_flash" class="ml-2 rounded-full bg-error-surface px-2 py-0.5 text-label-md text-on-error-surface">Flash</span>
                <span class="block text-secondary">sampai {{ formatDate(row.ends_at) }}</span>
              </li>
            </ul>
            <button type="button" class="mt-2 flex min-h-11 w-full items-center justify-between gap-2 rounded-xl bg-background px-3 text-left text-body-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="openTab('pemasaran')">
              <span>Voucher aktif <span class="ml-1 rounded-full bg-secondary-tint-12 px-2 py-0.5 text-label-md">{{ data.vouchers.active }}</span></span>
              <AdminIcon name="chevron-right" :size="16" />
            </button>
          </section>
        </aside>
      </div>

      <template v-else-if="tab.key === 'produk'">
        <section :class="card" aria-labelledby="top-title">
          <h2 id="top-title" class="font-heading text-headline-sm">Produk terlaris</h2>
          <p class="mb-3 text-body-sm text-secondary">{{ periodText }}{{ data.money ? ', berdasarkan pendapatan' : ', berdasarkan jumlah' }}</p>
          <p v-if="!data.top_products.length" class="text-body-sm text-secondary">Belum ada penjualan di periode ini.</p>
          <div v-else class="relative overflow-x-auto">
            <table class="w-full">
              <thead><tr><th scope="col" :class="`${th} w-10`">#</th><th scope="col" :class="th">Produk</th><th scope="col" :class="th">Peringkat</th><th scope="col" :class="`${th} text-right`">Terjual</th><th v-if="data.money" scope="col" :class="`${th} text-right`">Pendapatan</th></tr></thead>
              <tbody>
                <tr v-for="(row, i) in data.top_products" :key="row.name" class="border-t border-border">
                  <td :class="`${td} tabular-nums text-secondary`">{{ i + 1 }}</td>
                    <td :class="td">{{ row.name }}</td>
                    <td :class="td"><RankChange :change="row.rank_change" /></td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.qty }}</td>
                  <td v-if="data.money" :class="`${td} text-right tabular-nums`">{{ rupiah.format(row.revenue) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </template>

      <template v-else-if="tab.key === 'pemasaran'">
        <section :class="card" aria-labelledby="voucher-title">
          <h2 id="voucher-title" class="font-heading text-headline-sm">Voucher</h2>
          <p class="mb-3 text-body-sm text-secondary">{{ data.vouchers.active }} aktif, {{ data.vouchers.ending_soon }} berakhir dalam 7 hari. Urut dari yang paling banyak dipakai.</p>
          <p v-if="!data.vouchers.rows.length" class="text-body-sm text-secondary">Belum ada voucher.</p>
          <div v-else class="relative overflow-x-auto">
            <table class="w-full">
              <thead><tr><th scope="col" :class="th">Kode</th><th scope="col" :class="th">Potongan</th><th scope="col" :class="`${th} text-right`">Terpakai</th><th scope="col" :class="th">Status</th><th scope="col" :class="th">Berakhir</th></tr></thead>
              <tbody>
                <tr v-for="row in data.vouchers.rows" :key="row.code" class="border-t border-border">
                  <td :class="`${td} font-medium`">{{ row.code }}</td>
                  <td :class="td">{{ row.value }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.used }}{{ row.quota ? ` / ${row.quota}` : '' }}</td>
                  <td :class="td">{{ STATUS[row.status] }}</td>
                  <td :class="td">{{ row.ends_at ? formatDate(row.ends_at) : 'Tanpa batas' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section :class="card" aria-labelledby="campaign-title">
          <h2 id="campaign-title" class="mb-3 font-heading text-headline-sm">Kampanye</h2>
          <p v-if="!data.campaigns.length" class="text-body-sm text-secondary">Belum ada kampanye.</p>
          <div v-else class="relative overflow-x-auto">
            <table class="w-full">
              <thead><tr><th scope="col" :class="th">Kampanye</th><th scope="col" :class="th">Periode</th><th scope="col" :class="th">Status</th></tr></thead>
              <tbody>
                <tr v-for="row in data.campaigns" :key="row.title + row.starts_at" class="border-t border-border">
                  <td :class="td">{{ row.title }}<span v-if="row.is_flash" class="ml-2 rounded-full bg-error-surface px-2 py-0.5 text-label-md text-on-error-surface">Flash</span></td>
                  <td :class="td">{{ formatDate(row.starts_at) }} sampai {{ formatDate(row.ends_at) }}</td>
                  <td :class="td">{{ STATUS[row.status] }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section :class="card" aria-labelledby="content-title">
          <h2 id="content-title" class="font-heading text-headline-sm">Konten promo</h2>
          <p class="mb-3 text-body-sm text-secondary">Tayang dan draf menurut jenis</p>
          <p v-if="!data.contents.length" class="text-body-sm text-secondary">Belum ada konten.</p>
          <table v-else class="w-full">
            <thead><tr><th scope="col" :class="th">Jenis</th><th scope="col" :class="`${th} text-right`">Tayang</th><th scope="col" :class="`${th} text-right`">Draf</th></tr></thead>
            <tbody>
              <tr v-for="row in data.contents" :key="row.type" class="border-t border-border">
                <td :class="td">{{ CONTENT[row.type] || row.type }}</td>
                <td :class="`${td} text-right tabular-nums`">{{ row.published }}</td>
                <td :class="`${td} text-right tabular-nums`">{{ row.draft }}</td>
              </tr>
            </tbody>
          </table>
        </section>
      </template>

      <template v-else-if="tab.key === 'retur'">
        <section v-if="data.returns" :class="card" aria-labelledby="returns-title">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="returns-title" class="font-heading text-headline-sm">Rekap retur</h2>
            <DownloadButton :loading="reportExporting.returns" :hint="`${data.returns.length} ${period.name}, format xlsx`" @click="downloadReport('returns', 'rekap-retur')" />
          </div>
          <p v-if="reportExportError.returns" role="alert" class="mt-2 text-body-sm text-error">{{ reportExportError.returns }}</p>
          <p class="mb-3 text-body-sm text-secondary">Pengajuan dihitung di periode diajukan; dana dihitung di periode dikembalikan (sama dengan Dana dikembalikan di tab Ringkasan). Retur = produk utuh, klaim = barang bermasalah.</p>
          <div class="relative overflow-x-auto">
            <table class="w-full">
              <thead><tr><th scope="col" :class="`${th} ${stickyCol}`">Periode</th><th scope="col" :class="`${th} text-right`">Pengajuan</th><th scope="col" :class="`${th} text-right`">Retur</th><th scope="col" :class="`${th} text-right`">Klaim</th><th scope="col" :class="`${th} text-right`">Ditolak</th><th scope="col" :class="`${th} text-right`">Kirim ulang</th><th scope="col" :class="`${th} text-right`">Voucher</th><th scope="col" :class="`${th} text-right`">Refund</th><th scope="col" :class="`${th} text-right`">Dana retur</th><th scope="col" :class="`${th} text-right`">Dana klaim</th><th scope="col" :class="`${th} text-right`">Total dana</th></tr></thead>
              <tbody>
                <tr v-for="row in data.returns" :key="row.label" class="border-t border-border">
                  <th scope="row" :class="`${td} ${stickyCol} whitespace-nowrap text-left font-medium`">{{ row.label }}</th>
                  <td :class="`${td} text-right tabular-nums`">{{ row.submitted }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.returns }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.claims }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.rejected }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.resend }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.voucher }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.refunded_count }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ rupiah.format(row.refunded_return) }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ rupiah.format(row.refunded_claim) }}</td>
                  <td :class="`${td} text-right font-medium tabular-nums`">{{ rupiah.format(row.refunded_total) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section v-if="data.cancellations" :class="card" aria-labelledby="cancel-title">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="cancel-title" class="font-heading text-headline-sm">Pesanan dibatalkan</h2>
            <DownloadButton :loading="reportExporting.cancellations" :hint="`${data.cancellations.rows.length} ${period.name}, format xlsx`" @click="downloadReport('cancellations', 'pesanan-dibatalkan')" />
          </div>
          <p v-if="reportExportError.cancellations" role="alert" class="mt-2 text-body-sm text-error">{{ reportExportError.cancellations }}</p>
          <p class="mb-3 text-body-sm text-secondary">Data tersendiri, dihitung di periode pembatalan. Jumlah menunggu dana di bawah tidak terikat periode. Pesanan batal tidak masuk Pendapatan kotor maupun bersih, dan dananya tidak dihitung di Dana dikembalikan di tab Ringkasan. {{ data.cancellations.pending.count }} pesanan ({{ rupiah.format(data.cancellations.pending.value) }}) menunggu dana dikembalikan.</p>
          <div class="relative overflow-x-auto">
            <table class="w-full">
              <thead><tr><th scope="col" :class="`${th} ${stickyCol}`">Periode</th><th scope="col" :class="`${th} text-right`">Dibatalkan</th><th scope="col" :class="`${th} text-right`">Belum dibayar</th><th scope="col" :class="`${th} text-right`">Sudah dibayar</th><th scope="col" :class="`${th} text-right`">Nilai terbayar</th><th scope="col" :class="`${th} text-right`">Dana dikembalikan</th></tr></thead>
              <tbody>
                <tr v-for="row in data.cancellations.rows" :key="row.label" class="border-t border-border">
                  <th scope="row" :class="`${td} ${stickyCol} whitespace-nowrap text-left font-medium`">{{ row.label }}</th>
                  <td :class="`${td} text-right tabular-nums`">{{ row.cancelled }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.unpaid }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ row.paid }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ rupiah.format(row.paid_value) }}</td>
                  <td :class="`${td} text-right tabular-nums`">{{ rupiah.format(row.refunded) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </template>

      <template v-else-if="tab.key === 'finance'">
        <section :class="card" aria-labelledby="export-title">
          <h2 id="export-title" class="font-heading text-headline-sm">Ekspor penjualan untuk finance</h2>
          <p class="mb-3 text-body-sm text-secondary">Format template impor tagihan penjualan (xlsx). Hanya pesanan yang dibayar dan tidak dibatalkan; berisi nama, alamat, dan telepon pelanggan, jadi simpan dengan hati-hati. Pengunduhan dicatat di log audit.</p>
          <div class="grid grid-cols-2 items-end gap-3 sm:flex sm:flex-wrap">
            <label class="text-label-md text-secondary">Dari<input v-model="exportRange.from" type="date" class="mt-1 block h-10 w-full rounded-full border border-border bg-surface px-3 text-body-sm sm:w-auto" @change="exportInfo = null" /></label>
            <label class="text-label-md text-secondary">Sampai<input v-model="exportRange.to" type="date" class="mt-1 block h-10 w-full rounded-full border border-border bg-surface px-3 text-body-sm sm:w-auto" @change="exportInfo = null" /></label>
            <button type="button" class="inline-flex h-10 items-center justify-center rounded-full border border-border px-5 text-label-md hover:bg-secondary-tint-12" @click="previewExport">Periksa dulu</button>
            <DownloadButton :loading="exporting" :disabled="!exportInfo || !exportInfo.rows" :hint="exportInfo ? `${exportInfo.rows} baris, format xlsx` : ''" @click="downloadExport" />
          </div>
          <p v-if="exportInfo" class="mt-3 text-body-sm">{{ exportInfo.orders }} pesanan, {{ exportInfo.rows }} baris.<span v-if="exportInfo.no_fee" class="text-error"> {{ exportInfo.no_fee }} pesanan tanpa tarif biaya transaksi (metode bayar tidak ada di daftar tarif); kolom biayanya dikosongkan.</span></p>
          <p v-if="exportError" role="alert" class="mt-3 text-body-sm text-error">{{ exportError }}</p>
        </section>
      </template>

      <ReportAiBox v-if="tab.key === 'ringkasan' && data.ai" :status="data.ai" :params="periodParams" :period-text="dateText" />
    </div>
  </div>
</template>
