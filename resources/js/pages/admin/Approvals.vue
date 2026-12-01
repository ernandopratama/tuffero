<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { timeAgo } from '../../utils/datetime';

// Persetujuan dua orang (D-186). Pemutus (Pemilik, Super Admin) melihat semua; staf lain melihat permintaannya sendiri.
const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';
const TABS = [{ value: 'pending', label: 'Menunggu' }, { value: 'done', label: 'Sudah diputuskan' }];
const STATUS = {
    approved: { text: 'Disetujui', cls: 'bg-success-surface text-success' },
    rejected: { text: 'Ditolak', cls: 'bg-error-surface text-on-error-surface' },
    expired: { text: 'Kedaluwarsa', cls: 'bg-secondary-tint-12 text-secondary' },
    failed: { text: 'Gagal dijalankan', cls: 'bg-error-surface text-on-error-surface' },
};

const tab = ref('pending');
const items = ref([]);
const canDecide = ref(false);
const loading = ref(true);
const error = ref('');
const forms = reactive({});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const { data: body } = await api.get('/admin/approvals', { params: { status: tab.value } });
        items.value = body.data.items;
        canDecide.value = body.data.can_decide;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
watch(tab, load);
onMounted(load);

const form = (id) => (forms[id] ??= { note: '', busy: false, error: '' });

async function decide(item, approve) {
    const f = form(item.id);
    Object.assign(f, { busy: true, error: '' });
    try {
        await api.post(`/admin/approvals/${item.id}/decide`, { approve, note: f.note.trim() || null }, { toast: approve ? 'Disetujui.' : 'Ditolak.' });
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        f.error = fields.note?.[0] || fields.approval?.[0] || message;
    } finally {
        f.busy = false;
    }
}
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Persetujuan" description="Perubahan berisiko baru berlaku setelah disetujui orang lain: harga turun lebih dari 30%, stok manual lebih dari 50 pcs, voucher diskon di atas 50% atau Rp500 ribu, dan role Super Admin atau Pemilik. Batal otomatis setelah 72 jam." />
    <div class="w-full sm:w-auto"><SegmentedControl v-model="tab" label="Status" :options="TABS" /></div>
  </div>

  <div v-if="loading" class="mt-space-md h-60 animate-pulse-soft rounded-card bg-secondary-tint-12" role="status" aria-label="Memuat persetujuan"></div>

  <div v-else-if="error" role="alert" :class="`${card} mt-space-md`">
    <h2 class="font-heading text-headline-sm">Persetujuan belum bisa dimuat</h2>
    <p class="mt-1 text-secondary">{{ error }}</p>
    <button type="button" class="mt-4 inline-flex h-10 cursor-pointer items-center rounded-full bg-accent px-5 text-label-md hover:bg-accent-hover" @click="load">Coba lagi</button>
  </div>

  <section v-else :class="`${card} mt-space-md`" aria-label="Daftar persetujuan">
    <p v-if="!items.length" class="rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">{{ tab === 'pending' ? 'Tidak ada yang menunggu persetujuan.' : 'Belum ada yang diputuskan.' }}</p>
    <ul v-else class="divide-y divide-border">
      <li v-for="item in items" :key="item.id" class="py-4 first:pt-0 last:pb-0">
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
          <div class="min-w-0 flex-1">
            <p class="text-body-sm text-secondary">{{ item.type_label }}</p>
            <p class="text-label-md [overflow-wrap:anywhere]">{{ item.summary }}</p>
            <p class="text-body-sm text-secondary">Diajukan {{ item.requester || 'akun terhapus' }} · {{ timeAgo(item.created_at) }}<template v-if="item.status === 'pending'"> · batal {{ timeAgo(item.expires_at) }}</template></p>
            <p v-if="item.decider" class="text-body-sm text-secondary">Diputuskan {{ item.decider }} · {{ timeAgo(item.decided_at) }}<template v-if="item.decision_note">: "{{ item.decision_note }}"</template></p>
            <p v-if="item.error" class="text-body-sm text-error">{{ item.error }}</p>
          </div>
          <span v-if="STATUS[item.status]" class="shrink-0 rounded-full px-3 py-1 text-label-md" :class="STATUS[item.status].cls">{{ STATUS[item.status].text }}</span>
        </div>

        <form v-if="item.status === 'pending' && canDecide && !item.mine" class="mt-3 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-end" @submit.prevent>
          <label class="grid gap-1 text-label-md">Catatan <span class="font-normal text-secondary">(wajib bila menolak)</span>
            <input v-model="form(item.id).note" maxlength="255" class="h-11 rounded-2xl border border-secondary bg-surface px-3 text-body-md focus:border-primary focus:outline-2 focus:outline-primary">
          </label>
          <button type="button" :disabled="form(item.id).busy" class="inline-flex h-11 cursor-pointer items-center justify-center rounded-full border border-secondary px-5 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] hover:bg-accent-tint-15 active:scale-[0.97] disabled:opacity-60" @click="decide(item, false)">Tolak</button>
          <button type="button" :disabled="form(item.id).busy" class="inline-flex h-11 cursor-pointer items-center justify-center rounded-full bg-primary px-5 text-label-md text-background transition-[transform,translate,scale,opacity] duration-[160ms] hover:opacity-90 active:scale-[0.97] disabled:opacity-60" @click="decide(item, true)">Setujui</button>
        </form>
        <p v-else-if="item.status === 'pending' && item.mine" class="mt-2 text-body-sm text-secondary">Menunggu keputusan orang lain.</p>
        <p v-if="forms[item.id]?.error" role="alert" class="mt-2 text-body-sm text-error">{{ forms[item.id].error }}</p>
      </li>
    </ul>
  </section>
</template>
