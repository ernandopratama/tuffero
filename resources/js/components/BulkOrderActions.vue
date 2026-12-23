<script setup>
import { computed, reactive, ref, toRef } from 'vue';
import { useRouter } from 'vue-router';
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
    // Dari pesanan terpilih, yang sudah punya resi (bisa langsung dicetak).
    printable: { type: Array, default: () => [] },
});
const emit = defineEmits(['done']);

const auth = useAuthStore();
const router = useRouter();
const ACTIONS = {
    process: {
        label: 'Terima', icon: 'check', limit: 50, chunk: 50, permission: 'orders.update_status',
        title: 'Terima pesanan', text: 'Pesanan Dibayar diubah menjadi Diproses (siap dikemas). Pesanan dengan status lain, ditahan, atau punya pengajuan batal dilewati.',
    },
    arrange: {
        // chunk sama dengan OrderController::BULK_ARRANGE_LIMIT: satu order Biteship bisa butuh sampai 25 detik, jadi dikirim per 2.
        label: 'Proses (Biteship)', short: 'Biteship', icon: 'truck', limit: 20, chunk: 2, permission: 'shipments.manage',
        title: 'Proses via Biteship', text: 'Untuk setiap pesanan dibuat order Biteship sungguhan: saldo Biteship terpotong dan kurir datang menjemput. Order Biteship tidak bisa dibatalkan dari aplikasi. Pesanan yang sudah punya resi, ditahan, atau kurirnya belum didukung dilewati.',
        warn: true,
    },
};
const ids = toRef(props, 'ids');
const BULK_MAX = 50; // sama dengan OrderController::BULK_LIMIT
const available = computed(() => Object.entries(ACTIONS).filter(([, action]) => auth.can(action.permission)));

// "Proses sekaligus": langkah yang dicentang dijalankan berurutan; Cetak resi jadi tombol di hasil karena browser memblokir tab otomatis.
const picked = reactive({ process: true, arrange: true, print: true });
const canPrintLabels = computed(() => auth.can('shipments.manage'));

const dialog = ref(null);
let visible = false; // jendela ditutup saat masih berjalan: induk diberi tahu begitu selesai
const current = ref(null);
const busy = ref(false);
const progress = ref(0);
// Jumlah saat tombol ditekan: pilihan boleh berubah selama berjalan tanpa mengubah antrean.
const total = ref(0);
const running = ref('');
const results = ref([]);
const error = ref('');
const RESULT = { done: { text: 'Berhasil', class: 'text-success', icon: 'check' }, skipped: { text: 'Dilewati', class: 'text-warning', icon: 'alert' }, failed: { text: 'Gagal', class: 'text-error', icon: 'alert' } };

const steps = computed(() => (current.value === 'all' ? available.value.map(([key]) => key).filter((key) => picked[key]) : [current.value].filter(Boolean)));
const tooMany = computed(() => steps.value.find((key) => ids.value.length > ACTIONS[key].limit));
const orders = computed(() => Object.values(results.value.reduce((all, row) => {
    all[row.id] ??= { id: row.id, order_number: row.order_number, steps: [] };
    all[row.id].steps.push(row);
    return all;
}, {})));
const summary = computed(() => Object.keys(ACTIONS)
    .map((key) => ({ key, label: ACTIONS[key].label, rows: results.value.filter((row) => row.step === key) }))
    .filter((step) => step.rows.length));
const count = (rows, result) => rows.filter((row) => row.result === result).length;
const printIds = computed(() => [...new Set([...props.printable, ...results.value.filter((row) => row.step === 'arrange' && row.result === 'done').map((row) => row.id)])]);
const wantsPrint = computed(() => current.value === 'all' && picked.print && canPrintLabels.value);
const printAll = () => window.open(router.resolve({ name: 'AdminOrderLabels', query: { ids: printIds.value.join(',') } }).href, '_blank', 'noopener');

