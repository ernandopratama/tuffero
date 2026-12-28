<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminComments from '../../components/AdminComments.vue';
import CustomerHistory from '../../components/CustomerHistory.vue';
import FollowUps from '../../components/FollowUps.vue';
import ReplyPicker from '../../components/ReplyPicker.vue';
import { customerWaLink } from '../../utils/whatsapp';
import AdminIcon from '../../components/AdminIcon.vue';
import OrderActions from '../../components/OrderActions.vue';
import BulkOrderActions from '../../components/BulkOrderActions.vue';
import OrderReviewCard from '../../components/OrderReviewCard.vue';
import OrderHoldCard from '../../components/OrderHoldCard.vue';
import { HOLD_ROW, holdLabel, holdRowClass } from '../../utils/orderHold';
import AppModal from '../../components/ui/AppModal.vue';
import DataTable from '../../components/ui/DataTable.vue';
import FilterSelect from '../../components/ui/FilterSelect.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { useAuthStore } from '../../stores/auth';
import { formatDate, timeAgo } from '../../utils/datetime';
import { CANCELLATION_STATUS, CARRIER_STATUS, ORDER_STATUS, ORDER_STATUS_TONE, PAYMENT_STATUS, SHIPPING_STATUS, TONE_CLASS, refundBadge, rupiah } from '../../utils/orderLabels';
import PageHeader from '../../components/ui/PageHeader.vue';

// Lencana status di ringkasan detail: warna penuh dan tegas (bukan pastel) supaya status terbaca sekilas.
const SOLID_TONE = { ok: 'bg-success text-surface', info: 'bg-info text-surface', warn: 'bg-warning text-surface', bad: 'bg-error text-surface', neutral: 'bg-secondary text-surface' };
// Satu warna per status: tidak ada dua status berbeda yang sama warnanya. Hanya kata yang sama di dua kolom (Kedaluwarsa, Dibatalkan, Menunggu pembayaran, Dana dikembalikan) berbagi warna.
const BADGE = 'text-surface';
const ORDER_COLOR = {
    awaiting_approval: 'bg-st-yellow-700', rejected: 'bg-st-pink-800', pending_payment: 'bg-st-orange-700', paid: 'bg-st-emerald-700', processing: 'bg-st-blue-700',
    shipped: 'bg-st-violet-700', completed: 'bg-st-teal-700', expired: 'bg-st-slate-500', cancelled: 'bg-st-red-800', refunded: 'bg-st-fuchsia-800',
};
const PAYMENT_COLOR = { pending: 'bg-st-orange-700', paid: 'bg-st-lime-700', expired: 'bg-st-slate-500', cancelled: 'bg-st-red-800', refund_pending: 'bg-st-cyan-700', refunded: 'bg-st-fuchsia-800' };
// Warna badge pengiriman per label (status internal dan status paket Biteship), semuanya berbeda.
const SHIPPING_COLOR = {
    'Belum diproses': 'bg-st-slate-500', Dikemas: 'bg-st-emerald-700', Dikirim: 'bg-st-violet-800', Diterima: 'bg-st-lime-700',
    'Menunggu kurir': 'bg-st-sky-700', 'Kurir ditugaskan': 'bg-st-teal-800', 'Kurir menjemput': 'bg-st-blue-900', 'Paket diambil': 'bg-st-indigo-600',
    'Dalam pengiriman': 'bg-st-blue-600', 'Sedang diantar': 'bg-st-purple-600', Tertahan: 'bg-st-yellow-800',
    'Kurir belum ditemukan': 'bg-st-orange-700', 'Paket dalam pengembalian': 'bg-st-pink-600', 'Paket dikembalikan': 'bg-st-fuchsia-800', 'Ditolak kurir': 'bg-st-fuchsia-950',
    'Dibatalkan kurir': 'bg-st-red-800', Dimusnahkan: 'bg-st-gray-800',
};
const orderBadge = (status) => `${BADGE} ${ORDER_COLOR[status] || 'bg-secondary'}`;
const paymentBadge = (status) => `${BADGE} ${PAYMENT_COLOR[status] || 'bg-secondary'}`;
const HISTORY_TYPES = { order: 'Pesanan', payment: 'Pembayaran', shipping: 'Pengiriman' };
// Nama metode bayar Midtrans untuk catatan biaya di Rincian keuangan.
const PAY_METHOD = { qris: 'QRIS', other_qris: 'QRIS', bank_transfer: 'virtual account', echannel: 'Mandiri Bill', credit_card: 'kartu kredit', gopay: 'GoPay', shopeepay: 'ShopeePay' };
const HISTORY_LABELS = { order: ORDER_STATUS, payment: PAYMENT_STATUS, shipping: SHIPPING_STATUS };

const COLUMNS = [
    { key: 'select', label: 'Pilih', srOnly: true, class: 'w-10 xl:w-20' },
    { key: 'order_number', label: 'Pesanan' },
    { key: 'customer_name', label: 'Pembeli' },
    { key: 'products', label: 'Produk' },
    { key: 'status', label: 'Status pesanan' },
    { key: 'courier', label: 'Pengiriman' },
    { key: 'service', label: 'Layanan' },
    { key: 'total', label: 'Total' },
    { key: 'actions', label: 'Aksi' },
]// cell-<kunci> dipakai tata letak kartu di HP dan tablet.
    .map((column) => ({ ...column, class: `lg:px-2.5! cell-${column.key} ${column.class || ''}` })); // sembilan kolom harus muat di 1024 px dengan menu samping

// Tab status ala Seller Center; kuncinya sama dengan OrderController::STATUS_GROUPS.
const GROUPS = [
    { key: '', count: 'all', label: 'Semua' },
    { key: 'unpaid', count: 'unpaid', label: 'Belum bayar' },
    { key: 'to_ship', count: 'to_ship', label: 'Perlu dikirim' },
    { key: 'shipped', count: 'shipped', label: 'Dikirim' },
    { key: 'completed', count: 'completed', label: 'Selesai' },
    { key: 'cancelled', count: 'cancelled', label: 'Batal' },
];

// ?review=pending (dari peringatan tinjau) membuka daftar pesanan yang belum ditinjau (D-132).
const route = useRoute();
const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/orders', { filters: { group: '', payment_status: '', refund: '', review: route.query.review === 'pending' ? 'pending' : '' } });
watch(() => route.query.review, (value) => { filter.review = value === 'pending' ? 'pending' : ''; });
const REVIEW_FILTER = { pending: 'Belum ditinjau' };
const REFUND_FILTER = { active: 'Masih berjalan', all: 'Semua pengajuan' };
const reviewOverdue = (row) => !!row.review?.pending && new Date(row.review.due_at) <= new Date();

// Cetak Resi: resi sudah ada dan paket belum sampai (Diproses/Dikirim). Selesai/dibatalkan tidak perlu label baru.
const PRINTABLE = ['processing', 'shipped'];
const auth = useAuthStore();
const router = useRouter();
const canPrint = (row) => auth.can('shipments.manage') && !!row.waybill_id && PRINTABLE.includes(row.status);
const printLabel = (row) => window.open(`${router.resolve({ name: 'AdminOrderLabel', params: { id: row.id } }).href}?print=1`, '_blank', 'noopener');

