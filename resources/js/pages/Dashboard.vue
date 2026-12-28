<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import AdminIcon from '../components/AdminIcon.vue';
import AttentionModal from '../components/dashboard/AttentionModal.vue';
import BarChart from '../components/dashboard/BarChart.vue';
import ContentCalendar from '../components/dashboard/ContentCalendar.vue';
import ContentMetricsCard from '../components/dashboard/ContentMetricsCard.vue';
import SocialMetricsCard from '../components/dashboard/SocialMetricsCard.vue';
import GaugeCard from '../components/dashboard/GaugeCard.vue';
import KpiCard from '../components/dashboard/KpiCard.vue';
import ListCard from '../components/dashboard/ListCard.vue';
import { useAuthStore } from '../stores/auth';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { roleLabel as labelOf } from '../utils/adminMenu';

// Halaman ini juga dipakai Ringkasan Alur Kisah Cerita (D-188): `akc` mengganti sumber data, tombol cepat, dan menyembunyikan kartu Tuffero.
const props = defineProps({
    endpoint: { type: String, default: '/admin/dashboard' },
    akc: { type: Boolean, default: false },
});

const auth = useAuthStore();

// Dua tombol cepat per role. Tombol hanya tampil bila akun memang boleh membuka halamannya.
const SHORTCUTS = {
    'super-admin': [['Kelola pengguna', 'user', 'AdminUsers', 'users.manage'], ['Lihat audit log', 'shield', 'AdminAudit', 'audit.view']],
    owner: [['Lihat pembatalan', 'x', 'AdminCancellations', 'cancellations.view'], ['Lihat refund', 'undo', 'AdminRefunds', 'refunds.view'], ['Lihat pesanan', 'receipt', 'AdminOrders', 'orders.view']],
    'store-admin': [['Proses pesanan', 'receipt', 'AdminOrders', 'orders.update_status'], ['ACC pembatalan', 'x', 'AdminCancellations', 'orders.cancel'], ['Putuskan refund', 'undo', 'AdminRefunds', 'refunds.decide']],
    'customer-service': [['Chat pelanggan', 'chat', 'AdminSupportChats', 'chats.manage'], ['Validasi pengajuan', 'check', 'AdminCancellations', 'orders.cancel_request'], ['Laporan pelanggan', 'alert', 'AdminComplaints', 'refunds.process'], ['Proses refund', 'undo', 'AdminRefunds', 'refunds.process']],
    warehouse: [['Mulai pengemasan', 'box', 'AdminFulfillment', 'orders.view_fulfillment'], ['Sesuaikan stok', 'warehouse', 'AdminStock', 'stock.adjust']],
    marketing: [['Kelola voucher', 'ticket', 'AdminVouchers', 'vouchers.manage'], ['Kelola konten', 'sparkles', 'AdminContents', 'content.manage']],
};
// AKC: dua tombol pertama yang boleh dipakai (penulis menulis dan meriset, pemberi persetujuan memutuskan dan melihat metrik).
const AKC_SHORTCUTS = [
    ['Tulis cerita', 'edit', 'AdminAkcStories', 'akc.manage', { baru: '1' }],
    ['Riset ide', 'sparkles', 'AdminAkcResearch', 'akc.manage', { baru: '1' }],
    ['Putuskan cerita', 'check', 'AdminAkcStories', 'akc.approve', { status: 'in_review' }],
    ['Lihat metrik', 'chart', 'AdminAkcMetrics', 'akc.metrics'],
];

const data = ref(null);
const loading = ref(true);
const error = ref('');

