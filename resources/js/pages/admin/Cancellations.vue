<script setup>
import { ref } from 'vue';
import AdminComments from '../../components/AdminComments.vue';
import CustomerHistory from '../../components/CustomerHistory.vue';
import FollowUps from '../../components/FollowUps.vue';
import ReplyPicker from '../../components/ReplyPicker.vue';
import RefundPayout from '../../components/RefundPayout.vue';
import { customerWaLink } from '../../utils/whatsapp';
import AdminIcon from '../../components/AdminIcon.vue';
import AppModal from '../../components/ui/AppModal.vue';
import IconAction from '../../components/ui/IconAction.vue';
import DataTable from '../../components/ui/DataTable.vue';
import FilterSelect from '../../components/ui/FilterSelect.vue';
import TableToolbar from '../../components/ui/TableToolbar.vue';
import { useDataTable } from '../../composables/useDataTable';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';
import { CANCELLATION_STATUS, CANCELLATION_STATUS_TONE, PAYMENT_STATUS, rupiah } from '../../utils/orderLabels';
import { useAuthStore } from '../../stores/auth';
import PageHeader from '../../components/ui/PageHeader.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';

const auth = useAuthStore();

// Langkah berikutnya per status; pembedaan orang pada dua ACC dijaga server.
const NEXT = {
    submitted: { path: 'validate', label: 'Validasi dan Ajukan', permission: 'orders.cancel_request' },
    validated: { path: 'approve', label: 'ACC Admin Toko', permission: 'orders.cancel' },
};
const REJECT_PERMISSION = { submitted: 'orders.cancel_request', validated: 'orders.cancel' };

const COLUMNS = [
    { key: 'request_number', label: 'Pengajuan' },
    { key: 'order_number', label: 'Pesanan' },
    { key: 'reason', label: 'Alasan' },
    { key: 'status', label: 'Status' },
    { key: 'created_at', label: 'Diajukan' },
    { key: 'actions', label: 'Aksi' },
];

const { rows, meta, page, perPage, search, filter, loading, error, load } = useDataTable('/admin/cancellations', { filters: { status: '' } });

const actionError = ref('');
const busy = ref(false);

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const toneOf = (item) => CANCELLATION_STATUS_TONE[item.status] || 'neutral';

// Tahap persetujuan: CS memvalidasi, Admin Toko memberi ACC, lalu selesai (D-123: tanpa ACC Pemilik; aturan sebenarnya dijaga server).
const CURRENT = { submitted: 0, validated: 1 };
function stagesOf(item) {
    const steps = [{ label: 'CS' }, { label: 'Toko' }, { label: 'Selesai' }];
    const current = item.status in CURRENT ? CURRENT[item.status] : steps.length;
    return steps.map((step, i) => ({ ...step, state: i < current ? 'done' : i === current ? 'now' : 'next' }));
}

// Konfirmasi sebelum ACC atau tandai dana kembali: langkah ini tidak bisa dibatalkan dari dashboard.
const confirmDialog = ref(null);
const pending = ref(null);

const contactLink = (item) => customerWaLink(item.customer_phone, `Halo ${item.customer_name}, kami dari Tuffero terkait pengajuan pembatalan ${item.request_number} untuk pesanan ${item.order_number}.`);

const notesDialog = ref(null);
const notesFor = ref(null);

function openNotes(item) {
    notesFor.value = item;
    notesDialog.value.showModal();
}

// Keterangan dana kembali (D-290): dimuat saat dialog dibuka, bukan per baris daftar.
const payoutDialog = ref(null);
const payoutFor = ref(null);
const payout = ref(null);
const payoutError = ref('');
const hasPayout = (item) => ['approved', 'refunded'].includes(item.status) && ['refund_pending', 'refunded'].includes(item.payment_status);

async function loadPayout() {
    const { id } = payoutFor.value;
    payoutError.value = '';
    try {
        const { data } = await api.get(`/admin/cancellations/${id}/payout`);
        if (payoutFor.value.id === id) payout.value = data.data;
    } catch (e) {
        if (payoutFor.value.id === id) payoutError.value = apiError(e).message;
    }
}

function openPayout(item) {
    payoutFor.value = item;
    payout.value = null;
    payoutDialog.value.showModal();
    loadPayout();
}

const payoutChecked = () => Promise.all([loadPayout(), load()]);

const rejectDialog = ref(null);
const rejecting = ref(null);
const rejectReason = ref('');
const rejectError = ref('');

