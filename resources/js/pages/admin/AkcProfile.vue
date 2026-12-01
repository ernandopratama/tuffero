<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import CtaButton from '../../components/ui/CtaButton.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { useAuthStore } from '../../stores/auth';

// D-188 tahap 2: profil niche @alurkisahcerita. Admin AKC mengisi, Pemilik hanya melihat. Tahap 3 memakai isinya sebagai bahan riset AI.
const auth = useAuthStore();
const canManage = computed(() => auth.can('akc.manage'));
const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';
const field = 'mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-70 resize-y';
const stamp = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

const FIELDS = [
    { key: 'niche', label: 'Niche', hint: 'Jenis cerita yang dibangun, mis. misteri pendek, kisah inspiratif, horor lokal.' },
    { key: 'audience', label: 'Pembaca sasaran', hint: 'Usia, minat, dan kebiasaan pembaca yang dituju.' },
    { key: 'tone', label: 'Gaya bahasa', hint: 'Nada dan cara bercerita, mis. santai, puitis, menegangkan.' },
    { key: 'avoid', label: 'Hindari', hint: 'Topik atau kata yang tidak boleh dipakai.' },
];

const form = reactive({ niche: '', audience: '', tone: '', avoid: '' });
const meta = ref({ updated_at: null, editor: null });
const loading = ref(true);
const loadError = ref('');
const saving = ref(false);
const formError = ref('');
const fieldErrors = ref({});

function fill(data) {
    for (const { key } of FIELDS) form[key] = data[key] ?? '';
    meta.value = { updated_at: data.updated_at, editor: data.editor };
}

async function load() {
    loading.value = true;
    loadError.value = '';
    try {
        fill((await api.get('/admin/akc/profile')).data.data);
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
onMounted(load);

async function save() {
    saving.value = true;
    formError.value = '';
    fieldErrors.value = {};
    try {
        const body = Object.fromEntries(FIELDS.map(({ key }) => [key, form[key].trim() || null]));
        fill((await api.put('/admin/akc/profile', body, { toast: 'Profil niche disimpan.' })).data.data);
    } catch (e) {
        const { message, fields } = apiError(e);
        formError.value = message;
        fieldErrors.value = fields;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
  <PageHeader title="Profil Niche" description="Arah konten @alurkisahcerita. Riset AI nanti hanya memakai profil ini, tidak pernah data Tuffero." />

  <div v-if="loading" class="mt-space-md h-96 animate-pulse-soft rounded-card bg-secondary-tint-12" role="status" aria-label="Memuat profil niche"></div>

  <div v-else-if="loadError" role="alert" :class="`${card} mt-space-md`">
    <h2 class="font-heading text-headline-sm">Profil niche belum bisa dimuat</h2>
    <p class="mt-1 text-secondary">{{ loadError }}</p>
    <button type="button" class="mt-4 inline-flex h-10 cursor-pointer items-center rounded-full bg-accent px-5 text-label-md hover:bg-accent-hover" @click="load">Coba lagi</button>
  </div>

  <form v-else :class="`${card} mt-space-md space-y-space-md`" @submit.prevent="save">
    <p v-if="formError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ formError }}</p>
    <fieldset :disabled="saving || !canManage" class="grid gap-space-md md:grid-cols-2">
      <label v-for="item in FIELDS" :key="item.key" class="block text-label-md">
        {{ item.label }}
        <span class="block text-body-sm font-normal text-secondary">{{ item.hint }}</span>
        <textarea v-model="form[item.key]" rows="4" maxlength="2000" :class="field"></textarea>
        <span v-if="fieldErrors[item.key]" class="block text-body-sm font-normal text-error">{{ fieldErrors[item.key][0] }}</span>
      </label>
    </fieldset>
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-body-sm text-secondary">{{ meta.updated_at ? `Terakhir diubah ${meta.editor || 'akun yang sudah dihapus'}, ${stamp.format(new Date(meta.updated_at))}` : 'Belum pernah diisi.' }}</p>
      <!-- mr/mb: ruang untuk bayangan tombol miring -->
      <CtaButton v-if="canManage" type="submit" :busy="saving" class="mb-1.5 mr-2">{{ saving ? 'Menyimpan...' : 'Simpan' }}</CtaButton>
    </div>
  </form>
</template>
