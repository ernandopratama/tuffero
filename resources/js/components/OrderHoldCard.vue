<script setup>
import { computed, ref } from 'vue';
import AdminIcon from './AdminIcon.vue';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { useAuthStore } from '../stores/auth';
import { formatDate } from '../utils/datetime';

// Hold pesanan: otomatis dari pengajuan batal yang terbuka, atau manual oleh staf. Izin sebenarnya diperiksa server;
// di sini hanya menentukan tombol mana yang tampil.
const props = defineProps({ order: { type: Object, required: true } });
const emit = defineEmits(['updated']);
const auth = useAuthStore();

const hold = computed(() => props.order.hold);
const openRequests = computed(() => (props.order.cancellations || []).filter((c) => ['submitted', 'validated'].includes(c.status)).map((c) => c.request_number));
const canHold = computed(() => !hold.value?.manual && ['paid', 'processing'].includes(props.order.status) && auth.can('orders.hold_manage'));
const canRelease = computed(() => !!hold.value
    && (!hold.value.auto || auth.can('orders.hold_release_cancellation'))
    && (!hold.value.manual || auth.can('orders.hold_manage')));

const mode = ref('');
const reason = ref('');
const busy = ref(false);
const error = ref('');

function start(next) {
    mode.value = next;
    reason.value = '';
    error.value = '';
}

async function submit() {
    if (!reason.value.trim()) {
        error.value = 'Alasan wajib diisi.';
        return;
    }
    busy.value = true;
    error.value = '';
    const path = mode.value === 'hold' ? 'hold' : 'release-hold';
    const toast = mode.value === 'hold' ? 'Pesanan ditahan.' : 'Hold dilepas.';
    try {
        await api.post(`/admin/orders/${props.order.id}/${path}`, { reason: reason.value.trim() }, { toast });
        mode.value = '';
        emit('updated');
    } catch (e) {
        const failed = apiError(e);
        error.value = failed.fields?.reason?.[0] || failed.fields?.hold?.[0] || failed.message;
    } finally {
        busy.value = false;
    }
}

const BTN = 'inline-flex min-h-10 items-center gap-1.5 rounded-full px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60';
</script>

<template>
  <section v-if="hold || canHold" class="rounded-2xl border p-4" :class="hold ? 'border-warning/40 bg-warning-surface/50' : 'border-border'" aria-labelledby="od-hold">
    <h3 id="od-hold" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="alert" :size="20" />{{ hold ? 'Pesanan ditahan (Hold)' : 'Tahan pesanan' }}</h3>
    <template v-if="hold">
      <p v-if="hold.auto" class="mt-1">
        Ada pengajuan pembatalan yang belum selesai<template v-if="openRequests.length"> ({{ openRequests.join(', ') }})</template>. Pesanan tidak bisa diproses atau dikirim sampai pengajuan selesai.
        Melepas hold ini ikut menutup pengajuannya dengan alasan Anda, dan pelanggan diberi tahu lewat email. Hanya Super Admin.
      </p>
      <p v-if="hold.manual" class="mt-1">
        Ditahan manual oleh {{ hold.held_by || 'staf' }}<template v-if="hold.held_at"> · {{ formatDate(hold.held_at) }}</template><template v-if="hold.reason"> · “{{ hold.reason }}”</template>. Jangan dikemas atau dikirim sampai hold dilepas.
      </p>
    </template>
    <p v-else class="mt-1 text-secondary">Menahan pesanan supaya tidak diproses atau dikirim. Status, pembayaran, dan stok tidak berubah.</p>

    <div v-if="!mode" class="mt-space-sm flex flex-wrap gap-2">
      <button v-if="canRelease" type="button" :class="[BTN, 'bg-primary text-surface hover:bg-primary/90']" @click="start('release')"><AdminIcon name="check" :size="16" />Lepas Hold</button>
      <button v-if="canHold" type="button" :class="[BTN, 'border border-warning text-warning hover:bg-warning-surface']" @click="start('hold')"><AdminIcon name="alert" :size="16" />Tahan Pesanan</button>
    </div>

    <form v-if="mode" class="mt-space-sm space-y-2" @submit.prevent="submit">
      <label for="od-hold-reason" class="block text-label-md">{{ mode === 'hold' ? 'Alasan menahan (wajib, dicatat di audit log)' : 'Alasan melepas hold (wajib, dicatat di audit log)' }}</label>
      <textarea id="od-hold-reason" v-model="reason" rows="2" maxlength="500" required class="w-full rounded-xl border border-border bg-surface px-3 py-2 focus-visible:outline-2 focus-visible:outline-primary" :aria-invalid="!!error" :aria-describedby="error ? 'od-hold-error' : undefined"></textarea>
      <p v-if="error" id="od-hold-error" role="alert" class="text-error">{{ error }}</p>
      <div class="flex flex-wrap gap-2">
        <button type="submit" :disabled="busy" :aria-busy="busy" :class="[BTN, 'bg-primary text-surface hover:bg-primary/90']">{{ busy ? 'Menyimpan...' : mode === 'hold' ? 'Tahan pesanan' : 'Lepas Hold' }}</button>
        <button type="button" :disabled="busy" :class="[BTN, 'border border-border hover:bg-accent-tint-15']" @click="mode = ''">Batal</button>
      </div>
    </form>
  </section>
</template>
