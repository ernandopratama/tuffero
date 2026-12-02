<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import AddButton from '../../components/ui/AddButton.vue';
import AppModal from '../../components/ui/AppModal.vue';
import CtaButton from '../../components/ui/CtaButton.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { useAuthStore } from '../../stores/auth';

// D-188 tahap 2: cerita @alurkisahcerita. Admin AKC menyusun dan mengajukan, Pemilik atau Super Admin memutuskan, posting manual.
// Izin sebenarnya dijaga server; tombol di sini hanya mengikuti izin supaya tidak membingungkan.
const auth = useAuthStore();
const canManage = computed(() => auth.can('akc.manage'));
const canApprove = computed(() => auth.can('akc.approve'));

const day = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const STATUS = {
    draft: { label: 'Draf', solid: 'bg-[#64748B]' },
    in_review: { label: 'Menunggu keputusan', solid: 'bg-[#B45309]' },
    approved: { label: 'Disetujui', solid: 'bg-success' },
    rejected: { label: 'Ditolak', solid: 'bg-error' },
    posted: { label: 'Sudah diposting', solid: 'bg-[#4338CA]' },
};
const FORMAT_ICONS = { carousel: 'layers', reels: 'video', narrated_video: 'play', long_caption: 'document' };
const EDITABLE = ['draft', 'rejected'];

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-70';
const btn = `inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;
const chip = (on) => `inline-flex min-h-10 shrink-0 items-center whitespace-nowrap rounded-full border px-3 text-label-md ${press} ${on ? 'border-primary bg-accent-tint-15' : 'border-border hover:bg-accent-tint-12'}`;

const items = ref([]);
const formats = ref({});
const maxSlides = ref(20);
const maxCaption = ref(2200);
const loading = ref(true);
const loadError = ref('');
const filter = ref('');
const busy = ref(false);

const counts = computed(() => Object.fromEntries(Object.keys(STATUS).map((key) => [key, items.value.filter((row) => row.status === key).length])));
const visible = computed(() => (filter.value ? items.value.filter((row) => row.status === filter.value) : items.value));
const formatOptions = computed(() => Object.entries(formats.value).map(([value, label]) => ({ value, label, icon: FORMAT_ICONS[value] })));
const editable = (row) => EDITABLE.includes(row.status);
const label = (row) => (row ? `Cerita #${row.number} · ${row.title}` : '');

