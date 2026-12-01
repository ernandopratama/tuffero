<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import PageHeader from '../../components/ui/PageHeader.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { timeAgo } from '../../utils/datetime';

// Permintaan data pribadi (D-186, UU PDP): hanya Super Admin (privacy.manage).
const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';
const TABS = [{ value: 'pending', label: 'Menunggu' }, { value: 'done', label: 'Selesai' }];
const TYPE = { export: 'Salinan data', erase: 'Hapus akun' };
const CHANNEL = { account: 'dari halaman Akun', cs: 'dicatat CS' };
const STATUS = { completed: 'bg-success-surface text-success', rejected: 'bg-error-surface text-on-error-surface' };
const STATUS_TEXT = { completed: 'Selesai', rejected: 'Ditolak' };
const date = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' });

const tab = ref('pending');
const items = ref([]);
const loading = ref(true);
const error = ref('');
const forms = reactive({});
const form = (id) => (forms[id] ??= { note: '', busy: false, error: '' });

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const { data: body } = await api.get('/admin/privacy-requests', { params: { status: tab.value } });
        items.value = body.data.items;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
watch(tab, load);
onMounted(load);

async function process(item) {
    const warn = item.type === 'erase'
        ? 'Hapus akun ini? Akun, alamat, dan klaim voucher dihapus; nama, email, nomor HP, dan alamat jalan di pesanannya disamarkan. Tidak bisa dibatalkan.'
        : 'Buat salinan data? Pelanggan bisa mengunduhnya dari halaman Akun selama 7 hari.';
    if (!window.confirm(warn)) return;
    await act(item, () => api.post(`/admin/privacy-requests/${item.id}/process`, {}, { toast: item.type === 'erase' ? 'Akun dihapus dan pesanan disamarkan.' : 'Salinan data dibuat.' }));
}

async function reject(item) {
    await act(item, () => api.post(`/admin/privacy-requests/${item.id}/reject`, { note: form(item.id).note.trim() }, { toast: 'Permintaan ditolak.' }));
}

async function act(item, call) {
    const f = form(item.id);
    Object.assign(f, { busy: true, error: '' });
    try {
        await call();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        f.error = fields.note?.[0] || fields.request?.[0] || message;
    } finally {
        f.busy = false;
    }
}
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Permintaan Data" description="Permintaan salinan data dan hapus akun dari pelanggan (UU PDP). Tenggat bawaan 3 hari sejak diajukan; angka ini perlu dicek ahli hukum. Hapus akun tidak bisa dibatalkan." />
    <div class="w-full sm:w-auto"><SegmentedControl v-model="tab" label="Status" :options="TABS" /></div>
  </div>

  <div v-if="loading" class="mt-space-md h-60 animate-pulse-soft rounded-card bg-secondary-tint-12" role="status" aria-label="Memuat permintaan data"></div>

  <div v-else-if="error" role="alert" :class="`${card} mt-space-md`">
    <h2 class="font-heading text-headline-sm">Permintaan data belum bisa dimuat</h2>
    <p class="mt-1 text-secondary">{{ error }}</p>
    <button type="button" class="mt-4 inline-flex h-10 cursor-pointer items-center rounded-full bg-accent px-5 text-label-md hover:bg-accent-hover" @click="load">Coba lagi</button>
  </div>

  <section v-else :class="`${card} mt-space-md`" aria-label="Daftar permintaan data">
    <p v-if="!items.length" class="rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">{{ tab === 'pending' ? 'Tidak ada permintaan yang menunggu.' : 'Belum ada permintaan yang selesai.' }}</p>
    <ul v-else class="divide-y divide-border">
      <li v-for="item in items" :key="item.id" class="py-4 first:pt-0 last:pb-0">
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
          <div class="min-w-0 flex-1">
            <p class="text-label-md">{{ TYPE[item.type] }} · <RouterLink v-if="item.customer_id" :to="{ name: 'AdminCustomerDetail', params: { id: item.customer_id } }" class="underline-offset-2 hover:underline">{{ item.customer }}</RouterLink><span v-else>{{ item.customer }}</span></p>
            <p class="text-body-sm text-secondary">Diajukan {{ timeAgo(item.created_at) }} {{ CHANNEL[item.channel] }}<template v-if="item.recorded_by"> oleh {{ item.recorded_by }}</template></p>
            <p v-if="item.note" class="text-body-sm text-secondary [overflow-wrap:anywhere]">Catatan: {{ item.note }}</p>
            <p v-if="item.status === 'pending'" class="text-body-sm" :class="item.overdue ? 'font-semibold text-error' : 'text-secondary'">Tenggat {{ date.format(new Date(item.due_at)) }} WIB<template v-if="item.overdue"> (terlambat)</template></p>
            <p v-if="item.decided_by" class="text-body-sm text-secondary">Diproses {{ item.decided_by }} · {{ timeAgo(item.completed_at) }}<template v-if="item.decision_note">: "{{ item.decision_note }}"</template></p>
          </div>
          <span v-if="STATUS[item.status]" class="shrink-0 rounded-full px-3 py-1 text-label-md" :class="STATUS[item.status]">{{ STATUS_TEXT[item.status] }}</span>
        </div>

        <form v-if="item.status === 'pending'" class="mt-3 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-end" @submit.prevent>
          <label class="grid gap-1 text-label-md">Alasan menolak <span class="font-normal text-secondary">(dikirim ke pelanggan lewat email)</span>
            <input v-model="form(item.id).note" maxlength="500" class="h-11 rounded-2xl border border-secondary bg-surface px-3 text-body-md focus:border-primary focus:outline-2 focus:outline-primary">
          </label>
          <button type="button" :disabled="form(item.id).busy" class="inline-flex h-11 cursor-pointer items-center justify-center rounded-full border border-secondary px-5 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] hover:bg-accent-tint-15 active:scale-[0.97] disabled:opacity-60" @click="reject(item)">Tolak</button>
          <button type="button" :disabled="form(item.id).busy" class="inline-flex h-11 cursor-pointer items-center justify-center rounded-full px-5 text-label-md transition-[transform,translate,scale,opacity] duration-[160ms] hover:opacity-90 active:scale-[0.97] disabled:opacity-60" :class="item.type === 'erase' ? 'bg-error text-background' : 'bg-primary text-background'" @click="process(item)">{{ item.type === 'erase' ? 'Hapus akun' : 'Buat salinan' }}</button>
        </form>
        <p v-if="forms[item.id]?.error" role="alert" class="mt-2 text-body-sm text-error">{{ forms[item.id].error }}</p>
      </li>
    </ul>
  </section>
</template>