// Tombol utama tiap baris mengikuti tahap pesanan; "Proses" membuka detail, tempat cara pengiriman dipilih.
const rowAction = (row) => {
    if (auth.can('shipments.manage') && ['paid', 'processing'].includes(row.status) && !row.provider && !row.hold) return { label: 'Proses', run: () => open(row) };
    if (canPrint(row)) return { label: 'Cetak resi', run: () => printLabel(row) };
    return { label: 'Lihat detail', run: () => open(row) };
};

// Menu panah memakai popover bawaan browser (tidak terpotong tabel, tutup sendiri saat klik di luar atau Esc); posisinya di bawah tombol.
// Letakkan popover di bawah tombol (di atasnya bila tidak muat) dan jaga tetap di dalam layar.
function place(el, trigger, align) {
    const box = trigger.getBoundingClientRect();
    const above = box.bottom + el.offsetHeight + 8 > window.innerHeight && box.top > el.offsetHeight + 8;
    const wanted = align === 'center' ? box.left + box.width / 2 - el.offsetWidth / 2 : box.right - el.offsetWidth;
    const left = Math.min(Math.max(8, wanted), document.documentElement.clientWidth - el.offsetWidth - 8);
    el.style.left = `${left}px`;
    el.style.top = `${above ? box.top - el.offsetHeight - 6 : box.bottom + 6}px`;
    el.style.transformOrigin = `${box.left + box.width / 2 - left}px ${above ? 'bottom' : 'top'}`;
}
// Popover yang menempel pada tombol baris: klik lagi tombol yang sama menutupnya.
function anchored(align) {
    const el = ref(null);
    const row = ref(null);
    const open = ref(false);
    let closingSame = false; // popover sudah ditutup browser saat tombol ditekan: klik yang sama tidak membukanya lagi
    const isOpen = (item) => open.value && row.value?.id === item.id;
    return {
        el,
        row,
        isOpen,
        press: (item) => { closingSame = isOpen(item); },
        sync: (event) => { open.value = event.newState === 'open'; },
        toggle(item, event) {
            const trigger = event.currentTarget;
            if (closingSame || isOpen(item)) {
                closingSame = false;
                el.value.hidePopover();
                return;
            }
            row.value = item;
            el.value.showPopover();
            open.value = true;
            nextTick(() => place(el.value, trigger, align));
        },
    };
}
const { el: menu, row: menuRow, isOpen: menuOpen, press: pressMenu, sync: syncMenu, toggle: toggleMenu } = anchored('center');
const { el: productPop, row: productRow, isOpen: productsOpen, press: pressProducts, sync: syncProducts, toggle: toggleProducts } = anchored('center');
// Popover berposisi tetap tidak ikut bergulir: tutup begitu halaman digulir.
function closePopovers(event) {
    for (const el of [menu.value, productPop.value]) {
        if (el && el !== event.target && el.matches(':popover-open')) el.hidePopover();
    }
}
onMounted(() => window.addEventListener('scroll', closePopovers, { capture: true, passive: true }));
onBeforeUnmount(() => window.removeEventListener('scroll', closePopovers, { capture: true }));
function fromMenu(action) {
    const row = menuRow.value;
    menu.value.hidePopover();
    action(row);
}
async function addNote(row) {
    await open(row);
    tab.value = 'notes';
    await nextTick();
    document.getElementById('order-tab-notes')?.scrollIntoView({ block: 'start' });
}

// Badge dan menu baris membuka rincian pengajuan yang sama; `row.refund` hanya ada untuk pemegang refunds.view.
const refundRoute = ({ choice, number }) => ({ name: choice === 'refund' ? 'AdminRefundDetail' : 'AdminReplacementDetail', params: { number } });
const menuItems = computed(() => [
    { label: 'Lihat detail', icon: 'eye', run: open },
    { label: 'Tambah catatan', icon: 'chat', run: addNote },
    ...(menuRow.value && canPrint(menuRow.value) ? [{ label: 'Cetak resi', icon: 'printer', run: printLabel }] : []),
    ...(menuRow.value?.status === 'completed' && auth.can('refunds.process') ? [{ label: 'Catat laporan masalah', icon: 'alert', run: (row) => router.push({ name: 'AdminComplaints', query: { pesanan: row.order_number } }) }] : []),
    ...(menuRow.value?.refund ? [{ label: menuRow.value.refund.choice === 'refund' ? 'Lihat refund' : 'Lihat retur', icon: menuRow.value.refund.choice === 'refund' ? 'undo' : 'redo', run: (row) => router.push(refundRoute(row.refund)) }] : []),
]);
const quantityOf = (row) => row.products.reduce((sum, item) => sum + item.quantity, 0);

// Pilihan massal (D-228), pola sama dengan Pengemasan: id pesanan -> bisa dicetak resinya. Bertahan saat pindah halaman atau ganti filter.
const BULK_LIMIT = 50; // sama dengan OrderController::BULK_LIMIT
// Kotak centang hanya untuk akun yang punya aksi massal (Terima, Proses, atau Cetak resi); akun lihat-saja tidak melihatnya.
const canSelect = computed(() => auth.can('orders.update_status') || auth.can('shipments.manage'));
const columns = computed(() => (canSelect.value ? COLUMNS : COLUMNS.filter((column) => column.key !== 'select')));
const selected = ref({});
const selectedIds = computed(() => Object.keys(selected.value));
const labelIds = computed(() => selectedIds.value.filter((id) => selected.value[id]));
const allOnPage = computed(() => rows.value.length > 0 && rows.value.every((row) => row.id in selected.value));
const someOnPage = computed(() => rows.value.some((row) => row.id in selected.value));
function toggle(row) {
    const next = { ...selected.value };
    if (row.id in next) delete next[row.id];
    else next[row.id] = canPrint(row);
    selected.value = next;
}
function toggleAll() {
    const next = { ...selected.value };
    for (const row of rows.value) {
        if (allOnPage.value) delete next[row.id];
        else next[row.id] = canPrint(row);
    }
    selected.value = next;
}
function onBulkDone(doneIds) {
    const next = { ...selected.value };
    for (const id of doneIds) delete next[id];
    selected.value = next;
    load();
}
const printLabels = () => window.open(router.resolve({ name: 'AdminOrderLabels', query: { ids: labelIds.value.join(',') } }).href, '_blank', 'noopener');

const dialog = ref(null);
const detail = ref(null);
const detailError = ref('');
const proofDialog = ref(null);
const proof = ref(null);
const openProof = (url, i) => {
    proof.value = { url, number: i + 1 };
    proofDialog.value.showModal();
};
// Detail pesanan ikut ?buka=<id>: bisa dibagikan, ditandai, dan bertahan saat halaman dimuat ulang. replace, bukan push, supaya riwayat browser tidak penuh.
const opened = ref(false);
const setBuka = (id) => router.replace({ query: { ...route.query, buka: id ? String(id) : undefined } });

const historyLabel = (history) => HISTORY_LABELS[history.status_type]?.[history.to_status] || history.to_status;
const HISTORY_TONE = { order: 'bg-info-surface text-info', payment: 'bg-success-surface text-success', shipping: 'bg-warning-surface text-warning' };
const SOURCE_NAME = { biteship_webhook: 'Biteship', midtrans: 'Midtrans', midtrans_webhook: 'Midtrans', doku_webhook: 'DOKU' };
const historyActor = (history) => history.actor || SOURCE_NAME[history.source] || 'Sistem';

