<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AdminIcon from '../AdminIcon.vue';
import VideoLoader from './VideoLoader.vue';
import TidyText from '../TidyText.vue';
import WorkerQuestionCard from './WorkerQuestionCard.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// Produksi video dari draf yang sudah disetujui (D-166). Laptop editor mengerjakan antrean dan melapor tahapnya; Marketing
// meninjau preview, meminta revisi lewat prompt, lalu menyetujui. Setelah final siap, caption dibuat lewat Generator Caption.
// Publikasi tetap manual (BR-19): tombol Auto post hanya penanda fitur yang akan datang.
// Dipakai juga Studio Video (D-167): `apiBase`, `fileName`, `ready`, dan `idleText` menggantikan bawaan draf Marketing.
const props = defineProps({
    draft: { type: Object, required: true },
    tools: { type: Object, default: () => ({}) },
    canManage: { type: Boolean, default: false },
    // D-210: video brand Studio disetujui Pemilik, Admin Toko, atau Super Admin; null = sama dengan canManage.
    canApprove: { type: Boolean, default: null },
    // D-211: storyboard Rekaman staf hanya disetujui pembuat video.
    canApproveStoryboard: { type: Boolean, default: false },
    creator: { type: String, default: null },
    apiBase: { type: String, default: null },
    fileName: { type: String, default: null },
    ready: { type: Boolean, default: null },
    idleText: { type: String, default: null },
    // Studio Video (D-168): lampiran acuan di kotak revisi diunggah ke Bahan lewat URL ini, lalu namanya disebut di prompt revisi.
    attachUrl: { type: String, default: null },
    attachSlots: { type: Number, default: 0 },
});
const emit = defineEmits(['changed']);

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const btn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-accent px-4 text-label-md text-primary hover:bg-accent-hover ${press}`;
const field = 'mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-70';
const panel = 'rounded-3xl border border-border bg-surface p-space-md';

const video = computed(() => props.draft.video ?? { state: 'idle', jobs: [] });
const state = computed(() => video.value.state);
const jobs = computed(() => [...(video.value.jobs ?? [])].reverse());
const active = computed(() => jobs.value.find((job) => ['queued', 'running', 'needs_input'].includes(job.status)) ?? null);
const latest = computed(() => jobs.value.find((job) => job.status !== 'cancelled') ?? null);
// Rollback (D-170): `base_version` = versi lama yang dipilih sebagai dasar revisi atau final; null = versi terakhir.
const baseVersion = computed(() => video.value.base_version ?? null);
const reviewJob = computed(() => {
    if (state.value !== 'review') return null;
    return (baseVersion.value && jobs.value.find((job) => job.version === baseVersion.value && job.preview_url)) || latest.value;
});
const rolledBack = computed(() => !!reviewJob.value && reviewJob.value !== latest.value);
// Versi sebelumnya yang preview-nya masih tersimpan (server menyimpan 2 versi terakhir).
const previousJob = computed(() => (state.value === 'review' && latest.value
    ? jobs.value.find((job) => job.version < latest.value.version && job.kind !== 'final' && job.status === 'done' && job.preview_url) ?? null
    : null));
const tool = computed(() => props.tools[props.draft.video_tool] ?? null);
const styleLabel = computed(() => (props.draft.video_style ? tool.value?.styles?.[props.draft.video_style] ?? props.draft.video_style : null));
const working = computed(() => ['queued', 'working', 'finalizing'].includes(state.value));
const captionPending = computed(() => state.value === 'final_ready' && !video.value.captions && !video.value.caption_error);
const STATE = {
    idle: { label: 'Belum dibuat', cls: 'bg-accent-tint-12 text-primary' },
    queued: { label: 'Antre', cls: 'bg-warning-surface text-warning' },
    working: { label: 'Sedang dibuat', cls: 'bg-accent-tint-12 text-primary' },
    storyboard: { label: 'Storyboard siap ditinjau', cls: 'bg-info-surface text-info' },
    review: { label: 'Preview siap ditinjau', cls: 'bg-info-surface text-info' },
    needs_input: { label: 'Butuh jawaban', cls: 'bg-warning-surface text-warning' },
    failed: { label: 'Gagal', cls: 'bg-error-surface text-on-error-surface' },
    finalizing: { label: 'Render final', cls: 'bg-accent-tint-12 text-primary' },
    final_ready: { label: 'Final siap', cls: 'bg-success-surface text-success' },
    final_deleted: { label: 'Final dihapus otomatis', cls: 'bg-accent-tint-12 text-secondary' },
};
const KIND = { generate: 'Versi awal', revise: 'Revisi', final: 'Final' };
const JOB_STATUS = { queued: 'Antre', running: 'Berjalan', storyboard: 'Storyboard', review: 'Preview', needs_input: 'Bertanya', failed: 'Gagal', done: 'Selesai', cancelled: 'Dibatalkan' };
const time = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const when = (value) => (value ? time.format(new Date(value)) : '');
const day = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
const date = (value) => (value ? day.format(new Date(value)) : '');
const MAX_PROMPT = 1000;
// Storyboard Rekaman staf (D-211) dan Veo (D-219): bingkai klip asli atau gambar AI per adegan; pembuat menyetujui atau menulis catatan per adegan.
const storyboardJob = computed(() => (state.value === 'storyboard' ? latest.value : null));
const scenes = computed(() => storyboardJob.value?.storyboard?.adegan ?? []);
const GERAK = { diam: 'Diam', 'punch-in': 'Punch-in', 'zoom-in': 'Zoom masuk', 'zoom-out': 'Zoom keluar' };
const TRANSISI = { potong: 'Potong langsung', crossfade: 'Crossfade' };
const soundName = (key) => (key ? key.split('/').pop().replaceAll('-', ' ') : null);
const clipTime = (s) => (s == null ? '' : ` dari detik ${Number(s).toLocaleString('id-ID', { maximumFractionDigits: 1 })}`);
const sceneNotes = ref({});
const notedScenes = computed(() => Object.entries(sceneNotes.value).filter(([, v]) => v.trim()).map(([i, v]) => `Adegan ${Number(i) + 1}: ${v.trim()}`));
watch(() => storyboardJob.value?.id, () => (sceneNotes.value = {}));
// Audio storyboard (18 Des 2026): titik mulai lagu, suasana latar, dan dinamika musik per adegan, diubah tim sebelum disetujui.
// Kunci sama dengan berkas pustaka-audio/suasana/ di laptop editor; server menolak kunci lain.
const SUASANA = {
    'ruang/es-room_tone-quiet': 'Ruangan sepi',
    'ruang/es-fridge-hum': 'Dapur (dengung kulkas)',
    'ruang/es-cafe-busy': 'Toko/kafe ramai',
    'ruang/es-city-street': 'Jalan kota',
    'ruang/es-city-distant': 'Kota dari jauh',
    'cuaca/es-rain-window': 'Hujan di jendela',
    'cuaca/es-rain-roof': 'Hujan di atap',
    'cuaca/es-rain-tin_roof': 'Hujan di atap seng',
    'cuaca/es-rain-street': 'Hujan di jalan',
    'cuaca/es-wind-trees': 'Angin di pepohonan',
    'cuaca/es-wind-open': 'Angin di tempat terbuka',
    'alam/es-night-crickets': 'Malam (jangkrik)',
    'alam/es-forest-morning': 'Pagi di hutan',
    'alam/es-stream-brook': 'Aliran sungai kecil',
};
const DINAMIKA = { naik: 'Musik naik (klimaks/ajakan)', turun: 'Musik turun (bagian tenang)', jeda: 'Jeda musik sebelum kalimat penting' };
const audioOf = (job) => ({
    musik_mulai: job?.storyboard?.musik_mulai ?? '',
    adegan: (job?.storyboard?.adegan ?? []).map((scene) => ({ suasana: scene.suasana ?? '', musik: scene.musik ?? '' })),
});
const audio = ref(audioOf(null));
watch(() => storyboardJob.value?.id, () => (audio.value = audioOf(storyboardJob.value)), { immediate: true });
const audioDirty = computed(() => JSON.stringify(audio.value) !== JSON.stringify(audioOf(storyboardJob.value)));
const audioPayload = () => ({
    musik_mulai: audio.value.musik_mulai === '' || audio.value.musik_mulai === null ? null : Number(audio.value.musik_mulai),
    adegan: audio.value.adegan.map((scene) => ({ suasana: scene.suasana || null, musik: scene.musik || null })),
});
// Pemakaian AI Claude Code per versi (D-169): perkiraan setara harga API dalam USD, bukan tagihan bila memakai langganan.
const usd = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'USD', minimumFractionDigits: 2, maximumFractionDigits: 2 });
const compact = new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 });
const MODEL = { 'claude-opus-5-5': 'Opus 5.5', 'claude-sonnet-5-5': 'Sonnet 5.5', 'claude-haiku-5-5': 'Haiku 5.5', 'claude-fable-5-2': 'Fable 5.2' };
const modelName = (name) => MODEL[name] ?? name;
const minutes = (ms) => (ms ? `${Math.max(1, Math.round(ms / 60000))} menit` : null);
const totalCost = computed(() => video.value.ai_cost_usd ?? 0);

const prompt = ref('');
// Tinggi kotak revisi mengikuti isi; CSS field-sizing menangani browser baru, ini cadangan untuk yang belum (mis. Firefox).
const fitPrompt = (e) => {
    if (CSS.supports?.('field-sizing', 'content')) return;
    e.target.style.height = 'auto';
    e.target.style.height = `${e.target.scrollHeight + 2}px`;
};
const busy = ref(false);
const error = ref('');
const copied = ref(null);

async function run(request, toast) {
    busy.value = true;
    error.value = '';
    try {
        await request(toast);
        emit('changed');
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}
const base = computed(() => props.apiBase ?? `/admin/marketing-drafts/${props.draft.id}/video`);
const canStart = computed(() => props.ready ?? props.draft.storyboard_status === 'ready');
const start = () => run(() => api.post(`${base.value}/start`, {}, { toast: 'Video masuk antrean. Laptop editor akan mengambilnya.' }));
const approve = () => run(() => api.post(`${base.value}/approve`, {}, { toast: 'Hasil disetujui. Render final masuk antrean.' }));
const saveAudio = () => run(() => api.post(`${base.value}/storyboard/audio`, audioPayload(), { toast: 'Audio storyboard disimpan.' }));
// Perubahan audio yang belum disimpan ikut disimpan dulu, supaya render memakai yang terlihat di layar.
const approveStoryboard = () => run(async () => {
    if (audioDirty.value) await api.post(`${base.value}/storyboard/audio`, audioPayload());
    await api.post(`${base.value}/storyboard/approve`, {}, { toast: 'Storyboard disetujui. Laptop editor akan merender video.' });
});
const selectVersion = (version) => run(() => api.post(`${base.value}/base`, { version }, { toast: version ? `Kembali ke versi ${version}.` : 'Kembali ke versi terakhir.' }));
const cancel = (job) => run(() => api.post(`${base.value}/jobs/${job.id}/cancel`, {}, { toast: 'Pekerjaan dibatalkan.' }));
const regenerateCaption = () => run(() => api.post(`${base.value}/caption`, {}, { toast: 'Caption dibuat ulang.' }));
// Lampiran acuan revisi (gambar/video/PDF/teks): diunggah satu per satu ke Bahan dulu, baru revisi dikirim dengan daftar namanya.
// Dua tombol, bukan satu daftar jenis campuran: pemilih file Chrome di sebagian HP Android (mis. Samsung) tidak terbuka dengan daftar campuran.
const ATTACH_BUTTONS = [{ accept: 'image/*,video/*', icon: 'photos', text: 'Foto/Video' }, { accept: 'application/pdf,text/plain,.pdf,.txt,.md', icon: 'document', text: 'Dokumen' }];
const attachments = ref([]);
const uploading = ref(null);
function addAttachments(files) {
    const room = props.attachSlots - attachments.value.length;
    if (files.length > room) error.value = room > 0 ? `Sisa tempat bahan ${room} berkas. Hapus bahan lama bila perlu.` : 'Bahan sudah penuh (maks 10). Hapus bahan lama dulu.';
    attachments.value.push(...files.slice(0, Math.max(room, 0)));
}
function pickAttachments(event) {
    addAttachments([...event.target.files]);
    event.target.value = '';
}
// Tempel (Ctrl+V) tangkapan layar di kolom revisi atau kotak lampiran: gambar dari clipboard jadi lampiran. Nama dari clipboard
// selalu "image.png", jadi diberi nama unik bertanggal. Teks yang ikut tersalin tetap ditempel seperti biasa.
let pasteCount = 0;
function pasteAttachments(event) {
    if (!props.attachUrl || busy.value) return;
    const images = [...(event.clipboardData?.files ?? [])].filter((file) => ['image/png', 'image/jpeg'].includes(file.type));
    if (!images.length) return;
    if (!event.clipboardData.types.includes('text/plain')) event.preventDefault();
    const d = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const stamp = `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}-${pad(d.getHours())}${pad(d.getMinutes())}${pad(d.getSeconds())}`;
    addAttachments(images.map((file) => new File([file], `tempel-${stamp}-${++pasteCount}.${file.type === 'image/png' ? 'png' : 'jpg'}`, { type: file.type })));
}
const removeAttachment = (i) => attachments.value.splice(i, 1);
// Lampiran revisi draf yang sudah terunggah (D-182); Studio Video menampilkan bahannya di bagian Bahan, jadi `video.assets` kosong di sana.
const savedAssets = computed(() => video.value.assets ?? []);
const deleteAsset = (asset) => run(() => api.delete(asset.url.replace('/api/v1', ''), { toast: 'Lampiran dihapus.' }));
const fileSize = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

// Nama lampiran yang sudah masuk Bahan disimpan, supaya bila unggahan berikutnya gagal, kirim ulang tidak mengunggah dobel.
const sentNames = ref([]);
function revise() {
    const typed = [...notedScenes.value, prompt.value.trim()].filter(Boolean).join('\n');
    if (typed.length < 3) {
        error.value = 'Tulis revisi atau jawabannya.';
        return;
    }
    run(async () => {
        const total = attachments.value.length;
        try {
            while (attachments.value.length) {
                const file = attachments.value[0];
                uploading.value = { index: total - attachments.value.length + 1, total, percent: 0 };
                const body = new FormData();
                body.append('file', file);
                await api.post(props.attachUrl, body, { onUploadProgress: (e) => { if (e.total) uploading.value.percent = Math.round((e.loaded / e.total) * 100); } });
                sentNames.value.push(file.name);
                attachments.value.shift();
            }
        } catch (e) {
            if (sentNames.value.length) emit('changed');
            throw e;
        } finally {
            uploading.value = null;
        }
        const names = sentNames.value;
        const text = names.length ? `${typed}

