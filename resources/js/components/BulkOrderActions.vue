<script setup>
import { computed, ref, toRef } from 'vue';
import AdminIcon from './AdminIcon.vue';
import AppModal from './ui/AppModal.vue';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { useAuthStore } from '../stores/auth';

// D-228: Terima dan Proses (resi Biteship) massal. Dipakai di bilah pilihan halaman Pesanan dan Pengemasan.
// Server tetap memeriksa izin, status, dan hold per pesanan; tombol di sini hanya disembunyikan bila izinnya tidak ada.
const props = defineProps({
    // public_ref pesanan yang dipilih.
    ids: { type: Array, required: true },
});
const emit = defineEmits(['done']);

const auth = useAuthStore();
const ACTIONS = {
    process: {
        label: 'Terima', icon: 'check', limit: 50, chunk: 50, permission: 'orders.update_status',
        title: 'Terima pesanan', text: 'Pesanan Dibayar diubah menjadi Diproses (siap dikemas). Pesanan dengan status lain, ditahan, atau punya pengajuan batal dilewati.',
    },
    arrange: {
        // chunk sama dengan OrderController::BULK_ARRANGE_LIMIT: satu order Biteship bisa butuh sampai 25 detik, jadi dikirim per 2.
        label: 'Proses (Biteship)', icon: 'truck', limit: 20, chunk: 2, permission: 'shipments.manage',
        title: 'Proses via Biteship', text: 'Untuk setiap pesanan dibuat order Biteship sungguhan: saldo Biteship terpotong dan kurir datang menjemput. Order Biteship tidak bisa dibatalkan dari aplikasi. Pesanan yang sudah punya resi, ditahan, atau kurirnya belum didukung dilewati.',
        warn: true,
    },
};
const ids = toRef(props, 'ids');
const available = computed(() => Object.entries(ACTIONS).filter(([, action]) => auth.can(action.permission)));

const dialog = ref(null);
const current = ref(null);
const busy = ref(false);
const progress = ref(0);
// Jumlah saat tombol ditekan: pilihan boleh berubah selama berjalan tanpa mengubah antrean.
const total = ref(0);
const results = ref([]);
const error = ref('');
const RESULT = { done: { text: 'Berhasil', class: 'text-success', icon: 'check' }, skipped: { text: 'Dilewati', class: 'text-warning', icon: 'alert' }, failed: { text: 'Gagal', class: 'text-error', icon: 'alert' } };
const counts = computed(() => results.value.reduce((sum, row) => ({ ...sum, [row.result]: (sum[row.result] || 0) + 1 }), {}));

function open(key) {
    // Jendela ditutup (Esc) saat masih berjalan: tunggu selesai supaya hasil lama tidak tercampur dengan aksi baru.
    if (busy.value) return;
    current.value = key;
    results.value = [];
    error.value = '';
    progress.value = 0;
    dialog.value.showModal();
}

async function run() {
    const action = ACTIONS[current.value];
    const batch = crypto.randomUUID();
    const queue = [...ids.value];
    total.value = queue.length;
    busy.value = true;
    error.value = '';
    try {
        for (let start = 0; start < queue.length; start += action.chunk) {
            const { data } = await api.post(`/admin/orders/bulk/${current.value}`, { ids: queue.slice(start, start + action.chunk), batch }, { toast: false });
            results.value.push(...data.data.results);
            progress.value = results.value.length;
        }
    } catch (e) {
        // Bagian yang sudah jalan tetap tampil; sisanya tidak dikirim.
        const { message, fields } = apiError(e);
        error.value = `${fields.ids?.[0] || message} ${queue.length - results.value.length} pesanan belum dijalankan.`;
    } finally {
        busy.value = false;
        if (results.value.length) emit('done', results.value.filter((row) => row.result === 'done').map((row) => row.id));
    }
}
</script>

<template>
  <button
    v-for="[key, action] in available"
    :key="key"
    type="button"
    :disabled="busy || ids.length > action.limit"
    :title="ids.length > action.limit ? `Maksimal ${action.limit} pesanan sekali jalan` : ''"
    class="inline-flex min-h-10 items-center gap-2 rounded-full border border-primary px-4 text-label-md hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60"
    @click="open(key)"
  >
    <AdminIcon :name="action.icon" :size="16" />{{ busy && current === key ? 'Memproses...' : action.label }}<span v-if="ids.length > action.limit" class="text-label-sm text-error">(maks. {{ action.limit }})</span>
  </button>

  <AppModal ref="dialog" variant="update" size="lg" :guard="false" :title="ACTIONS[current]?.title || 'Aksi massal'" :subtitle="results.length ? `${results.length} pesanan dijalankan` : `${ids.length} pesanan dipilih`" @close="busy || (current = null)">
    <template v-if="current">
      <p v-if="!results.length && !busy" class="text-body-md" :class="ACTIONS[current].warn && 'rounded-2xl border border-warning bg-warning/10 p-3'">
        <AdminIcon v-if="ACTIONS[current].warn" name="alert" :size="16" class="mr-1 inline text-warning" />{{ ACTIONS[current].text }}
      </p>
      <p v-if="busy" role="status" class="text-body-md">Memproses {{ progress }} dari {{ total }} pesanan... Jangan tutup halaman ini.</p>
      <p v-if="error" role="alert" class="mt-3 text-body-sm text-error">{{ error }}</p>
      <template v-if="results.length">
        <p class="mt-3 text-label-md" role="status">
          <span v-for="(label, key) in RESULT" :key="key" class="mr-3" :class="label.class">{{ label.text }}: {{ counts[key] || 0 }}</span>
        </p>
        <ul class="mt-3 divide-y divide-border rounded-2xl border border-border">
          <li v-for="row in results" :key="row.id" class="flex flex-wrap items-start gap-x-3 gap-y-1 px-3 py-2 text-body-sm">
            <span class="font-mono text-label-md">{{ row.order_number || row.id }}</span>
            <span class="inline-flex items-center gap-1 text-label-md" :class="RESULT[row.result].class"><AdminIcon :name="RESULT[row.result].icon" :size="14" />{{ RESULT[row.result].text }}</span>
            <span v-if="row.reason" class="basis-full text-secondary">{{ row.reason }}</span>
          </li>
        </ul>
      </template>
    </template>
    <template #footer>
      <button type="button" :disabled="busy" class="inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60" @click="dialog.close()">{{ results.length ? 'Tutup' : 'Batal' }}</button>
      <button v-if="current && !results.length" type="button" :disabled="busy" class="inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60" @click="run">
        <AdminIcon :name="ACTIONS[current]?.icon || 'check'" :size="16" />{{ busy ? 'Memproses...' : `${ACTIONS[current]?.label} ${ids.length} pesanan` }}
      </button>
    </template>
  </AppModal>
</template>
