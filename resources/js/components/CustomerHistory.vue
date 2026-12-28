<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { useAuthStore } from '../stores/auth';
import { formatDate } from '../utils/datetime';
import { CANCELLATION_STATUS, CANCELLATION_STATUS_TONE, ORDER_STATUS, ORDER_STATUS_TONE, REFUND_STATUS_TONE, refundStatusLabel } from '../utils/orderLabels';
import AdminIcon from './AdminIcon.vue';
import StatusBadge from './ui/StatusBadge.vue';

// Riwayat satu pelanggan (pesanan lain, refund, pembatalan dengan HP atau email yang sama), terutama untuk pelanggan tamu.
// url = endpoint riwayat untuk satu data, mis. /admin/orders/1/customer-history. Hanya nomor, tanggal, dan status.
const props = defineProps({ url: { type: String, required: true } });
// Dipanggil sebelum berpindah halaman supaya jendela rincian induk bisa ditutup.
const emit = defineEmits(['navigate']);

const auth = useAuthStore();
const router = useRouter();
const groups = ref([]);
const loading = ref(false);
const error = ref('');

// Label dan warna mengikuti halaman asalnya (Pesanan, Refund, Pembatalan).
const BADGE = {
    orders: (row) => [ORDER_STATUS[row.status], ORDER_STATUS_TONE[row.status]],
    refunds: (row) => [refundStatusLabel(row.status, row.method), REFUND_STATUS_TONE[row.status]],
    cancellations: (row) => [CANCELLATION_STATUS[row.status], CANCELLATION_STATUS_TONE[row.status]],
};
const badge = (group, row) => {
    const [label, tone] = BADGE[group.key]?.(row) ?? [];
    return { label: label || row.status, tone };
};

// Tiap kelompok menampilkan data terbaru dulu; sisanya dibuka lewat "Lihat semua".
const PREVIEW = 3;
const expanded = ref({});
const visible = (group) => (expanded.value[group.key] ? group.rows : group.rows.slice(0, PREVIEW));

const total = computed(() => groups.value.reduce((sum, group) => sum + group.rows.length, 0));

async function load() {
    if (!auth.can('search.quick')) return;
    loading.value = true;
    error.value = '';
    expanded.value = {};
    try {
        const { data } = await api.get(props.url);
        groups.value = data.data.groups;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

function go(group, row) {
    emit('navigate');
    router.push({ name: group.route, query: { cari: row.search } });
}

watch(() => props.url, load);
onMounted(load);
</script>

<template>
  <section v-if="auth.can('search.quick')" class="rounded-2xl border border-border p-4" aria-labelledby="history-title">
    <h3 id="history-title" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="user" :size="18" />Riwayat pelanggan<span v-if="!loading && !error" class="font-sans text-label-md text-secondary">({{ total }})</span></h3>
    <p class="mt-1 text-body-sm text-secondary">Data lain dengan nomor HP atau email yang sama.</p>

    <p v-if="loading" role="status" class="mt-space-md text-body-sm text-secondary">Memuat riwayat...</p>
    <p v-else-if="error" role="alert" class="mt-space-md text-body-sm text-error">{{ error }}<button type="button" class="ml-2 inline-flex min-h-9 pointer-coarse:min-h-11 items-center rounded-full border border-error px-3 text-label-md hover:bg-error-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="load">Coba lagi</button></p>
    <p v-else-if="!total" class="mt-space-md text-body-sm text-secondary">Tidak ada data lain untuk pelanggan ini.</p>

    <template v-else>
      <div v-for="group in groups.filter((g) => g.rows.length)" :key="group.key" class="mt-space-md">
        <h4 class="text-label-md">{{ group.label }} <span class="text-secondary">({{ group.rows.length }})</span></h4>
        <ul :id="`history-${group.key}`" class="mt-1 divide-y divide-border">
          <li v-for="row in visible(group)" :key="row.id">
            <button type="button" class="flex w-full cursor-pointer flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2.5 text-left pointer-coarse:min-h-11 transition-colors hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary" @click="go(group, row)">
              <span class="min-w-0">
                <span class="block break-all font-mono text-label-md">{{ row.title }}</span>
                <span class="block text-body-sm text-secondary">{{ formatDate(row.created_at) }}<template v-if="row.subtitle"> · {{ row.subtitle }}</template></span>
              </span>
              <StatusBadge :tone="badge(group, row).tone" size="sm">{{ badge(group, row).label }}</StatusBadge>
            </button>
          </li>
        </ul>
        <button
          v-if="group.rows.length > PREVIEW"
          type="button"
          class="mt-1 inline-flex min-h-9 cursor-pointer items-center gap-1 rounded-full text-label-md underline-offset-4 pointer-coarse:min-h-11 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
          :aria-expanded="!!expanded[group.key]"
          :aria-controls="`history-${group.key}`"
          @click="expanded[group.key] = !expanded[group.key]"
        >{{ expanded[group.key] ? 'Tampilkan lebih sedikit' : `Lihat semua (${group.rows.length})` }}<AdminIcon name="chevron-down" :size="16" :class="expanded[group.key] && 'rotate-180'" /></button>
      </div>
    </template>
  </section>
</template>
