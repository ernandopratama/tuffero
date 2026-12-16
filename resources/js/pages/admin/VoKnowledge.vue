<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import AppModal from '../../components/ui/AppModal.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import AddButton from '../../components/ui/AddButton.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// Data pelajaran AI Skrip VO: contoh naskah per gaya, gaya bahasa brand, kata dipakai dan dilarang. Dikirim ke AI sebagai acuan
// (contoh acak per gaya, tiap bagian dipotong supaya biaya terkendali). Marketing hanya melihat; izin dijaga server.
const MAX_BODY = 2000;
const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary';

const items = ref([]);
const brands = ref([]);
const styles = ref([]);
const kinds = ref([]);
const canManage = ref(false);
const loading = ref(true);
const error = ref('');
const filter = reactive({ brand: 'tuffero', kind: '' });

const dialog = ref(null);
const editing = ref(null);
const saving = ref(false);
const formError = ref('');
const fieldErrors = ref({});
const blank = { brand: 'tuffero', kind: 'contoh', style: 'santai', title: '', body: '', sort_order: '', is_active: true };
const form = reactive({ ...blank });

const label = (list, key) => list.find((item) => item.key === key)?.label ?? key;
const shown = computed(() => items.value.filter((item) => item.brand === filter.brand && (!filter.kind || item.kind === filter.kind)));
const count = (brand) => items.value.filter((item) => item.brand === brand && item.is_active).length;

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const { data } = await api.get('/admin/vo-knowledge');
        ({ items: items.value, brands: brands.value, styles: styles.value, kinds: kinds.value, can_manage: canManage.value } = data.data);
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

function open(item = null) {
    editing.value = item;
    Object.assign(form, blank, { brand: filter.brand }, item ? { ...item, style: item.style || 'santai' } : {});
    formError.value = '';
    fieldErrors.value = {};
    dialog.value.showModal();
}