const PAYMENT_TONE = { pending: 'warn', paid: 'ok', expired: 'neutral', cancelled: 'bad', refund_pending: 'warn', refunded: 'neutral' };
const orderTone = (status) => ORDER_STATUS_TONE[status] || 'neutral';
const DOT_CLASS = { ok: 'bg-success', info: 'bg-info', warn: 'bg-warning', bad: 'bg-error', neutral: 'bg-secondary' };
const carrierOf = (status) => CARRIER_STATUS[status] || null;

// Ringkasan pengiriman: status paket dari Biteship bila ada, kalau tidak status internal.
const shippingBadge = computed(() => {
    const carrier = carrierOf(detail.value?.shipment?.status);
    if (detail.value?.shipment?.provider === 'biteship' && carrier) return carrier;
    return { label: SHIPPING_STATUS[detail.value?.shipping_status] || detail.value?.shipping_status, tone: detail.value?.shipping_status === 'delivered' ? 'ok' : 'neutral' };
});
const shipment = computed(() => detail.value?.shipment || null);
const courierName = computed(() => `${detail.value.shipping_courier.toUpperCase()} ${detail.value.shipping_service.toUpperCase()}`);
const timeline = computed(() => [...(detail.value?.histories || [])].reverse());

const copied = ref(false);
let copyTimer;
async function copyWaybill() {
    try {
        await navigator.clipboard.writeText(detail.value.waybill_id);
        copied.value = true;
        clearTimeout(copyTimer);
        copyTimer = setTimeout(() => { copied.value = false; }, 1600);
    } catch { /* clipboard ditolak browser: nomor tetap bisa disalin manual */ }
}

// Tab Catatan internal dan Riwayat status. Lencana menghitung yang baru sejak tab itu terakhir dibuka; kunjungan pertama jadi titik awal.
const tab = ref('notes');
const TABS = [{ key: 'notes', label: 'Catatan internal' }, { key: 'history', label: 'Riwayat status' }];
const seen = ref({ notes: undefined, history: undefined });
const counts = ref({ notes: undefined, history: undefined });
const seenKey = () => `tuffero:order-seen:${detail.value?.id}`;

function loadSeen() {
    try { seen.value = { notes: undefined, history: undefined, ...JSON.parse(localStorage.getItem(seenKey()) || '{}') }; } catch { seen.value = { notes: undefined, history: undefined }; }
}
function markSeen(key) {
    if (counts.value[key] === undefined) return;
    seen.value = { ...seen.value, [key]: counts.value[key] };
    try { localStorage.setItem(seenKey(), JSON.stringify(seen.value)); } catch { /* penyimpanan penuh atau diblokir: lencana hanya tidak diingat */ }
}
function setCount(key, total) {
    counts.value = { ...counts.value, [key]: total };
    if (seen.value[key] === undefined || tab.value === key) markSeen(key);
}
const unseen = (key) => (counts.value[key] === undefined || seen.value[key] === undefined ? 0 : Math.max(0, counts.value[key] - seen.value[key]));

function selectTab(key) {
    tab.value = key;
    markSeen(key);
}
function tabKeys(event) {
    const dir = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
    if (!dir) return;
    event.preventDefault();
    const next = TABS[(TABS.findIndex((t) => t.key === tab.value) + dir + TABS.length) % TABS.length].key;
    selectTab(next);
    nextTick(() => document.getElementById(`order-tab-${next}`)?.focus());
}

async function loadDetail(id) {
    detailError.value = '';
    try {
        const { data } = await api.get(`/admin/orders/${id}`);
        detail.value = data.data;
    } catch (e) {
        detailError.value = apiError(e).message;
    }
}

async function open(order) {
    opened.value = true;
    detail.value = null;
    counts.value = { notes: undefined, history: undefined };
    tab.value = 'notes';
    if (String(route.query.buka || '') !== String(order.id)) setBuka(order.id);
    dialog.value.showModal();
    await loadDetail(order.id);
    loadSeen();
    setCount('history', detail.value?.histories?.length ?? 0);
}

function onClose() {
    opened.value = false;
    if (route.query.buka) setBuka(null);
}
watch(() => route.query.buka, (id) => {
    if (id && !opened.value) open({ id });
    else if (!id && opened.value) dialog.value.close();
});
onMounted(() => { if (route.query.buka) open({ id: route.query.buka }); });

async function refresh() {
    await loadDetail(detail.value.id);
    setCount('history', detail.value?.histories?.length ?? 0);
    await load();
}