async function load(quiet = false) {
    if (!quiet) loading.value = true;
    loadError.value = '';
    try {
        const { data } = await api.get('/admin/akc/stories');
        items.value = data.data.items;
        formats.value = data.data.formats;
        maxSlides.value = data.data.max_slides;
        maxCaption.value = data.data.max_caption;
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
// Tautan dari Ringkasan AKC: `?status=` membuka filter status, `?baru=1` langsung membuka formulir tambah.
const route = useRoute();
const router = useRouter();
onMounted(async () => {
    if (STATUS[route.query.status]) filter.value = route.query.status;
    await load();
    if (route.query.baru && canManage.value && !loadError.value) {
        router.replace({ query: { ...route.query, baru: undefined } });
        open();
    }
});

// Formulir tambah dan ubah. Pemilik membuka dalam mode baca.
const dialog = ref(null);
const editing = ref(null);
const readOnly = computed(() => Boolean(editing.value) && !(canManage.value && editable(editing.value)));
const blank = { format: 'carousel', title: '', body: '', slides: [''], caption: '', scheduled_on: '' };
const form = reactive({ ...blank });
const saving = ref(false);
const formError = ref('');
const fieldErrors = ref({});

function open(row = null) {
    formError.value = '';
    fieldErrors.value = {};
    editing.value = row;
    Object.assign(form, blank, row ? { format: row.format, title: row.title, body: row.body, slides: row.slides.length ? [...row.slides] : [''], caption: row.caption ?? '', scheduled_on: row.scheduled_on ?? '' } : { slides: [''] });
    dialog.value.showModal();
}

function addSlide() {
    if (form.slides.length < maxSlides.value) form.slides.push('');
}

async function save() {
    saving.value = true;
    formError.value = '';
    fieldErrors.value = {};
    const body = { ...form, slides: form.format === 'carousel' ? form.slides : [], caption: form.caption || null, scheduled_on: form.scheduled_on || null };
    try {
        if (editing.value) await api.patch(`/admin/akc/stories/${editing.value.id}`, body, { toast: 'Cerita disimpan.' });
        else await api.post('/admin/akc/stories', body, { toast: 'Cerita dibuat.' });
        dialog.value.close();
        await load(true);
    } catch (e) {
        const { message, fields } = apiError(e);
        formError.value = message;
        fieldErrors.value = fields;
    } finally {
        saving.value = false;
    }
}

const MOVE_TOAST = { submit: 'Cerita diajukan ke Pemilik.', withdraw: 'Cerita ditarik kembali.', post: 'Cerita ditandai sudah diposting.' };
async function move(row, action) {
    busy.value = true;
    try {
        await api.post(`/admin/akc/stories/${row.id}/move`, { action }, { toast: MOVE_TOAST[action] });
        await load(true);
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}

// Keputusan Pemilik atau Super Admin; menolak wajib memberi alasan.
const decideDialog = ref(null);
const toDecide = ref(null);
const decision = ref('approve');
const note = ref('');
const decideError = ref('');

function askDecide(row, kind) {
    toDecide.value = row;
    decision.value = kind;
    note.value = '';
    decideError.value = '';
    decideDialog.value.showModal();
}

async function confirmDecide() {
    busy.value = true;
    decideError.value = '';
    try {
        await api.post(`/admin/akc/stories/${toDecide.value.id}/decide`, { decision: decision.value, note: note.value.trim() || null }, { toast: decision.value === 'approve' ? 'Cerita disetujui.' : 'Cerita ditolak.' });
        decideDialog.value.close();
        await load(true);
    } catch (e) {
        const { message, fields } = apiError(e);
        decideError.value = fields.note?.[0] || message;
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
        await api.delete(`/admin/akc/stories/${toDelete.value.id}`, { toast: 'Cerita dihapus.' });
        deleteDialog.value.close();
        await load(true);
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
    <PageHeader title="Cerita" description="Naskah untuk Instagram @alurkisahcerita. Admin AKC menyusun dan mengajukan, Pemilik memutuskan. Memposting tetap dilakukan manual." />
    <AddButton v-if="canManage" label="Tambah cerita" @click="open()" />
  </div>

  <div v-if="loading" role="status" aria-label="Memuat cerita" class="mt-space-lg grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
    <div v-for="n in 3" :key="n" class="h-48 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
  </div>

  <div v-else-if="loadError && !items.length" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`rounded-full border border-on-error-surface px-4 py-1.5 pointer-coarse:min-h-11 text-label-md hover:bg-error/10 ${press}`" @click="load()">Muat ulang</button>
  </div>

  <template v-else>
    <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>

    <!-- Ponsel: chip filter satu baris yang bisa digeser, bukan beberapa baris kecil -->
    <div class="mt-space-md flex gap-2 max-sm:-mx-3 max-sm:overflow-x-auto max-sm:px-3 max-sm:pb-1 max-sm:[scrollbar-width:none] sm:flex-wrap" role="group" aria-label="Filter status">
      <button type="button" :aria-pressed="filter === ''" :class="chip(filter === '')" @click="filter = ''">Semua ({{ items.length }})</button>
      <button v-for="(meta, key) in STATUS" :key="key" type="button" :aria-pressed="filter === key" :class="chip(filter === key)" @click="filter = key">{{ meta.label }} ({{ counts[key] }})</button>
    </div>

    <div v-if="!visible.length" class="mt-space-lg flex flex-col items-center gap-3 rounded-3xl border border-dashed border-border bg-surface px-6 py-14 text-center">
      <span class="grid size-14 place-items-center rounded-2xl bg-accent-tint-15 text-primary" aria-hidden="true"><AdminIcon name="edit" :size="26" /></span>
      <p class="font-heading text-headline-sm">{{ filter ? 'Tidak ada cerita dengan status ini' : 'Belum ada cerita' }}</p>
      <p class="max-w-md text-body-sm text-secondary">Tulis naskah carousel, Reels, video narasi, atau caption panjang, lalu ajukan ke Pemilik untuk disetujui.</p>
      <AddButton v-if="canManage && !filter" label="Tambah cerita" expanded class="mt-1" @click="open()" />
    </div>

    <ul v-else class="mt-space-lg grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="row in visible" :key="row.id" class="flex min-w-0 flex-col gap-2 rounded-3xl border border-border bg-surface p-space-md shadow-card">
        <p class="text-body-lg font-semibold tabular-nums text-primary">Cerita #{{ row.number }}</p>
        <div class="flex flex-wrap items-center gap-2">
          <span class="rounded-full px-2.5 py-1 text-label-sm text-surface" :class="STATUS[row.status].solid">{{ STATUS[row.status].label }}</span>
          <span class="inline-flex items-center gap-1 rounded-full bg-secondary-tint-12 px-2.5 py-1 text-label-sm text-primary"><AdminIcon :name="FORMAT_ICONS[row.format]" :size="12" />{{ formats[row.format] }}<template v-if="row.slides.length"> · {{ row.slides.length }} slide</template></span>
        </div>
        <h2 class="font-heading text-headline-sm break-words">{{ row.title }}</h2>
        <p class="line-clamp-3 whitespace-pre-line break-words text-body-sm text-secondary">{{ row.body }}</p>
        <p v-if="row.scheduled_on" class="flex items-center gap-1.5 text-body-sm"><AdminIcon name="clock" :size="16" class="shrink-0 text-secondary" />Jadwal {{ day.format(new Date(`${row.scheduled_on}T00:00:00`)) }}</p>
        <p v-if="row.review_note" class="rounded-2xl bg-secondary-tint-12 px-3 py-2 text-body-sm break-words">Catatan {{ row.reviewer || 'peninjau' }}: {{ row.review_note }}</p>
        <p class="text-body-sm text-secondary">Disusun {{ row.creator || 'akun yang sudah dihapus' }} · {{ day.format(new Date(row.created_at)) }}</p>

        <div class="mt-auto flex flex-wrap items-center justify-between gap-2 pt-2">
          <div class="flex flex-wrap gap-2">
            <button v-if="canManage && editable(row)" type="button" :disabled="busy" :class="btnPrimary" @click="move(row, 'submit')">Ajukan</button>
            <button v-if="canManage && row.status === 'in_review'" type="button" :disabled="busy" :class="btn" @click="move(row, 'withdraw')">Tarik kembali</button>
            <button v-if="canApprove && row.status === 'in_review'" type="button" :disabled="busy" :class="btnPrimary" @click="askDecide(row, 'approve')">Setujui</button>
            <button v-if="canApprove && row.status === 'in_review'" type="button" :disabled="busy" :class="btn" @click="askDecide(row, 'reject')">Tolak</button>
            <button v-if="canManage && row.status === 'approved'" type="button" :disabled="busy" :class="btnPrimary" @click="move(row, 'post')">Tandai sudah diposting</button>
          </div>
          <div class="flex items-center gap-1">
            <IconAction v-if="canManage && editable(row)" icon="trash" tone="danger" label="Hapus" :subject="row.title" @click="askDelete(row)" />
            <IconAction :icon="canManage && editable(row) ? 'edit' : 'eye'" :label="canManage && editable(row) ? 'Ubah' : 'Lihat'" :subject="row.title" @click="open(row)" />
          </div>
        </div>
      </li>
    </ul>
  </template>

  <AppModal ref="dialog" :variant="editing ? (readOnly ? 'read' : 'update') : 'create'" size="3xl" :title="editing ? `${readOnly ? 'Lihat' : 'Ubah'} Cerita #${editing.number}` : 'Tambah cerita'" :subtitle="editing?.title">
    <form id="akc-story-form" class="space-y-space-md" @submit.prevent="save">
      <p v-if="formError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ formError }}</p>
      <p v-if="editing?.review_note" class="rounded-2xl bg-secondary-tint-12 px-4 py-3 text-body-sm break-words">Catatan {{ editing.reviewer || 'peninjau' }}: {{ editing.review_note }}</p>
      <fieldset :disabled="saving || readOnly" class="space-y-space-md">
        <SegmentedControl v-model="form.format" variant="card" label="Format cerita" :options="formatOptions" :disabled="readOnly" />
        <span v-if="fieldErrors.format" class="block text-body-sm text-error">{{ fieldErrors.format[0] }}</span>

        <div class="grid gap-space-md md:grid-cols-[1fr_12rem]">
          <label class="block text-label-md">
            Judul
            <input v-model="form.title" required maxlength="150" :class="field">
            <span v-if="fieldErrors.title" class="block text-body-sm font-normal text-error">{{ fieldErrors.title[0] }}</span>
          </label>
          <label class="block text-label-md">
            Jadwal posting <span class="font-normal text-secondary">(opsional)</span>
            <input v-model="form.scheduled_on" type="date" :class="field">
          </label>
        </div>

        <label class="block text-label-md">
          Naskah
          <textarea v-model="form.body" required rows="8" maxlength="10000" :class="`${field} resize-y`"></textarea>
          <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ form.body.length }}/10000</span>
          <span v-if="fieldErrors.body" class="block text-body-sm font-normal text-error">{{ fieldErrors.body[0] }}</span>
        </label>

        <fieldset v-if="form.format === 'carousel'" class="space-y-2">
          <legend class="text-label-md">Isi tiap slide <span class="font-normal text-secondary">({{ form.slides.length }}/{{ maxSlides }}, slide kosong dibuang)</span></legend>
          <div v-for="(slide, index) in form.slides" :key="index" class="flex items-start gap-2">
            <span class="mt-3 w-6 shrink-0 text-right text-label-md tabular-nums text-secondary">{{ index + 1 }}</span>
            <textarea v-model="form.slides[index]" rows="2" maxlength="1000" :aria-label="`Slide ${index + 1}`" :class="`${field} mt-0 resize-y`"></textarea>
            <IconAction v-if="!readOnly && form.slides.length > 1" icon="trash" tone="danger" label="Hapus slide" :subject="`${index + 1}`" @click="form.slides.splice(index, 1)" />
          </div>
          <button v-if="!readOnly && form.slides.length < maxSlides" type="button" :class="btn" @click="addSlide"><AdminIcon name="plus" :size="16" />Tambah slide</button>
          <span v-if="fieldErrors.slides" class="block text-body-sm text-error">{{ fieldErrors.slides[0] }}</span>
        </fieldset>

        <label class="block text-label-md">
          Caption <span class="font-normal text-secondary">(opsional)</span>
          <textarea v-model="form.caption" rows="4" :maxlength="maxCaption" :class="`${field} resize-y`"></textarea>
          <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ form.caption.length }}/{{ maxCaption }}</span>
          <span v-if="fieldErrors.caption" class="block text-body-sm font-normal text-error">{{ fieldErrors.caption[0] }}</span>
        </label>
      </fieldset>
    </form>
    <template #footer>
      <button type="button" :class="btn" @click="dialog.close()">Tutup</button>
      <!-- ml/mr/mb: jarak dari tombol sebelah dan ruang untuk sisi serta bayangan tombol miring -->
      <CtaButton v-if="!readOnly" type="submit" form="akc-story-form" :busy="saving" class="mb-1.5 ml-3 mr-2">{{ saving ? 'Menyimpan...' : (editing ? 'Simpan' : 'Buat cerita') }}</CtaButton>
    </template>
  </AppModal>

  <AppModal ref="decideDialog" variant="update" size="md" :title="decision === 'approve' ? 'Setujui cerita?' : 'Tolak cerita?'" :subtitle="label(toDecide)">
    <p v-if="decideError" role="alert" class="mb-3 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ decideError }}</p>
    <p class="text-body-sm">{{ decision === 'approve' ? 'Setelah disetujui, Admin AKC boleh memposting secara manual. Sistem tidak memposting otomatis.' : 'Cerita kembali ke Admin AKC untuk diperbaiki. Tulis alasannya.' }}</p>
    <label class="mt-3 block text-label-md">
      Catatan <span class="font-normal text-secondary">{{ decision === 'approve' ? '(opsional)' : '(wajib)' }}</span>
      <textarea v-model="note" rows="3" maxlength="500" :class="`${field} resize-none`"></textarea>
    </label>
    <template #footer>
      <button type="button" :disabled="busy" :class="btn" @click="decideDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="btnPrimary" @click="confirmDecide"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : (decision === 'approve' ? 'Setujui' : 'Tolak') }}</button>
    </template>
  </AppModal>

  <AppModal ref="deleteDialog" variant="delete" size="md" title="Hapus cerita?" :subtitle="label(toDelete)">
    <p class="text-body-sm">Cerita ini hilang dari daftar dan tidak bisa dikembalikan dari dashboard. Penghapusan tercatat di Audit Log.</p>
    <template #footer>
      <button type="button" :disabled="busy" :class="btn" @click="deleteDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="confirmDelete"><AdminIcon name="trash" :size="16" />{{ busy ? 'Menghapus...' : 'Hapus' }}</button>
    </template>
  </AppModal>
</template>