async function save() {
    saving.value = true;
    formError.value = '';
    fieldErrors.value = {};
    const body = { brand: form.brand, kind: form.kind, style: form.kind === 'contoh' ? form.style : null, title: form.title, body: form.body, is_active: form.is_active };
    if (form.sort_order !== '' && form.sort_order !== null) body.sort_order = Number(form.sort_order);
    try {
        if (editing.value) await api.patch(`/admin/vo-knowledge/${editing.value.id}`, body, { toast: 'Data pelajaran disimpan.' });
        else await api.post('/admin/vo-knowledge', body, { toast: 'Data pelajaran ditambah.' });
        dialog.value.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        formError.value = message;
        fieldErrors.value = fields;
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Data Pelajaran AI Skrip VO" description="Acuan gaya untuk Generator Skrip VO: contoh naskah bagus per gaya, gaya bahasa brand, serta kata yang dipakai dan dilarang. Tiap permintaan memakai gaya bahasa dan daftar kata brand itu, plus 3 contoh acak dengan gaya yang sama. Fakta, harga, dan nama di contoh tidak dipakai AI kecuali ditulis di prompt. Yang tidak dipakai lagi dinonaktifkan. Setiap perubahan tercatat di Audit Log." />
    <AddButton v-if="canManage" label="Tambah data" @click="open()" />
  </div>

  <p v-if="!loading && !error && !canManage" class="mt-space-md rounded-2xl bg-info-surface px-4 py-3 text-body-sm text-info">Anda hanya bisa melihat. Perubahan dilakukan Pemilik, Admin Toko, atau Super Admin.</p>

  <div class="mt-space-lg flex flex-wrap items-end gap-space-md">
    <div role="group" aria-label="Brand" class="inline-flex rounded-full border border-border bg-surface p-1">
      <button v-for="brand in brands" :key="brand.key" type="button" :aria-pressed="filter.brand === brand.key" class="inline-flex min-h-11 items-center gap-2 rounded-full px-4 text-label-md" :class="[press, filter.brand === brand.key ? 'bg-accent' : 'hover:bg-accent-tint-15']" @click="filter.brand = brand.key">
        {{ brand.label }} <span class="tabular-nums text-secondary">{{ count(brand.key) }}</span>
      </button>
    </div>
    <label class="block min-w-52 text-label-md">
      Jenis
      <select v-model="filter.kind" :class="field">
        <option value="">Semua jenis</option>
        <option v-for="kind in kinds" :key="kind.key" :value="kind.key">{{ kind.label }}</option>
      </select>
    </label>
  </div>

  <div v-if="loading" role="status" aria-label="Memuat data pelajaran" class="mt-space-lg grid gap-space-md lg:grid-cols-2">
    <div v-for="n in 4" :key="n" class="h-44 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
  </div>

  <div v-else-if="error" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ error }}</span>
    <button type="button" :class="`min-h-11 rounded-full border border-on-error-surface px-4 text-label-md hover:bg-error/10 ${press}`" @click="load">Coba lagi</button>
  </div>

  <div v-else-if="!shown.length" class="mt-space-lg flex flex-col items-center gap-3 rounded-3xl border border-dashed border-border bg-surface px-6 py-14 text-center">
    <span class="grid size-14 place-items-center rounded-2xl bg-accent-tint-15 text-primary" aria-hidden="true"><AdminIcon name="document" :size="26" /></span>
    <p class="font-heading text-headline-sm">Belum ada data</p>
    <p class="max-w-md text-body-sm text-secondary">Tambahkan contoh naskah yang sudah terbukti bagus supaya AI menulis dengan gaya tim.</p>
    <AddButton v-if="canManage" label="Tambah data" expanded class="mt-1" @click="open()" />
  </div>

  <ul v-else class="mt-space-lg grid grid-cols-1 gap-space-md lg:grid-cols-2">
    <li v-for="item in shown" :key="item.id" class="flex min-w-0 flex-col rounded-3xl border bg-surface p-space-md shadow-card" :class="item.is_active ? 'border-border' : 'border-dashed border-border bg-surface/60'">
      <div class="flex items-start gap-3">
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap gap-1.5">
            <span class="rounded-full bg-secondary-tint-12 px-2.5 py-0.5 text-label-sm">{{ label(kinds, item.kind) }}</span>
            <span v-if="item.style" class="rounded-full bg-accent-tint-15 px-2.5 py-0.5 text-label-sm">{{ label(styles, item.style) }}</span>
            <span v-if="!item.is_active" class="rounded-full bg-secondary-tint-12 px-2.5 py-0.5 text-label-sm text-secondary">Nonaktif</span>
          </div>
          <h2 class="mt-2 break-words font-heading text-headline-sm" :class="item.is_active ? '' : 'text-secondary'">{{ item.title }}</h2>
        </div>
        <IconAction v-if="canManage" icon="edit" label="Ubah" :subject="item.title" @click="open(item)" />
      </div>
      <details class="mt-space-sm text-body-sm">
        <summary class="flex min-h-11 cursor-pointer items-center text-label-md">Lihat isi <span class="ml-1 font-normal text-secondary">({{ item.body.length }} karakter)</span></summary>
        <p class="whitespace-pre-line break-words leading-relaxed">{{ item.body }}</p>
      </details>
      <p class="mt-auto pt-2 text-label-sm text-secondary">{{ item.editor || 'Data awal' }}</p>
    </li>
  </ul>

  <AppModal ref="dialog" :variant="editing ? 'update' : 'create'" size="2xl" :title="editing ? 'Ubah data pelajaran' : 'Tambah data pelajaran'" :subtitle="editing ? editing.title : 'Acuan gaya Generator Skrip VO'">
    <form id="vo-knowledge-form" class="space-y-space-md" @submit.prevent="save">
      <p v-if="formError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ formError }}</p>
      <div class="grid gap-space-md sm:grid-cols-3">
        <label class="block text-label-md">
          Brand
          <select v-model="form.brand" :class="field"><option v-for="brand in brands" :key="brand.key" :value="brand.key">{{ brand.label }}</option></select>
          <span v-if="fieldErrors.brand" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.brand[0] }}</span>
        </label>
        <label class="block text-label-md">
          Jenis
          <select v-model="form.kind" :class="field"><option v-for="kind in kinds" :key="kind.key" :value="kind.key">{{ kind.label }}</option></select>
          <span v-if="fieldErrors.kind" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.kind[0] }}</span>
        </label>
        <label v-if="form.kind === 'contoh'" class="block text-label-md">
          Gaya
          <select v-model="form.style" :class="field"><option v-for="style in styles" :key="style.key" :value="style.key">{{ style.label }}</option></select>
          <span v-if="fieldErrors.style" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.style[0] }}</span>
        </label>
      </div>
      <label class="block text-label-md">
        Judul singkat
        <input v-model="form.title" required minlength="3" maxlength="120" :class="field" />
        <span v-if="fieldErrors.title" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.title[0] }}</span>
      </label>
      <label class="block text-label-md">
        Isi
        <textarea v-model="form.body" required rows="8" :maxlength="MAX_BODY" :class="`${field} resize-y`" :placeholder="form.kind === 'contoh' ? 'Tempel satu naskah VO yang bagus, satu paragraf.' : form.kind === 'gaya' ? 'Cara brand bertutur: sapaan, nada, pembuka, penutup.' : 'Pisahkan dengan koma.'"></textarea>
        <span class="mt-1 flex justify-between gap-2 text-body-sm font-normal text-secondary">
          <span v-if="fieldErrors.body" class="text-error">{{ fieldErrors.body[0] }}</span>
          <span class="ml-auto tabular-nums">{{ form.body.length }}/{{ MAX_BODY }}</span>
        </span>
        <span class="block text-body-sm font-normal text-secondary">AI membaca paling banyak 1.000 karakter per contoh, 1.500 untuk gaya bahasa, dan 800 untuk tiap daftar kata.</span>
      </label>
      <div class="grid gap-space-md sm:grid-cols-2">
        <label class="block text-label-md">
          Urutan <span class="font-normal text-secondary">(opsional)</span>
          <input v-model="form.sort_order" type="number" min="0" max="1000" :class="field" />
        </label>
        <label class="mt-6 flex min-h-11 cursor-pointer items-center gap-3 rounded-2xl border p-3" :class="form.is_active ? 'border-primary bg-accent-tint-12' : 'border-border'">
          <input v-model="form.is_active" type="checkbox" class="size-4 accent-primary" />
          <span class="text-label-md">Aktif, dipakai AI</span>
        </label>
      </div>
    </form>
    <template #footer>
      <button type="button" :class="`inline-flex min-h-11 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="dialog.close()">Batal</button>
      <button form="vo-knowledge-form" :disabled="saving" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`"><AdminIcon name="check" :size="16" />{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
    </template>
  </AppModal>
</template>