const nextStep = (item) => {
    const step = NEXT[item.status];
    return step && auth.can(step.permission) ? step : null;
};
const canReject = (item) => !!REJECT_PERMISSION[item.status] && auth.can(REJECT_PERMISSION[item.status]);
// Order kurir Biteship yang masih aktif: tombol cadangan membatalkannya lebih dulu (Admin Toko dan Super Admin); ACC terakhir juga membatalkannya.
const canCancelCourier = (item) => item.courier_active && item.status === 'validated' && auth.can('orders.cancel');
// Refund otomatis Midtrans (D-138 tahap 4, bawaan mati): percobaan eksplisit; hanya kartu, QRIS, GoPay, dan ShopeePay, virtual account tetap manual.
const canAutoRefund = (item) => item.auto_refund_available && auth.can('orders.cancel');
const canMarkRefunded = (item) => item.status === 'approved' && item.payment_status === 'refund_pending' && auth.can('orders.cancel');

function ask(item, path, label, text) {
    pending.value = { item, path, label, text };
    actionError.value = '';
    confirmDialog.value.showModal();
}

async function confirmAct() {
    const { item, path } = pending.value;
    busy.value = true;
    actionError.value = '';
    try {
        await api.post(`/admin/cancellations/${item.id}/${path}`);
        confirmDialog.value.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        actionError.value = `${item.request_number}: ${fields.request?.[0] || message}`;
    } finally {
        busy.value = false;
    }
}

function openReject(item) {
    rejecting.value = item;
    rejectReason.value = '';
    rejectError.value = '';
    rejectDialog.value.showModal();
}

