<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import BarChart from '../../components/dashboard/BarChart.vue';
import KpiCard from '../../components/dashboard/KpiCard.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import { toast } from '../../composables/useToast';
import { useAuthStore } from '../../stores/auth';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { timeAgo } from '../../utils/datetime';
import { rupiah } from '../../utils/orderLabels';

// Statistik pengunjung toko tanpa cookie (D-184): Super Admin, Pemilik, Admin Toko. Data dari /admin/visitors.
const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';
const TABS = [
    { value: 'summary', label: 'Ringkasan' },
    { value: 'funnel', label: 'Corong' },
    { value: 'carts', label: 'Keranjang ditinggal' },
    { value: 'missing', label: 'Alamat rusak' },
    { value: 'security', label: 'Lalu lintas mencurigakan' },
];
const PERIODS = [
    { value: 7, label: '7 hari' },
    { value: 30, label: '30 hari' },
    { value: 90, label: '90 hari' },
    { value: 365, label: '1 tahun' },
];
const KIND = {
    home: 'Beranda', catalog: 'Katalog', product: 'Produk', category: 'Kategori', promo: 'Promo dan voucher', cart: 'Keranjang',
    checkout: 'Checkout', order: 'Halaman pesanan', service: 'Cek pesanan dan refund', auth: 'Masuk dan daftar', account: 'Akun', info: 'Halaman info',
};
const SOURCE = {
    direct: 'Langsung', google: 'Google', bing: 'Bing', instagram: 'Instagram', facebook: 'Facebook', tiktok: 'TikTok', whatsapp: 'WhatsApp',
    youtube: 'YouTube', x: 'X (Twitter)', other: 'Situs lain',
};
const DEVICE = { mobile: 'HP', tablet: 'Tablet', desktop: 'Komputer' };
const LIMITER = {
    login: 'Masuk staf dan pelanggan', checkout: 'Checkout', 'order-lookup': 'Cek pesanan', 'order-cancellation': 'Ajukan batal', 'shipping-rates': 'Ongkir',
    'chat-rates': 'Chat', 'chat-ai': 'Chat AI', 'site-lock': 'Password situs', 'phone-otp': 'Kode WhatsApp', profile: 'Profil', mfa: 'MFA',
    'whatsapp-code': 'Kirim kode WhatsApp', 'register-code': 'Kirim kode pendaftaran', 'chat-order': 'Cek pesanan di chat',
};
const DURATIONS = [
    { value: '1', label: '24 jam' },
    { value: '7', label: '7 hari' },
    { value: '30', label: '30 hari' },
    { value: 'permanent', label: 'Permanen' },
];

const auth = useAuthStore();
const tab = ref('summary');
const days = ref(30);
const data = ref(null);
const loading = ref(true);
const error = ref('');

const iso = (d) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(d);
const number = (v) => Number(v).toLocaleString('id-ID');
// Tanggal WIB tanpa jam (YYYY-MM-DD dibaca sebagai UTC tengah malam, jadi diformat di UTC).
const day = (d) => new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(d));

