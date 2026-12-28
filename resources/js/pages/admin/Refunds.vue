<script setup>
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import DataTable from '../../components/ui/DataTable.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import { useDataTable } from '../../composables/useDataTable';
import { formatDate } from '../../utils/datetime';
import { REFUND_REASON, REFUND_STATUS_TONE, refundStatusLabel, rupiah } from '../../utils/orderLabels';

// Pengajuan barang bermasalah (retur produk utuh hanya data lama, D-246). Alur: CS menghubungi pelanggan dan memeriksa bukti, Admin Toko
// memutuskan, CS menyelesaikan sesuai pilihan pelanggan. Uang hanya keluar lewat transfer manual atau tombol refund Midtrans oleh staf.
// D-249: satu halaman untuk dua menu menurut pilihan pelanggan: Refund (dana kembali) dan Retur & Tukar (kirim ulang, tukar, voucher).
const COLUMNS = [
    { key: 'refund_number', label: 'Pengajuan' },
    { key: 'order_number', label: 'Pesanan' },
    { key: 'reason_type', label: 'Masalah' },
    { key: 'requested_amount', label: 'Nilai' },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: 'Aksi' },
];

// Penyaring cepat per tahap, urut sesuai alur. Angka dari server dan tidak ikut pencarian.
const TABS = [
    { value: '', label: 'Semua' },
    { value: 'submitted', label: 'Perlu diproses' },
    { value: 'awaiting_evidence', label: 'Menunggu bukti' },
    { value: 'under_review', label: 'Menunggu keputusan' },
    { value: 'approved', label: 'Disetujui' },
    { value: 'refunded', label: 'Selesai' },
    { value: 'rejected', label: 'Ditolak' },
    { value: 'cancelled', label: 'Dibatalkan' },
];

const KINDS = {
    refund: {
        title: 'Refund',
        detail: 'AdminRefundDetail',
        description: 'Pelanggan memilih dana kembali. CS memeriksa bukti, Admin Toko memutuskan, lalu CS mengembalikan dana lewat Midtrans atau transfer manual. Sistem tidak mengembalikan dana tanpa tindakan staf.',
        search: 'Cari nomor refund, pesanan, atau nama',
        empty: 'Belum ada pengajuan dana kembali.',
        finish: 'Dana dikembalikan lewat tombol Midtrans (kartu, QRIS, GoPay, ShopeePay) atau transfer manual ke rekening atas nama pemesan. Rekening tidak disimpan di sistem.',
    },
    replacement: {
        title: 'Retur & Tukar',
        detail: 'AdminReplacementDetail',
        description: 'Pelanggan memilih kirim ulang, tukar produk, atau voucher. CS memeriksa bukti, Admin Toko memutuskan, lalu CS mencatat resi pengganti atau kode voucher. Tanpa transfer dana.',
        search: 'Cari nomor pengajuan, pesanan, atau nama',
        empty: 'Belum ada pengajuan kirim ulang, tukar, atau voucher.',
        finish: 'Kirim ulang dan tukar produk selesai saat resi pengganti dicatat; voucher selesai saat kodenya dicatat. Untuk salah kirim, produk yang benar dikirim setelah barang yang salah tiba.',
    },
};
const route = useRoute();
const kind = computed(() => (route.meta.kind === 'replacement' ? 'replacement' : 'refund'));
const copy = computed(() => KINDS[kind.value]);

const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/refunds', { filters: { status: '' }, params: () => ({ kind: kind.value }) });
// Dua menu memakai komponen yang sama: pindah menu = mulai dari tab Semua dan halaman 1.
watch(kind, () => {
    page.value = 1;
    if (filter.status) filter.status = '';
    else load();
});

const counts = computed(() => meta.value.counts || {});
const countOf = (tab) => (tab.value === '' ? Object.values(counts.value).reduce((sum, n) => sum + Number(n), 0) : Number(counts.value[tab.value] || 0));
const toneOf = (row) => REFUND_STATUS_TONE[row.status] || 'neutral';
const isReturn = (row) => row.reason_type === 'return_unopened';

