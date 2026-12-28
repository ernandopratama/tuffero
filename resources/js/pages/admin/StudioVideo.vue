<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import { STUDIO_BUSY, STUDIO_STATE, studioDetailRoute, studioStyleLabel, studioStylePreview, studioToolLabel } from '../../components/marketing/studioVideo';
import AppModal from '../../components/ui/AppModal.vue';
import CtaButton from '../../components/ui/CtaButton.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import ElevenLabsBalance from '../../components/marketing/ElevenLabsBalance.vue';
import { firstOpenVoice, voiceOptions } from '../../utils/voices';
import { SUASANA } from '../../utils/storyboardAudio';
import TrashButton from '../../components/ui/TrashButton.vue';
import StudioShareDialog from '../../components/marketing/StudioShareDialog.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// Studio Video (D-167): Pemilik dan Super Admin membuat video bebas dari prompt, tidak harus tentang Tuffero. Halaman ini: formulir
// "Video baru" di atas, daftar video di bawah. Produksi (preview, revisi, bahan, final, caption) ada di halaman detail tiap video.
// Izin (`studio.manage` + MFA) dijaga server; halaman ini hanya tampilan.
const TOOL_ICONS = { staff: 'video', lemo: 'layers', kit3d: 'box', veo: 'sparkles', blender: 'blender' };
const NARRATION_OPTIONS = [{ value: 'yes', label: 'Dengan narasi', fa: 'microphone' }, { value: 'no', label: 'Tanpa narasi', fa: 'microphone-slash' }];
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-60';
const btn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;

const route = useRoute();
// D-183: hanya video milik sendiri + yang dibagikan (Super Admin melihat semua). Filter per akun dan urutan dikirim ke server.
const owners = ref([]);
const ownerFilter = ref('');
const sort = ref('newest');
const shareAll = ref(null);
const ACCESS = { edit: 'Edit', view: 'Lihat' };
const router = useRouter();
// D-188: ruang kerja Tuffero dan Alur Kisah Cerita. Tiap ruang punya halaman sendiri (rute AdminStudioVideo dan
// AdminStudioVideoAkc, prop `ruang`), jadi daftar dan formulir di halaman ini selalu satu ruang. Video AKC tidak dibagikan.
const props = defineProps({ ruang: { type: String, default: 'tuffero' } });
const createWorkspaces = ref([]);
const isAkc = computed(() => props.ruang === 'akc');
const canCreateHere = computed(() => createWorkspaces.value.includes(props.ruang));
const canShareAll = computed(() => !isAkc.value && canCreateHere.value);

const tools = ref({});
const languages = ref({});
const voices = ref({});
const voiceDefault = ref('velora');
const elevenlabs = ref(null);
const platforms = ref({ instagram: 'Instagram', tiktok: 'TikTok' });
const promptMax = ref(3000);
// D-210: video brand tim Marketing (disetujui Pemilik, Admin Toko, atau Super Admin) dan format 9:16 atau 1:1.
const brands = ref({});
const aspectRatios = ref({ '9:16': '9:16 Reels/TikTok', '1:1': '1:1 Feed' });
const brandRequired = ref(false);
const items = ref([]);
const loading = ref(true);
const loadError = ref('');

const blank = () => ({ title: '', prompt: '', video_tool: 'lemo', video_style: '', narration: 'yes', narration_language: 'id', narration_text: '', voice: '', platform: 'instagram', workspace: '', mlt_logo: true, brand: brandRequired.value ? 'tuffero' : '', aspect_ratio: '9:16', musik_mulai: '', suasana: '' });
const form = reactive(blank());
const formEl = ref(null);
const editingId = ref(null);
const saving = ref(false);
const error = ref('');
const fieldErrors = ref({});

