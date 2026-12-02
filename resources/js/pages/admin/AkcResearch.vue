<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import TidyText from '../../components/TidyText.vue';
import AppModal from '../../components/ui/AppModal.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { useAuthStore } from '../../stores/auth';

// D-188 tahap 3: riset AI @alurkisahcerita. Claude mencari di web memakai Profil Niche saja, tidak pernah data Tuffero.
// Jadwal mingguan (Senin 07.00 WIB) dan tombol Riset ide menghasilkan laporan bacaan, bukan konten untuk diposting.
const auth = useAuthStore();
const canManage = computed(() => auth.can('akc.manage'));

const stamp = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-70';
const btn = `inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;

const items = ref([]);
const aiEnabled = ref(false);
const loading = ref(true);
const loadError = ref('');
const openId = ref('');

async function load() {
    loading.value = true;
    loadError.value = '';
    try {
        const { data } = await api.get('/admin/akc/research');
        items.value = data.data.items;
        aiEnabled.value = data.data.ai_enabled;
        openId.value = items.value[0]?.id ?? '';
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
// `?baru=1` dari Ringkasan AKC langsung membuka dialog Riset ide (bila riset AI aktif).
const route = useRoute();
const router = useRouter();
onMounted(async () => {
    await load();
    if (route.query.baru && canManage.value && aiEnabled.value) {
        router.replace({ query: {} });
        openDialog();
    }
});

// Riset baru: brief opsional; bisa memakan sampai 2 menit karena mencari di web.
const dialog = ref(null);
const brief = ref('');
const busy = ref(false);
const formError = ref('');

function openDialog() {
    brief.value = '';
    formError.value = '';
    dialog.value.showModal();
}

async function generate() {
    busy.value = true;
    formError.value = '';
    try {
        const { data } = await api.post('/admin/akc/research', { brief: brief.value.trim() || null }, { toast: 'Riset selesai.', timeout: 150000 });
        items.value = data.data.items;
        openId.value = items.value[0]?.id ?? '';
        dialog.value.close();
    } catch (e) {
        formError.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}

const deleteDialog = ref(null);
const toDelete = ref(null);

function askDelete(row) {
    toDelete.value = row;
    deleteDialog.value.showModal();
}

async function confirmDelete() {
    busy.value = true;
    try {
        await api.delete(`/admin/akc/research/${toDelete.value.id}`, { toast: 'Riset dihapus.' });
        items.value = items.value.filter((row) => row.id !== toDelete.value.id);
        deleteDialog.value.close();
    } catch (e) {
        loadError.value = apiError(e).message;
        deleteDialog.value.close();
    } finally {
        busy.value = false;
    }
}
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Riset AI" description="Ide dan tren untuk @alurkisahcerita, dicari Claude di web dengan sumber dan periode. Hanya memakai Profil Niche dan judul cerita AKC. Otomatis tiap Senin 07.00 WIB." />
    <button v-if="canManage" type="button" :disabled="!aiEnabled" :title="aiEnabled ? '' : 'Riset AI belum aktif. Hubungi Super Admin.'" :class="btnPrimary" @click="openDialog"><AdminIcon name="sparkles" :size="16" />Riset ide</button>
  </div>

  <div v-if="loading" role="status" aria-label="Memuat riset" class="mt-space-lg space-y-space-md">
    <div v-for="n in 2" :key="n" class="h-32 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
  </div>

  <div v-else-if="loadError && !items.length" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`rounded-full border border-on-error-surface px-4 py-1.5 pointer-coarse:min-h-11 text-label-md hover:bg-error/10 ${press}`" @click="load">Muat ulang</button>
  </div>

  <template v-else>
    <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>
    <p v-if="!aiEnabled" role="status" class="mt-space-md rounded-2xl bg-warning-surface px-4 py-3 text-body-sm text-warning">Riset AI belum aktif di server (kunci Claude API atau saklar AI Marketing mati). Jadwal mingguan juga dilewati.</p>

    <div v-if="!items.length" class="mt-space-lg flex flex-col items-center gap-3 rounded-3xl border border-dashed border-border bg-surface px-6 py-14 text-center">
      <span class="grid size-14 place-items-center rounded-2xl bg-accent-tint-15 text-primary" aria-hidden="true"><AdminIcon name="sparkles" :size="26" /></span>
      <p class="font-heading text-headline-sm">Belum ada riset</p>
      <p class="max-w-md text-body-sm text-secondary">Isi Profil Niche dulu, lalu tekan Riset ide. Riset juga dibuat otomatis tiap Senin.</p>
      <RouterLink :to="{ name: 'AdminAkcProfile' }" :class="btn">Buka Profil Niche</RouterLink>
    </div>

    <ul v-else class="mt-space-lg space-y-space-md">
      <li v-for="row in items" :key="row.id" class="rounded-3xl border border-border bg-surface shadow-card">
        <div class="flex items-start gap-2 p-space-md max-sm:p-4">
          <button type="button" class="min-w-0 flex-1 cursor-pointer text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" :aria-expanded="openId === row.id" @click="openId = openId === row.id ? '' : row.id">
            <span class="flex flex-wrap items-center gap-2">
              <span class="rounded-full px-2.5 py-1 text-label-sm text-surface" :class="row.origin === 'scheduled' ? 'bg-[#0F766E]' : 'bg-[#6D28D9]'">{{ row.origin === 'scheduled' ? 'Jadwal mingguan' : 'Riset ide' }}</span>
              <span class="text-body-sm text-secondary">{{ stamp.format(new Date(row.created_at)) }}<template v-if="row.requester"> · {{ row.requester }}</template></span>
            </span>
            <span class="mt-2 block font-heading text-headline-sm break-words">{{ row.title }}</span>
            <span class="mt-1 block text-body-sm text-secondary">Periode {{ row.source_period }}</span>
          </button>
          <IconAction v-if="canManage" icon="trash" tone="danger" label="Hapus" :subject="row.title" @click="askDelete(row)" />
        </div>
        <div v-if="openId === row.id" class="border-t border-border p-space-md max-sm:p-4">
          <p v-if="row.brief" class="mb-3 rounded-2xl bg-secondary-tint-12 px-3 py-2 text-body-sm break-words">Brief: {{ row.brief }}</p>
          <TidyText :text="row.body" class="text-body-md" />
          <h3 class="mt-4 text-label-md">Sumber</h3>
          <ul class="mt-1 space-y-1">
            <li v-for="source in row.sources" :key="source.url" class="min-w-0 text-body-sm">
              <a :href="source.url" target="_blank" rel="noopener noreferrer nofollow" class="break-all underline underline-offset-2 hover:text-primary">{{ source.title }}</a>
            </li>
          </ul>
        </div>
      </li>
    </ul>
  </template>

  <AppModal ref="dialog" variant="create" size="lg" icon="sparkles" title="Riset ide" subtitle="Claude mencari tren 7 hari terakhir untuk niche @alurkisahcerita.">
    <form id="akc-research-form" class="space-y-space-md" @submit.prevent="generate">
      <p v-if="formError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ formError }}</p>
      <label class="block text-label-md">
        Arah tambahan <span class="font-normal text-secondary">(opsional)</span>
        <textarea v-model="brief" :disabled="busy" rows="4" maxlength="1000" placeholder="Contoh: ide cerita misteri untuk malam Jumat, format carousel." :class="`${field} resize-y`"></textarea>
        <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ brief.length }}/1000</span>
      </label>
      <p class="text-body-sm text-secondary">Bisa memakan waktu sampai 2 menit. Yang dikirim ke Claude hanya Profil Niche, judul cerita AKC, dan arah tambahan ini. Tanpa sumber yang bisa dikutip, riset tidak disimpan.</p>
    </form>
    <template #footer>
      <button type="button" :disabled="busy" :class="btn" @click="dialog.close()">Batal</button>
      <button form="akc-research-form" :disabled="busy" :class="btnPrimary"><AdminIcon name="sparkles" :size="16" />{{ busy ? 'Claude sedang meriset...' : 'Mulai riset' }}</button>
    </template>
  </AppModal>

  <AppModal ref="deleteDialog" variant="delete" size="md" title="Hapus riset?" :subtitle="toDelete?.title">
    <p class="text-body-sm">Riset ini hilang dari daftar. Penghapusan tercatat di Audit Log.</p>
    <template #footer>
      <button type="button" :disabled="busy" :class="btn" @click="deleteDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="confirmDelete"><AdminIcon name="trash" :size="16" />{{ busy ? 'Menghapus...' : 'Hapus' }}</button>
    </template>
  </AppModal>
</template>
