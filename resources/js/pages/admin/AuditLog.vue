<script setup>
import DataTable from '../../components/ui/DataTable.vue';
import FilterSelect from '../../components/ui/FilterSelect.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import { ACTIONS, TARGET_TYPES, actionLabel } from '../../utils/auditActions';
import PageHeader from '../../components/ui/PageHeader.vue';

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const COLUMNS = [
    { key: 'created_at', label: 'Waktu' },
    { key: 'actor', label: 'Pelaku' },
    { key: 'action', label: 'Aksi', card: 'title' },
    { key: 'target', label: 'Objek' },
    { key: 'changes', label: 'Perubahan' },
    { key: 'ip_address', label: 'IP' },
];
const KINDS = { changes: 'Perubahan data', login: 'Riwayat login staf' };

const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/audit-logs', { filters: { kind: '', action: '', type: '', from: '', to: '' }, perPage: 50 });

const dateClass = 'h-10 pointer-coarse:h-11 rounded-full border border-secondary bg-surface px-3 text-body-sm focus:border-primary focus:outline-2 focus:outline-offset-1 focus:outline-primary';

const targetText = (target) => {
    const [type, ...id] = String(target || '').split(' ');
    return [TARGET_TYPES[type] || type, ...id].join(' ');
};
const isLogin = (row) => row.action.startsWith('auth.');
const device = (row) => (row.changes?.browser ? `${row.changes.browser} di ${row.changes.os}` : '-');
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Audit Log" description="Riwayat perubahan penting dan masuk-keluar staf. Riwayat login disimpan 90 hari. Catatan ini tidak bisa diubah dari dashboard." />
    <TableToolbar v-model="search" placeholder="Cari nama pelaku">
      <FilterSelect v-model="filter.action" label="Jenis aksi" :options="ACTIONS" />
      <FilterSelect v-model="filter.type" label="Jenis objek" :options="TARGET_TYPES" />
      <FilterSelect v-model="filter.kind" label="Kategori" :options="KINDS" />
    </TableToolbar>
  </div>

  <fieldset class="mt-space-md flex flex-wrap items-center justify-end gap-2 max-sm:justify-start">
    <legend class="sr-only">Rentang tanggal (WIB)</legend>
    <label class="flex items-center gap-2 text-label-md text-secondary">Dari
      <input v-model="filter.from" type="date" :max="filter.to || undefined" :class="dateClass">
    </label>
    <label class="flex items-center gap-2 text-label-md text-secondary">Sampai
      <input v-model="filter.to" type="date" :min="filter.from || undefined" :class="dateClass">
    </label>
    <button v-if="filter.from || filter.to" type="button" class="inline-flex min-h-10 items-center rounded-full px-3 text-label-md text-secondary underline hover:text-primary focus-visible:outline-2 focus-visible:outline-primary" @click="filter.from = ''; filter.to = ''">Hapus tanggal</button>
  </fieldset>

  <DataTable
    v-model:page="page"
    v-model:per-page="perPage"
    min-width="min-w-[860px]"
    class="mt-space-lg"
    caption="Daftar audit log"
    empty-text="Belum ada catatan yang cocok."
    :columns="COLUMNS"
    :rows="rows"
    :meta="meta"
    :loading="loading"
    :error="error"
    @retry="load"
  >
    <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ dateFormat.format(new Date(row.created_at)) }}</span></template>
    <template #cell-actor="{ row }">{{ row.actor || 'Sistem' }}<span v-if="row.impersonator" class="block text-body-sm text-secondary">oleh Super Admin ({{ row.impersonator }})</span></template>
    <template #cell-action="{ row }">{{ actionLabel(row.action) }}</template>
    <template #cell-target="{ row }"><span class="whitespace-nowrap">{{ targetText(row.target) }}</span></template>
    <template #cell-changes="{ row }">
      <span v-if="isLogin(row)" class="block max-w-xs break-words text-secondary">{{ device(row) }}</span>
      <span v-else class="block max-w-xs break-words font-mono text-secondary">{{ row.changes ? JSON.stringify(row.changes) : '-' }}</span>
    </template>
    <template #cell-ip_address="{ row }"><span class="whitespace-nowrap">{{ row.ip_address || '-' }}</span></template>
  </DataTable>
</template>