// Rekaman staf hanya di ruang Tuffero (StudioVideo::TUFFERO_ONLY_TOOLS); daftar `tools` utuh tetap dipakai untuk label video lama.
const TOOL_OPTIONS = computed(() => Object.entries(tools.value).filter(([value]) => !(isAkc.value && value === 'staff')).map(([value, tool]) => ({ value, label: tool.label, hint: tool.hint, icon: TOOL_ICONS[value] ?? 'video' })));
// Suara narasi (D-177): ElevenLabs dan Google, cewek dan cowok. Memilih Google di sini = izin memakainya.
const VOICE_OPTIONS = computed(() => voiceOptions(voices.value, elevenlabs.value));
const PLATFORM_OPTIONS = computed(() => Object.entries(platforms.value).map(([value, label]) => ({ value, label })));
const RATIO_OPTIONS = computed(() => Object.entries(aspectRatios.value).map(([value, label]) => ({ value, label })));
const isStaff = computed(() => form.video_tool === 'staff');
// Audio (18 Des 2026): hanya alat yang disunting editor lewat storyboard (Rekaman staf, Veo); sama dengan StudioVideo::AUDIO_TOOLS.
const hasAudio = computed(() => ['staff', 'veo'].includes(form.video_tool));
const styles = computed(() => tools.value[form.video_tool]?.styles ?? {});
const hasStyles = computed(() => Object.keys(styles.value).length > 0);
const promptLeft = computed(() => promptMax.value - form.prompt.length);
const stylePreview = computed(() => (form.video_style ? studioStylePreview(form.video_tool, form.video_style) : null));
const editable = (item) => item.access !== 'view' && ['idle', 'failed'].includes(item.video.state);

// Gaya lama yang tidak ada di alat baru dikosongkan, supaya server tidak menolak.
watch(() => form.video_tool, () => {
    if (!(form.video_style in styles.value)) form.video_style = '';
});

