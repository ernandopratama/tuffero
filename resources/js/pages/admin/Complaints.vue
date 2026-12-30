<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import AddButton from '../../components/ui/AddButton.vue';
import AppModal from '../../components/ui/AppModal.vue';
import DataTable from '../../components/ui/DataTable.vue';
import FormField from '../../components/ui/FormField.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import { useAuthStore } from '../../stores/auth';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';
import { REFUND_REASON } from '../../utils/orderLabels';
import { customerWaLink } from '../../utils/whatsapp';

// Laporan masalah yang dicatat CS (D-282, D-293). Refund/retur biasanya dimulai dari Chat Pelanggan; di sini untuk laporan lewat WhatsApp, email, atau telepon
// supaya batas klaimnya tidak habis. Status "Menunggu CS" tinggal sisa alur lama. Admin Toko dan Pemilik hanya melihat.
const COLUMNS = [
    { key: 'complaint_number', label: 'Laporan' },
    { key: 'order_number', label: 'Pesanan' },
    { key: 'message', label: 'Masalah' },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: 'Aksi' },
];
const TABS = [
    { value: '', label: 'Semua' },
    { value: 'waiting', label: 'Menunggu CS' },
    { value: 'opened', label: 'Form dibuka' },
    { value: 'closed', label: 'Ditutup' },
];
const REASONS = ['damaged', 'wrong_item', 'missing_item', 'not_fit_for_consumption', 'return_unopened', 'other'];

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/complaints', { filters: { status: '' } });

const canProcess = computed(() => auth.can('refunds.process'));
const counts = computed(() => meta.value.counts || {});
const countOf = (tab) => (tab.value === '' ? Object.values(counts.value).reduce((sum, n) => sum + Number(n), 0) : Number(counts.value[tab.value] || 0));
const statusOf = (row) => (row.is_expired ? { tone: 'neutral', label: 'Form kedaluwarsa' }
    : { waiting: { tone: 'warn', label: 'Menunggu CS' }, opened: { tone: 'ok', label: 'Form dibuka' }, closed: { tone: 'neutral', label: 'Ditutup' } }[row.status]);
const canOpen = (row) => canProcess.value && (row.status === 'waiting' || row.is_expired);
const contactLink = (row) => customerWaLink(row.customer_phone, `Halo ${row.customer_name}, kami dari Tuffero terkait laporan masalah pada pesanan ${row.order_number}.`);
const refundRoute = (refund) => ({ name: refund.choice === 'refund' ? 'AdminRefundDetail' : 'AdminReplacementDetail', params: { number: refund.number } });

const busy = ref(false);
const actionError = ref('');
const current = ref(null);
const openDialog = ref(null);
const closeDialog = ref(null);
const closeReason = ref('');

function ask(row, dialog) {
    current.value = row;
    actionError.value = '';
    closeReason.value = '';
    dialog.showModal();
}

async function act(path, body, dialog) {
    busy.value = true;
    actionError.value = '';
    try {
        await api.post(`/admin/complaints/${current.value.id}/${path}`, body);
        dialog.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        actionError.value = fields.reason?.[0] || fields.complaint?.[0] || message;
    } finally {
        busy.value = false;
    }
}

// Laporan yang masuk lewat WhatsApp, email, atau telepon. Waktunya diisi staf karena batas klaim dihitung sampai pelanggan melapor.
const nowWib = () => new Date(Date.now() + 7 * 3600 * 1000).toISOString().slice(0, 16);
const recordDialog = ref(null);
const form = reactive({ order_number: '', reason_type: '', message: '', reported_at: '' });
const formErrors = ref({});
const formError = ref('');

function openRecord(orderNumber = '') {
    Object.assign(form, { order_number: orderNumber, reason_type: '', message: '', reported_at: nowWib() });
    formErrors.value = {};
    formError.value = '';
    recordDialog.value.showModal();
}

async function submitRecord() {
    busy.value = true;
    formErrors.value = {};
    formError.value = '';
    try {
        await api.post('/admin/complaints', form);
        recordDialog.value.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        formErrors.value = fields;
        if (!Object.keys(fields).length) formError.value = message;
    } finally {
        busy.value = false;
    }
}

