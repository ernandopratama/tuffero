<script setup>
import { reactive, ref } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import AppModal from '../../components/ui/AppModal.vue';
import DataTable from '../../components/ui/DataTable.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';
import { REFUND_REASON, RETURN_STATUS } from '../../utils/orderLabels';

// Barang retur yang dikirim balik pelanggan (D-239), untuk Gudang dan Admin Toko. Tanpa nominal dan kontak pelanggan (D-041).
const COLUMNS = [
    { key: 'refund_number', label: 'Retur' },
    { key: 'items', label: 'Barang' },
    { key: 'waybill_id', label: 'Kurir dan resi' },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: 'Aksi' },
];
const TABS = [{ value: '', label: 'Belum diperiksa' }, { value: '1', label: 'Sudah diperiksa' }];

const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/refund-returns', { filters: { done: '' } });

const dialog = ref(null);
const current = ref(null);
const form = reactive({ note: '' });
const busy = ref(false);
const formError = ref('');
const toneOf = (row) => (row.received_condition === 'good' ? 'ok' : row.received_condition === 'problem' ? 'bad' : row.status === 'delivered' ? 'warn' : 'neutral');
const statusOf = (row) => (row.received_condition === 'good' ? 'Sesuai' : row.received_condition === 'problem' ? 'Bermasalah' : RETURN_STATUS[row.status] || row.status);

function open(row) {
    current.value = row;
    form.note = '';
    formError.value = '';
    dialog.value.showModal();
}

async function check(condition) {
    busy.value = true;
    formError.value = '';
    try {
        await api.post(`/admin/refunds/${current.value.id}/received`, { condition, note: form.note || null }, { toast: condition === 'good' ? 'Barang dicatat sesuai.' : 'Barang dicatat bermasalah, Admin Toko dikabari.' });
        dialog.value.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        formError.value = Object.values(fields)[0]?.[0] || message;
    } finally {
        busy.value = false;
    }
}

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
      <div class="flex items-center justify-center">
        <IconAction v-if="!row.received_at" icon="check" label="Periksa barang" :subject="row.refund_number" @click="open(row)" />
        <span v-else class="text-secondary">-</span>
      </div>
    </template>
  </DataTable>

  <AppModal ref="dialog" title="Periksa barang retur" :subtitle="current ? `${current.refund_number}, pesanan ${current.order_number}` : ''">
    <form v-if="current" class="space-y-4" @submit.prevent>
      <ul class="divide-y divide-border rounded-2xl border border-border px-4 text-body-sm">
        <li v-for="item in current.items" :key="item.name + item.variant" class="flex justify-between gap-3 py-3"><span class="min-w-0">{{ item.name }} <span class="text-secondary">{{ item.variant }}</span></span><strong class="shrink-0 tabular-nums">{{ item.quantity }}</strong></li>
      </ul>
      <p class="text-body-sm text-secondary">{{ current.reason_type === 'return_unopened' ? 'Retur utuh: produk harus utuh dan segel belum dibuka.' : 'Salah kirim: pastikan barang yang kembali adalah barang yang salah terkirim.' }} Stok tidak berubah otomatis.</p>
      <label class="block text-label-md">Catatan (wajib bila bermasalah)<input v-model="form.note" maxlength="200" placeholder="Contoh: segel sudah terbuka" class="mt-1 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md focus:outline-2 focus:outline-primary"></label>
      <p v-if="formError" role="alert" class="flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ formError }}</p>
    </form>
    <template #footer>
      <button type="button" :disabled="busy || !form.note.trim()" :class="`inline-flex min-h-11 items-center rounded-full border border-error px-4 text-label-md text-error hover:bg-error-surface ${press}`" @click="check('problem')">Bermasalah</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="check('good')"><AdminIcon name="check" :size="16" />Barang sesuai</button>
    </template>
  </AppModal>
</template>