</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Pesanan" description="Status pembayaran berubah hanya dari notifikasi gateway pembayaran yang terverifikasi." />
    <TableToolbar v-model="search" placeholder="Cari nomor, nama, email, atau HP">
      <FilterSelect v-model="filter.payment_status" label="Pembayaran" :options="PAYMENT_STATUS" />
      <FilterSelect v-if="auth.can('orders.review_alert')" v-model="filter.review" label="Tinjauan" :options="REVIEW_FILTER" />
      <FilterSelect v-if="auth.can('refunds.view')" v-model="filter.refund" label="Refund/Retur" :options="REFUND_FILTER" />
    </TableToolbar>
  </div>

  <div class="mt-space-md flex flex-wrap justify-center gap-2 md:gap-3" role="group" aria-label="Status pesanan">
    <button
      v-for="g in GROUPS"
      :key="g.count"
      type="button"
      :aria-pressed="filter.group === g.key"
      class="flex min-h-11 cursor-pointer items-center gap-2 whitespace-nowrap rounded-full border pl-4 pr-1.5 text-label-md transition-[background-color,color,scale] duration-150 ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]"
      :class="filter.group === g.key ? 'border-accent bg-accent text-primary shadow-sm' : 'border-secondary/35 bg-surface text-secondary hover:bg-accent-tint-15 hover:text-primary'"
      @click="filter.group = g.key"
    >
      {{ g.label }}
      <span v-if="meta.counts" class="grid h-8 min-w-8 place-items-center rounded-full px-1.5 text-body-md font-bold tabular-nums" :class="filter.group === g.key ? 'bg-white text-primary' : 'bg-accent-tint-15 text-primary'">{{ meta.counts[g.count] }}</span>
    </button>
  </div>

  <!-- Bilah melayang: warna kebalikan halaman, selalu terlihat saat menggulir. Di HP duduk di atas menu bawah. -->
  <Transition name="dock">
    <div v-if="selectedIds.length" role="region" aria-label="Pilihan massal" class="bulk-dock fixed inset-x-3 z-40 mx-auto flex w-fit max-w-[calc(100vw-1.5rem)] flex-wrap items-center justify-center gap-2 rounded-3xl bg-primary p-2 text-surface shadow-float">
      <p class="flex items-center gap-2 px-2 text-label-md" role="status">
        <span class="grid h-8 min-w-8 place-items-center rounded-full bg-accent px-1.5 font-bold tabular-nums text-primary">{{ selectedIds.length }}</span>dipilih
      </p>
      <BulkOrderActions :ids="selectedIds" :printable="labelIds" @done="onBulkDone" />
      <button v-if="auth.can('shipments.manage')" type="button" :disabled="selectedIds.length > BULK_LIMIT || !labelIds.length" :title="labelIds.length ? '' : 'Belum ada pesanan terpilih yang punya resi'" class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full border border-current/40 px-4 text-label-md transition-[background-color,scale] duration-150 ease-out-strong hover:bg-accent/20 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent active:scale-[0.97] disabled:opacity-60" @click="printLabels">
        <AdminIcon name="printer" :size="16" /><span class="max-sm:hidden">Cetak resi</span><span class="sm:hidden">Resi</span> ({{ labelIds.length }})
      </button>
      <button type="button" class="grid size-10 cursor-pointer place-items-center rounded-full transition-colors hover:bg-accent/20 focus-visible:outline-2 focus-visible:outline-accent" data-close aria-label="Hapus pilihan" title="Hapus pilihan" @click="selected = {}"><AdminIcon name="x" :size="18" /></button>
      <p v-if="selectedIds.length > BULK_LIMIT" class="basis-full text-center text-body-sm">Maksimal {{ BULK_LIMIT }} pesanan sekali jalan. Kurangi pilihan Anda.</p>
    </div>
  </Transition>
  <label v-if="canSelect && rows.length" class="mt-space-md flex min-h-10 items-center gap-3 text-label-md xl:hidden">
    <input type="checkbox" class="size-5 cursor-pointer accent-primary" :checked="allOnPage" :indeterminate.prop="someOnPage && !allOnPage" @change="toggleAll">
    Pilih semua pesanan di halaman ini
  </label>

  <DataTable
    v-model:page="page"
    v-model:per-page="perPage"
    class="orders-table mt-space-md"
    min-width="min-w-[860px]"
    caption="Daftar pesanan"
    empty-text="Belum ada pesanan."
    :columns="columns"
    :rows="rows"
    :meta="meta"
    :loading="loading"
    :error="error"
    :row-class="holdRowClass"
    @retry="load"
  >
    <template #head-select>
      <input type="checkbox" class="mx-auto block size-5 cursor-pointer accent-primary" :checked="allOnPage" :indeterminate.prop="someOnPage && !allOnPage" aria-label="Pilih semua pesanan di halaman ini" @change="toggleAll">
    </template>
    <template #cell-select="{ row }">
      <input type="checkbox" class="mx-auto block size-5 cursor-pointer accent-primary" :checked="row.id in selected" :aria-label="`Pilih pesanan ${row.order_number}`" @change="toggle(row)">
    </template>
    <template #cell-order_number="{ row }">
      <button type="button" class="whitespace-nowrap font-mono underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="open(row)">{{ row.order_number }}</button>
      <span class="mt-0.5 block whitespace-nowrap text-label-sm text-secondary" :title="formatDate(row.created_at)">{{ timeAgo(row.created_at) }}</span>
    </template>
    <template #cell-customer_name="{ row }">
      <span class="block">{{ row.customer_name }}</span>
      <span v-if="row.repeat_order" class="mt-1 inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-success-surface px-2 py-0.5 text-label-sm text-success" :title="`${row.completed_orders} pesanan selesai atas nomor WhatsApp ini`"><AdminIcon name="sparkles" :size="12" />Repeat order</span>
    </template>
    <template #cell-products="{ row }">
      <span v-if="!row.products.length" class="text-secondary">0 produk</span>
      <button
        v-else
        type="button"
        class="inline-flex min-h-11 cursor-pointer flex-col items-center justify-center gap-1 rounded-xl px-2 py-1 transition-[background-color,scale] duration-150 ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary active:scale-[0.97] max-lg:items-start"
        aria-haspopup="dialog"
        :aria-expanded="productsOpen(row)"
        :aria-label="`Lihat ${quantityOf(row)} produk pesanan ${row.order_number}`"
        @pointerdown="pressProducts(row)"
        @click="toggleProducts(row, $event)"
      >
        <span class="flex items-center gap-1 whitespace-nowrap">{{ quantityOf(row) }} produk<AdminIcon name="chevron-down" :size="14" class="transition-transform duration-150 ease-out-strong" :class="productsOpen(row) && 'rotate-180'" /></span>
        <span class="flex gap-1">
          <template v-for="(item, i) in row.products.slice(0, 3)" :key="i">
            <img v-if="item.image" :src="item.image" alt="" class="size-8 rounded-md border border-border object-cover" loading="lazy">
            <span v-else class="grid size-8 place-items-center rounded-md border border-border text-secondary" aria-hidden="true"><AdminIcon name="box" :size="16" /></span>
          </template>
        </span>
      </button>
    </template>
    <template #cell-status="{ row }">
      <span class="inline-flex whitespace-nowrap rounded-full px-3 py-1 text-label-sm" :class="orderBadge(row.status)">{{ ORDER_STATUS[row.status] || row.status }}</span>
      <span class="mt-1 block text-label-sm text-secondary">Bayar: {{ PAYMENT_STATUS[row.payment_status] || row.payment_status }}</span>
      <!-- Pengajuan refund/retur (D-269); field `refund` hanya dikirim ke pemegang refunds.view. -->
      <span v-if="row.refund" class="refund-badge mt-1 flex items-center justify-center gap-1 @max-5xl:justify-start">
        <RouterLink
          :to="refundRoute(row.refund)"
          class="relative inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-1 text-label-sm underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary pointer-coarse:after:absolute pointer-coarse:after:-inset-y-2.5 pointer-coarse:after:inset-x-0"
          :class="TONE_CLASS[refundBadge(row.refund).tone]"
        >{{ refundBadge(row.refund).label }}</RouterLink>
        <span v-if="row.refund.others" class="text-label-sm text-secondary"><span aria-hidden="true">+{{ row.refund.others }}</span><span class="sr-only">dan {{ row.refund.others }} pengajuan lain</span></span>
      </span>
      <span v-if="row.hold" class="mt-1 flex items-center justify-center gap-1 whitespace-nowrap text-label-sm text-warning @max-5xl:justify-start"><AdminIcon name="alert" :size="14" />{{ holdLabel(row.hold) }}</span>
      <span v-if="carrierOf(row.carrier_status)" class="mt-1 flex items-center justify-center gap-1.5 text-label-sm text-secondary @max-5xl:justify-start" title="Status paket dari Biteship">
        <i class="size-1.5 rounded-full" :class="DOT_CLASS[carrierOf(row.carrier_status).tone]" aria-hidden="true"></i>{{ carrierOf(row.carrier_status).label }}
      </span>
    </template>
    <template #cell-courier="{ row }">
      <span class="block whitespace-nowrap">{{ row.courier.toUpperCase() }}</span>
      <span class="block whitespace-nowrap text-label-sm text-secondary">{{ row.provider === 'biteship' ? 'Lewat Biteship' : row.provider ? 'Resi manual' : 'Belum diproses' }}</span>
    </template>
    <template #cell-service="{ row }"><span class="whitespace-nowrap">{{ row.service.toUpperCase() }}</span></template>
    <template #cell-total="{ row }">
      <span class="whitespace-nowrap">{{ rupiah(row.total) }}</span>
      <!-- Penanda Rp1 juta ke atas yang belum ditinjau (D-132); merah dan teks berbeda bila lewat tenggat. -->
      <span v-if="row.review?.pending" class="mt-1 flex items-center justify-center gap-1 whitespace-nowrap text-label-sm @max-5xl:justify-start" :class="reviewOverdue(row) ? 'text-error' : 'text-warning'" :title="`Tenggat tinjau ${formatDate(row.review.due_at)}`">
        <AdminIcon name="alert" :size="14" />{{ reviewOverdue(row) ? 'Lewat tenggat' : 'Perlu ditinjau' }}
      </span>
    </template>
    <template #cell-actions="{ row }">
      <div class="inline-flex overflow-hidden rounded-lg shadow-sm">
        <button type="button" class="min-h-10 cursor-pointer whitespace-nowrap bg-accent px-2.5 text-primary text-label-md transition-colors duration-150 hover:bg-accent-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" :aria-label="`${rowAction(row).label} ${row.order_number}`" @click="rowAction(row).run()">{{ rowAction(row).label }}</button>
        <button type="button" class="grid min-h-10 w-10 cursor-pointer place-items-center rounded-r-lg border border-accent bg-accent-tint-15 text-primary transition-colors duration-150 hover:bg-accent/35 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" :aria-label="`Aksi lain ${row.order_number}`" aria-haspopup="true" :aria-expanded="menuOpen(row)" @pointerdown="pressMenu(row)" @click="toggleMenu(row, $event)">
          <AdminIcon name="chevron-down" :size="16" class="transition-transform duration-200 ease-out-strong motion-reduce:transition-none" :class="menuOpen(row) && 'rotate-180'" />
        </button>
      </div>
    </template>
  </DataTable>
  <p class="mt-2 flex items-center gap-2 text-label-sm text-secondary"><i class="inline-block h-3 w-5 rounded" :class="HOLD_ROW" aria-hidden="true"></i>Baris berwarna: pesanan ditahan (Hold) karena pengajuan pembatalan atau ditahan staf. Buka detail untuk melepasnya.</p>

  <!-- Ruang kosong supaya baris terakhir dan penomoran tidak tertutup bilah. -->
  <div v-if="selectedIds.length" class="h-32 sm:h-24" aria-hidden="true"></div>

  <div ref="productPop" popover role="dialog" aria-label="Produk dalam pesanan" class="product-pop fixed inset-auto m-0 max-h-72 w-80 max-w-[calc(100vw-1rem)] overflow-y-auto rounded-2xl border-0 bg-primary p-2 text-surface shadow-float" @toggle="syncProducts">
    <p class="px-2 py-1 text-label-sm opacity-75">{{ productRow?.order_number }}</p>
    <ul>
      <li v-for="(item, i) in productRow?.products" :key="i" class="flex items-center gap-3 rounded-xl px-2 py-2">
        <img v-if="item.image" :src="item.image" alt="" class="size-11 shrink-0 rounded-lg object-cover">
        <span v-else class="grid size-11 shrink-0 place-items-center rounded-lg border border-current/30" aria-hidden="true"><AdminIcon name="box" :size="18" /></span>
        <span class="min-w-0 flex-1 text-left">
          <span class="block text-label-md">{{ item.name }}</span>
          <span class="block text-label-sm opacity-75">{{ item.variant }}</span>
        </span>
        <span class="shrink-0 text-label-md tabular-nums">×{{ item.quantity }}</span>
      </li>
    </ul>
  </div>

  <div ref="menu" popover class="action-menu fixed inset-auto m-0 w-48 rounded-lg border border-border bg-surface p-2 text-primary shadow-float" @toggle="syncMenu">
    <ul class="flex flex-col gap-1">
      <li v-for="item in menuItems" :key="item.label">
        <button type="button" class="flex min-h-10 w-full cursor-pointer items-center gap-2 whitespace-nowrap rounded-md px-2 text-label-md transition-colors duration-150 hover:bg-accent-tint-20 focus-visible:outline-2 focus-visible:outline-primary" @click="fromMenu(item.run)"><AdminIcon :name="item.icon" :size="16" />{{ item.label }}</button>
      </li>
    </ul>
  </div>

  <AppModal ref="dialog" variant="read" size="4xl" :title="detail?.order_number || 'Detail pesanan'" subtitle="Detail pesanan" @close="onClose">
    <p v-if="detailError" role="alert" class="text-body-sm text-error">{{ detailError }}</p>
    <p v-else-if="!detail" role="status" class="text-secondary">Memuat detail...</p>
    <div v-else class="space-y-space-md text-body-sm">
      <!-- Ringkasan: total besar di kiri, tiga status di kanan -->
      <div class="grid gap-space-md rounded-3xl border border-border bg-gradient-to-br from-accent-tint-12 to-background/60 p-4 sm:p-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] lg:items-center">
        <div class="min-w-0">
          <p class="text-label-sm uppercase tracking-wide text-secondary">Total pesanan</p>
          <p class="mt-1 truncate font-heading text-headline-md tabular-nums">{{ rupiah(detail.total) }}</p>
          <p class="mt-1 text-secondary">{{ formatDate(detail.created_at) }} · {{ detail.items.length }} jenis item</p>
        </div>
        <dl class="grid gap-3 sm:grid-cols-3">
          <div class="max-sm:flex max-sm:items-center max-sm:justify-between max-sm:gap-3 rounded-2xl border border-primary bg-info-surface p-3 shadow-[4px_4px_0_0_var(--color-primary)] transition-[transform,translate,scale,box-shadow] duration-150 ease-out-strong [@media(hover:hover)]:hover:-translate-x-px [@media(hover:hover)]:hover:-translate-y-px [@media(hover:hover)]:hover:shadow-[6px_6px_0_0_var(--color-primary)]">
            <dt class="text-label-sm uppercase tracking-wide text-info">Pesanan</dt>
            <dd class="mt-1.5 max-sm:mt-0"><span class="inline-flex rounded-full px-3 py-1 text-label-md" :class="orderBadge(detail.status)">{{ ORDER_STATUS[detail.status] || detail.status }}</span></dd>
          </div>
          <div class="max-sm:flex max-sm:items-center max-sm:justify-between max-sm:gap-3 rounded-2xl border border-primary bg-accent-tint-20 p-3 shadow-[4px_4px_0_0_var(--color-primary)] transition-[transform,translate,scale,box-shadow] duration-150 ease-out-strong [@media(hover:hover)]:hover:-translate-x-px [@media(hover:hover)]:hover:-translate-y-px [@media(hover:hover)]:hover:shadow-[6px_6px_0_0_var(--color-primary)]">
            <dt class="text-label-sm uppercase tracking-wide text-primary">Pembayaran</dt>
            <dd class="mt-1.5 max-sm:mt-0"><span class="inline-flex rounded-full px-3 py-1 text-label-md" :class="paymentBadge(detail.payment_status)">{{ PAYMENT_STATUS[detail.payment_status] || detail.payment_status }}</span></dd>
          </div>
          <div class="max-sm:flex max-sm:items-center max-sm:justify-between max-sm:gap-3 rounded-2xl border border-primary bg-success-surface p-3 shadow-[4px_4px_0_0_var(--color-primary)] transition-[transform,translate,scale,box-shadow] duration-150 ease-out-strong [@media(hover:hover)]:hover:-translate-x-px [@media(hover:hover)]:hover:-translate-y-px [@media(hover:hover)]:hover:shadow-[6px_6px_0_0_var(--color-primary)]">
            <dt class="text-label-sm uppercase tracking-wide text-success">Pengiriman<template v-if="shipment?.provider === 'biteship'"> · Biteship</template></dt>
            <dd class="mt-1.5 max-sm:mt-0"><span class="inline-flex rounded-full px-3 py-1 text-label-md" :class="`${BADGE} ${SHIPPING_COLOR[shippingBadge.label] || 'bg-secondary'}`">{{ shippingBadge.label }}</span></dd>
          </div>
        </dl>
      </div>

      <!-- Dua kolom di layar lebar: pekerjaan (pengiriman, item) di kiri, konteks pelanggan dan riwayat di kanan -->
      <div class="grid items-start gap-space-md lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-space-md animate-rise">
      <OrderHoldCard :order="detail" @updated="refresh" />
      <OrderReviewCard v-if="detail.review" :order="detail" @updated="refresh" />
      <!-- Kartu pengiriman: kurir, resi, waktu, lalu aksi -->
      <section class="rounded-2xl border border-border p-4" aria-labelledby="od-ship">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 id="od-ship" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="truck" :size="20" />Pengiriman</h3>
          <span class="rounded-full bg-secondary-tint-12 px-2.5 py-1 text-label-sm">{{ courierName }}</span>
        </div>
        <div class="mt-space-sm flex flex-wrap items-center gap-2 rounded-xl bg-background/60 px-3 py-2.5">
          <div class="min-w-0 flex-1">
            <p class="text-label-sm uppercase tracking-wide text-secondary">Nomor resi</p>
            <p v-if="detail.waybill_id" class="truncate font-mono text-body-md">{{ detail.waybill_id }}</p>
            <p v-else class="text-secondary">Belum ada. Muncul setelah pesanan diproses.</p>
          </div>
          <button v-if="detail.waybill_id" type="button" class="flex min-h-10 items-center gap-1.5 rounded-full border border-border px-3 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]" @click="copyWaybill">
            <AdminIcon :name="copied ? 'check' : 'copy'" :size="16" />{{ copied ? 'Tersalin' : 'Salin' }}
          </button>
        </div>
        <dl v-if="detail.driver" class="mt-space-sm grid gap-2 sm:grid-cols-2">
          <div v-if="detail.driver.name"><dt class="text-secondary">Nama kurir</dt><dd class="text-label-md">{{ detail.driver.name }}</dd></div>
          <div v-if="detail.driver.phone">
            <dt class="text-secondary">WA kurir</dt>
            <dd class="text-label-md"><a class="inline-flex min-h-10 items-center underline underline-offset-4" :href="customerWaLink(detail.driver.phone, `Halo, kami dari Tuffero terkait paket resi ${detail.waybill_id || detail.order_number}.`)" target="_blank" rel="noopener noreferrer">{{ detail.driver.phone }}</a></dd>
          </div>
        </dl>
        <dl v-if="shipment?.shipped_at || shipment?.delivered_at" class="mt-space-sm grid gap-2 sm:grid-cols-2">
          <div v-if="shipment.shipped_at"><dt class="text-secondary">Dikirim</dt><dd class="text-label-md">{{ formatDate(shipment.shipped_at) }}</dd></div>
          <div v-if="shipment.delivered_at"><dt class="text-secondary">Diterima</dt><dd class="text-label-md">{{ formatDate(shipment.delivered_at) }}</dd></div>
        </dl>
        <!-- Foto bukti terima dari kurir (D-234); klik untuk ukuran penuh di modal -->
        <div v-if="detail.delivery_proofs?.length" class="mt-space-sm">
          <p class="text-label-sm uppercase tracking-wide text-secondary">Bukti terima kurir</p>
          <ul class="mt-2 flex flex-wrap gap-2">
            <li v-for="(url, i) in detail.delivery_proofs" :key="url">
              <button type="button" aria-haspopup="dialog" class="block cursor-zoom-in overflow-hidden rounded-xl border border-border focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="openProof(url, i)">
                <img :src="url" :alt="`Perbesar bukti terima kurir ${i + 1}`" loading="lazy" class="size-24 object-cover sm:size-28" />
              </button>
            </li>
          </ul>
        </div>
        <p v-else-if="shipment?.provider === 'biteship' && shipment?.status === 'delivered'" class="mt-space-sm text-body-sm text-secondary">Belum ada foto bukti terima dari kurir.</p>
        <div class="mt-space-sm"><OrderActions :order="detail" :show-waybill="false" @updated="refresh" /></div>
      </section>
      <section class="rounded-2xl border border-border p-4">
        <h3 class="font-heading text-headline-sm">Item</h3>
        <ul class="mt-1 space-y-1">
          <li v-for="item in detail.items" :key="item.sku" class="flex justify-between gap-space-md">
            <span>{{ item.quantity }} × {{ item.product_name }} <span class="font-mono text-secondary">{{ item.sku }}</span></span>
            <span class="whitespace-nowrap">{{ rupiah(item.line_total) }}</span>
          </li>
        </ul>
        <dl class="mt-space-sm space-y-1 border-t border-border pt-space-sm">
          <div class="flex justify-between"><dt class="text-secondary">Subtotal</dt><dd>{{ rupiah(detail.subtotal) }}</dd></div>
          <div v-if="detail.discount_total" class="flex justify-between"><dt class="text-secondary">Diskon</dt><dd>-{{ rupiah(detail.discount_total) }}</dd></div>
          <div class="flex justify-between"><dt class="text-secondary">Ongkir</dt><dd>{{ rupiah(detail.shipping_fee) }}</dd></div>
          <div v-if="detail.shipping_discount" class="flex justify-between text-success"><dt>Diskon ongkir <span class="font-mono">{{ detail.shipping_voucher_code }}</span></dt><dd>-{{ rupiah(detail.shipping_discount) }}</dd></div>
          <div class="flex justify-between text-label-md"><dt>Total</dt><dd>{{ rupiah(detail.total) }}</dd></div>
        </dl>
      </section>
      <section v-if="detail.finance" class="rounded-2xl border border-border p-4" aria-labelledby="finance-title">
        <h3 id="finance-title" class="font-heading text-headline-sm">Rincian keuangan</h3>
        <p v-if="detail.finance.cancelled" class="mt-1 rounded-xl bg-background/60 px-3 py-2 text-body-sm text-secondary">Pesanan dibatalkan: tidak masuk data keuangan (D-131). Angka di bawah hanya sebagai catatan.</p>
        <dl class="mt-1 space-y-1">
          <div class="flex justify-between gap-space-md"><dt class="text-secondary">Penjualan produk (subtotal)</dt><dd class="whitespace-nowrap">{{ rupiah(detail.finance.product_sales) }}</dd></div>
          <div v-if="detail.finance.voucher" class="flex justify-between gap-space-md"><dt class="text-secondary">Voucher</dt><dd class="whitespace-nowrap">{{ rupiah(-detail.finance.voucher) }}</dd></div>
          <div class="flex justify-between gap-space-md border-t border-border pt-1 text-label-md"><dt>Penjualan bersih produk</dt><dd class="whitespace-nowrap">{{ rupiah(detail.finance.net_sales) }}</dd></div>
          <div v-if="detail.finance.refunded" class="flex justify-between gap-space-md"><dt class="text-secondary">Retur/refund dikembalikan</dt><dd class="whitespace-nowrap">{{ rupiah(-detail.finance.refunded) }}</dd></div>
          <div class="flex justify-between gap-space-md"><dt class="text-secondary">Ongkir dibayar pelanggan</dt><dd class="whitespace-nowrap">{{ rupiah(detail.finance.shipping_paid) }}</dd></div>
          <div class="flex justify-between gap-space-md">
            <dt class="text-secondary">Ongkir ke kurir <span class="block text-body-sm">{{ detail.finance.shipped ? 'Perkiraan: tarif saat checkout, cek dashboard Biteship' : 'Belum ada resi, belum jadi biaya' }}</span></dt>
            <dd class="whitespace-nowrap">{{ rupiah(-detail.finance.courier_cost) }}</dd>
          </div>
          <div class="flex justify-between gap-space-md">
            <dt class="text-secondary">Biaya Midtrans <span class="block text-body-sm">{{ detail.finance.payment_fee === null ? `Tarif ${PAY_METHOD[detail.finance.payment_type] || detail.finance.payment_type || 'metode ini'} belum ada, tidak dihitung` : `Perkiraan ${PAY_METHOD[detail.finance.payment_type] || detail.finance.payment_type}, cek laporan settlement` }}</span></dt>
            <dd class="whitespace-nowrap">{{ detail.finance.payment_fee === null ? '-' : rupiah(-detail.finance.payment_fee) }}</dd>
          </div>
          <div class="flex justify-between gap-space-md border-t border-border pt-1 text-label-md"><dt>Pendapatan bersih</dt><dd class="whitespace-nowrap" :class="detail.finance.net_income < 0 ? 'text-error' : ''">{{ rupiah(detail.finance.net_income) }}</dd></div>
        </dl>
        <p class="mt-space-sm text-body-sm text-secondary">Dihitung dari harga jual produk, belum dikurangi modal barang.</p>
      </section>
      <CustomerHistory :url="`/admin/orders/${detail.id}/customer-history`" @navigate="dialog.close()" />
      <section v-if="detail.cancellations.length" class="rounded-2xl border border-border p-4">
        <h3 class="font-heading text-headline-sm">Pengajuan pembatalan</h3>
        <ul class="mt-1 space-y-1">
          <li v-for="item in detail.cancellations" :key="item.request_number"><span class="font-mono">{{ item.request_number }}</span>: {{ CANCELLATION_STATUS[item.status] || item.status }}</li>
        </ul>
      </section>
        </div>

        <div class="min-w-0 space-y-space-md animate-rise" style="animation-delay: 60ms">
          <section class="grid gap-space-md rounded-2xl border border-border p-4">
            <div class="flex items-start gap-3">
              <span class="grid size-11 shrink-0 place-items-center rounded-full bg-accent-tint-20 text-label-md text-primary" aria-hidden="true">{{ detail.customer_name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase() }}</span>
              <div class="min-w-0">
                <h3 class="font-heading text-headline-sm">Pemesan</h3>
                <p class="text-label-md">{{ detail.customer_name }}</p>
                <span v-if="detail.repeat_order" class="mt-1 inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-success-surface px-2 py-0.5 text-label-sm text-success" :title="`${detail.completed_orders} pesanan selesai atas nomor WhatsApp ini`"><AdminIcon name="sparkles" :size="12" />Repeat order</span>
                <p>{{ detail.customer_phone }}</p>
                <p class="break-all text-secondary">{{ detail.customer_email }}</p>
              </div>
            </div>
            <a
              v-if="auth.can('templates.manage') && customerWaLink(detail.customer_phone, `Halo ${detail.customer_name}, kami dari Tuffero terkait pesanan ${detail.order_number}.`)"
              :href="customerWaLink(detail.customer_phone, `Halo ${detail.customer_name}, kami dari Tuffero terkait pesanan ${detail.order_number}.`)"
              target="_blank"
              rel="noopener noreferrer"
              class="inline-flex min-h-10 items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]"
            ><AdminIcon name="chat" :size="16" />Hubungi pelanggan</a>
            <div class="border-t border-border pt-space-md">
              <h3 class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="pin" :size="18" />Alamat tujuan</h3>
              <p class="mt-1">{{ detail.shipping_address.street }}, {{ detail.shipping_address.district }}, {{ detail.shipping_address.city }}, {{ detail.shipping_address.province }} {{ detail.shipping_address.postal_code }}</p>
              <a v-if="detail.shipping_address.latitude != null" :href="`https://www.google.com/maps?q=${Number(detail.shipping_address.latitude)},${Number(detail.shipping_address.longitude)}`" target="_blank" rel="noopener noreferrer" class="mt-1 inline-flex min-h-10 items-center gap-1 text-label-md underline focus-visible:outline-2 focus-visible:outline-primary">Lihat titik rumah di peta</a>
              <!-- Titik wajib di checkout kecuali peta gagal dimuat: pesanan tanpa titik perlu ditanyakan arahnya lewat WhatsApp. -->
              <p v-else class="mt-1 text-label-md text-warning">Tanpa titik peta. Hubungi pembeli lewat WhatsApp bila kurir perlu arahan.</p>
            </div>
          </section>
      <ReplyPicker :url="`/admin/orders/${detail.id}/reply-templates`" />
      <FollowUps :url="`/admin/orders/${detail.id}/follow-ups`" />
        </div>
      </div>

      <!-- Dua tab: catatan staf dan riwayat. Panel memakai hidden supaya jumlah catatan tetap termuat untuk lencana -->
      <section aria-label="Catatan dan riwayat">
        <div class="relative grid grid-cols-2 rounded-full bg-secondary-tint-12 p-1" role="tablist" aria-label="Catatan dan riwayat" @keydown="tabKeys">
          <span class="pointer-events-none absolute inset-y-1 left-1 w-[calc(50%-0.25rem)] rounded-full bg-surface shadow-sm transition-transform duration-200 ease-out-strong motion-reduce:transition-none" :style="{ transform: tab === 'history' ? 'translateX(100%)' : 'translateX(0)' }" aria-hidden="true"></span>
          <button
            v-for="t in TABS"
            :id="`order-tab-${t.key}`"
            :key="t.key"
            type="button"
            role="tab"
            :aria-selected="tab === t.key"
            :aria-controls="`order-panel-${t.key}`"
            :tabindex="tab === t.key ? 0 : -1"
            class="relative flex min-h-10 items-center justify-center gap-2 rounded-full px-3 text-label-md transition-colors duration-[160ms] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            :class="tab === t.key ? 'text-primary' : 'text-secondary hover:text-primary'"
            @click="selectTab(t.key)"
          >
            {{ t.label }}
            <span v-if="unseen(t.key) && tab !== t.key" class="flex min-w-5 items-center justify-center rounded-full bg-accent px-1.5 text-label-sm text-primary motion-safe:animate-pop" :aria-label="`${unseen(t.key)} baru`">{{ unseen(t.key) }}</span>
          </button>
        </div>

        <div id="order-panel-notes" role="tabpanel" aria-labelledby="order-tab-notes" class="mt-space-sm" :hidden="tab !== 'notes'">
          <AdminComments :url="`/admin/orders/${detail.id}/comments`" @count="setCount('notes', $event)" />
        </div>

        <div id="order-panel-history" role="tabpanel" aria-labelledby="order-tab-history" class="mt-space-sm" :hidden="tab !== 'history'">
          <ol v-if="timeline.length" class="relative space-y-3 border-l border-border pl-5">
            <li v-for="(history, i) in timeline" :key="timeline.length - i" class="relative">
              <span class="absolute -left-[1.6rem] top-1.5 size-2.5 rounded-full border-2 border-surface" :class="i === 0 ? 'bg-accent' : 'bg-border'" aria-hidden="true"></span>
              <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <span class="rounded-full px-2 py-0.5 text-label-sm" :class="HISTORY_TONE[history.status_type] || TONE_CLASS.neutral">{{ HISTORY_TYPES[history.status_type] || history.status_type }}</span>
                <span class="text-label-md">{{ historyLabel(history) }}</span>
              </div>
              <p class="text-secondary">{{ formatDate(history.created_at) }} · {{ historyActor(history) }}</p>
              <p v-if="history.reason" class="mt-0.5">{{ history.reason }}</p>
            </li>
          </ol>
          <p v-else class="text-secondary">Belum ada riwayat.</p>
        </div>
      </section>
    </div>
  </AppModal>

  <AppModal ref="proofDialog" size="2xl" title="Bukti terima kurir" :subtitle="detail?.order_number" @close="proof = null">
    <img v-if="proof" :src="proof.url" :alt="`Bukti terima kurir ${proof.number}`" class="mx-auto max-h-[70dvh] max-w-full rounded-xl object-contain" />
  </AppModal>