async function load() {
    try {
        const { data } = await api.get('/admin/studio-videos', { params: { owner: ownerFilter.value || undefined, sort: sort.value, workspace: props.ruang } });
        tools.value = data.data.tools;
        languages.value = data.data.languages;
        voices.value = data.data.voices ?? {};
        voiceDefault.value = data.data.voice_default ?? 'velora';
        elevenlabs.value = data.data.elevenlabs ?? null;
        if (!form.voice) form.voice = firstOpenVoice(voices.value, elevenlabs.value, voiceDefault.value);
        platforms.value = data.data.platforms;
        promptMax.value = data.data.prompt_max;
        brands.value = data.data.brands ?? {};
        aspectRatios.value = data.data.aspect_ratios ?? aspectRatios.value;
        brandRequired.value = !!data.data.brand_required;
        if (brandRequired.value && !form.brand) form.brand = 'tuffero';
        items.value = data.data.items;
        createWorkspaces.value = data.data.create_workspaces ?? [];
        if (!editingId.value) form.workspace = props.ruang;
        owners.value = data.data.owners ?? [];
        loadError.value = '';
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

function reset() {
    Object.assign(form, blank(), { voice: firstOpenVoice(voices.value, elevenlabs.value, voiceDefault.value), workspace: props.ruang });
    editingId.value = null;
    error.value = '';
    fieldErrors.value = {};
    if (route.query.ubah) router.replace({ query: {} });
}

function edit(item) {
    Object.assign(form, {
        title: item.title, prompt: item.prompt, video_tool: item.video_tool, video_style: item.video_style ?? '',
        narration: item.narration ? 'yes' : 'no', narration_language: item.narration_language, voice: item.voice ?? voiceDefault.value, platform: item.platform, workspace: item.workspace, mlt_logo: item.mlt_logo ?? true,
        brand: item.brand ?? '', aspect_ratio: item.aspect_ratio ?? '9:16', narration_text: item.narration_text ?? '', musik_mulai: item.musik_mulai ?? '', suasana: item.suasana ?? '',
    });
    editingId.value = item.id;
    error.value = '';
    fieldErrors.value = {};
    nextTick(() => {
        formEl.value?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
        formEl.value?.querySelector('input')?.focus({ preventScroll: true });
    });
}

// Simpan lalu buka halaman detail, tempat tombol "Buat video" dan bahan acuan berada.
async function save() {
    saving.value = true;
    error.value = '';
    fieldErrors.value = {};
    const narration = form.narration === 'yes';
    const body = { ...form, workspace: form.workspace || null, narration, narration_language: narration ? form.narration_language : null, voice: narration ? form.voice || null : null, video_style: hasStyles.value ? form.video_style || null : null, brand: isAkc.value ? null : form.brand || null, narration_text: narration ? form.narration_text || null : null,
        musik_mulai: hasAudio.value && form.musik_mulai !== '' && form.musik_mulai !== null ? Number(form.musik_mulai) : null, suasana: hasAudio.value ? form.suasana || null : null };
    try {
        const { data } = editingId.value
            ? await api.patch(`/admin/studio-videos/${editingId.value}`, body, { toast: 'Isian video disimpan.' })
            : await api.post('/admin/studio-videos', body, { toast: 'Video disimpan. Tambahkan bahan bila perlu, lalu tekan "Buat video".' });
        router.push({ name: studioDetailRoute(data.data.item.workspace), params: { id: data.data.item.id } });
    } catch (e) {
        const { message, fields } = apiError(e);
        error.value = message;
        fieldErrors.value = fields;
    } finally {
        saving.value = false;
    }
}

// Hapus permanen (video, preview, cover, caption, bahan). Ditolak server selama laptop editor sedang mengerjakannya.
const deleteDialog = ref(null);
const deleting = ref(null);
const deleteBusy = ref(false);
const deleteError = ref('');
function askDelete(item) {
    deleting.value = item;
    deleteError.value = '';
    deleteDialog.value.showModal();
}
async function confirmDelete() {
    deleteBusy.value = true;
    deleteError.value = '';
    try {
        await api.delete(`/admin/studio-videos/${deleting.value.id}`, { toast: 'Video dihapus.' });
        if (editingId.value === deleting.value.id) reset();
        deleteDialog.value.close();
        await load();
    } catch (e) {
        deleteError.value = apiError(e).message;
    } finally {
        deleteBusy.value = false;
    }
}

// Pindah antara halaman Tuffero dan AKC memakai komponen yang sama; muat ulang untuk ruang yang baru.
watch(() => props.ruang, () => {
    reset();
    loading.value = true;
    items.value = [];
    load();
});

onMounted(async () => {
    await load();
    // Tombol "Ubah isian" di halaman detail membuka formulir di sini (?ubah=<id>).
    const target = items.value.find((item) => item.id === route.query.ubah);
    if (target && editable(target)) edit(target);
});
</script>

<template>
  <PageHeader v-if="isAkc" title="Studio Video AKC" description="Video untuk Alur Kisah Cerita. Terlihat oleh tim AKC, Pemilik, dan Super Admin, dan tidak dibagikan. Laptop editor membuatnya; Anda meninjau preview, merevisi lewat prompt, lalu menyetujui. Posting tetap manual." />
  <PageHeader v-else-if="brandRequired" title="Studio Video" description="Buat video brand Tuffero atau King Abdi dari prompt atau dari rekaman tim. Laptop editor membuatnya; Anda meninjau preview dan merevisi lewat prompt. Render final setelah disetujui Pemilik, Admin Toko, atau Super Admin. Posting tetap manual." />
  <PageHeader v-else title="Studio Video" description="Buat video apa saja dari prompt, tidak harus tentang Tuffero. Laptop editor membuatnya; Anda meninjau preview, merevisi lewat prompt, lalu menyetujui. Hasil final dan caption bisa diunduh; posting tetap manual." />

  <form v-if="canCreateHere || editingId" ref="formEl" class="mt-space-lg scroll-mt-28 rounded-3xl border bg-surface p-space-md shadow-card" :class="editingId ? 'border-primary' : 'border-border'" @submit.prevent="save">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="flex items-center gap-2 font-heading text-headline-sm"><span class="grid size-10 place-items-center rounded-full bg-primary text-surface" aria-hidden="true"><AdminIcon :name="editingId ? 'edit' : 'plus'" :size="20" /></span>{{ editingId ? 'Ubah isian video' : 'Video baru' }}</h2>
      <p v-if="editingId" class="text-body-sm text-secondary">Mengubah "{{ form.title }}"</p>
    </div>
    <p v-if="error" role="alert" class="mt-space-sm rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

    <!-- Desktop: isi video di kiri, pengaturan produksi di kanan. HP dan tablet: satu kolom. -->
    <div class="mt-space-md grid gap-space-md lg:grid-cols-[minmax(0,7fr)_minmax(0,5fr)] lg:gap-space-lg">
      <div class="min-w-0 space-y-space-md">
        <p v-if="!editingId && isAkc" class="flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Video ini masuk ruang Alur Kisah Cerita dan terlihat oleh tim AKC, Pemilik, dan Super Admin.</p>
        <label class="block text-label-md">
          Judul
          <input v-model="form.title" type="text" required maxlength="150" placeholder="Contoh: Cara kerja roket" :class="field">
          <span v-if="fieldErrors.title" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.title[0] }}</span>
        </label>
        <label class="block text-label-md">
          Prompt
          <textarea v-model="form.prompt" rows="9" required :maxlength="promptMax" placeholder="Tulis seperti brief untuk editor:&#10;• Tujuan dan penonton: untuk siapa, dan setelah menonton mereka harus paham atau melakukan apa.&#10;• Alur dan durasi: pembuka 3 detik yang memancing, isi 2-4 poin, penutup dengan ajakan.&#10;• Tampilan: suasana, warna, tokoh atau produk yang wajib muncul.&#10;• Fakta: angka, harga, atau klaim yang boleh dipakai, beserta sumbernya.&#10;• Hindari: hal yang tidak boleh muncul atau diucapkan.&#10;Contoh: Untuk anak SD, 30 detik. Buka dengan “Kenapa roket bisa terbang?”, 3 langkah sederhana dengan tokoh astronot kecil, warna cerah, tutup dengan fakta lucu. Hindari istilah teknis." :class="`${field} min-h-56 max-h-[70dvh] resize-y [field-sizing:content]`"></textarea>
          <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ promptLeft }} karakter tersisa</span>
          <span v-if="fieldErrors.prompt" class="block text-body-sm font-normal text-error">{{ fieldErrors.prompt[0] }}</span>
        </label>
        <figure v-if="hasStyles && form.video_style" aria-live="polite">
          <figcaption class="text-label-md">Contoh gaya {{ styles[form.video_style] }}</figcaption>
          <img v-zoom v-if="stylePreview" :key="stylePreview" :src="stylePreview" width="864" height="384" loading="lazy" decoding="async" :alt="`Empat adegan contoh video bergaya ${styles[form.video_style]}`" class="mt-2 h-auto w-full rounded-2xl border border-border bg-background">
          <p v-else class="mt-2 flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Contoh untuk gaya ini belum ada.</p>
          <p class="mt-1 text-body-sm text-secondary">Contoh hanya memperlihatkan teknik animasi. Video Anda mengikuti isi, warna, dan font dari prompt.</p>
        </figure>
      </div>

      <div class="min-w-0 space-y-space-md">
        <!-- D-210: brand = video tim, wajib disetujui sebelum render final. Tanpa brand = video bebas, hanya pemegang Studio. -->
        <label v-if="!isAkc && Object.keys(brands).length" class="block text-label-md">
          Brand
          <select v-model="form.brand" :class="field">
            <option v-if="!brandRequired" value="">Bebas (tanpa brand)</option>
            <option v-for="(label, key) in brands" :key="key" :value="key">{{ label }}</option>
          </select>
          <span v-if="form.brand" class="mt-1 block text-body-sm font-normal text-secondary">Terlihat tim Marketing. Render final setelah disetujui Pemilik, Admin Toko, atau Super Admin.</span>
          <span v-if="fieldErrors.brand" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.brand[0] }}</span>
        </label>
        <fieldset class="space-y-2">
          <legend class="text-label-md">Format</legend>
          <SegmentedControl v-model="form.aspect_ratio" label="Format video" :options="RATIO_OPTIONS" />
          <span v-if="fieldErrors.aspect_ratio" class="block text-body-sm text-error">{{ fieldErrors.aspect_ratio[0] }}</span>
        </fieldset>
        <fieldset class="space-y-2">
          <legend class="text-label-md">Alat video</legend>
          <SegmentedControl v-model="form.video_tool" variant="card" label="Alat video" :options="TOOL_OPTIONS" />
          <span v-if="fieldErrors.video_tool" class="block text-body-sm text-error">{{ fieldErrors.video_tool[0] }}</span>
        </fieldset>
        <label v-if="hasStyles" class="block text-label-md">
          Gaya
          <select v-model="form.video_style" required :class="field">
            <option value="" disabled>Pilih gaya</option>
            <option v-for="(label, key) in styles" :key="key" :value="key">{{ label }}</option>
          </select>
          <span class="mt-1 block text-body-sm font-normal text-secondary">Gaya hanya menentukan teknik animasi. Warna, font, dan isi mengikuti prompt.</span>
          <span v-if="fieldErrors.video_style" class="block text-body-sm font-normal text-error">{{ fieldErrors.video_style[0] }}</span>
        </label>
        <p v-if="isStaff" class="flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Setelah disimpan, unggah klip dan foto tim di Bahan (minimal satu), plus satu suara VO (MP3, WAV, atau M4A) bila ada. Tanpa suara VO, narasi dibacakan suara AI. AI menyusun klip mengikuti kalimat narasi.</p>
        <p v-if="form.video_tool === 'veo'" class="flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Gambar dan klip dibuat otomatis oleh AI Google (Nano Banana 2.1 dan Gemini Omni Flash). Gambar adegan dikirim dulu sebagai storyboard; klip baru dibuat setelah pembuat video menyetujuinya. Perkiraan biaya Rp65-140 ribu per Reels 30 detik, batas Rp200 ribu per video dan Rp1 juta per bulan; laptop editor bertanya di sini bila perkiraan melewati batas.</p>

        <div class="grid gap-space-md sm:grid-cols-2 lg:grid-cols-1">
          <fieldset class="min-w-0 space-y-2">
            <legend class="text-label-md">Narasi</legend>
            <SegmentedControl v-model="form.narration" label="Narasi" :options="NARRATION_OPTIONS" />
          </fieldset>
          <label v-if="form.narration === 'yes'" class="block min-w-0 text-label-md">
            Bahasa narasi
            <select v-model="form.narration_language" :class="field"><option v-for="(label, key) in languages" :key="key" :value="key">{{ label }}</option></select>
            <span v-if="fieldErrors.narration_language" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.narration_language[0] }}</span>
          </label>
        </div>

        <label v-if="form.narration === 'yes'" class="block text-label-md">
          Teks narasi <span class="font-normal text-secondary">(opsional)</span>
          <textarea v-model="form.narration_text" rows="5" maxlength="5000" placeholder="Tempel narasi dari Generator Skrip VO. Kosongkan bila narasi dibuat AI dari prompt." :class="`${field} resize-y`"></textarea>
          <span class="mt-1 block text-body-sm font-normal text-secondary">{{ isStaff ? 'Dipakai untuk subtitle suara VO unggahan, atau dibacakan suara AI bila tidak ada.' : 'Bila diisi, narasi dibacakan persis seperti ini.' }}</span>
          <span v-if="fieldErrors.narration_text" class="block text-body-sm font-normal text-error">{{ fieldErrors.narration_text[0] }}</span>
        </label>

        <fieldset v-if="form.narration === 'yes' && VOICE_OPTIONS.length" class="space-y-2">
          <legend class="text-label-md">Suara narasi</legend>
          <SegmentedControl v-model="form.voice" variant="card" label="Suara narasi" :options="VOICE_OPTIONS" />
          <ElevenLabsBalance :balance="elevenlabs" :provider="voices[form.voice]?.provider ?? ''" />
          <span v-if="fieldErrors.voice" class="block text-body-sm text-error">{{ fieldErrors.voice[0] }}</span>
        </fieldset>

        <!-- Audio (18 Des 2026): bawaan storyboard; suasana dan musik per adegan diatur lagi saat meninjau storyboard. -->
        <div v-if="hasAudio" class="grid gap-space-md sm:grid-cols-2 lg:grid-cols-1">
          <label class="block min-w-0 text-label-md">
            Suasana latar <span class="font-normal text-secondary">(opsional)</span>
            <select v-model="form.suasana" :class="field">
              <option value="">Tanpa suasana</option>
              <option v-for="(label, key) in SUASANA" :key="key" :value="key">{{ label }}</option>
            </select>
            <span class="mt-1 block text-body-sm font-normal text-secondary">Bunyi pelan di bawah musik untuk semua adegan. Bisa diubah per adegan di storyboard.</span>
            <span v-if="fieldErrors.suasana" class="block text-body-sm font-normal text-error">{{ fieldErrors.suasana[0] }}</span>
          </label>
          <label class="block min-w-0 text-label-md">
            Lagu mulai dari detik <span class="font-normal text-secondary">(opsional)</span>
            <input v-model="form.musik_mulai" type="number" min="0" max="600" step="0.1" inputmode="decimal" placeholder="0" :class="field" />
            <span class="mt-1 block text-body-sm font-normal text-secondary">Lewati intro lagu yang lambat. Kosongkan bila dipilih laptop editor.</span>
            <span v-if="fieldErrors.musik_mulai" class="block text-body-sm font-normal text-error">{{ fieldErrors.musik_mulai[0] }}</span>
          </label>
        </div>

        <fieldset class="space-y-2">
          <legend class="text-label-md">Platform caption</legend>
          <SegmentedControl v-model="form.platform" label="Platform caption" :options="PLATFORM_OPTIONS" />
        </fieldset>

        <!-- D-205: khusus Studio AKC. Logo MLT NEWS bicara ditempel pekerja di pojok kiri atas video. -->
        <label v-if="isAkc" class="flex cursor-pointer items-start gap-3 rounded-2xl border p-3 transition-colors duration-150 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary" :class="form.mlt_logo ? 'border-primary bg-accent-tint-12' : 'border-border hover:border-secondary'">
          <input v-model="form.mlt_logo" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-primary">
          <span><span class="block text-label-md">Tampilkan logo MLT NEWS</span>
            <span class="block text-body-sm text-secondary">Logo ditempel di pojok kiri atas video dan bibirnya ikut narasi. Hilangkan centang bila video ini tanpa logo.</span>
          </span>
        </label>
      </div>
    </div>

    <!-- Keterangan di kiri, aksi di kanan; ruang bawah-kanan untuk bayangan tombol miring. -->
    <div class="mt-space-md flex flex-wrap items-center justify-end gap-x-space-md gap-y-3 border-t border-border pb-2 pr-3 pt-space-md">
      <span class="mr-auto min-w-0 basis-full text-body-sm text-secondary sm:basis-auto sm:flex-1">Setelah disimpan, halaman video terbuka untuk menambah bahan dan menekan "Buat video".</span>
      <button v-if="editingId || form.title || form.prompt" type="button" :disabled="saving" :class="btn" @click="reset"><AdminIcon name="x" :size="16" />{{ editingId ? 'Batal ubah' : 'Bersihkan' }}</button>
      <CtaButton type="submit" :busy="saving">{{ saving ? 'Menyimpan...' : editingId ? 'Simpan perubahan' : 'Simpan video' }}</CtaButton>
    </div>
  </form>

  <section aria-labelledby="daftar-studio" class="mt-space-xl space-y-space-md">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 id="daftar-studio" class="font-heading text-headline-sm">Video</h2>
        <p class="text-body-sm tabular-nums text-secondary">{{ items.length }} video{{ canCreateHere || isAkc ? '' : ', dibagikan ke Anda' }}</p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <label v-if="owners.length > 1" class="block min-w-0 text-label-sm text-secondary">
          Akun
          <select v-model="ownerFilter" class="mt-1 block min-h-11 rounded-full border border-secondary bg-surface px-4 text-label-md text-primary focus:outline-2 focus:outline-primary" @change="load">
            <option value="">Semua akun</option>
            <option v-for="o in owners" :key="o.id" :value="o.id">{{ o.name }}</option>
          </select>
        </label>
        <label class="block text-label-sm text-secondary">
          Urutan
          <select v-model="sort" class="mt-1 block min-h-11 rounded-full border border-secondary bg-surface px-4 text-label-md text-primary focus:outline-2 focus:outline-primary" @change="load">
            <option value="newest">Terbaru</option>
            <option value="oldest">Terlama</option>
          </select>
        </label>
        <button v-if="canShareAll" type="button" :class="btn" @click="shareAll.open()"><AdminIcon name="users" :size="16" />Bagikan semua video saya</button>
      </div>
    </div>
    <p v-if="loadError" role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}<button type="button" :class="`${btn} border-on-error-surface`" @click="load">Coba lagi</button></p>

    <ul v-if="loading" class="grid grid-cols-1 gap-space-md md:grid-cols-2 xl:grid-cols-3" aria-busy="true" aria-label="Memuat video">
      <li v-for="n in 3" :key="n" class="flex gap-4 rounded-3xl border border-border bg-surface p-3">
        <div class="aspect-[9/16] w-20 shrink-0 animate-pulse rounded-2xl bg-accent-tint-12 motion-reduce:animate-none sm:w-24"></div>
        <div class="flex-1 space-y-2 py-1"><div class="h-5 w-2/3 animate-pulse rounded-full bg-accent-tint-12 motion-reduce:animate-none"></div><div class="h-4 w-full animate-pulse rounded-full bg-accent-tint-12 motion-reduce:animate-none"></div></div>
      </li>
    </ul>
    <p v-else-if="!items.length && !loadError" class="rounded-3xl border border-dashed border-border p-space-md text-center text-body-sm text-secondary">{{ canCreateHere ? 'Belum ada video. Isi formulir di atas untuk membuat yang pertama.' : 'Belum ada video yang dibagikan ke Anda.' }}</p>

    <ul v-else class="grid grid-cols-1 gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="item in items" :key="item.id" class="studio-card group relative flex gap-4 rounded-3xl border border-border bg-surface p-3 shadow-card transition-[border-color,transform,translate,scale] duration-200 ease-out-strong focus-within:border-primary active:scale-[0.99] motion-reduce:active:scale-100">
        <!-- Gambar kecil: cover final atau bingkai preview terakhir -->
        <div class="relative aspect-[9/16] w-20 shrink-0 overflow-hidden rounded-2xl bg-primary sm:w-24" aria-hidden="true">
          <img v-if="item.thumb?.type === 'image'" :src="item.thumb.url" alt="" loading="lazy" decoding="async" class="size-full object-cover">
          <video v-else-if="item.thumb?.type === 'video'" :src="`${item.thumb.url}#t=0.5`" preload="metadata" muted playsinline tabindex="-1" class="size-full object-cover"></video>
          <span v-else class="grid size-full place-items-center text-surface/70"><AdminIcon :name="TOOL_ICONS[item.video_tool] ?? 'video'" :size="24" /></span>
        </div>

        <div class="flex min-w-0 flex-1 flex-col">
          <span class="flex flex-wrap gap-1.5">
            <span class="w-fit rounded-full px-2.5 py-0.5 text-label-sm" :class="STUDIO_STATE[item.video.state]?.[1]">{{ STUDIO_STATE[item.video.state]?.[0] ?? item.video.state }}</span>
            <span v-if="item.brand" class="w-fit rounded-full bg-accent-tint-12 px-2.5 py-0.5 text-label-sm text-primary">{{ brands[item.brand] ?? item.brand }} · {{ item.aspect_ratio }}</span>
            <span v-if="item.workspace !== 'akc' && item.access && item.access !== 'owner' && !item.brand" class="w-fit rounded-full bg-info-surface px-2.5 py-0.5 text-label-sm text-info">Dibagikan · {{ ACCESS[item.access] }}</span>
          </span>
          <h3 class="mt-1.5 break-words font-heading text-headline-sm leading-tight">
            <!-- Seluruh kartu bisa diklik lewat tautan judul; tombol hapus berada di atas lapisan tautan. -->
            <RouterLink :to="{ name: studioDetailRoute(item.workspace), params: { id: item.id } }" class="rounded-md after:absolute after:inset-0 after:rounded-3xl after:content-[''] focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-offset-2 focus-visible:after:outline-primary">{{ item.title }}</RouterLink>
          </h3>
          <p class="mt-1 line-clamp-2 break-words text-body-sm text-secondary">{{ item.prompt }}</p>
          <p class="mt-auto pt-2 text-label-sm text-secondary">
            {{ studioToolLabel(tools, item) }}<template v-if="studioStyleLabel(tools, item)">, {{ studioStyleLabel(tools, item) }}</template>
            <span class="block"><template v-if="owners.length > 1">{{ item.creator || 'Akun dihapus' }} · </template>{{ item.narration ? `Narasi ${languages[item.narration_language] ?? item.narration_language}, ${voices[item.voice ?? voiceDefault]?.label ?? ''}` : 'Tanpa narasi' }} · {{ dateTime.format(new Date(item.created_at)) }}</span>
          </p>
        </div>

        <div class="relative z-10 flex shrink-0 flex-col items-end justify-between gap-2">
          <TrashButton v-if="item.access === 'owner' && !STUDIO_BUSY.includes(item.video.state)" icon-only :subject="`video ${item.title}`" @click="askDelete(item)" />
          <AdminIcon name="chevron-right" :size="20" class="mt-auto text-secondary transition-transform duration-200 ease-out-strong group-hover:translate-x-0.5" aria-hidden="true" />
        </div>
      </li>
    </ul>
  </section>

  <StudioShareDialog ref="shareAll" />

  <AppModal ref="deleteDialog" variant="delete" size="md" title="Hapus video?" :subtitle="deleting?.title">
    <p class="text-body-sm">Semua versi, preview, video final, cover, bahan, dan caption video ini dihapus permanen dan tidak bisa dikembalikan. Unduh dulu bila masih perlu.</p>
    <p v-if="deleteError" role="alert" class="mt-3 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ deleteError }}</p>
    <template #footer>
      <button type="button" :disabled="deleteBusy" :class="btn" @click="deleteDialog.close()">Batal</button>
      <button type="button" :disabled="deleteBusy" :aria-busy="deleteBusy" :class="`inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:opacity-90 ${press}`" @click="confirmDelete"><AdminIcon name="trash" :size="16" />{{ deleteBusy ? 'Menghapus...' : 'Hapus permanen' }}</button>
    </template>
  </AppModal>
</template>

<style scoped>
/* Sorot kartu hanya di perangkat dengan hover sungguhan; di layar sentuh, tekan memberi umpan balik lewat scale. */
@media (hover: hover) and (pointer: fine) {
  .studio-card:hover { border-color: var(--color-secondary); }
}
</style>