const press = 'transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]';
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader :title="copy.title" :description="copy.description" />
    <TableToolbar v-model="search" :placeholder="copy.search" />
  </div>

  <!-- aturan yang berlaku, ringkas -->
  <details class="mt-space-md rounded-2xl border border-border bg-surface px-4 py-3 text-body-sm shadow-card">
    <summary class="flex min-h-8 pointer-coarse:min-h-11 cursor-pointer items-center gap-2 text-label-md"><AdminIcon name="info" :size="16" />Aturan yang berlaku</summary>
    <ul class="mt-2 grid gap-1.5 text-secondary sm:grid-cols-2">
      <li><strong class="text-primary">Barang rusak, salah kirim, kurang, tidak layak:</strong> paling lambat 7 hari setelah diterima (D-043).</li>
      <li><strong class="text-primary">Bukti wajib:</strong> minimal 1 foto atau video; video unboxing jelas mulai dari nomor resi, paket masih tersegel, sampai produk di dalamnya.</li>
      <li><strong class="text-primary">Barang dikirim balik</strong> untuk salah kirim, rusak, dan tidak layak konsumsi, dengan ongkir Tuffero. Penyelesaian menunggu barang tiba dan sesuai (D-239, D-246).</li>
      <li><strong class="text-primary">Pilihan pelanggan</strong> menentukan menu: dana kembali di Refund, kirim ulang, tukar, dan voucher di Retur &amp; Tukar. CS bisa mengubahnya sampai Admin Toko memutuskan (D-249).</li>
      <li><strong class="text-primary">Penyelesaian:</strong> {{ copy.finish }}</li>
      <li><strong class="text-primary">Batas proses:</strong> paling lama 7 hari sejak pengajuan. Lewat batas, sistem hanya menandai.</li>
    </ul>
  </details>

  <!-- penyaring per tahap -->
  <div class="mt-space-md -mx-1 overflow-x-auto px-1 pb-1" role="group" aria-label="Saring menurut tahap">
    <div class="flex w-max gap-2">
      <button
        v-for="tab in TABS"
        :key="tab.value"
        type="button"
        :aria-pressed="filter.status === tab.value"
        :class="`inline-flex min-h-10 items-center gap-2 whitespace-nowrap rounded-full border px-4 text-label-md ${press} ${filter.status === tab.value ? 'border-primary bg-accent text-primary' : 'border-border bg-surface hover:bg-accent-tint-15'}`"
        @click="filter.status = tab.value"
      >
        {{ tab.label }}
        <span class="min-w-6 rounded-full px-1.5 py-0.5 text-center text-label-sm tabular-nums" :class="filter.status === tab.value ? 'bg-surface/70' : 'bg-secondary-tint-12'">{{ countOf(tab) }}</span>
      </button>
    </div>
  </div>

  <DataTable
    v-model:page="page"
    v-model:per-page="perPage"
    class="mt-space-md"
    :caption="`Daftar pengajuan ${copy.title}`"
    :empty-text="copy.empty"
    min-width="min-w-[880px]"
    :columns="COLUMNS"
    :rows="rows"
    :meta="meta"
    :loading="loading"
    :error="error"
    @retry="load"
  >
    <template #cell-refund_number="{ row }">
      <span class="block whitespace-nowrap font-mono">{{ row.refund_number }}</span>
      <span class="block whitespace-nowrap text-body-sm text-secondary">Diajukan {{ formatDate(row.created_at) }}</span>
    </template>
    <template #cell-order_number="{ row }">
      <span class="block whitespace-nowrap font-mono">{{ row.order_number }}</span>
      <span class="block whitespace-nowrap text-body-sm text-secondary">{{ row.customer_name }}</span>
    </template>
    <template #cell-reason_type="{ row }">
      <span class="block whitespace-nowrap">{{ REFUND_REASON[row.reason_type] || row.reason_type }}</span>
      <span v-if="kind === 'replacement'" class="block whitespace-nowrap text-label-sm text-secondary">{{ row.customer_choice === 'voucher' ? 'Voucher' : row.reason_type === 'wrong_item' ? 'Tukar produk' : 'Kirim ulang' }}</span>
      <span v-else class="block whitespace-nowrap text-label-sm text-secondary">{{ isReturn(row) ? 'Retur utuh (lama)' : 'Dana kembali' }}</span>
    </template>
    <template #cell-requested_amount="{ row }">
      <span class="block whitespace-nowrap text-label-md tabular-nums">{{ rupiah(row.total_refund) }}</span>
      <span v-if="row.estimate" class="block whitespace-nowrap text-label-sm text-secondary">{{ kind === 'replacement' ? 'nilai barang' : row.estimate.return_fee > 0 ? 'perkiraan, dipotong ongkir retur' : row.estimate.shipping > 0 ? 'perkiraan, termasuk ongkir' : 'perkiraan' }}</span>
      <span v-else-if="row.return_fee > 0" class="block whitespace-nowrap text-label-sm text-secondary">dipotong ongkir retur</span>
      <span v-else-if="row.shipping_amount > 0" class="block whitespace-nowrap text-label-sm text-secondary">termasuk ongkir</span>
      <span v-else-if="row.approved_amount !== null && row.approved_amount !== row.requested_amount" class="block whitespace-nowrap text-label-sm text-secondary">diminta {{ rupiah(row.requested_amount) }}</span>
    </template>
    <template #cell-status="{ row }">
      <StatusBadge :tone="toneOf(row)">{{ refundStatusLabel(row.status, row.refund_method) }}</StatusBadge>
      <span v-if="row.awaiting_goods && row.status === 'approved'" class="mt-1 block text-label-sm text-secondary">Menunggu barang retur</span>
      <span v-if="row.is_overdue" class="mt-1 block text-label-sm text-error">Lewat batas proses</span>
    </template>
    <template #cell-actions="{ row }">
      <div class="flex items-center justify-center">
        <IconAction icon="eye" label="Buka rincian" :subject="row.refund_number" :to="{ name: copy.detail, params: { number: row.refund_number } }" />
      </div>
    </template>
  </DataTable>
</template>