function open(key) {
    // Jendela ditutup (Esc) saat masih berjalan: tunggu selesai supaya hasil lama tidak tercampur dengan aksi baru.
    if (busy.value) return;
    current.value = key;
    results.value = [];
    error.value = '';
    visible = true;
    dialog.value.showModal();
}

// Induk baru diberi tahu saat jendela tertutup: pilihan yang menyusut tidak boleh menghilangkan jendela hasil.
function finish() {
    if (!results.value.length) return;
    const done = results.value.filter((row) => row.result === 'done').map((row) => row.id);
    results.value = [];
    emit('done', [...new Set(done)]);
}
function onClose() {
    visible = false;
    if (busy.value) return;
    finish();
    current.value = null;
}

async function run() {
    const queue = [...ids.value];
    const todo = [...steps.value];
    total.value = queue.length;
    busy.value = true;
    error.value = '';
    try {
        for (const step of todo) {
            const { chunk } = ACTIONS[step];
            const batch = crypto.randomUUID();
            running.value = ACTIONS[step].label;
            progress.value = 0;
            for (let start = 0; start < queue.length; start += chunk) {
                const { data } = await api.post(`/admin/orders/bulk/${step}`, { ids: queue.slice(start, start + chunk), batch }, { toast: false });
                results.value.push(...data.data.results.map((row) => ({ ...row, step })));
                progress.value += data.data.results.length;
            }
        }
    } catch (e) {
        // Bagian yang sudah jalan tetap tampil; sisanya tidak dikirim.
        const { message, fields } = apiError(e);
        error.value = `${running.value}: ${fields.ids?.[0] || message} ${queue.length - progress.value} pesanan belum dijalankan; langkah sesudahnya dibatalkan.`;
    } finally {
        busy.value = false;
        if (!visible) finish();
    }
}
</script>