Lampiran revisi (lihat bahan): ${names.join(', ')}` : typed;
        await api.post(`${base.value}/revise`, { prompt: text.slice(0, 2000) }, { toast: names.length ? `Revisi dan ${names.length} lampiran terkirim ke laptop editor.` : 'Revisi terkirim ke laptop editor.' });
        prompt.value = '';
        sceneNotes.value = {};
        sentNames.value = [];
    });
}
async function copy(text, index) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = index;
        setTimeout(() => (copied.value = null), 1600);
    } catch {
        error.value = 'Tidak bisa menyalin. Pilih teks lalu salin manual.';
    }
}
function downloadCaption() {
    const text = (video.value.captions ?? []).map((c, i) => `Caption ${i + 1}\n${c}`).join('\n\n');
    const url = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
    const a = Object.assign(document.createElement('a'), { href: url, download: `${props.fileName ?? `draf-${props.draft.number}`}-caption.txt` });
    a.click();
    URL.revokeObjectURL(url);
}

// Selama video dibuat atau caption sedang dibuat, data dimuat ulang tiap 5 detik supaya tahap dan keterangan loading terbaru tampil.
let timer = null;
watch(() => working.value || captionPending.value, (on) => {
    clearInterval(timer);
    if (on) timer = setInterval(() => emit('changed'), 5000);
}, { immediate: true });
onBeforeUnmount(() => clearInterval(timer));

// "Jadikan revisi" dari komentar link preview: teks komentar ditambahkan ke kotak revisi, tim tetap meninjau sebelum mengirim.
const promptBox = ref(null);
function prefill(text) {
    prompt.value = prompt.value.trim() ? `${prompt.value.trim()}