// Menu "Catat laporan masalah" di halaman Pesanan membawa nomornya di ?pesanan=.
onMounted(async () => {
    if (!route.query.pesanan || !canProcess.value) return;
    const number = String(route.query.pesanan);
    await router.replace({ query: {} });
    await nextTick();
    openRecord(number);
});

const press = 'transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary';
const ghostBtn = `inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Laporan Pelanggan" description="Refund dan retur diminta lewat Chat Pelanggan, dan izin yang Anda beri di sana ikut tercatat di sini. Catat sendiri hanya bila pelanggan melapor lewat WhatsApp, email, atau telepon. Form lalu bisa diisi dalam 3 hari." />
    <TableToolbar v-model="search" placeholder="Cari nomor laporan, pesanan, atau nama">
      <AddButton v-if="canProcess" label="Catat laporan" @click="openRecord()" />
    </TableToolbar>
  </div>

  <div class="mt-space-md -mx-1 overflow-x-auto px-1 pb-1" role="group" aria-label="Saring menurut status">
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
    caption="Daftar laporan pelanggan"
    empty-text="Belum ada laporan pelanggan."
    min-width="min-w-[960px]"
    :columns="COLUMNS"
    :rows="rows"
    :meta="meta"
    :loading="loading"
    :error="error"
    @retry="load"
  >
    <template #cell-complaint_number="{ row }">
      <span class="block whitespace-nowrap font-mono text-label-md">{{ row.complaint_number }}</span>
      <span class="block whitespace-nowrap text-body-sm text-secondary">Dilaporkan {{ formatDate(row.reported_at) }}</span>
      <span v-if="row.recorded_by" class="block text-label-sm text-secondary">Dicatat {{ row.recorded_by }}</span>
    </template>
    <template #cell-order_number="{ row }">
      <span class="block whitespace-nowrap font-mono">{{ row.order_number }}</span>
      <span class="block text-body-sm text-secondary">{{ row.customer_name }}</span>
    </template>
    <template #cell-message="{ row }">
      <span class="block text-label-md">{{ REFUND_REASON[row.reason_type] || row.reason_type }}</span>
      <span class="mx-auto mt-0.5 block max-w-sm whitespace-pre-line break-words text-body-sm">{{ row.message }}</span>
      <span v-if="row.closed_reason" class="mx-auto mt-2 block max-w-sm break-words rounded-xl bg-background/70 px-3 py-2 text-body-sm">
        <span class="block text-label-sm text-secondary">Alasan ditutup</span>{{ row.closed_reason }}
      </span>
    </template>
    <template #cell-status="{ row }">
      <StatusBadge :tone="statusOf(row).tone">{{ statusOf(row).label }}</StatusBadge>
      <span v-if="row.status === 'waiting'" class="mt-1 block text-label-sm" :class="row.is_overdue ? 'text-error' : 'text-secondary'">{{ row.is_overdue ? 'Lewat batas' : 'Batas' }} {{ formatDate(row.due_at) }}</span>
      <span v-else-if="row.status === 'opened'" class="mt-1 block text-label-sm text-secondary">Berlaku sampai {{ formatDate(row.expires_at) }}</span>
      <span v-if="row.opened_by || row.closed_by" class="mt-1 block text-label-sm text-secondary">oleh {{ row.closed_by || row.opened_by }}</span>
      <RouterLink v-for="refund in row.refunds" :key="refund.number" :to="refundRoute(refund)" class="mt-1 block whitespace-nowrap font-mono text-label-sm underline underline-offset-2">{{ refund.number }}</RouterLink>
    </template>
    <template #cell-actions="{ row }">
      <div class="flex items-center justify-center gap-1 max-lg:justify-start">
        <IconAction v-if="canProcess && contactLink(row)" icon="chat" label="Hubungi pelanggan" :subject="`${row.complaint_number} lewat WhatsApp`" :href="contactLink(row)" />
        <IconAction v-if="canOpen(row)" icon="check" tone="primary" :label="row.is_expired ? 'Buka lagi pengajuan' : 'Buka pengajuan'" :subject="row.complaint_number" :disabled="busy" @click="ask(row, openDialog)" />
        <IconAction v-if="canProcess && row.status === 'waiting'" icon="x" tone="danger" label="Tutup laporan" :subject="row.complaint_number" :disabled="busy" @click="ask(row, closeDialog)" />
      </div>
    </template>
  </DataTable>

  <AppModal ref="openDialog" variant="update" icon="check" size="md" title="Buka pengajuan" :subtitle="current?.complaint_number" :guard="false">
    <template v-if="current">
      <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-2xl bg-background/70 p-3 text-body-sm">
        <dt class="text-secondary">Pesanan</dt><dd class="font-mono">{{ current.order_number }}</dd>
        <dt class="text-secondary">Pemesan</dt><dd>{{ current.customer_name }}</dd>
        <dt class="text-secondary">Masalah</dt><dd>{{ REFUND_REASON[current.reason_type] || current.reason_type }}</dd>
      </dl>
      <p class="mt-3 text-body-sm">Form refund atau retur terbuka 3 hari untuk pesanan ini dan pelanggan dikabari. Ini belum persetujuan: Admin Toko memutuskan setelah pelanggan mengirim form dan bukti.</p>
      <p v-if="actionError" role="alert" class="mt-3 text-body-sm text-error">{{ actionError }}</p>
    </template>
    <template #footer>
      <button type="button" :disabled="busy" :class="ghostBtn" @click="openDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="act('open', {}, openDialog)"><AdminIcon name="check" :size="16" />{{ busy ? 'Membuka...' : 'Buka pengajuan' }}</button>
    </template>
  </AppModal>

  <AppModal ref="closeDialog" variant="delete" icon="x" size="lg" title="Tutup laporan" :subtitle="current?.complaint_number">
    <form id="complaint-close" class="space-y-space-md" @submit.prevent="act('close', { reason: closeReason }, closeDialog)">
      <p class="text-body-sm">Laporan selesai tanpa pengajuan refund. Pelanggan dikabari tanpa alasan di bawah, dan tetap boleh mengisi form selama batas klaimnya belum lewat.</p>
      <FormField label="Alasan" :error="actionError" hint="Hanya untuk staf, tersimpan di audit log.">
        <textarea v-model="closeReason" rows="3" required minlength="5" maxlength="255" :class="`${field} resize-none`"></textarea>
      </FormField>
    </form>
    <template #footer>
      <button type="button" :class="ghostBtn" @click="closeDialog.close()">Batal</button>
      <button form="complaint-close" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`"><AdminIcon name="x" :size="16" />{{ busy ? 'Menutup...' : 'Tutup laporan' }}</button>
    </template>
  </AppModal>

  <AppModal ref="recordDialog" variant="create" size="lg" title="Catat laporan" subtitle="Laporan yang masuk lewat WhatsApp, email, atau telepon">
    <form id="complaint-record" class="grid gap-space-md sm:grid-cols-2" @submit.prevent="submitRecord">
      <FormField label="Nomor pesanan" :error="formErrors.order_number">
        <input v-model="form.order_number" type="text" required maxlength="20" placeholder="TF2612-000123" autocomplete="off" :class="field">
      </FormField>
      <FormField label="Waktu pelanggan melapor (WIB)" :error="formErrors.reported_at" hint="Batas klaim dihitung sampai waktu ini.">
        <input v-model="form.reported_at" type="datetime-local" required :class="field">
      </FormField>
      <FormField label="Jenis masalah" :error="formErrors.reason_type" class="sm:col-span-2">
        <select v-model="form.reason_type" required :class="field">
          <option value="" disabled>Pilih jenis masalah</option>
          <option v-for="reason in REASONS" :key="reason" :value="reason">{{ REFUND_REASON[reason] }}</option>
        </select>
      </FormField>
      <FormField label="Keluhan pelanggan" :error="formErrors.message" class="sm:col-span-2">
        <textarea v-model="form.message" rows="4" required minlength="10" maxlength="1000" :class="`${field} resize-y`"></textarea>
      </FormField>
      <p v-if="formError" role="alert" class="text-body-sm text-error sm:col-span-2">{{ formError }}</p>
    </form>
    <template #footer>
      <button type="button" :class="ghostBtn" @click="recordDialog.close()">Batal</button>
      <button form="complaint-record" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`"><AdminIcon name="plus" :size="16" />{{ busy ? 'Menyimpan...' : 'Simpan laporan' }}</button>
    </template>
  </AppModal>
</template>
