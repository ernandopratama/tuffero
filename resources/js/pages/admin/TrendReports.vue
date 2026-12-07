<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import FaIcon from '../../components/FaIcon.vue';
import TrendReportModal from '../../components/marketing/TrendReportModal.vue';
import AddButton from '../../components/ui/AddButton.vue';
import AppModal from '../../components/ui/AppModal.vue';
import CtaButton from '../../components/ui/CtaButton.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { sourceLinks, trendReport } from '../../utils/sourceLinks';
import { useAuthStore } from '../../stores/auth';

// Riset Tren (D-202): halaman sendiri, dipisah dari Draf Konten. Data tetap draf `trend_report` di API draf konten.
// Marketing, Admin Toko, dan Super Admin (`marketing_trends.manage`) membuat, mengubah, menyetujui, dan menghapus; riset yang belum
// disetujui hanya dikirim server kepada mereka. Buat dengan AI butuh `marketing_drafts.manage` (rute generate).
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const canTrend = computed(() => auth.can('marketing_trends.manage'));
const canAi = computed(() => auth.can('marketing_drafts.manage'));

const day = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-70';
const btn = `inline-flex min-h-10 pointer-coarse:min-h-11 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-10 pointer-coarse:min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;
const btnApprove = `inline-flex min-h-10 pointer-coarse:min-h-11 items-center gap-1.5 rounded-full bg-success px-4 text-label-md text-surface hover:bg-success/90 ${press}`;

const items = ref([]);
const aiEnabled = ref(false);
const loading = ref(true);
const loadError = ref('');
const busy = ref(false);

// Riset tren hanya punya dua keadaan yang berarti: menunggu persetujuan atau disetujui (status lama in_review/rejected ikut "menunggu").
const FILTERS = { '': 'Semua', pending: 'Menunggu persetujuan', approved: 'Disetujui' };
const filter = ref('');
const query = ref('');
const isApproved = (row) => row.status === 'approved';
const counts = computed(() => ({ '': items.value.length, pending: items.value.filter((row) => !isApproved(row)).length, approved: items.value.filter(isApproved).length }));
// Ringkasan kartu: jumlah temuan dan sumber, plus judul dua temuan pertama sebagai pratinjau.
const enrich = (row) => {
    const blocks = trendReport(row.body);
    const findings = blocks.filter((block) => block.kind === 'finding');
    const lead = blocks.find((block) => block.kind === 'text' && block.text);
    return { ...row, findings: findings.length, sourceCount: sourceLinks(row.sources).length, preview: findings.slice(0, 2).map((f) => f.title), lead: lead ? `${lead.label ? `${lead.label}: ` : ''}${lead.text}` : '' };
};
const visible = computed(() => {
    const needle = query.value.trim().toLowerCase();
    return items.value
        .filter((row) => (filter.value === '' ? true : filter.value === 'approved' ? isApproved(row) : !isApproved(row)))
        .filter((row) => !needle || `${row.title} ${row.body} ${row.sources ?? ''}`.toLowerCase().includes(needle))
        .map(enrich);
});

async function load(quiet = false) {
    if (!quiet) loading.value = true;
    loadError.value = '';
    try {
        const { data } = await api.get('/admin/marketing-drafts');
        items.value = data.data.items.filter((row) => row.type === 'trend_report');
        aiEnabled.value = data.data.ai_enabled;
        if (viewing.value) viewing.value = items.value.find((row) => row.id === viewing.value.id) ?? viewing.value;
        // Tautan ?riset=ID (dari Draf Konten, kalender, atau notifikasi) membuka riset itu sekali.
        const target = items.value.find((row) => String(row.id) === String(route.query.riset));
        if (target) {
            router.replace({ query: {} });
            nextTick(() => view(target));
        }
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

// ----- Baca dan setujui -----
const trendModal = ref(null);
const viewing = ref(null);
const viewError = ref('');
function view(row) {
    viewing.value = items.value.find((item) => item.id === row.id) ?? row;
    viewError.value = '';
    trendModal.value.showModal();
}
async function approve(row, fromModal = false) {
    busy.value = true;
    viewError.value = '';
    try {
        await api.post(`/admin/marketing-drafts/${row.id}/approve-trend`, {}, { toast: 'Riset tren disetujui. Sekarang terlihat oleh semua tim marketing.' });
        await load(true);
    } catch (e) {
        if (fromModal) viewError.value = apiError(e).message;
        else loadError.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}

// ----- Tambah dan ubah -----
const formDialog = ref(null);
const editing = ref(null);
const blank = { title: '', body: '', sources: '', source_period: '', scheduled_on: '' };
const form = reactive({ ...blank });
const saving = ref(false);
const formError = ref('');
const fieldErrors = ref({});
const detectedLinks = computed(() => sourceLinks(form.sources).filter((source) => source.url).length);
function openForm(row = null) {
    trendModal.value?.close();
    editing.value = row;
    formError.value = '';
    fieldErrors.value = {};
    Object.assign(form, blank, row ? { title: row.title, body: row.body, sources: row.sources ?? '', source_period: row.source_period ?? '', scheduled_on: row.scheduled_on ?? '' } : {});
    formDialog.value.showModal();
}
async function save() {
    saving.value = true;
    formError.value = '';
    fieldErrors.value = {};
    // Riset tren bukan konten untuk diunggah: platform, durasi, dan produksi video tidak berlaku.
    const body = { ...form, type: 'trend_report', platform: null, scheduled_on: form.scheduled_on || null, duration_seconds: null, music_note: null, video_tool: 'staff', video_style: null, voice: null, narration: true, with_mascot: false };
    try {
        if (editing.value) await api.patch(`/admin/marketing-drafts/${editing.value.id}`, body, { toast: 'Riset tren disimpan.' });
        else await api.post('/admin/marketing-drafts', body, { toast: 'Riset tren dibuat. Setujui bila sudah siap dibaca tim.' });
        formDialog.value.close();
        await load(true);
    } catch (e) {
        const { message, fields } = apiError(e);
        formError.value = message;
        fieldErrors.value = fields;
    } finally {
        saving.value = false;
    }
}

// ----- Riset dengan AI -----
const aiDialog = ref(null);
const ai = reactive({ brief: '', scheduled_on: '' });
const aiBusy = ref(false);
const aiError = ref('');
const aiFields = ref({});
function openAi() {
    Object.assign(ai, { brief: '', scheduled_on: '' });
    aiError.value = '';
    aiFields.value = {};
    aiDialog.value.showModal();
}
async function generate() {
    aiBusy.value = true;
    aiError.value = '';
    aiFields.value = {};
    try {
        await api.post('/admin/marketing-drafts/generate', { type: 'trend_report', platform: null, brief: ai.brief, scheduled_on: ai.scheduled_on || null }, { toast: 'Riset dibuat. Periksa sumbernya sebelum disetujui.', timeout: 150000 });
        aiDialog.value.close();
        filter.value = 'pending';
        await load(true);
    } catch (e) {
        const { message, fields } = apiError(e);
        aiError.value = message;
        aiFields.value = fields;
    } finally {
        aiBusy.value = false;
    }
}

// ----- Hapus -----
const deleteDialog = ref(null);
const toDelete = ref(null);
function askDelete(row) {
    toDelete.value = row;
    deleteDialog.value.showModal();
}
async function confirmDelete() {
    busy.value = true;
    try {
        await api.delete(`/admin/marketing-drafts/${toDelete.value.id}`, { toast: 'Riset tren dihapus.' });
        deleteDialog.value.close();
        await load(true);
    } catch (e) {
        loadError.value = apiError(e).message;
        deleteDialog.value.close();
    } finally {
        busy.value = false;
    }
}

onMounted(load);
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Riset Tren" description="Temuan tren dan kompetitor bersumber, bahan baca tim marketing. Marketing menyetujui riset sebelum terlihat oleh seluruh tim; Admin Toko dan Super Admin membantu bila perlu." />
    <div v-if="canTrend" class="flex flex-wrap items-center gap-2">
      <button v-if="canAi" type="button" :disabled="!aiEnabled" :title="aiEnabled ? '' : 'Pembuat AI belum aktif. Hubungi Super Admin.'" :class="btn" @click="openAi"><AdminIcon name="sparkles" :size="16" />Riset dengan AI</button>
      <AddButton label="Tambah riset" @click="openForm()" />
    </div>
  </div>

  <div v-if="loading" role="status" aria-label="Memuat riset tren" class="mt-space-lg grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
    <div v-for="n in 3" :key="n" class="h-64 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
  </div>

  <div v-else-if="loadError && !items.length" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`rounded-full border border-on-error-surface px-4 py-1.5 pointer-coarse:min-h-11 text-label-md hover:bg-error/10 ${press}`" @click="load()">Muat ulang</button>
  </div>

  <template v-else>
    <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>

    <!-- Penyaring: chip status satu baris (geser di ponsel) dan pencarian -->
    <div class="mt-space-lg flex flex-wrap items-center justify-between gap-x-space-md gap-y-3">
      <div class="flex gap-2 max-sm:-mx-3 max-sm:overflow-x-auto max-sm:px-3 max-sm:pb-1 max-sm:[scrollbar-width:none]" role="group" aria-label="Filter status">
        <button v-for="(label, key) in FILTERS" :key="key" type="button" :aria-pressed="filter === key" :class="`inline-flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-full border px-3.5 text-label-md ${press} ${filter === key ? 'border-primary bg-accent-tint-15' : 'border-border hover:bg-accent-tint-12'}`" @click="filter = key">
          {{ label }}<span class="rounded-full bg-secondary-tint-12 px-1.5 text-label-sm tabular-nums">{{ counts[key] }}</span>
        </button>
      </div>
      <label class="relative block max-sm:w-full sm:w-72">
        <span class="sr-only">Cari riset</span>
        <AdminIcon name="search" :size="16" class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-secondary" />
        <input v-model="query" type="search" placeholder="Cari judul, isi, atau sumber" class="h-10 w-full rounded-full border border-border bg-surface pl-10 pr-4 text-body-sm focus:border-primary focus:outline-2 focus:outline-offset-1 focus:outline-primary">
      </label>
    </div>

    <div v-if="!visible.length" class="mt-space-lg flex flex-col items-center gap-3 rounded-3xl border border-dashed border-border bg-surface px-6 py-14 text-center">
      <span class="grid size-14 place-items-center rounded-2xl bg-info-surface text-info" aria-hidden="true"><FaIcon name="lightbulb" :size="24" /></span>
      <p class="font-heading text-headline-sm">{{ items.length ? 'Tidak ada riset yang cocok' : 'Belum ada riset tren' }}</p>
      <p class="max-w-md text-body-sm text-secondary">{{ items.length ? 'Ganti filter atau kata pencarian.' : 'Riset dari Hermes masuk ke sini otomatis. Anda juga bisa menulis riset sendiri, lengkap dengan sumbernya.' }}</p>
      <AddButton v-if="canTrend && !items.length" label="Tambah riset" expanded class="mt-1" @click="openForm()" />
    </div>

    <ul v-else class="mt-space-md grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="row in visible" :key="row.id" class="flex min-w-0 flex-col rounded-3xl bg-surface p-space-md shadow-card ring-1 ring-inset ring-border">
        <div class="flex flex-wrap items-center gap-2">
          <span v-if="isApproved(row)" class="inline-flex items-center gap-1.5 rounded-full bg-success px-2.5 py-1 text-label-sm text-surface"><FaIcon name="check" :size="11" />Disetujui</span>
          <span v-else class="inline-flex items-center gap-1.5 rounded-full bg-warning-surface px-2.5 py-1 text-label-sm text-warning ring-1 ring-inset ring-warning/30"><FaIcon name="clock" :size="11" />Menunggu persetujuan</span>
          <span v-if="row.origin === 'hermes'" class="inline-flex items-center gap-1 rounded-full bg-[#0F766E] px-2.5 py-1 text-label-sm text-surface"><AdminIcon name="sparkles" :size="12" />Hermes</span>
          <span v-else-if="row.origin === 'ai'" class="inline-flex items-center gap-1 rounded-full bg-[#6D28D9] px-2.5 py-1 text-label-sm text-surface"><AdminIcon name="sparkles" :size="12" />AI</span>
          <span class="ml-auto text-label-sm tabular-nums text-secondary">#{{ row.number }}</span>
        </div>

        <button type="button" class="mt-3 rounded-xl text-left focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary" @click="view(row)">
          <h2 class="break-words font-heading text-headline-sm leading-snug [@media(hover:hover)]:hover:underline [@media(hover:hover)]:hover:underline-offset-4">{{ row.title }}</h2>
        </button>
        <p v-if="row.lead" class="mt-2 line-clamp-2 break-words text-body-sm text-secondary">{{ row.lead }}</p>

        <ol v-if="row.preview.length" class="mt-3 space-y-1.5" aria-label="Pratinjau temuan">
          <li v-for="(title, i) in row.preview" :key="i" class="flex gap-2 text-body-sm">
            <span class="mt-0.5 grid size-5 shrink-0 place-items-center rounded-md bg-info-surface text-label-sm tabular-nums text-info" aria-hidden="true">{{ i + 1 }}</span>
            <span class="line-clamp-1 min-w-0 break-words">{{ title }}</span>
          </li>
        </ol>

        <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-label-sm text-secondary" aria-label="Ringkasan">
          <li v-if="row.source_period" class="inline-flex items-center gap-1.5"><FaIcon name="calendar-check" :size="12" />{{ row.source_period }}</li>
          <li class="inline-flex items-center gap-1.5 tabular-nums"><FaIcon name="lightbulb" :size="12" />{{ row.findings }} temuan</li>
          <li class="inline-flex items-center gap-1.5 tabular-nums"><FaIcon name="link" :size="12" />{{ row.sourceCount }} sumber</li>
        </ul>
        <p class="mt-2 text-label-sm text-secondary">
          {{ row.origin === 'hermes' ? 'Hermes' : row.creator || 'Akun dihapus' }}, {{ day.format(new Date(row.created_at)) }}<template v-if="isApproved(row) && row.reviewer">. Disetujui {{ row.reviewer }}</template>
        </p>

        <div class="min-h-4 flex-1" aria-hidden="true"></div>
        <div class="flex items-center justify-between gap-2 border-t border-border pt-3">
          <button v-if="canTrend && !isApproved(row)" type="button" :disabled="busy" :class="btnApprove" @click="approve(row)"><FaIcon name="check" :size="13" />Setujui</button>
          <span v-else></span>
          <div class="flex items-center gap-1">
            <IconAction v-if="canTrend" icon="trash" tone="danger" label="Hapus" :subject="row.title" @click="askDelete(row)" />
            <IconAction v-if="canTrend" icon="edit" label="Ubah" :subject="row.title" @click="openForm(row)" />
            <IconAction icon="eye" label="Lihat" :subject="row.title" @click="view(row)" />
          </div>
        </div>
      </li>
    </ul>
  </template>

  <TrendReportModal ref="trendModal" :row="viewing" :can-manage="canTrend" :busy="busy" :error="viewError" @approve="approve($event, true)" @edit="openForm" />

  <AppModal ref="formDialog" :variant="editing ? 'update' : 'create'" size="3xl" :title="editing ? `Ubah riset #${editing.number}` : 'Tambah riset tren'" :subtitle="editing?.title">
    <form id="trend-form" class="space-y-space-md" @submit.prevent="save">
      <p v-if="formError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ formError }}</p>
      <div class="grid items-start gap-space-md lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="space-y-space-md">
          <label class="block text-label-md">
            Judul
            <input v-model="form.title" required maxlength="150" placeholder="Contoh: Riset tren mingguan 23 Nov 2026" :class="field">
            <span class="mt-1 flex justify-between gap-2 text-label-sm font-normal text-secondary"><span class="text-error">{{ fieldErrors.title?.[0] }}</span><span class="tabular-nums">{{ form.title.length }}/150</span></span>
          </label>
          <label class="block text-label-md">
            Temuan dan ringkasan
            <textarea v-model="form.body" required rows="12" maxlength="5000" placeholder="Paragraf ringkasan, lalu temuan bernomor: 1. Judul temuan. Isi. Pelajaran: ..." :class="`${field} resize-y`"></textarea>
            <span class="mt-1 flex justify-between gap-2 text-label-sm font-normal text-secondary"><span class="text-error">{{ fieldErrors.body?.[0] }}</span><span class="tabular-nums">{{ form.body.length }}/5000</span></span>
          </label>
        </div>
        <div class="space-y-space-md rounded-2xl bg-info-surface/50 p-4 ring-1 ring-inset ring-info/15">
          <label class="block text-label-md">
            Tautan sumber <span class="font-normal text-secondary">(wajib)</span>
            <textarea v-model="form.sources" required rows="5" maxlength="1000" placeholder="Satu tautan per baris" :class="`${field} resize-y`"></textarea>
            <span class="mt-1 block text-label-sm font-normal" :class="fieldErrors.sources ? 'text-error' : 'text-secondary'">{{ fieldErrors.sources?.[0] || `${detectedLinks} tautan terdeteksi` }}</span>
          </label>
          <label class="block text-label-md">
            Periode data <span class="font-normal text-secondary">(wajib)</span>
            <input v-model="form.source_period" required maxlength="100" placeholder="Contoh: 1 sampai 7 November 2026" :class="field">
            <span v-if="fieldErrors.source_period" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.source_period[0] }}</span>
          </label>
          <label class="block text-label-md">
            Jadwal tinjau <span class="font-normal text-secondary">(opsional)</span>
            <input v-model="form.scheduled_on" type="date" :class="field">
          </label>
        </div>
      </div>
      <p class="text-body-sm text-secondary">Jangan menulis klaim kesehatan, alergen, atau halal tanpa data resmi (OQ-20).</p>
    </form>
    <template #footer>
      <button type="button" :class="btn" @click="formDialog.close()">Batal</button>
      <CtaButton type="submit" form="trend-form" :busy="saving" class="mb-1.5 ml-3 mr-2">{{ saving ? 'Menyimpan...' : (editing ? 'Simpan' : 'Buat riset') }}</CtaButton>
    </template>
  </AppModal>

  <AppModal ref="aiDialog" variant="create" size="lg" title="Riset dengan AI" subtitle="Claude mencari di web untuk 7 hari terakhir dan menyertakan sumbernya.">
    <form id="trend-ai-form" class="space-y-space-md" @submit.prevent="generate">
      <p v-if="aiError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ aiError }}</p>
      <fieldset :disabled="aiBusy" class="space-y-space-md">
        <label class="block text-label-md">
          Yang ingin diriset
          <textarea v-model="ai.brief" required rows="5" minlength="10" maxlength="1000" placeholder="Contoh: tren hampers Natal di Instagram dan harga kompetitor bakery Malang." :class="`${field} resize-y`"></textarea>
          <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ ai.brief.length }}/1000</span>
          <span v-if="aiFields.brief" class="block text-body-sm font-normal text-error">{{ aiFields.brief[0] }}</span>
        </label>
        <label class="block text-label-md sm:max-w-xs">
          Jadwal tinjau <span class="font-normal text-secondary">(opsional)</span>
          <input v-model="ai.scheduled_on" type="date" :class="field">
        </label>
        <p class="text-body-sm text-secondary">Bisa memakan waktu sampai 2 menit. Tanpa sumber yang bisa dikutip, riset tidak dibuat. AI tidak menerima data pesanan, pelanggan, harga, atau stok.</p>
      </fieldset>
    </form>
    <template #footer>
      <button type="button" :disabled="aiBusy" :class="btn" @click="aiDialog.close()">Batal</button>
      <button form="trend-ai-form" :disabled="aiBusy" :class="btnPrimary"><AdminIcon name="sparkles" :size="16" />{{ aiBusy ? 'AI sedang meriset...' : 'Mulai riset' }}</button>
    </template>
  </AppModal>

  <AppModal ref="deleteDialog" variant="delete" size="md" title="Hapus riset?" :subtitle="toDelete ? `#${toDelete.number} ${toDelete.title}` : ''">
    <p class="text-body-sm">Riset ini hilang dari daftar dan tidak bisa dikembalikan dari dashboard. Penghapusan tercatat di Audit Log.</p>
    <template #footer>
      <button type="button" :disabled="busy" :class="btn" @click="deleteDialog.close()">Batal</button>
      <button type="button" :disabled="busy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="confirmDelete"><AdminIcon name="trash" :size="16" />{{ busy ? 'Menghapus...' : 'Hapus' }}</button>
    </template>
  </AppModal>
</template>