const greeting = computed(() => {
    const hour = new Date().getHours();
    const part = hour < 11 ? 'pagi' : hour < 15 ? 'siang' : hour < 19 ? 'sore' : 'malam';
    return `Selamat ${part}, ${auth.user?.name}`;
});
const weekday = new Intl.DateTimeFormat('id-ID', { weekday: 'long' }).format(new Date());
const date = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date());
// Di layar lebar (xl) tanggal dan status toko pindah ke bilah atas; di bawahnya tetap di kartu sapaan.
const xl = window.matchMedia('(min-width: 1280px)');
const wide = ref(xl.matches);
const onWide = (e) => { wide.value = e.matches; };
xl.addEventListener('change', onWide);
onUnmounted(() => xl.removeEventListener('change', onWide));
const roleLabel = computed(() => labelOf(auth.activeRole, auth.user?.role_label));
// Kalender konten: Super Admin, Pemilik, dan Marketing (pemegang izin menyusun atau memutuskan draf konten).
const showCalendar = computed(() => !props.akc && (auth.can('marketing_drafts.manage') || auth.can('marketing_drafts.approve')));
// Kartu performa konten: juga untuk pemegang izin mencatat metrik (Admin Toko).
const showMetrics = computed(() => !props.akc && (showCalendar.value || auth.can('content_metrics.manage')));
const shortcuts = computed(() => (props.akc ? AKC_SHORTCUTS : SHORTCUTS[auth.activeRole] || []).filter(([, , , permission]) => auth.can(permission)).slice(0, props.akc ? 2 : undefined));

// Pesan pelanggan yang belum dibaca, untuk lencana tombol Chat pelanggan; disegarkan selama halaman terlihat.
// shortcut: hanya halaman pertama antrean menunggu; bila antrean sering lebih dari satu halaman, hitung di server.
const unreadChats = ref(0);
async function loadUnread() {
    if (document.hidden || !auth.can('chats.manage')) return;
    try {
        const { data: body } = await api.get('/admin/support-chats', { params: { status: 'waiting', per_page: 50 } });
        unreadChats.value = body.data.items.reduce((sum, chat) => sum + chat.unread, 0);
    } catch {
        // Lencana hanya pelengkap: ringkasan tetap tampil bila gagal.
    }
}
const unreadTimer = setInterval(loadUnread, 20000);
onUnmounted(() => clearInterval(unreadTimer));

// Layar sentuh tidak punya hover: ketukan pertama menampilkan nama tombol, ketukan kedua membuka halamannya.
const revealed = ref('');
function reveal(event, label) {
    if (revealed.value === label || !window.matchMedia('(hover: none)').matches) return;
    event.preventDefault();
    revealed.value = label;
}

