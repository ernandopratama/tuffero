<script setup>
import DataTable from '../../components/ui/DataTable.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import { formatDate } from '../../utils/datetime';
import { REFUND_REASON, RETURN_STATUS } from '../../utils/orderLabels';

// Barang retur yang dikirim balik pelanggan (D-239), untuk Gudang dan Admin Toko. Tanpa nominal dan kontak pelanggan (D-041).
// Pemeriksaan dilakukan di halaman rincian (foto bukti ikut tampil), bukan dari daftar.
const COLUMNS = [
    { key: 'refund_number', label: 'Retur' },
    { key: 'items', label: 'Barang' },
    { key: 'waybill_id', label: 'Kurir dan resi' },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: 'Aksi' },
];
const TABS = [{ value: '', label: 'Belum diperiksa' }, { value: '1', label: 'Sudah diperiksa' }];

const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/refund-returns', { filters: { done: '' } });

const toneOf = (row) => (row.received_condition === 'good' ? 'ok' : row.received_condition === 'problem' ? 'bad' : row.status === 'delivered' ? 'warn' : 'neutral');
const statusOf = (row) => (row.received_condition === 'good' ? 'Sesuai' : row.received_condition === 'problem' ? 'Bermasalah' : RETURN_STATUS[row.status] || row.status);

const press = 'transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Retur Masuk" description="Barang retur yang dikirim balik pelanggan. Periksa jumlah dan kondisinya saat tiba; dana pelanggan baru diproses setelah barang dinyatakan sesuai." />
    <TableToolbar v-model="search" placeholder="Cari nomor retur, pesanan, atau resi" />
  </div>

  <div class="mt-space-md flex flex-wrap gap-2" role="group" aria-label="Saring menurut pemeriksaan">
    <button
      v-for="tab in TABS"
      :key="tab.value"
      type="button"
      :aria-pressed="filter.done === tab.value"
      :class="`inline-flex min-h-10 pointer-coarse:min-h-11 items-center whitespace-nowrap rounded-full border px-4 text-label-md ${press} ${filter.done === tab.value ? 'border-primary bg-accent text-primary' : 'border-border bg-surface hover:bg-accent-tint-15'}`"
      @click="filter.done = tab.value"
    >{{ tab.label }}</button>
  </div>

  <DataTable
    v-model:page="page"
    v-model:per-page="perPage"
    class="mt-space-md"
    caption="Daftar barang retur"
    empty-text="Tidak ada barang retur."
    min-width="min-w-[820px]"
    :columns="COLUMNS"
    :rows="rows"
    :meta="meta"
    :loading="loading"
    :error="error"
    @retry="load"
  >
    <template #cell-refund_number="{ row }">
      <span class="block whitespace-nowrap font-mono">{{ row.refund_number }}</span>
      <span class="block whitespace-nowrap text-body-sm text-secondary">{{ row.order_number }} · {{ row.customer_name }}</span>
      <span class="block whitespace-nowrap text-label-sm text-secondary">{{ REFUND_REASON[row.reason_type] || row.reason_type }}</span>
    </template>
    <template #cell-items="{ row }">
      <span v-for="item in row.items" :key="item.name + item.variant" class="block">{{ item.quantity }} × {{ item.name }} <span class="text-secondary">{{ item.variant }}</span></span>
    </template>
    <template #cell-waybill_id="{ row }">
      <span class="block whitespace-nowrap">{{ row.courier_label }}</span>
      <span class="block whitespace-nowrap font-mono text-body-sm text-secondary">{{ row.waybill_id || 'Belum ada resi' }}</span>
    </template>
    <template #cell-status="{ row }">
      <StatusBadge :tone="toneOf(row)">{{ statusOf(row) }}</StatusBadge>
      <span v-if="row.received_at" class="mt-1 block text-label-sm text-secondary">{{ formatDate(row.received_at) }}. {{ row.received_note }}</span>
    </template>
    <template #cell-actions="{ row }">
      <div class="flex items-center justify-center gap-1">
        <IconAction icon="eye" label="Lihat detail" :subject="row.refund_number" :to="{ name: 'AdminRefundReturnDetail', params: { number: row.refund_number } }" />
        <IconAction v-if="!row.received_at" icon="check" label="Periksa barang" tone="primary" :subject="row.refund_number" :to="{ name: 'AdminRefundReturnDetail', params: { number: row.refund_number } }" />
      </div>
    </template>
  </DataTable>
</template>