</template>

<style scoped>
/* Tema gelap: bilah massal cokelat berbingkai emas, bukan blok putih yang menyilaukan. */
:global(html[data-theme='dark'] .bulk-dock) { --color-primary: #32251E; --color-surface: #F5F5F5; border: 1px solid #C6A15B; }
.bulk-dock { bottom: 16px; }
/* Selama ada pilihan, bilah ini menggantikan menu bawah HP (menu itu juga sudah bersembunyi saat kotak centang fokus). */
@media (max-width: 767px) {
    .bulk-dock { bottom: calc(10px + env(safe-area-inset-bottom)); }
    :global(body:has(.bulk-dock) .admin-bnav:not(.is-open)), :global(body:has(.bulk-dock) .cs-launcher) { opacity: 0; visibility: hidden; pointer-events: none; }
}
/* HP: dua baris. Jumlah, Proses sekaligus, tutup; lalu tiga aksi satuan sama lebar. */
@media (max-width: 639px) {
    .bulk-dock { width: auto; gap: 6px; }
    .bulk-dock::before { content: ''; order: 4; flex-basis: 100%; }
    .bulk-dock :deep(> button) { order: 5; flex: 1 1 0; justify-content: center; gap: 4px; padding-inline: 6px; white-space: nowrap; }
    .bulk-dock :deep(> button[data-main]) { order: 2; }
    .bulk-dock > button[data-close] { order: 3; flex: none; }
    .bulk-dock > p { order: 1; padding-inline: 0 2px; }
}
/* HP dan tablet: tiap pesanan satu kartu ringkas, bukan daftar label dan isi. */
@container (width < 64rem) {
    .orders-table :deep(tbody) { display: flex; flex-direction: column; gap: 10px; padding: 10px; }
    .orders-table :deep(tr:has(> .cell-actions)) { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: 'select order status' 'buyer buyer buyer' 'products products total' 'courier courier service' 'actions actions actions'; align-items: center; column-gap: 10px; row-gap: 10px; padding: 14px; border: 1px solid var(--color-border); border-radius: 18px; }
    .orders-table :deep(:where(tr:has(> .cell-actions)) > td) { position: static; display: block; min-width: 0; min-height: 0; margin: 0; padding: 0; border: 0; text-align: left; }
    .orders-table :deep(td .whitespace-nowrap) { white-space: nowrap; }
    .orders-table :deep(:where(tr:has(> .cell-actions)) > td::before) { content: none; }
    .orders-table :deep(td.cell-select) { grid-area: select; }
    .orders-table :deep(td.cell-order_number) { grid-area: order; }
    .orders-table :deep(td.cell-status) { grid-area: status; align-self: start; text-align: right; }
    .orders-table :deep(td.cell-status > span) { justify-content: flex-end; }
    .orders-table :deep(td.cell-customer_name) { grid-area: buyer; padding-top: 10px; border-top: 1px solid var(--color-border); font-weight: 600; }
    .orders-table :deep(td.cell-products) { grid-area: products; }
    .orders-table :deep(td.cell-total) { grid-area: total; align-self: end; text-align: right; font-size: 1.05rem; font-weight: 700; }
    .orders-table :deep(td.cell-total::before) { content: 'Total'; position: static; display: block; width: auto; color: var(--color-secondary); font-size: 0.75rem; font-weight: 500; }
    .orders-table :deep(td.cell-courier) { grid-area: courier; }
    .orders-table :deep(td.cell-courier > span) { display: inline; margin-right: 6px; }
    .orders-table :deep(td.cell-service) { grid-area: service; text-align: right; }
    .orders-table :deep(td.cell-actions) { grid-area: actions; }
    .orders-table :deep(td.cell-actions > div) { display: flex; }
    .orders-table :deep(td.cell-actions > div > button:first-child) { flex: 1; min-height: 44px; }
    .orders-table :deep(td.cell-actions > div > button:last-child) { width: 52px; min-height: 44px; }
}
/* Kartu HP dengan badge refund/retur: status turun ke baris sendiri supaya tidak menimpa nomor dan waktu pesanan. */
@container (width < 36rem) {
    .orders-table :deep(tr:has(> .cell-actions):has(.refund-badge)) { grid-template-areas: 'select order order' 'status status status' 'buyer buyer buyer' 'products products total' 'courier courier service' 'actions actions actions'; }
    .orders-table :deep(tr:has(.refund-badge) > td.cell-status) { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; text-align: left; }
    .orders-table :deep(tr:has(.refund-badge) > td.cell-status > span) { margin-top: 0; justify-content: flex-start; }
}
.dock-enter-active, .dock-leave-active { transition: opacity 180ms ease, translate 220ms cubic-bezier(0.23, 1, 0.32, 1); }
.dock-enter-from, .dock-leave-to { opacity: 0; translate: 0 16px; }
@media (prefers-reduced-motion: reduce) { .dock-enter-from, .dock-leave-to { translate: 0; } }
/* Tumbuh dari tombolnya (transform-origin diisi place()); tutupnya langsung. */
.product-pop:popover-open { opacity: 1; scale: 1; transition: opacity 150ms cubic-bezier(0.23, 1, 0.32, 1), scale 150ms cubic-bezier(0.23, 1, 0.32, 1); }
@starting-style { .product-pop:popover-open { opacity: 0; scale: 0.95; } }
@media (prefers-reduced-motion: reduce) { .product-pop:popover-open { transition-property: opacity; } }

/* Menu aksi terbuka dari atas, lalu isinya turun berurutan dan ikonnya membesar. */
.action-menu:popover-open { scale: 1 1; transition: scale 160ms cubic-bezier(0.23, 1, 0.32, 1); }
.action-menu li { transition: opacity 180ms ease, translate 220ms cubic-bezier(0.23, 1, 0.32, 1); }
.action-menu li :deep(svg) { transition: scale 220ms cubic-bezier(0.23, 1, 0.32, 1); }
.action-menu li:nth-child(1), .action-menu li:nth-child(1) :deep(svg) { transition-delay: 60ms; }
.action-menu li:nth-child(2), .action-menu li:nth-child(2) :deep(svg) { transition-delay: 110ms; }
.action-menu li:nth-child(3), .action-menu li:nth-child(3) :deep(svg) { transition-delay: 150ms; }
.action-menu li:nth-child(4), .action-menu li:nth-child(4) :deep(svg) { transition-delay: 180ms; }
@starting-style {
    .action-menu:popover-open { scale: 1 0; }
    .action-menu:popover-open li { opacity: 0; translate: 0 -12px; }
    .action-menu:popover-open li :deep(svg) { scale: 0; }
}
@media (prefers-reduced-motion: reduce) { .action-menu:popover-open, .action-menu li, .action-menu li :deep(svg) { transition: none; } }
</style>
