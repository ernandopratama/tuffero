<script setup>
// Bagikan Studio Video (D-183): pembuat memberi akun admin lain hak "Lihat" (hanya hasil) atau "Edit" (semua kecuali hapus dan
// bagikan). `studioId` terisi = satu video; kosong = semua video saya, termasuk yang dibuat nanti. Server yang menjaga haknya.
import { computed, ref } from 'vue';
import AdminIcon from '../AdminIcon.vue';
import AppModal from '../ui/AppModal.vue';
import SegmentedControl from '../ui/SegmentedControl.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

const props = defineProps({
    studioId: { type: String, default: null },
    title: { type: String, default: '' },
});
const emit = defineEmits(['changed']);

const ROLE_OPTIONS = [{ value: 'view', label: 'Lihat', fa: 'eye' }, { value: 'edit', label: 'Edit', fa: 'pen-to-square' }];
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary';
const btn = 'inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong active:scale-[0.97] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60';

const dialog = ref(null);
const targets = ref([]);
const shares = ref([]);
const loading = ref(false);
const busy = ref(false);
const error = ref('');
const pick = ref('');
const role = ref('view');

const shared = computed(() => new Set(shares.value.filter((s) => s.scope === (props.studioId ? 'video' : 'semua')).map((s) => s.user.id)));
const available = computed(() => targets.value.filter((t) => !shared.value.has(t.id)));

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const [t, s] = await Promise.all([
            api.get('/admin/studio-videos/share-targets'),
            props.studioId ? api.get(`/admin/studio-videos/${props.studioId}`) : api.get('/admin/studio-videos/shares'),
        ]);
        targets.value = t.data.data.items;
        shares.value = props.studioId ? (s.data.data.shares ?? []) : s.data.data.items;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

function open() {
    pick.value = '';
    role.value = 'view';
    dialog.value.showModal();
    load();
}
defineExpose({ open });

async function save(userId, canEdit) {
    busy.value = true;
    error.value = '';
    try {
        await api.post('/admin/studio-videos/shares', { user: userId, can_edit: canEdit, studio: props.studioId }, { toast: 'Akses disimpan.' });
        pick.value = '';
        await load();
        emit('changed');
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}

async function remove(share) {
    busy.value = true;
    error.value = '';
    try {
        await api.delete(`/admin/studio-videos/shares/${share.id}`, { toast: 'Akses dicabut.' });
        await load();
        emit('changed');
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
  <AppModal ref="dialog" variant="update" size="md" :title="studioId ? 'Bagikan video' : 'Bagikan semua video saya'" :subtitle="studioId ? title : 'Termasuk video yang dibuat nanti'">
    <p class="text-body-sm text-secondary">
      <strong class="font-semibold text-primary">Lihat</strong>: membuka video, preview, unduh hasil, dan caption.
      <strong class="font-semibold text-primary">Edit</strong>: juga ubah isian, bahan, buat video, revisi, setujui. Hapus dan mengatur bagikan tetap hanya Anda.
    </p>
    <p v-if="error" role="alert" class="mt-3 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

    <form class="mt-space-md space-y-3 rounded-2xl border border-border p-3" @submit.prevent="pick && save(pick, role === 'edit')">
      <label class="block text-label-md">
        Bagikan ke
        <select v-model="pick" :disabled="busy || loading" :class="field">
          <option value="" disabled>{{ loading ? 'Memuat akun...' : available.length ? 'Pilih akun admin' : 'Semua akun sudah mendapat akses' }}</option>
          <option v-for="t in available" :key="t.id" :value="t.id">{{ t.name }}{{ t.role ? ` (${t.role})` : '' }}</option>
        </select>
      </label>
      <fieldset>
        <legend class="mb-1 text-label-md">Hak akses</legend>
        <SegmentedControl v-model="role" label="Hak akses" :options="ROLE_OPTIONS" />
      </fieldset>
      <button type="submit" :disabled="busy || !pick" :class="`${btn} w-full sm:w-auto`"><AdminIcon name="plus" :size="16" />{{ busy ? 'Menyimpan...' : 'Beri akses' }}</button>
    </form>

    <h3 class="mt-space-md text-label-md">Sudah punya akses</h3>
    <div v-if="loading" class="mt-2 space-y-2" aria-busy="true"><div v-for="n in 2" :key="n" class="h-14 animate-pulse rounded-2xl bg-accent-tint-12 motion-reduce:animate-none"></div></div>
    <p v-else-if="!shares.length" class="mt-2 text-body-sm text-secondary">Belum dibagikan ke siapa pun.</p>
    <ul v-else class="mt-2 space-y-2">
      <li v-for="share in shares" :key="share.id" class="flex flex-wrap items-center gap-2 rounded-2xl bg-accent-tint-12 p-2 pl-3">
        <span class="min-w-0 flex-1">
          <span class="block truncate text-label-md">{{ share.user.name }}</span>
          <span class="block text-body-sm text-secondary">{{ share.scope === 'semua' ? 'Semua video' : 'Video ini' }} · {{ share.can_edit ? 'Edit' : 'Lihat' }}</span>
        </span>
        <!-- Bagikan "semua video" diatur dari halaman daftar; di sini hanya ditampilkan. -->
        <template v-if="share.scope === (studioId ? 'video' : 'semua')">
          <button type="button" :disabled="busy" :class="btn" :aria-label="`Ubah akses ${share.user.name} menjadi ${share.can_edit ? 'Lihat' : 'Edit'}`" @click="save(share.user.id, !share.can_edit)">{{ share.can_edit ? 'Jadikan Lihat' : 'Jadikan Edit' }}</button>
          <button type="button" :disabled="busy" class="grid size-11 place-items-center rounded-full text-error hover:bg-error-surface focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50" :aria-label="`Cabut akses ${share.user.name}`" @click="remove(share)"><AdminIcon name="x" :size="18" /></button>
        </template>
      </li>
    </ul>

    <template #footer>
      <button type="button" :class="btn" @click="dialog.close()">Selesai</button>
    </template>
  </AppModal>
</template>