async function submitReject() {
    busy.value = true;
    rejectError.value = '';
    try {
        await api.post(`/admin/cancellations/${rejecting.value.id}/reject`, { reason: rejectReason.value });
        rejectDialog.value.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        rejectError.value = fields.reason?.[0] || fields.request?.[0] || message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
  <div class="flex flex-wrap items-start justify-between gap-space-md">
    <PageHeader title="Pembatalan" description="CS memvalidasi, Admin Toko memberi ACC; Pemilik hanya melihat. Sistem hanya mengingatkan bila lewat batas, tidak menyetujui apa pun." />
  </div>

  <div class="mt-space-md flex justify-end">
    <TableToolbar v-model="search" placeholder="Cari nomor pengajuan, pesanan, atau nama">
      <FilterSelect v-model="filter.status" label="Status" :options="CANCELLATION_STATUS" />
    </TableToolbar>
  </div>

  <DataTable
    v-model:page="page"
    v-model:per-page="perPage"
    class="mt-space-lg"
    caption="Daftar pengajuan pembatalan"
    empty-text="Belum ada pengajuan pembatalan."
    min-width="min-w-[1040px]"
    :columns="COLUMNS"
    :rows="rows"
    :meta="meta"
    :loading="loading"
    :error="error"
    @retry="load"
  >
    <template #cell-request_number="{ row }">
      <span class="block whitespace-nowrap font-mono text-label-md">{{ row.request_number }}</span>
      <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-secondary-tint-12 px-2 py-0.5 text-label-sm text-secondary">
        <AdminIcon :name="row.channel === 'whatsapp' ? 'chat' : 'mail'" :size="12" />{{ row.channel === 'whatsapp' ? 'WhatsApp' : 'Email' }}
      </span>
    </template>
    <template #cell-order_number="{ row }">
      <span class="block whitespace-nowrap font-mono">{{ row.order_number }}</span>
      <span class="block text-label-md">{{ row.customer_name }}</span>
      <span class="block whitespace-nowrap text-body-sm text-secondary"><span class="tabular-nums">{{ rupiah(row.total) }}</span> · {{ PAYMENT_STATUS[row.payment_status] || row.payment_status }}</span>
      <span v-if="row.courier_active" class="mt-1 inline-flex items-center gap-1 rounded-full bg-warning-surface px-2 py-0.5 text-label-sm text-warning"><AdminIcon name="truck" :size="12" />Order kurir aktif</span>
    </template>
    <template #cell-reason="{ row }">
      <span v-if="row.reason_label" class="mx-auto mb-1 block max-w-xs text-label-sm text-secondary">{{ row.reason_label }}</span>
      <span class="mx-auto block max-w-xs break-words">{{ row.reason }}</span>
      <span v-if="row.rejection_reason" class="mx-auto mt-2 block max-w-xs break-words rounded-xl bg-error-surface px-3 py-2 text-body-sm text-on-error-surface">
        <span class="block text-label-sm">Alasan penolakan</span>{{ row.rejection_reason }}
      </span>
    </template>
    <template #cell-status="{ row }">
      <div class="flex flex-col items-center gap-1.5">
        <StatusBadge :tone="toneOf(row)">{{ CANCELLATION_STATUS[row.status] || row.status }}</StatusBadge>
        <span v-if="row.is_overdue" class="inline-flex items-center gap-1 whitespace-nowrap text-label-sm text-error"><AdminIcon name="alert" :size="14" />Lewat batas proses</span>
        <span v-if="row.auto_refund_status === 'done'" class="inline-flex items-center gap-1 whitespace-nowrap text-label-sm text-success"><AdminIcon name="check" :size="14" />Dana dikembalikan otomatis</span>
        <span v-else-if="row.auto_refund_status === 'failed'" class="block max-w-[14rem] break-words text-center text-label-sm text-error">Refund otomatis belum berhasil: {{ row.auto_refund_error }}</span>
        <ol v-if="row.status !== 'rejected'" class="mt-1 flex items-start" aria-hidden="true">
          <li v-for="(stage, i) in stagesOf(row)" :key="stage.label" class="flex items-start">
            <span class="flex w-11 flex-col items-center gap-1">
              <span class="grid size-5 place-items-center rounded-full border text-primary transition-colors duration-200" :class="stage.state === 'done' ? 'border-accent bg-accent' : stage.state === 'now' ? 'border-primary bg-surface ring-2 ring-accent-tint-20' : 'border-border bg-surface text-secondary'">
                <AdminIcon v-if="stage.state === 'done'" name="check" :size="12" />
                <i v-else-if="stage.state === 'now'" class="size-1.5 rounded-full bg-primary"></i>
              </span>
              <span class="text-[11px] leading-none" :class="stage.state === 'next' ? 'text-secondary' : 'text-primary'">{{ stage.label }}</span>
            </span>
            <span v-if="i < stagesOf(row).length - 1" class="mt-[9px] -mx-2.5 h-px w-5" :class="stage.state === 'done' ? 'bg-accent' : 'bg-border'"></span>
          </li>
        </ol>
      </div>
    </template>
    <template #cell-created_at="{ row }">
      <span class="block whitespace-nowrap">{{ formatDate(row.created_at) }}</span>
      <span class="mt-0.5 inline-flex items-center gap-1 whitespace-nowrap text-body-sm" :class="row.is_overdue ? 'text-error' : 'text-secondary'">
        <AdminIcon name="clock" :size="14" />Batas {{ formatDate(row.due_at) }}
      </span>
    </template>
    <template #cell-actions="{ row }">
      <div class="flex items-center justify-center gap-1 max-lg:justify-start">
        <IconAction v-if="auth.can('templates.manage') && contactLink(row)" icon="mail" label="Hubungi pelanggan" :subject="`${row.request_number} lewat WhatsApp`" :href="contactLink(row)" />
        <IconAction icon="chat" label="Catatan dan balasan" :subject="row.request_number" @click="openNotes(row)" />
        <IconAction v-if="hasPayout(row)" icon="info" label="Status pengembalian dana" :subject="row.request_number" @click="openPayout(row)" />
        <IconAction v-if="nextStep(row)" icon="check" tone="primary" :label="nextStep(row).label" :subject="row.request_number" :disabled="busy" @click="ask(row, nextStep(row).path, nextStep(row).label, 'Pengajuan lanjut ke tahap berikutnya dan tercatat atas nama Anda.' + (row.courier_active ? ' Order kurir di Biteship ikut dibatalkan; bila kurir sudah mengambil paket, ACC ditolak.' : ''))" />
        <IconAction v-if="canCancelCourier(row)" icon="truck" label="Batalkan order kurir (Biteship)" :subject="row.request_number" :disabled="busy" @click="ask(row, 'courier-cancel', 'Batalkan order kurir', 'Order kurir di Biteship dibatalkan lebih dulu. Bila kurir sudah mengambil paket, Biteship menolak dan tidak ada yang berubah. Pesanan baru dibatalkan saat ACC.')" />
        <IconAction v-if="canAutoRefund(row)" icon="undo" tone="primary" label="Coba refund otomatis" :subject="row.request_number" :disabled="busy" @click="ask(row, 'auto-refund', 'Coba refund otomatis', 'Dana dikembalikan lewat Midtrans ke metode bayar pelanggan, sebesar total pesanan. Jangan dipakai bila dana sudah ditransfer manual.')" />
        <IconAction v-if="canMarkRefunded(row)" icon="wallet" tone="primary" label="Dana sudah dikembalikan" :subject="row.request_number" :disabled="busy" @click="ask(row, 'refunded', 'Dana sudah dikembalikan', 'Tandai hanya bila dana sudah diterima pelanggan.')" />
        <IconAction v-if="canReject(row)" icon="x" tone="danger" label="Tolak pengajuan" :subject="row.request_number" :disabled="busy" @click="openReject(row)" />
      </div>
    </template>
  </DataTable>

  <AppModal ref="notesDialog" variant="read" size="lg" title="Catatan dan balasan" :subtitle="notesFor?.request_number">
    <div v-if="notesFor" class="space-y-space-md">
      <ReplyPicker :url="`/admin/cancellations/${notesFor.id}/reply-templates`" />
      <FollowUps :url="`/admin/cancellations/${notesFor.id}/follow-ups`" />
      <AdminComments :url="`/admin/cancellations/${notesFor.id}/comments`" />
      <CustomerHistory :url="`/admin/cancellations/${notesFor.id}/customer-history`" @navigate="notesDialog.close()" />
    </div>
    <template #footer>
      <button type="button" class="inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15" @click="notesDialog.close()">Tutup</button>
    </template>
  </AppModal>

  <AppModal ref="payoutDialog" variant="read" size="md" title="Pengembalian dana" :subtitle="payoutFor?.request_number">
    <div v-if="payoutError" role="alert" class="flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-3 text-body-sm text-on-error-surface">
      <span class="flex-1">{{ payoutError }}</span>
      <button type="button" :class="`min-h-10 rounded-full border border-on-error-surface px-4 text-label-md ${press}`" @click="loadPayout">Coba lagi</button>
    </div>
    <div v-else-if="!payout" role="status" aria-label="Memuat keterangan dana" class="h-48 animate-pulse-soft rounded-2xl bg-secondary-tint-12"></div>
    <template v-else>
      <p class="mb-3 flex items-baseline justify-between gap-4 border-b border-border pb-3"><span class="text-label-md">Total dana kembali</span><span class="font-heading text-headline-sm tabular-nums">{{ rupiah(payout.total) }}</span></p>
      <RefundPayout :key="payoutFor.id" :payout="payout" :check-url="`/admin/cancellations/${payoutFor.id}/refund-status`" :allowed="auth.can('orders.cancel')" @checked="payoutChecked" />
    </template>
    <template #footer>
      <button type="button" :class="`inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="payoutDialog.close()">Tutup</button>
    </template>
  </AppModal>

  <AppModal ref="confirmDialog" variant="update" size="md" :title="pending?.label || 'Konfirmasi'" :subtitle="pending?.item.request_number">
    <template v-if="pending">
      <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-2xl bg-background/70 p-3 text-body-sm">
        <dt class="text-secondary">Pesanan</dt><dd class="font-mono">{{ pending.item.order_number }}</dd>
        <dt class="text-secondary">Pemesan</dt><dd>{{ pending.item.customer_name }}</dd>
        <dt class="text-secondary">Total</dt><dd class="tabular-nums">{{ rupiah(pending.item.total) }}</dd>
      </dl>
      <p class="mt-3 text-body-sm">{{ pending.text }}</p>
      <p v-if="actionError" role="alert" class="mt-3 text-body-sm text-error">{{ actionError }}</p>
    </template>
    <template #footer>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="confirmDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="confirmAct"><AdminIcon name="check" :size="16" />{{ busy ? 'Memproses...' : pending?.label }}</button>
    </template>
  </AppModal>

  <AppModal ref="rejectDialog" variant="delete" title="Tolak pengajuan" :subtitle="rejecting?.request_number" size="lg">
    <form id="reject-form" class="space-y-space-md" @submit.prevent="submitReject">
      <p v-if="rejecting" class="rounded-2xl bg-background/70 p-3 text-body-sm"><span class="text-secondary">Alasan pelanggan:</span> {{ rejecting.reason }}</p>
      <label class="block text-label-md">
        Alasan penolakan
        <textarea v-model="rejectReason" rows="3" required maxlength="500" class="mt-1 w-full resize-none rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md focus:outline-2 focus:outline-primary"></textarea>
        <span class="mt-1 block text-right text-label-sm font-normal text-secondary">{{ rejectReason.length }}/500</span>
      </label>
      <p v-if="rejectError" role="alert" class="text-body-sm text-error">{{ rejectError }}</p>
    </form>
    <template #footer>
      <button type="button" :class="`inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="rejectDialog.close()">Batal</button>
      <button form="reject-form" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`"><AdminIcon name="x" :size="16" />{{ busy ? 'Menolak...' : 'Tolak pengajuan' }}</button>
    </template>
  </AppModal>
</template>