async function load(quiet = false) {
    // Muat ulang diam-diam (tanpa kerangka) dipakai setelah cek integrasi supaya halaman tidak berkedip.
    if (!quiet) loading.value = true;
    error.value = '';
    try {
        const { data: body } = await api.get(props.endpoint);
        data.value = body.data;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

// Empat kartu (role biasa) muat lima kolom hanya di layar lebar; di bawahnya sapaan satu baris penuh dan kartu 2 kolom.
const crowded = computed(() => (data.value?.kpis.length ?? 0) > 3);
const kpiGrid = computed(() => (crowded.value ? 'sm:grid-cols-2 xl:grid-cols-[minmax(0,2.3fr)_repeat(4,minmax(0,1fr))]' : 'sm:grid-cols-3 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))]'));
const heroSpan = computed(() => (crowded.value ? 'sm:col-span-2 xl:col-span-1' : 'sm:col-span-3 lg:col-span-1'));

const attentionModal = ref(null);
const attentionTotal = computed(() => data.value?.kpis.find((kpi) => kpi.key === 'attention_total')?.value ?? 0);
const openKpi = (action) => {
    if (action === 'attention') attentionModal.value?.open();
};

const checking = ref(false);
const checkError = ref('');

// Menguji kunci Midtrans dan Biteship langsung ke penyedia (dibatasi 6 kali per menit di server), lalu memuat ulang ringkasan.
async function checkIntegrations() {
    checking.value = true;
    checkError.value = '';
    try {
        await api.post('/admin/integrations/check');
        await load(true);
    } catch (e) {
        checkError.value = apiError(e).message;
    } finally {
        checking.value = false;
    }
}

onMounted(() => {
    load();
    loadUnread();
});
</script>

<template>
  <div :aria-busy="loading">
    <h1 class="sr-only">{{ akc ? 'Ringkasan Alur Kisah Cerita' : `Ringkasan ${roleLabel}` }}</h1>

    <!-- memuat: kerangka dengan ukuran sama supaya halaman tidak melompat -->
    <div v-if="loading" class="grid grid-cols-1 gap-4 sm:grid-cols-3 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))]" role="status" aria-label="Memuat ringkasan">
      <div class="h-56 animate-pulse-soft rounded-card bg-secondary-tint-12 sm:col-span-3 lg:col-span-1 lg:h-[14.5rem]"></div>
      <div v-for="n in 3" :key="n" class="h-32 animate-pulse-soft rounded-card bg-secondary-tint-12 sm:h-44 lg:h-[14.5rem]"></div>
      <div class="h-96 animate-pulse-soft rounded-card bg-secondary-tint-12 sm:col-span-3 lg:col-span-3"></div>
      <div class="h-96 animate-pulse-soft rounded-card bg-secondary-tint-12 sm:col-span-3 lg:col-span-1"></div>
    </div>

    <div v-else-if="error" role="alert" class="rounded-card border border-border bg-surface p-6 shadow-card">
      <h2 class="font-heading text-headline-sm">Ringkasan belum bisa dimuat</h2>
      <p class="mt-1 text-secondary">{{ error }}</p>
      <button
        type="button"
        class="mt-4 inline-flex h-10 items-center rounded-full bg-accent px-5 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]"
        @click="load()"
      >
        Coba lagi
      </button>
    </div>

    <div v-else class="grid grid-cols-1 gap-4">
      <div class="grid grid-cols-1 gap-4" :class="kpiGrid">
        <section class="tf-hero flex animate-rise flex-col justify-between gap-5 rounded-card border border-border bg-surface p-6 shadow-card lg:min-h-[14.5rem]" :class="heroSpan" aria-labelledby="hero-title">
          <div>
            <div class="flex flex-wrap gap-2">
              <Teleport defer to="#topbar-start" :disabled="!wide">
                <p class="inline-flex h-10 animate-rise items-center gap-2 whitespace-nowrap rounded-full border pl-1 pr-4 border-accent bg-accent-tint-15">
                  <span class="flex size-8 items-center justify-center rounded-full bg-accent" aria-hidden="true"><AdminIcon name="calendar" :size="16" /></span>
                  <span class="text-left">
                    <span class="block text-label-sm leading-tight text-secondary">{{ weekday }}</span>
                    <span class="block text-label-md leading-tight tabular-nums">{{ date }}</span>
                  </span>
                </p>
              </Teleport>
              <p v-if="akc" class="inline-flex items-center gap-2 rounded-full border border-border bg-background px-3 py-1 text-label-md text-secondary">
                <AdminIcon name="instagram" :size="14" />@alurkisahcerita
              </p>
              <Teleport defer to="#topbar-end" :disabled="!wide">
                <p v-if="data.store_hours" class="inline-flex h-10 animate-rise items-center gap-2 whitespace-nowrap rounded-full border pl-1 pr-4" :class="data.store_hours.open ? 'border-success/50 bg-success/10' : 'border-border bg-background'" role="status">
                  <span class="flex size-8 items-center justify-center rounded-full" :class="data.store_hours.open ? 'bg-success/20' : 'bg-secondary-tint-12'" aria-hidden="true">
                    <span class="relative flex size-2.5">
                      <span v-if="data.store_hours.open" class="absolute inline-flex size-full rounded-full bg-success opacity-60 motion-safe:animate-ping [animation-duration:2s]"></span>
                      <span class="relative inline-flex size-2.5 rounded-full" :class="data.store_hours.open ? 'bg-success' : 'bg-secondary'"></span>
                    </span>
                  </span>
                  <span class="text-left">
                    <span class="block text-label-md leading-tight">{{ data.store_hours.text.split(', ')[0] }}</span>
                    <span v-if="data.store_hours.text.includes(', ')" class="block text-label-sm leading-tight text-secondary">{{ data.store_hours.text.split(', ').slice(1).join(', ') }}</span>
                  </span>
                </p>
              </Teleport>
            </div>
            <h2 id="hero-title" class="mt-3 font-heading text-[1.75rem] font-medium leading-tight tracking-tight lg:text-[1.875rem]">{{ greeting }}</h2>
            <p class="mt-2 text-body-sm text-secondary">{{ data.summary }}</p>
          </div>
          <!-- Desain "button-7" (21st.dev): lingkaran yang melebar menampilkan nama. Sebaris: tombol lain bergeser saat satu melebar. -->
          <div v-if="shortcuts.length" class="flex justify-center gap-1.5 max-[359px]:gap-1">
            <router-link
              v-for="([label, icon, to, , query], i) in shortcuts"
              :key="label"
              :to="{ name: to, query }"
              :data-c="i"
              class="group relative inline-flex h-10 min-w-10 shrink-0 items-center justify-end rounded-full border-2 border-accent bg-linear-to-r px-[9px] text-label-md max-sm:text-label-sm max-[359px]:h-9 max-[359px]:min-w-9 max-[359px]:px-[7px] transition-[scale] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]"
              :class="i === 0 ? 'bg-accent from-accent to-accent-hover' : 'bg-surface from-surface to-accent-tint-20'"
              @click.capture="reveal($event, label)"
              @blur="revealed = ''"
            >
              <span class="grid grid-cols-[0fr] opacity-0 transition-[grid-template-columns,opacity] duration-300 ease-out-strong group-hover:grid-cols-[1fr] group-hover:opacity-100 group-focus-visible:grid-cols-[1fr] group-focus-visible:opacity-100 motion-reduce:transition-none" :class="{ 'grid-cols-[1fr]! opacity-100!': revealed === label }">
                <span class="overflow-hidden whitespace-nowrap"><span class="block px-2 max-sm:px-1">{{ label }}</span></span>
              </span>
              <AdminIcon :name="icon" :size="18" class="shrink-0" />
              <span v-if="to === 'AdminSupportChats' && unreadChats" class="absolute -right-1.5 -top-1.5 flex h-5 min-w-5 animate-rise items-center justify-center rounded-full border-2 border-surface bg-error px-1 text-label-sm leading-none tabular-nums text-surface">
                <span aria-hidden="true">{{ unreadChats > 99 ? '99+' : unreadChats }}</span><span class="sr-only">, {{ unreadChats }} pesan belum dibaca</span>
              </span>
            </router-link>
          </div>
        </section>

        <KpiCard v-for="(kpi, i) in data.kpis" :key="kpi.key" :kpi="kpi" :index="i" tinted @open="openKpi" />
      </div>

      <AttentionModal ref="attentionModal" :items="data.attention" :total="attentionTotal" />

      <div v-if="data.chart || data.gauge" class="grid grid-cols-1 gap-4" :class="data.gauge ? 'lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]' : ''">
        <section v-if="data.chart" class="animate-rise rounded-card border border-border bg-surface p-6 shadow-card" style="animation-delay: 240ms" aria-labelledby="chart-title">
          <header class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <h2 id="chart-title" class="font-heading text-headline-sm">{{ data.chart.title }}</h2>
            <span class="rounded-full border border-border bg-background px-3 py-1 text-label-md">{{ data.chart.range }}</span>
          </header>
          <BarChart :chart="data.chart" />
        </section>

        <section v-if="data.gauge" class="animate-rise rounded-card border border-border bg-surface p-6 shadow-card" style="animation-delay: 290ms" aria-labelledby="gauge-title">
          <h2 id="gauge-title" class="mb-3 font-heading text-headline-sm">{{ data.gauge.title }}</h2>
          <GaugeCard :gauge="data.gauge" />
        </section>
      </div>

      <ContentMetricsCard v-if="showMetrics" />

      <SocialMetricsCard v-if="showMetrics" />

      <ContentCalendar v-if="showCalendar" />

      <section v-if="data.service_stats?.length" class="animate-rise rounded-card border border-border bg-surface p-6 shadow-card" style="animation-delay: 320ms" aria-labelledby="stats-title">
        <header class="mb-4 flex flex-wrap items-center justify-between gap-2">
          <h2 id="stats-title" class="font-heading text-headline-sm">Angka layanan</h2>
          <span class="rounded-full border border-border bg-background px-3 py-1 text-label-md">30 hari terakhir</span>
        </header>
        <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <div v-for="tile in data.service_stats" :key="tile.key" class="rounded-2xl bg-background px-4 py-3">
            <dt class="text-body-sm text-secondary">{{ tile.label }}</dt>
            <dd class="font-heading text-headline-sm tabular-nums">{{ tile.value }}</dd>
            <dd class="text-body-sm text-secondary">{{ tile.foot }}</dd>
          </div>
        </dl>
      </section>

      <section v-if="data.business_stats?.length" class="animate-rise rounded-card border border-border bg-surface p-6 shadow-card" style="animation-delay: 320ms" aria-labelledby="business-title">
        <header class="mb-4 flex flex-wrap items-center justify-between gap-2">
          <h2 id="business-title" class="font-heading text-headline-sm">Angka bisnis</h2>
          <span class="rounded-full border border-border bg-background px-3 py-1 text-label-md">Bulan ini</span>
        </header>
        <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <div v-for="tile in data.business_stats" :key="tile.key" class="rounded-2xl bg-background px-4 py-3">
            <dt class="text-body-sm text-secondary">{{ tile.label }}</dt>
            <dd class="font-heading text-headline-sm tabular-nums">{{ tile.value }}</dd>
            <dd class="text-body-sm text-secondary">{{ tile.foot }}</dd>
          </div>
        </dl>
      </section>

      <div class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3" :class="data.lists.length > 3 ? 'xl:grid-cols-4' : ''">
        <ListCard v-for="(list, i) in data.lists" :key="list.key" :list="list" :index="i">
          <template v-if="list.key === 'integrations'" #footer>
            <button
              type="button"
              class="mt-auto inline-flex h-10 items-center justify-center rounded-full border border-border bg-surface px-5 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60"
              :disabled="checking"
              @click="checkIntegrations"
            >
              {{ checking ? 'Memeriksa…' : 'Cek ke API sekarang' }}
            </button>
            <p v-if="checkError" role="alert" class="text-body-sm text-on-error-surface">{{ checkError }}</p>
          </template>
        </ListCard>
      </div>
    </div>
  </div>
</template>

<style>
/* Baris atas Ringkasan: kartu sapaan bergradasi gelap dan kartu angka berwarna (mockup pemilik, 28 Des 2026). */
.tf-hero {
    --color-primary: #fff;
    --color-secondary: rgb(255 255 255 / 0.78);
    --color-success: #7FE0A8;
    color: #fff;
    border-color: rgb(255 255 255 / 0.1);
    background: radial-gradient(120% 120% at 100% 100%, #1F4A5E 0%, transparent 60%), linear-gradient(135deg, #172038, #26304F 55%, #1B2E48);
    box-shadow: 0 18px 36px -18px rgb(23 32 56 / 0.55);
}
html[data-theme='dark'] .tf-hero {
    background: radial-gradient(120% 120% at 100% 100%, #1C7A58 0%, transparent 60%), linear-gradient(135deg, #0B3A2C, #115A43 55%, #0C4232);
    box-shadow: 0 18px 40px -18px rgb(28 122 88 / 0.6);
}
/* Satu warna per tombol; ikon putih kontras minimal 3:1 terhadap tiap warna. */
html .tf-hero a.group {
    --b: #2F6FDB;
    color: #fff;
    border: 1px solid rgb(255 255 255 / 0.3);
    background: var(--b);
    box-shadow: 0 8px 16px -10px var(--b);
}
html .tf-hero a.group[data-c='1'] { --b: #1F8A5B; }
html .tf-hero a.group[data-c='2'] { --b: #B06A0A; }
html .tf-hero a.group[data-c='3'] { --b: #C23B5A; }
/* Kartu tema gelap sudah hijau, jadi tombol kedua memakai ungu. */
html[data-theme='dark'] .tf-hero a.group[data-c='1'] { --b: #7C4DD6; }
@media (hover: hover) {
    html .tf-hero a.group:hover { filter: brightness(1.12); }
}
html .tf-hero a.group > span.absolute { border-color: transparent; background: #C62828; color: #fff; }
html[data-theme='dark'] .tf-hero a.group > span.absolute { background: #F2B04A; color: #1B1206; }
html .tf-hero p.rounded-full { border-color: rgb(255 255 255 / 0.22); background: rgb(255 255 255 / 0.1); }
html .tf-hero p.rounded-full .bg-accent { color: #2B1B14; }

[data-tint] { --k: #5B7A99; }
[data-tint='1'] { --k: #D99A2B; }
[data-tint='2'] { --k: #D9646F; }
[data-tint='3'] { --k: #5E9B7A; }
[data-tint='attention'] { --k: #5E9B7A; }
html [data-tint] {
    border-color: color-mix(in srgb, var(--k) 30%, transparent);
    background: linear-gradient(var(--k), var(--k)) top / 100% 3px no-repeat, linear-gradient(165deg, color-mix(in srgb, var(--k) 16%, var(--color-surface)), color-mix(in srgb, var(--k) 6%, var(--color-surface)));
    box-shadow: 0 14px 28px -20px color-mix(in srgb, var(--k) 70%, transparent);
}
html [data-tint] > div:first-child > span { background: color-mix(in srgb, var(--k) 22%, transparent); color: color-mix(in srgb, var(--k) 65%, #000); }
html [data-tint='attention'] > div:first-child > span { background: #F6C7A8; color: #8A3A0F; }
html [data-tint='attention'] > p:first-of-type { color: #C2541B; }
html[data-theme='dark'] [data-tint='0'] { --k: #3FD1A5; }
html[data-theme='dark'] [data-tint='1'] { --k: #5FD0E6; }
html[data-theme='dark'] [data-tint='2'] { --k: #F07A90; }
html[data-theme='dark'] [data-tint='3'] { --k: #9DB7FF; }
html[data-theme='dark'] [data-tint='attention'] { --k: #F2A33A; }
html[data-theme='dark'] [data-tint] {
    background: linear-gradient(var(--k), var(--k)) top / 100% 2px no-repeat, radial-gradient(110% 60% at 50% 0%, color-mix(in srgb, var(--k) 16%, transparent), transparent), color-mix(in srgb, var(--color-surface) 88%, transparent);
}
html[data-theme='dark'] [data-tint='attention'] {
    background: linear-gradient(var(--k), var(--k)) top / 100% 2px no-repeat, linear-gradient(165deg, color-mix(in srgb, var(--k) 26%, var(--color-surface)), color-mix(in srgb, var(--k) 8%, var(--color-surface)));
}
html[data-theme='dark'] [data-tint] > div:first-child > span { background: color-mix(in srgb, var(--k) 18%, transparent); color: var(--k); box-shadow: 0 0 14px color-mix(in srgb, var(--k) 40%, transparent); }
html[data-theme='dark'] [data-tint] > p:first-of-type { color: color-mix(in srgb, var(--k) 60%, #fff); text-shadow: 0 0 18px color-mix(in srgb, var(--k) 55%, transparent); }
</style>