async function load() {
    loading.value = true;
    error.value = '';
    const to = new Date();
    const from = new Date(to.getTime() - (days.value - 1) * 86400000);
    try {
        const { data: body } = await api.get('/admin/visitors', { params: { from: iso(from), to: iso(to) } });
        data.value = body.data;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
watch(days, load);
onMounted(load);

// D-185: blokir IP dari login, checkout, dan kode WhatsApp. Hanya Super Admin (izin security.ip_block).
const canBlock = computed(() => auth.can('security.ip_block'));
const blocks = ref([]);
const blockForm = reactive({ ip: '', reason: '', duration: '7', busy: false, error: '' });
const unblocking = ref(null);

async function loadBlocks() {
    if (!canBlock.value) return;
    try {
        const { data: body } = await api.get('/admin/ip-blocks');
        blocks.value = body.data.items;
    } catch (e) {
        toast.error(apiError(e).message);
    }
}
onMounted(loadBlocks);

function prefill(ip) {
    Object.assign(blockForm, { ip, error: '' });
    document.getElementById('block-reason')?.focus();
}

async function block() {
    Object.assign(blockForm, { busy: true, error: '' });
    try {
        await api.post('/admin/ip-blocks', { ip: blockForm.ip.trim(), reason: blockForm.reason.trim(), duration: blockForm.duration });
        toast.success(`IP ${blockForm.ip.trim()} diblokir.`);
        Object.assign(blockForm, { ip: '', reason: '' });
        await Promise.all([loadBlocks(), load()]);
    } catch (e) {
        const { message, fields } = apiError(e);
        blockForm.error = fields.ip?.[0] || fields.reason?.[0] || message;
    } finally {
        blockForm.busy = false;
    }
}

async function unblock(item) {
    unblocking.value = item.id;
    try {
        await api.delete(`/admin/ip-blocks/${item.id}`);
        toast.success(`Blokir ${item.ip} dibuka.`);
        await Promise.all([loadBlocks(), load()]);
    } catch (e) {
        toast.error(apiError(e).message);
    } finally {
        unblocking.value = null;
    }
}
const until = (item) => (item.expires_at ? `sampai ${new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' }).format(new Date(item.expires_at))} WIB` : 'permanen');

const kpis = computed(() => {
    const k = data.value.kpis;
    const delta = k.visitors_prev > 0 ? Math.round(((k.visitors - k.visitors_prev) / k.visitors_prev) * 100) : null;
    return [
        { key: 'visitors', label: 'Pengunjung', value: k.visitors, icon: 'users', tone: 'neutral', delta, foot: 'Unik per hari, dijumlahkan' },
        { key: 'pageviews', label: 'Halaman dibuka', value: k.pageviews, icon: 'eye', tone: 'neutral', foot: k.visitors ? `${(k.pageviews / k.visitors).toLocaleString('id-ID', { maximumFractionDigits: 1 })} halaman per pengunjung` : 'Belum ada kunjungan' },
        { key: 'online', label: 'Sedang online', value: k.online, icon: 'circle', tone: k.online ? 'ok' : 'neutral', foot: '5 menit terakhir' },
        { key: 'not_found', label: 'Alamat rusak dibuka', value: k.not_found, icon: 'alert', tone: 'warn', foot: 'Halaman 404' },
    ];
});

// Daftar berperingkat dengan batang mendatar relatif terhadap baris teratas.
const ranked = (rows, labels = null) => {
    const max = Math.max(1, ...rows.map((r) => r.value));
    return rows.map((r) => ({ ...r, text: labels ? labels[r.label] || r.label : r.label, width: `${Math.max(2, (r.value / max) * 100)}%` }));
};
const lists = computed(() => [
    { key: 'pages', title: 'Halaman terpopuler', rows: ranked(data.value.pages), mono: true },
    { key: 'products', title: 'Produk paling dilihat', rows: ranked(data.value.products) },
    { key: 'sources', title: 'Asal kunjungan', hint: 'Kunjungan yang datang dari luar toko', rows: ranked(data.value.sources, SOURCE) },
    { key: 'devices', title: 'Perangkat', rows: ranked(data.value.devices, DEVICE) },
    { key: 'kinds', title: 'Jenis halaman', rows: ranked(data.value.kinds, KIND) },
]);

const funnel = computed(() => {
    const steps = data.value.funnel;
    const first = Math.max(1, steps[0].value);
    return steps.map((s, i) => {
        const prev = i ? steps[i - 1].value : null;
        return { ...s, width: `${Math.max(2, (s.value / first) * 100)}%`, cont: prev ? Math.round((s.value / prev) * 100) : null };
    });
});

const cartItems = (cart) => cart.items.map((i) => `${i.name} × ${i.quantity}`).join(', ');
const limiterLabel = (name) => LIMITER[name] || name;
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Pengunjung" description="Statistik toko tanpa cookie dan tanpa menyimpan IP pengunjung. Staf yang masuk dan bot tidak dihitung. Waktu dalam WIB." />
    <div class="w-full sm:w-auto">
      <SegmentedControl v-model="days" label="Periode" :options="PERIODS" />
    </div>
  </div>

  <div class="mt-space-md overflow-x-auto pb-1 [scrollbar-width:thin]">
    <div class="min-w-max"><SegmentedControl v-model="tab" label="Bagian laporan" :options="TABS" class="!grid-flow-col !grid-cols-none" /></div>
  </div>

  <div v-if="loading" class="mt-space-md h-96 animate-pulse-soft rounded-card bg-secondary-tint-12" role="status" aria-label="Memuat statistik pengunjung"></div>

  <div v-else-if="error" role="alert" :class="`${card} mt-space-md`">
    <h2 class="font-heading text-headline-sm">Statistik pengunjung belum bisa dimuat</h2>
    <p class="mt-1 text-secondary">{{ error }}</p>
    <button type="button" class="mt-4 inline-flex h-10 cursor-pointer items-center rounded-full bg-accent px-5 text-label-md hover:bg-accent-hover" @click="load">Coba lagi</button>
  </div>

  <template v-else>
    <!-- Ringkasan -->
    <div v-if="tab === 'summary'" class="mt-space-md grid gap-4">
      <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <KpiCard v-for="(kpi, i) in kpis" :key="kpi.key" :kpi="kpi" :index="i" />
      </div>
      <section :class="card" aria-labelledby="chart-title">
        <h2 id="chart-title" class="font-heading text-headline-sm">Per hari</h2>
        <p class="text-body-sm text-secondary">{{ day(data.range.from) }} sampai {{ day(data.range.to) }}. Hari ini dihitung langsung; hari sebelumnya dari rekap malam.</p>
        <BarChart class="mt-4" :chart="data.chart" />
      </section>
      <div class="grid gap-4 md:grid-cols-2">
        <section v-for="list in lists" :key="list.key" :class="card" :aria-labelledby="`list-${list.key}`">
          <h2 :id="`list-${list.key}`" class="font-heading text-headline-sm">{{ list.title }}</h2>
          <p v-if="list.hint" class="text-body-sm text-secondary">{{ list.hint }}</p>
          <p v-if="!list.rows.length" class="mt-3 rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Belum ada data di periode ini.</p>
          <ol v-else class="mt-3 flex flex-col gap-2">
            <li v-for="row in list.rows" :key="row.label" class="relative overflow-hidden rounded-xl px-3 py-2">
              <span class="absolute inset-y-0 left-0 rounded-xl bg-accent-tint-20" :style="{ width: row.width }" aria-hidden="true"></span>
              <span class="relative flex items-center justify-between gap-3 text-body-sm">
                <span class="min-w-0 truncate" :class="list.mono ? 'font-mono' : ''" :title="row.text">{{ row.text }}</span>
                <span class="shrink-0 font-semibold">{{ number(row.value) }}</span>
              </span>
            </li>
          </ol>
        </section>
      </div>
    </div>

    <!-- Corong -->
    <section v-else-if="tab === 'funnel'" :class="`${card} mt-space-md`" aria-labelledby="funnel-title">
      <h2 id="funnel-title" class="font-heading text-headline-sm">Corong belanja</h2>
      <p class="text-body-sm text-secondary">Jumlah pengunjung (unik per hari) yang mencapai tiap langkah. Persen = yang lanjut dari langkah sebelumnya.</p>
      <ol class="mt-5 flex flex-col gap-3">
        <li v-for="step in funnel" :key="step.key">
          <div class="flex items-baseline justify-between gap-3 text-body-sm">
            <span class="text-label-md">{{ step.label }}</span>
            <span><span class="font-semibold">{{ number(step.value) }}</span><span v-if="step.cont !== null" class="ml-2 text-secondary">{{ step.cont }}% lanjut</span></span>
          </div>
          <div class="mt-1.5 h-3 rounded-full bg-secondary-tint-12" aria-hidden="true"><div class="h-3 rounded-full bg-primary" :style="{ width: step.width }"></div></div>
        </li>
      </ol>
      <p class="mt-5 rounded-2xl bg-background p-4 text-body-sm text-secondary">
        Menambah ke keranjang tapi tidak membuat pesanan di hari yang sama: <span class="font-semibold text-primary">{{ number(data.kpis.abandoned) }}</span> pengunjung. Isi keranjang tamu tidak tersimpan; hanya pelanggan yang masuk yang tampil di tab Keranjang ditinggal.
      </p>
    </section>

    <!-- Keranjang ditinggal -->
    <section v-else-if="tab === 'carts'" :class="`${card} mt-space-md`" aria-labelledby="carts-title">
      <h2 id="carts-title" class="font-heading text-headline-sm">Keranjang ditinggal ({{ number(data.carts.total) }})</h2>
      <p class="text-body-sm text-secondary">Pelanggan yang sedang masuk, keranjang tidak berubah lebih dari 1 jam. Tidak ada pesan otomatis; hubungi manual bila perlu.</p>
      <p v-if="!data.carts.rows.length" class="mt-4 rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Belum ada keranjang yang ditinggal.</p>
      <ul v-else class="mt-4 divide-y divide-border">
        <li v-for="cart in data.carts.rows" :key="cart.id" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3">
          <div class="min-w-0 flex-1">
            <RouterLink v-if="auth.can('customers.view') && cart.customer_id" :to="{ name: 'AdminCustomerDetail', params: { id: cart.customer_id } }" class="text-label-md underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-primary">{{ cart.customer || 'Pelanggan' }}</RouterLink>
            <span v-else class="text-label-md">{{ cart.customer || 'Pelanggan' }}</span>
            <p class="text-body-sm text-secondary [overflow-wrap:anywhere]">{{ cartItems(cart) }}</p>
          </div>
          <div class="shrink-0 text-right max-sm:text-left">
            <p class="text-label-md">{{ rupiah(cart.value) }}</p>
            <p class="text-body-sm text-secondary">{{ timeAgo(cart.updated_at) }}</p>
          </div>
        </li>
      </ul>
    </section>

    <!-- Alamat rusak -->
    <section v-else-if="tab === 'missing'" :class="`${card} mt-space-md`" aria-labelledby="missing-title">
      <h2 id="missing-title" class="font-heading text-headline-sm">Alamat rusak (404)</h2>
      <p class="text-body-sm text-secondary">Alamat toko yang tidak ada tetapi dibuka pengunjung. Perbaiki tautannya atau buat pengalihan.</p>
      <p v-if="!data.not_found.length" class="mt-4 rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Tidak ada alamat rusak di periode ini.</p>
      <ol v-else class="mt-4 divide-y divide-border">
        <li v-for="row in data.not_found" :key="row.label" class="flex items-center justify-between gap-3 py-2.5 text-body-sm">
          <span class="min-w-0 font-mono [overflow-wrap:anywhere]">{{ row.label }}</span>
          <span class="shrink-0 font-semibold">{{ number(row.value) }}×</span>
        </li>
      </ol>
    </section>

    <!-- Lalu lintas mencurigakan -->
    <div v-else class="mt-space-md grid gap-4">
      <section v-if="canBlock" :class="card" aria-labelledby="block-title">
        <h2 id="block-title" class="font-heading text-headline-sm">Blokir IP</h2>
        <p class="text-body-sm text-secondary">IP yang diblokir tidak bisa login, checkout, atau meminta dan memakai kode WhatsApp. Halaman toko lain tetap terbuka. Dicatat di Audit Log.</p>
        <form class="mt-4 grid gap-3 md:grid-cols-[minmax(0,12rem)_minmax(0,1fr)_auto_auto] md:items-end" @submit.prevent="block">
          <label class="grid gap-1 text-label-md">IP
            <input v-model="blockForm.ip" required maxlength="45" inputmode="decimal" autocomplete="off" class="h-11 rounded-2xl border border-secondary bg-surface px-3 font-mono text-body-md focus:border-primary focus:outline-2 focus:outline-primary" placeholder="103.21.44.9">
          </label>
          <label class="grid gap-1 text-label-md">Alasan
            <input id="block-reason" v-model="blockForm.reason" required minlength="3" maxlength="255" class="h-11 rounded-2xl border border-secondary bg-surface px-3 text-body-md focus:border-primary focus:outline-2 focus:outline-primary" placeholder="Contoh: menebak kode WhatsApp">
          </label>
          <label class="grid gap-1 text-label-md">Lama
            <select v-model="blockForm.duration" class="h-11 rounded-2xl border border-secondary bg-surface px-3 text-body-md focus:border-primary focus:outline-2 focus:outline-primary">
              <option v-for="d in DURATIONS" :key="d.value" :value="d.value">{{ d.label }}</option>
            </select>
          </label>
          <button type="submit" :disabled="blockForm.busy" class="inline-flex h-11 cursor-pointer items-center justify-center rounded-full bg-primary px-5 text-label-md text-background transition-[transform,translate,scale,opacity] duration-[160ms] hover:opacity-90 active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-60">{{ blockForm.busy ? 'Memblokir...' : 'Blokir' }}</button>
        </form>
        <p v-if="blockForm.error" role="alert" class="mt-2 text-body-sm text-error">{{ blockForm.error }}</p>

        <h3 class="mt-5 text-label-md">IP yang sedang diblokir ({{ blocks.length }})</h3>
        <p v-if="!blocks.length" class="mt-2 rounded-2xl bg-background px-4 py-4 text-center text-body-sm text-secondary">Belum ada IP yang diblokir.</p>
        <ul v-else class="mt-2 divide-y divide-border">
          <li v-for="item in blocks" :key="item.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2.5 text-body-sm">
            <div class="min-w-0 flex-1">
              <p class="break-all font-mono">{{ item.ip }}</p>
              <p class="text-secondary [overflow-wrap:anywhere]">{{ item.reason }} · {{ until(item) }} · oleh {{ item.created_by || 'Sistem' }}</p>
            </div>
            <button type="button" :disabled="unblocking === item.id" class="inline-flex min-h-11 cursor-pointer items-center rounded-full border border-secondary px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] hover:bg-accent-tint-15 active:scale-[0.97] disabled:opacity-60" @click="unblock(item)">{{ unblocking === item.id ? 'Membuka...' : 'Buka blokir' }}</button>
          </li>
        </ul>
      </section>

      <section :class="card" aria-labelledby="limit-title">
        <h2 id="limit-title" class="font-heading text-headline-sm">Batas akses terlewati</h2>
        <p class="text-body-sm text-secondary">IP yang terkena batas permintaan (429). Disimpan 14 hari.<template v-if="data.ip_masked"> IP disamarkan; IP lengkap hanya untuk Super Admin.</template></p>
        <p v-if="!data.rate_limits.length" class="mt-4 rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Tidak ada yang terkena batas di periode ini.</p>
        <div v-else class="@container relative mt-4 overflow-x-auto">
          <table class="w-full min-w-[32rem] text-left text-body-sm [--card-pad:0px] @max-xl:card-table">
            <caption class="sr-only">Batas akses terlewati per IP</caption>
            <thead class="text-secondary"><tr><th scope="col" class="py-2 pr-3 font-medium">Batas</th><th scope="col" class="py-2 pr-3 font-medium">IP</th><th scope="col" class="py-2 pr-3 text-right font-medium">Kali</th><th scope="col" class="py-2 pr-3 font-medium">Terakhir</th><th v-if="canBlock" scope="col" class="py-2 font-medium"><span class="sr-only">Aksi</span></th></tr></thead>
            <tbody class="divide-y divide-border">
              <tr v-for="row in data.rate_limits" :key="`${row.limiter}-${row.ip}`">
                <td data-card="title" class="py-2 pr-3">{{ limiterLabel(row.limiter) }}</td>
                <td data-label="IP" class="py-2 pr-3 font-mono">{{ row.ip }}</td>
                <td data-label="Kali" class="py-2 pr-3 text-right font-semibold">{{ number(row.hits) }}</td>
                <td data-label="Terakhir" class="whitespace-nowrap py-2 pr-3 text-secondary">{{ row.last_at ? timeAgo(row.last_at) : '-' }}</td>
                <td v-if="canBlock" data-card="actions" class="py-1 text-right">
                  <span v-if="row.blocked" class="rounded-full bg-error-surface px-2.5 py-1 text-label-md text-on-error-surface">Diblokir</span>
                  <button v-else type="button" class="inline-flex min-h-10 cursor-pointer items-center rounded-full border border-secondary px-3 text-label-md hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary @max-xl:border-error/30 @max-xl:bg-error-surface @max-xl:text-error" :aria-label="`Blokir ${row.ip}`" @click="prefill(row.ip)">Blokir</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
      <section :class="card" aria-labelledby="bot-title">
        <h2 id="bot-title" class="font-heading text-headline-sm">Bot terbanyak</h2>
        <p class="text-body-sm text-secondary">Mesin pencari dan robot yang membuka toko. Tidak dihitung sebagai pengunjung.</p>
        <p v-if="!data.bots.length" class="mt-4 rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Belum ada bot tercatat.</p>
        <ol v-else class="mt-4 divide-y divide-border">
          <li v-for="row in data.bots" :key="row.label" class="flex items-center justify-between gap-3 py-2.5 text-body-sm">
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ row.label }}</span>
            <span class="shrink-0 font-semibold">{{ number(row.value) }}</span>
          </li>
        </ol>
      </section>
    </div>
  </template>
</template>