${text}` : text;
    prompt.value = prompt.value.slice(0, MAX_PROMPT);
    requestAnimationFrame(() => {
        promptBox.value?.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        promptBox.value?.focus({ preventScroll: true });
    });
}
const mayApprove = computed(() => props.canApprove ?? props.canManage);
const canRevise = computed(() => props.canManage && ['review', 'storyboard', 'needs_input', 'failed'].includes(state.value));
defineExpose({ prefill, canRevise });
</script>

<template>
  <section aria-label="Produksi video" class="mt-space-lg space-y-space-md">
    <div class="rounded-3xl border border-border bg-gradient-to-br from-accent-tint-12 to-background/60 p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h4 class="flex items-center gap-2 font-heading text-headline-sm"><span class="grid size-10 place-items-center rounded-full bg-primary text-surface" aria-hidden="true"><AdminIcon name="play" :size="20" /></span>Produksi video</h4>
        <span class="rounded-full px-3 py-1 text-label-md" :class="STATE[state]?.cls">{{ STATE[state]?.label ?? state }}</span>
      </div>
      <dl class="mt-space-sm flex flex-wrap gap-x-space-md gap-y-1 text-body-sm">
        <div class="flex gap-1.5"><dt class="text-secondary">Alat</dt><dd class="text-label-md">{{ tool?.label ?? draft.video_tool }}</dd></div>
        <div v-if="styleLabel" class="flex gap-1.5"><dt class="text-secondary">Gaya</dt><dd class="text-label-md">{{ styleLabel }}</dd></div>
        <div v-if="totalCost > 0" class="flex gap-1.5"><dt class="text-secondary">Biaya AI</dt><dd class="text-label-md tabular-nums" title="Perkiraan setara harga API dari Claude Code; dengan langganan, ini memotong kuota, bukan tagihan terpisah.">≈ {{ usd.format(totalCost) }}</dd></div>
        <div v-if="video.approved_by" class="flex gap-1.5"><dt class="text-secondary">Disetujui</dt><dd class="text-label-md">{{ video.approved_by }} · {{ when(video.approved_at) }}</dd></div>
      </dl>
      <p v-if="error" role="alert" class="mt-space-sm rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

      <!-- Belum dibuat -->
      <div v-if="state === 'idle'" class="mt-space-md flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p class="max-w-prose text-body-sm text-secondary">{{ idleText ?? 'Laptop editor membuat video dari storyboard ini dengan alat di atas. Preview setengah resolusi muncul di sini untuk ditinjau; revisi dikirim lewat prompt.' }}</p>
        <button v-if="canManage" type="button" :disabled="busy || !canStart" :class="btnPrimary" @click="start"><AdminIcon name="play" :size="16" />{{ busy ? 'Mengirim...' : 'Buat video' }}</button>
      </div>
      <p v-if="state === 'idle' && !canStart" class="mt-2 text-body-sm text-secondary">Tombol aktif setelah storyboard siap.</p>

      <!-- Sedang dibuat: loader kubus + tahap + keterangan dari laptop -->
      <div v-if="working && active" class="mt-space-md">
        <VideoLoader :stage="active.stage" :message="active.message" :progress="active.progress" :title="active.kind === 'final' ? 'Render final' : `Versi ${active.version} sedang dibuat`" />
        <p v-if="active.status === 'queued'" class="mt-2 text-center text-body-sm text-secondary">Laptop editor harus menyala dan online untuk mengambil antrean.</p>
        <div v-if="canManage" class="mt-space-sm flex justify-center">
          <button type="button" :disabled="busy" :class="btn" @click="cancel(active)"><AdminIcon name="x" :size="16" />Batalkan</button>
        </div>
      </div>

      <!-- Pekerja bertanya -->
      <WorkerQuestionCard v-if="state === 'needs_input' && active" :question="active.question ?? ''" :version="active.version" />

      <!-- Gagal -->
      <div v-if="state === 'failed' && latest" class="mt-space-md rounded-2xl bg-error-surface p-4 text-on-error-surface">
        <p class="text-label-md">Versi {{ latest.version }} gagal</p>
        <p class="mt-1 break-words text-body-sm">{{ latest.error }}</p>
        <button v-if="canManage" type="button" :disabled="busy" :class="`${btn} mt-space-sm border-on-error-surface`" @click="start"><AdminIcon name="undo" :size="16" />Coba lagi</button>
      </div>

      <!-- Preview siap -->
      <div v-if="reviewJob" class="mt-space-md grid items-start gap-space-md md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div class="mx-auto w-full max-w-xs overflow-hidden rounded-2xl bg-primary">
          <video :key="reviewJob.id" :src="`/api/v1${base}/jobs/${reviewJob.id}/preview`" controls playsinline preload="metadata" class="aspect-[9/16] w-full" :aria-label="`Preview versi ${reviewJob.version}`"></video>
        </div>
        <div class="min-w-0 space-y-space-sm">
          <p class="flex flex-wrap items-center gap-2 text-label-md">Preview versi {{ reviewJob.version }}<span v-if="rolledBack" class="rounded-full bg-warning-surface px-2.5 py-0.5 text-label-sm text-warning">Versi sebelumnya dipilih</span></p>
          <p class="text-body-sm text-secondary">Setengah resolusi untuk ditinjau. Setelah disetujui, laptop merender final penuh (1080×1920) lalu caption dibuat otomatis.</p>
          <p v-if="rolledBack" class="text-body-sm">Revisi berikutnya dan persetujuan memakai versi {{ reviewJob.version }}. Versi {{ latest.version }} tetap tersimpan.</p>
          <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
            <p v-if="canManage && !mayApprove" class="basis-full text-body-sm text-secondary">Menunggu persetujuan Pemilik, Admin Toko, atau Super Admin sebelum render final.</p>
            <button v-if="mayApprove" type="button" :disabled="busy" :class="btnPrimary" @click="approve"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : `Setujui versi ${reviewJob.version}` }}</button>
            <button v-if="canManage && rolledBack" type="button" :disabled="busy" :class="btn" @click="selectVersion(null)"><AdminIcon name="redo" :size="16" />Kembali ke versi terakhir (v{{ latest.version }})</button>
            <button v-else-if="canManage && previousJob" type="button" :disabled="busy" :class="btn" @click="selectVersion(previousJob.version)"><AdminIcon name="undo" :size="16" />Pakai versi sebelumnya (v{{ previousJob.version }})</button>
          </div>
        </div>
      </div>

      <!-- Storyboard Rekaman staf (D-211) dan Veo (D-219): disetujui pembuat sebelum render -->
      <div v-if="storyboardJob" class="mt-space-md space-y-space-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="text-label-md">Storyboard versi {{ storyboardJob.version }} · {{ scenes.length }} adegan</p>
            <p class="mt-0.5 text-body-sm text-secondary">Belum ada video yang dirender. Periksa bingkai dan kalimat tiap adegan, lalu setujui atau tulis catatan di adegan yang perlu diubah.</p>
          </div>
          <button v-if="canApproveStoryboard" type="button" :disabled="busy" :class="btnPrimary" @click="approveStoryboard"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : 'Setujui storyboard' }}</button>
        </div>
        <p v-if="!canApproveStoryboard" class="rounded-2xl bg-info-surface px-4 py-3 text-body-sm text-info">Storyboard disetujui oleh pembuat video{{ creator ? ` (${creator})` : '' }}.{{ canManage ? ' Anda tetap bisa menulis catatan revisi.' : '' }}</p>
        <dl v-if="storyboardJob.storyboard.musik || storyboardJob.storyboard.catatan || canManage || storyboardJob.storyboard.musik_mulai != null" class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-1 rounded-2xl bg-surface p-3 text-body-sm">
          <template v-if="storyboardJob.storyboard.musik"><dt class="text-secondary">Musik</dt><dd class="break-words capitalize">{{ soundName(storyboardJob.storyboard.musik) }}</dd></template>
          <template v-if="canManage">
            <dt><label for="musik-mulai" class="text-secondary">Lagu mulai dari</label></dt>
            <dd class="flex flex-wrap items-center gap-2">
              <input id="musik-mulai" v-model="audio.musik_mulai" type="number" min="0" max="600" step="0.1" inputmode="decimal" placeholder="0" :disabled="busy" class="min-h-11 w-28 rounded-2xl border border-secondary bg-surface px-3 py-1.5 text-body-sm focus:outline-2 focus:outline-primary disabled:opacity-70" />
              <span class="text-label-sm text-secondary">detik (lewati intro lagu yang lambat)</span>
            </dd>
          </template>
          <template v-else-if="storyboardJob.storyboard.musik_mulai != null"><dt class="text-secondary">Lagu mulai dari</dt><dd>detik {{ storyboardJob.storyboard.musik_mulai }}</dd></template>
          <template v-if="storyboardJob.storyboard.catatan"><dt class="text-secondary">Catatan</dt><dd class="whitespace-pre-line break-words">{{ storyboardJob.storyboard.catatan }}</dd></template>
        </dl>
        <ol class="grid gap-3 sm:grid-cols-2">
          <li v-for="(scene, i) in scenes" :key="i" class="flex min-w-0 gap-3 rounded-2xl border border-border bg-surface p-3">
            <div class="w-20 shrink-0 sm:w-24">
              <img v-if="scene.frame_url" :src="scene.frame_url" :alt="`Bingkai adegan ${i + 1}`" loading="lazy" class="aspect-[9/16] w-full rounded-xl bg-accent-tint-12 object-cover" />
              <div v-else class="grid aspect-[9/16] w-full place-items-center rounded-xl bg-accent-tint-12 text-label-sm text-secondary">Tanpa bingkai</div>
            </div>
            <div class="min-w-0 flex-1 space-y-1.5">
              <p class="text-label-sm text-secondary">Adegan {{ i + 1 }}<template v-if="scene.detik"> · {{ scene.detik }} dtk</template></p>
              <p class="break-words text-body-sm">“{{ scene.teks }}”</p>
              <p class="break-words text-label-sm text-secondary">{{ scene.bahan }}{{ clipTime(scene.mulai_klip) }}</p>
              <ul class="flex flex-wrap gap-1 text-label-sm">
                <li v-if="scene.teks_layar" class="rounded-full bg-accent px-2 py-0.5 text-primary">{{ scene.teks_layar }}</li>
                <li v-if="scene.gerak && scene.gerak !== 'diam'" class="rounded-full bg-accent-tint-12 px-2 py-0.5">{{ GERAK[scene.gerak] ?? scene.gerak }}</li>
                <li v-if="scene.transisi" class="rounded-full bg-accent-tint-12 px-2 py-0.5">{{ TRANSISI[scene.transisi] ?? scene.transisi }}</li>
                <li v-if="scene.efek" class="rounded-full bg-accent-tint-12 px-2 py-0.5 capitalize">{{ soundName(scene.efek) }}</li>
                <template v-if="!canManage">
                  <li v-if="scene.suasana" class="rounded-full bg-accent-tint-12 px-2 py-0.5">{{ SUASANA[scene.suasana] ?? scene.suasana }}</li>
                  <li v-if="scene.musik" class="rounded-full bg-accent-tint-12 px-2 py-0.5">{{ DINAMIKA[scene.musik] ?? scene.musik }}</li>
                </template>
                <li v-if="scene.layar" class="break-all rounded-full bg-accent-tint-12 px-2 py-0.5">Layar HP: {{ scene.layar }}</li>
              </ul>
              <p v-if="scene.alasan" class="break-words text-label-sm text-secondary">{{ scene.alasan }}</p>
              <details v-if="scene.prompt" class="group">
                <summary class="flex min-h-9 cursor-pointer pointer-coarse:min-h-11 list-none items-center gap-1.5 text-label-sm text-secondary hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"><AdminIcon name="sparkles" :size="12" />Prompt klip AI<AdminIcon name="chevron-down" :size="12" class="transition-transform duration-150 group-open:rotate-180" /></summary>
                <p class="mt-1 break-words rounded-xl bg-secondary-tint-12 px-3 py-2 text-body-sm" lang="en">{{ scene.prompt }}</p>
              </details>
              <div v-if="canManage && audio.adegan[i]" class="grid gap-1.5">
                <label class="block text-label-sm text-secondary">Suasana
                  <select v-model="audio.adegan[i].suasana" :disabled="busy" :class="`${field} min-h-11 py-1.5 text-body-sm text-primary`">
                    <option value="">Tanpa suasana</option>
                    <option v-for="(label, key) in SUASANA" :key="key" :value="key">{{ label }}</option>
                  </select>
                </label>
                <label class="block text-label-sm text-secondary">Musik
                  <select v-model="audio.adegan[i].musik" :disabled="busy" :class="`${field} min-h-11 py-1.5 text-body-sm text-primary`">
                    <option value="">Biasa</option>
                    <option v-for="(label, key) in DINAMIKA" :key="key" :value="key">{{ label }}</option>
                  </select>
                </label>
              </div>
              <label v-if="canManage" class="block">
                <span class="sr-only">Catatan revisi adegan {{ i + 1 }}</span>
                <input v-model="sceneNotes[i]" type="text" maxlength="200" :disabled="busy" placeholder="Catatan (opsional)" :class="`${field} min-h-11 py-1.5 text-body-sm`" />
              </label>
            </div>
          </li>
        </ol>
        <div v-if="canManage && audioDirty" class="flex flex-wrap items-center gap-3">
          <button type="button" :disabled="busy" :class="btn" @click="saveAudio"><AdminIcon name="volume" :size="16" />{{ busy ? 'Menyimpan...' : 'Simpan audio' }}</button>
          <span class="text-body-sm text-secondary">Perubahan audio belum disimpan{{ canApproveStoryboard ? ', atau ikut tersimpan saat storyboard disetujui' : '' }}.</span>
        </div>
      </div>

      <!-- Prompt revisi / jawaban -->
      <form v-if="canManage && ['review', 'storyboard', 'needs_input', 'failed'].includes(state)" class="mt-space-md" @submit.prevent="revise">
        <label class="block text-label-md">
          {{ state === 'needs_input' ? 'Jawaban untuk laptop editor' : state === 'storyboard' ? 'Revisi storyboard' : 'Revisi lewat prompt' }}
          <textarea ref="promptBox" v-model="prompt" rows="3" :maxlength="MAX_PROMPT" :disabled="busy" :placeholder="state === 'needs_input' ? 'Contoh: pakai musik versi 2.' : 'Contoh: caption kedua terlalu cepat, beri jeda; ganti foto pembuka dengan bahan 3.'" :class="`${field} min-h-24 max-h-[60dvh] resize-none [field-sizing:content]`" @input="fitPrompt" @paste="pasteAttachments"></textarea>
        </label>
        <div class="mt-1 flex flex-wrap items-center justify-between gap-2">
          <span class="text-label-sm text-secondary">Dikerjakan sebagai versi baru{{ rolledBack ? ` dari versi ${reviewJob.version}` : '' }}. Hanya tentang video ini.</span>
          <span class="text-label-sm tabular-nums text-secondary">{{ prompt.length }}/{{ MAX_PROMPT }}</span>
        </div>

        <!-- Lampiran acuan (Studio Video): gambar/video koreksi ikut terkirim sebagai bahan -->
        <div v-if="attachUrl" class="mt-space-sm rounded-2xl border border-dashed border-secondary/50 bg-surface/70 p-3" tabindex="-1" @paste="pasteAttachments">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-label-md">Lampiran acuan <span class="text-body-sm font-normal text-secondary">(opsional)</span></p>
            <div v-if="attachSlots - attachments.length > 0" class="flex flex-wrap gap-2">
              <label v-for="btn in ATTACH_BUTTONS" :key="btn.text" class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-full border border-secondary bg-surface px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 active:scale-[0.97] has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary" :class="{ 'pointer-events-none opacity-60': busy }">
                <AdminIcon :name="btn.icon" :size="16" />{{ btn.text }}
                <input type="file" multiple class="sr-only" :accept="btn.accept" :disabled="busy" :aria-label="`Lampirkan ${btn.text}`" @change="pickAttachments" />
              </label>
            </div>
          </div>
          <p class="mt-1 text-body-sm text-secondary">Tangkapan layar bagian yang salah, foto atau video acuan, PDF, atau catatan TXT. Tangkapan layar juga bisa langsung ditempel (Ctrl+V) di kolom revisi. Berkas disimpan sebagai bahan video dan namanya disebut di revisi.</p>
          <ul v-if="attachments.length || sentNames.length" class="mt-2 space-y-1.5">
            <li v-for="name in sentNames" :key="`s-${name}`" class="flex min-w-0 items-center gap-2 rounded-xl bg-success-surface px-3 py-2 text-body-sm text-success"><AdminIcon name="check" :size="16" class="shrink-0" /><span class="truncate">{{ name }}</span><span class="ml-auto shrink-0">terunggah</span></li>
            <li v-for="(file, i) in attachments" :key="`${file.name}-${file.size}-${i}`" class="flex min-w-0 items-center gap-2 rounded-xl bg-accent-tint-12 py-1 pl-3 pr-1 text-body-sm">
              <AdminIcon :name="file.type.startsWith('video') ? 'video' : file.type.startsWith('image') ? 'image' : 'document'" :size="16" class="shrink-0" />
              <span class="min-w-0 truncate">{{ file.name }}</span>
              <span class="ml-auto shrink-0 tabular-nums text-secondary">{{ uploading && i === 0 ? `${uploading.percent}%` : fileSize(file.size) }}</span>
              <button type="button" :disabled="busy" class="grid size-11 shrink-0 place-items-center rounded-full hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50" :aria-label="`Hapus lampiran ${file.name}`" @click="removeAttachment(i)"><AdminIcon name="x" :size="16" /></button>
            </li>
          </ul>
          <p v-if="attachSlots - attachments.length <= 0" class="mt-2 text-body-sm text-secondary">{{ savedAssets.length ? 'Lampiran penuh (maks 10). Hapus lampiran lama di daftar Lampiran revisi untuk melampirkan lagi.' : 'Bahan penuh (maks 10). Hapus bahan lama di bagian Bahan untuk melampirkan lagi.' }}</p>
        </div>

        <p v-if="notedScenes.length" class="mt-space-sm text-body-sm text-secondary">{{ notedScenes.length }} catatan adegan ikut terkirim bersama revisi.</p>
        <button type="submit" :disabled="busy || (prompt.trim().length < 3 && !notedScenes.length)" :aria-busy="busy" :class="`${btn} mt-space-sm`"><AdminIcon name="undo" :size="16" />{{ uploading ? `Mengunggah lampiran ${uploading.index}/${uploading.total}...` : busy ? 'Mengirim...' : (state === 'needs_input' ? 'Kirim jawaban' : 'Kirim revisi') }}</button>
      </form>

      <!-- Final dihapus otomatis setelah masa simpan (D-170); caption tetap -->
      <div v-if="state === 'final_deleted'" class="mt-space-md space-y-space-sm rounded-2xl bg-surface p-4">
        <p class="text-body-sm">Video final, cover, dan preview sudah dihapus otomatis dari server pada {{ date(video.final_deleted_at) }} (masa simpan 60 hari). Caption tetap tersimpan.</p>
        <button v-if="video.captions" type="button" :class="btn" @click="downloadCaption"><AdminIcon name="document" :size="16" />Unduh caption</button>
      </div>

      <!-- Final siap: video, cover, caption, unduh, auto post (segera hadir) -->
      <div v-if="state === 'final_ready' && video.final" class="mt-space-md grid items-start gap-space-md md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div class="mx-auto w-full max-w-xs overflow-hidden rounded-2xl bg-primary">
          <video :src="`/api/v1${base}/final/video`" :poster="`/api/v1${base}/final/cover`" controls playsinline preload="metadata" class="aspect-[9/16] w-full" aria-label="Video final"></video>
        </div>
        <div class="min-w-0 space-y-space-sm">
          <p class="text-label-md">Video final · {{ when(video.final.uploaded_at) }}</p>
          <p v-if="video.final.delete_at" class="text-body-sm text-secondary">Video dan cover dihapus otomatis dari server pada {{ date(video.final.delete_at) }} (masa simpan 60 hari). Unduh dan simpan sebelum tanggal itu.</p>
          <div class="grid gap-2 sm:grid-cols-2 md:grid-cols-1 xl:grid-cols-2">
            <a :href="`/api/v1${base}/final/video?download=1`" :class="btnPrimary"><AdminIcon name="video" :size="16" />Unduh video</a>
            <a :href="`/api/v1${base}/final/cover?download=1`" :class="btn"><AdminIcon name="image" :size="16" />Unduh cover</a>
            <button type="button" :disabled="!video.captions" :class="btn" @click="downloadCaption"><AdminIcon name="document" :size="16" />Unduh caption</button>
            <button type="button" disabled aria-disabled="true" :class="`${btn} cursor-not-allowed flex-wrap whitespace-nowrap`" title="Segera hadir"><AdminIcon name="megaphone" :size="16" />Auto post<span class="rounded-full bg-accent-tint-12 px-2 py-0.5 text-label-sm">Segera hadir</span></button>
          </div>

          <div class="rounded-2xl border border-border bg-surface p-3">
            <p class="flex items-center gap-1.5 text-label-md"><AdminIcon name="sparkles" :size="16" />Caption {{ video.caption_platform ? `· ${video.caption_platform === 'tiktok' ? 'TikTok' : 'Instagram'}` : '' }}</p>
            <div v-if="captionPending" class="mt-2 flex items-center gap-2 text-body-sm text-secondary" role="status"><span class="size-2 animate-pulse rounded-full bg-accent" aria-hidden="true"></span>Caption sedang dibuat...</div>
            <div v-else-if="video.caption_error" class="mt-2 space-y-2">
              <p role="alert" class="text-body-sm text-error">{{ video.caption_error }}</p>
              <button v-if="canManage" type="button" :disabled="busy" :class="btn" @click="regenerateCaption"><AdminIcon name="sparkles" :size="16" />Buat ulang caption</button>
            </div>
            <ol v-else class="mt-2 space-y-2">
              <li v-for="(caption, i) in video.captions" :key="i" class="rounded-2xl bg-accent-tint-12 p-3">
                <p class="whitespace-pre-line break-words text-body-sm">{{ caption }}</p>
                <button type="button" :class="`${btn} mt-2 min-h-10`" :aria-label="`Salin caption ${i + 1}`" @click="copy(caption, i)"><AdminIcon :name="copied === i ? 'check' : 'copy'" :size="14" />{{ copied === i ? 'Tersalin' : 'Salin' }}</button>
              </li>
            </ol>
          </div>
        </div>
      </div>
    </div>

    <!-- Lampiran revisi draf yang sudah terunggah: buka atau hapus (dikunci selama laptop editor bekerja) -->
    <section v-if="savedAssets.length" :class="panel" aria-labelledby="lampiran-revisi">
      <h5 id="lampiran-revisi" class="flex items-center gap-2 text-label-md"><AdminIcon name="document" :size="16" />Lampiran revisi ({{ savedAssets.length }}/{{ video.max_assets }})</h5>
      <p v-if="video.assets_delete_at" class="mt-1 text-body-sm text-secondary">Dihapus otomatis pada {{ date(video.assets_delete_at) }}.</p>
      <ul class="mt-space-sm space-y-1.5">
        <li v-for="asset in savedAssets" :key="asset.id" class="flex min-w-0 items-center gap-2 rounded-xl bg-accent-tint-12 py-1 pl-3 pr-1 text-body-sm">
          <AdminIcon :name="asset.kind === 'video' ? 'video' : asset.kind === 'image' ? 'image' : 'document'" :size="16" class="shrink-0" />
          <a :href="asset.url" target="_blank" rel="noopener" class="flex min-h-11 min-w-0 flex-1 items-center truncate rounded-lg underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-primary">{{ asset.name }}</a>
          <span class="shrink-0 tabular-nums text-secondary">{{ fileSize(asset.size) }}</span>
          <button v-if="canManage" type="button" :disabled="busy || working" class="grid size-11 shrink-0 place-items-center rounded-full hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-50" :aria-label="`Hapus lampiran ${asset.name}`" @click="deleteAsset(asset)"><AdminIcon name="trash" :size="16" /></button>
        </li>
      </ul>
    </section>

    <!-- Riwayat versi -->
    <details v-if="jobs.length" :class="panel">
      <summary class="flex min-h-11 cursor-pointer flex-wrap items-center gap-2 text-label-md"><AdminIcon name="layers" :size="16" />Riwayat versi ({{ jobs.length }})<span v-if="totalCost > 0" class="ml-auto text-body-sm font-normal tabular-nums text-secondary">Total biaya AI ≈ {{ usd.format(totalCost) }}</span></summary>
      <p v-if="totalCost > 0" class="mt-1 text-label-sm text-secondary">Biaya AI adalah perkiraan setara harga API dari Claude Code di laptop editor. Dengan langganan Claude, biaya ini memotong kuota, bukan tagihan terpisah.</p>
      <ol class="mt-space-sm divide-y divide-border">
        <li v-for="job in jobs" :key="job.id" class="py-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-label-md">v{{ job.version }} · {{ KIND[job.kind] }}</p>
            <span class="text-label-sm text-secondary">{{ JOB_STATUS[job.status] ?? job.status }} · {{ when(job.created_at) }}</span>
          </div>
          <p v-if="job.ai" class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-body-sm tabular-nums">
            <span><span class="text-secondary">Biaya AI</span> ≈ {{ usd.format(job.ai.cost_usd) }}</span>
            <span><span class="text-secondary">Token</span> {{ compact.format(job.ai.tokens_in) }} masuk, {{ compact.format(job.ai.tokens_out) }} keluar</span>
            <span v-if="job.ai.models.length" class="text-secondary">{{ job.ai.models.map((m) => modelName(m.name)).join(' + ') }}<template v-if="minutes(job.ai.duration_ms)">, {{ minutes(job.ai.duration_ms) }}</template></span>
          </p>
          <p v-if="job.prompt" class="mt-1 break-words text-body-sm"><span class="text-secondary">Prompt:</span> {{ job.prompt }}</p>
          <div v-if="job.question" class="mt-1 text-body-sm"><span class="text-secondary">Pertanyaan:</span><TidyText :text="job.question" class="mt-0.5" /></div>
          <p v-if="job.error" class="mt-1 break-words text-body-sm text-error">{{ job.error }}</p>
          <p v-if="job.storyboard_approved_at" class="mt-1 text-body-sm text-secondary">Dirender dari storyboard yang disetujui {{ when(job.storyboard_approved_at) }}</p>
          <p v-if="job.base_version && job.kind !== 'generate'" class="mt-1 text-body-sm text-secondary">Dari versi {{ job.base_version }}</p>
          <a v-if="job.preview_url" :href="job.preview_url" target="_blank" rel="noopener" class="mt-1 inline-flex min-h-11 items-center gap-1 text-body-sm text-primary underline-offset-2 hover:underline">Buka preview v{{ job.version }}</a>
          <p v-else-if="job.kind !== 'final' && job.status === 'done' && !job.storyboard" class="mt-1 text-body-sm text-secondary">Preview dihapus otomatis (server menyimpan 2 versi terakhir).</p>
        </li>
      </ol>
    </details>
  </section>
</template>