<template>
  <button
    v-if="available.length"
    type="button"
    data-main
    :disabled="busy || ids.length > BULK_MAX"
    :title="ids.length > BULK_MAX ? `Maksimal ${BULK_MAX} pesanan sekali jalan` : ''"
    class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full bg-accent px-4 text-label-md text-primary transition-[background-color,scale] duration-150 ease-out-strong hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent active:scale-[0.97] disabled:opacity-60"
    @click="open('all')"
  >
    <AdminIcon name="sparkles" :size="16" />{{ busy && current === 'all' ? 'Memproses...' : 'Proses sekaligus' }}
  </button>
  <button
    v-for="[key, action] in available"
    :key="key"
    type="button"
    :disabled="busy || ids.length > action.limit"
    :title="ids.length > action.limit ? `Maksimal ${action.limit} pesanan sekali jalan` : ''"
    class="inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full border border-current/40 px-4 text-label-md transition-[background-color,scale] duration-150 ease-out-strong hover:bg-accent/20 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent active:scale-[0.97] disabled:opacity-60"
    @click="open(key)"
  >
    <AdminIcon :name="action.icon" :size="16" /><template v-if="busy && current === key">Memproses...</template><template v-else><span class="max-sm:hidden">{{ action.label }}</span><span class="sm:hidden">{{ action.short || action.label }}</span></template><span v-if="ids.length > action.limit" class="text-label-sm">(maks. {{ action.limit }})</span>
  </button>

  <Teleport to="body">
    <AppModal ref="dialog" variant="update" size="lg" :guard="false" :title="current === 'all' ? 'Proses sekaligus' : ACTIONS[current]?.title || 'Aksi massal'" :subtitle="results.length ? `${orders.length} pesanan dijalankan` : `${ids.length} pesanan dipilih`" @close="onClose">
      <template v-if="current">
        <template v-if="!results.length && !busy">
          <fieldset v-if="current === 'all'" class="space-y-2">
            <legend class="mb-2 text-label-md">Langkah yang dijalankan, berurutan</legend>
            <label v-for="[key, action] in available" :key="key" class="flex cursor-pointer gap-3 rounded-2xl border p-3" :class="picked[key] ? (action.warn ? 'border-warning bg-warning/10' : 'border-accent bg-accent-tint-12') : 'border-border'">
              <input v-model="picked[key]" type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary">
              <span class="min-w-0">
                <span class="flex items-center gap-2 text-label-md"><AdminIcon :name="action.icon" :size="16" />{{ action.title }}</span>
                <span class="mt-1 block text-body-sm text-secondary">{{ action.text }}</span>
              </span>
            </label>
            <label v-if="canPrintLabels" class="flex cursor-pointer gap-3 rounded-2xl border p-3" :class="picked.print ? 'border-accent bg-accent-tint-12' : 'border-border'">
              <input v-model="picked.print" type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary">
              <span class="min-w-0">
                <span class="flex items-center gap-2 text-label-md"><AdminIcon name="printer" :size="16" />Cetak resi</span>
                <span class="mt-1 block text-body-sm text-secondary">Sesudah selesai muncul tombol untuk membuka semua label.</span>
              </span>
            </label>
          </fieldset>
          <p v-else class="text-body-md" :class="ACTIONS[current].warn && 'rounded-2xl border border-warning bg-warning/10 p-3'">
            <AdminIcon v-if="ACTIONS[current].warn" name="alert" :size="16" class="mr-1 inline text-warning" />{{ ACTIONS[current].text }}
          </p>
          <p v-if="tooMany" role="alert" class="mt-3 text-body-sm text-error">{{ ACTIONS[tooMany].label }} maksimal {{ ACTIONS[tooMany].limit }} pesanan sekali jalan. Kurangi pilihan atau lepas langkahnya.</p>
        </template>
        <p v-if="busy" role="status" class="text-body-md">{{ running }}: {{ progress }} dari {{ total }} pesanan... Jangan tutup halaman ini.</p>
        <p v-if="error" role="alert" class="mt-3 text-body-sm text-error">{{ error }}</p>
        <template v-if="results.length">
          <p v-for="step in summary" :key="step.key" class="mt-3 text-label-md" role="status">
            <span class="mr-3">{{ step.label }}</span>
            <span v-for="(label, key) in RESULT" :key="key" class="mr-3" :class="label.class">{{ label.text }}: {{ count(step.rows, key) }}</span>
          </p>
          <ul class="mt-3 divide-y divide-border rounded-2xl border border-border">
            <li v-for="order in orders" :key="order.id" class="px-3 py-2 text-body-sm">
              <span class="font-mono text-label-md">{{ order.order_number || order.id }}</span>
              <div v-for="row in order.steps" :key="row.step" class="mt-1 flex flex-wrap items-start gap-x-2">
                <span class="inline-flex items-center gap-1 text-label-md" :class="RESULT[row.result].class"><AdminIcon :name="RESULT[row.result].icon" :size="14" />{{ ACTIONS[row.step].label }}: {{ RESULT[row.result].text }}</span>
                <span v-if="row.reason" class="basis-full text-secondary">{{ row.reason }}</span>
              </div>
            </li>
          </ul>
        </template>
      </template>
      <template #footer>
        <button type="button" :disabled="busy" class="inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60" @click="dialog.close()">{{ results.length ? 'Tutup' : 'Batal' }}</button>
        <button v-if="current && !results.length && (steps.length || !wantsPrint)" type="button" :disabled="busy || !steps.length || !!tooMany" class="inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60" @click="run">
          <AdminIcon :name="ACTIONS[current]?.icon || 'sparkles'" :size="16" />{{ busy ? 'Memproses...' : `${ACTIONS[current]?.label || 'Jalankan'} ${ids.length} pesanan` }}
        </button>
        <button v-if="wantsPrint && !busy && (results.length || !steps.length)" type="button" :disabled="!printIds.length" class="inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60" @click="printAll">
          <AdminIcon name="printer" :size="16" />Cetak resi ({{ printIds.length }})
        </button>
      </template>
    </AppModal>
  </Teleport>
</template>
