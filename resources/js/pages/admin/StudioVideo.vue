<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import { STUDIO_BUSY, STUDIO_STATE, studioStyleLabel, studioStylePreview, studioToolLabel } from '../../components/marketing/studioVideo';
import AppModal from '../../components/ui/AppModal.vue';
import CtaButton from '../../components/ui/CtaButton.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import TrashButton from '../../components/ui/TrashButton.vue';
import StudioShareDialog from '../../components/marketing/StudioShareDialog.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { useAuthStore } from '../../stores/auth';

// Studio Video (D-167): Pemilik dan Super Admin membuat video bebas dari prompt, tidak harus tentang Tuffero. Halaman ini: formulir
// "Video baru" di atas, daftar video di bawah. Produksi (preview, revisi, bahan, final, caption) ada di halaman detail tiap video.
// Izin (`studio.manage` + MFA) dijaga server; halaman ini hanya tampilan.
const TOOL_ICONS = { lemo: 'layers', kit3d: 'box', veo: 'sparkles' };
const NARRATION_OPTIONS = [{ value: 'yes', label: 'Dengan narasi', fa: 'microphone' }, { value: 'no', label: 'Tanpa narasi', fa: 'microphone-slash' }];
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-60';
const btn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;

const route = useRoute();
// D-183: hanya video milik sendiri + yang dibagikan (Super Admin melihat semua). Filter per akun dan urutan dikirim ke server.
const canCreate = ref(false);
const owners = ref([]);
const ownerFilter = ref('');
const sort = ref('newest');
const shareAll = ref(null);
const ACCESS = { edit: 'Edit', view: 'Lihat' };
const router = useRouter();
const auth = useAuthStore();
// D-188: ruang kerja Tuffero dan Alur Kisah Cerita (?ruang=akc dari menu AKC). Video AKC tidak dibagikan.
const workspaces = ref({ tuffero: 'Tuffero', akc: 'Alur Kisah Cerita' });
const createWorkspaces = ref([]);
const workspaceFilter = ref(['akc', 'tuffero'].includes(route.query.ruang) ? route.query.ruang : '');
const seesBoth = computed(() => auth.can('akc.view') && (auth.can('studio.manage') || auth.can('studio.shared')));
const canShareAll = computed(() => createWorkspaces.value.includes('tuffero'));
const WORKSPACE_OPTIONS = computed(() => createWorkspaces.value.map((value) => ({ value, label: workspaces.value[value] ?? value })));

const tools = ref({});
const languages = ref({});
const voices = ref({});
const voiceDefault = ref('velora');
const platforms = ref({ instagram: 'Instagram', tiktok: 'TikTok' });
const promptMax = ref(3000);
const items = ref([]);
const loading = ref(true);
const loadError = ref('');

const blank = () => ({ title: '', prompt: '', video_tool: 'lemo', video_style: '', narration: 'yes', narration_language: 'id', voice: '', platform: 'instagram', workspace: '' });
const form = reactive(blank());
const formEl = ref(null);
const editingId = ref(null);
const saving = ref(false);
const error = ref('');
const fieldErrors = ref({});

const TOOL_OPTIONS = computed(() => Object.entries(tools.value).map(([value, tool]) => ({ value, label: tool.label, hint: tool.hint, icon: TOOL_ICONS[value] ?? 'video' })));
// Suara narasi (D-177): ElevenLabs dan Google, cewek dan cowok. Memilih Google di sini = izin memakainya.
const VOICE_OPTIONS = computed(() => Object.entries(voices.value).map(([value, v]) => ({ value, label: `${v.label}, ${v.gender.toLowerCase()}`, hint: `${v.provider}. ${v.hint}`, fa: v.gender === 'Cowok' ? 'mars' : 'venus' })));
const PLATFORM_OPTIONS = computed(() => Object.entries(platforms.value).map(([value, label]) => ({ value, label })));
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
        const { data } = await api.get('/admin/studio-videos', { params: { owner: ownerFilter.value || undefined, sort: sort.value, workspace: workspaceFilter.value || undefined } });
        tools.value = data.data.tools;
        languages.value = data.data.languages;
        voices.value = data.data.voices ?? {};
        voiceDefault.value = data.data.voice_default ?? 'velora';
        if (!form.voice) form.voice = voiceDefault.value;
        platforms.value = data.data.platforms;
        promptMax.value = data.data.prompt_max;
        items.value = data.data.items;
        canCreate.value = Boolean(data.data.can_create);
        createWorkspaces.value = data.data.create_workspaces ?? [];
        workspaces.value = data.data.workspaces ?? workspaces.value;
        if (!createWorkspaces.value.includes(form.workspace)) form.workspace = createWorkspaces.value.includes(workspaceFilter.value) ? workspaceFilter.value : (createWorkspaces.value[0] ?? '');
        owners.value = data.data.owners ?? [];
        loadError.value = '';
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

function reset() {
    Object.assign(form, blank(), { voice: voiceDefault.value, workspace: createWorkspaces.value.includes(workspaceFilter.value) ? workspaceFilter.value : (createWorkspaces.value[0] ?? '') });
    editingId.value = null;
    error.value = '';
    fieldErrors.value = {};
    if (route.query.ubah) router.replace({ query: {} });
}

function edit(item) {
    Object.assign(form, {
        title: item.title, prompt: item.prompt, video_tool: item.video_tool, video_style: item.video_style ?? '',
        narration: item.narration ? 'yes' : 'no', narration_language: item.narration_language, voice: item.voice ?? voiceDefault.value, platform: item.platform, workspace: item.workspace,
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
    const body = { ...form, workspace: form.workspace || null, narration, narration_language: narration ? form.narration_language : null, voice: narration ? form.voice || null : null, video_style: hasStyles.value ? form.video_style || null : null };
    try {
        const { data } = editingId.value
            ? await api.patch(`/admin/studio-videos/${editingId.value}`, body, { toast: 'Isian video disimpan.' })
            : await api.post('/admin/studio-videos', body, { toast: 'Video disimpan. Tambahkan bahan bila perlu, lalu tekan "Buat video".' });
        router.push({ name: 'AdminStudioVideoDetail', params: { id: data.data.item.id } });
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

// Menu "Studio Video" dan "Studio Video AKC" membuka rute yang sama; ganti filter bila ?ruang berubah.
watch(() => route.query.ruang, (ruang) => {
    const next = ['akc', 'tuffero'].includes(ruang) ? ruang : '';
    if (next === workspaceFilter.value) return;
    workspaceFilter.value = next;
    if (!editingId.value) reset();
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
  <PageHeader title="Studio Video" description="Buat video apa saja dari prompt, tidak harus tentang Tuffero. Laptop editor membuatnya; Anda meninjau preview, merevisi lewat prompt, lalu menyetujui. Hasil final dan caption bisa diunduh; posting tetap manual." />

  <form v-if="canCreate || editingId" ref="formEl" class="mt-space-lg scroll-mt-28 rounded-3xl border bg-surface p-space-md shadow-card" :class="editingId ? 'border-primary' : 'border-border'" @submit.prevent="save">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="flex items-center gap-2 font-heading text-headline-sm"><span class="grid size-10 place-items-center rounded-full bg-primary text-surface" aria-hidden="true"><AdminIcon :name="editingId ? 'edit' : 'plus'" :size="20" /></span>{{ editingId ? 'Ubah isian video' : 'Video baru' }}</h2>
      <p v-if="editingId" class="text-body-sm text-secondary">Mengubah "{{ form.title }}"</p>
    </div>
    <p v-if="error" role="alert" class="mt-space-sm rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

    <!-- Desktop: isi video di kiri, pengaturan produksi di kanan. HP dan tablet: satu kolom. -->
    <div class="mt-space-md grid gap-space-md lg:grid-cols-[minmax(0,7fr)_minmax(0,5fr)] lg:gap-space-lg">
      <div class="min-w-0 space-y-space-md">
        <fieldset v-if="!editingId && WORKSPACE_OPTIONS.length > 1" class="space-y-2">
          <legend class="text-label-md">Ruang kerja</legend>
          <SegmentedControl v-model="form.workspace" label="Ruang kerja" :options="WORKSPACE_OPTIONS" />
          <span class="block text-body-sm text-secondary">{{ form.workspace === 'akc' ? 'Terlihat oleh tim Alur Kisah Cerita, Pemilik, dan Super Admin. Tidak dibagikan.' : 'Terlihat oleh Anda, Super Admin, dan akun yang Anda bagikan.' }}</span>
        </fieldset>
        <p v-else-if="!editingId && form.workspace === 'akc'" class="flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Video ini masuk ruang Alur Kisah Cerita dan terlihat oleh tim AKC, Pemilik, dan Super Admin.</p>
        <label class="block text-label-md">
          Judul
          <input v-model="form.title" type="text" required maxlength="150" placeholder="Contoh: Cara kerja roket" :class="field">
          <span v-if="fieldErrors.title" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.title[0] }}</span>
        </label>
        <label class="block text-label-md">
          Prompt
          <textarea v-model="form.prompt" rows="9" required :maxlength="promptMax" placeholder="Jelaskan isi video: topik, alur, suasana, warna, dan pesan akhirnya. Contoh: Jelaskan cara kerja roket untuk anak SD dalam 30 detik, warna cerah, akhiri dengan fakta lucu." :class="`${field} resize-y`"></textarea>
          <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ promptLeft }} karakter tersisa</span>
          <span v-if="fieldErrors.prompt" class="block text-body-sm font-normal text-error">{{ fieldErrors.prompt[0] }}</span>
        </label>
        <figure v-if="hasStyles && form.video_style" aria-live="polite">
          <figcaption class="text-label-md">Contoh gaya {{ styles[form.video_style] }}</figcaption>
          <img v-if="stylePreview" :key="stylePreview" :src="stylePreview" width="864" height="384" loading="lazy" decoding="async" :alt="`Empat adegan contoh video bergaya ${styles[form.video_style]}`" class="mt-2 h-auto w-full rounded-2xl border border-border bg-background">
          <p v-else class="mt-2 flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Contoh untuk gaya ini belum ada.</p>
          <p class="mt-1 text-body-sm text-secondary">Contoh hanya memperlihatkan teknik animasi. Video Anda mengikuti isi, warna, dan font dari prompt.</p>
        </figure>
      </div>

      <div class="min-w-0 space-y-space-md">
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
        <p v-if="form.video_tool === 'veo'" class="flex items-start gap-2 rounded-2xl bg-background/70 p-3 text-body-sm text-secondary"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Klip Veo dibuat manual di Google Flow. Laptop editor akan menyiapkan prompt per adegan dan bertanya di sini.</p>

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

        <fieldset v-if="form.narration === 'yes' && VOICE_OPTIONS.length" class="space-y-2">
          <legend class="text-label-md">Suara narasi</legend>
          <SegmentedControl v-model="form.voice" variant="card" label="Suara narasi" :options="VOICE_OPTIONS" />
          <span v-if="fieldErrors.voice" class="block text-body-sm text-error">{{ fieldErrors.voice[0] }}</span>
        </fieldset>

        <fieldset class="space-y-2">
          <legend class="text-label-md">Platform caption</legend>
          <SegmentedControl v-model="form.platform" label="Platform caption" :options="PLATFORM_OPTIONS" />
        </fieldset>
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
        <p class="text-body-sm tabular-nums text-secondary">{{ items.length }} video{{ canCreate || auth.can('akc.view') ? '' : ', dibagikan ke Anda' }}</p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <label v-if="seesBoth" class="block min-w-0 text-label-sm text-secondary">
          Ruang
          <select v-model="workspaceFilter" class="mt-1 block min-h-11 rounded-full border border-secondary bg-surface px-4 text-label-md text-primary focus:outline-2 focus:outline-primary" @change="router.replace({ query: workspaceFilter ? { ruang: workspaceFilter } : {} }); load()">
            <option value="">Semua ruang</option>
            <option v-for="(label, key) in workspaces" :key="key" :value="key">{{ label }}</option>
          </select>
        </label>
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

    <ul v-if="loading" class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3" aria-busy="true" aria-label="Memuat video">
      <li v-for="n in 3" :key="n" class="flex gap-4 rounded-3xl border border-border bg-surface p-3">
        <div class="aspect-[9/16] w-20 shrink-0 animate-pulse rounded-2xl bg-accent-tint-12 motion-reduce:animate-none sm:w-24"></div>
        <div class="flex-1 space-y-2 py-1"><div class="h-5 w-2/3 animate-pulse rounded-full bg-accent-tint-12 motion-reduce:animate-none"></div><div class="h-4 w-full animate-pulse rounded-full bg-accent-tint-12 motion-reduce:animate-none"></div></div>
      </li>
    </ul>
    <p v-else-if="!items.length && !loadError" class="rounded-3xl border border-dashed border-border p-space-md text-center text-body-sm text-secondary">{{ canCreate ? 'Belum ada video. Isi formulir di atas untuk membuat yang pertama.' : 'Belum ada video yang dibagikan ke Anda.' }}</p>

    <ul v-else class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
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
            <span v-if="item.workspace === 'akc'" class="w-fit rounded-full bg-[#0F766E] px-2.5 py-0.5 text-label-sm text-surface">AKC</span>
            <span v-if="item.workspace !== 'akc' && item.access && item.access !== 'owner'" class="w-fit rounded-full bg-info-surface px-2.5 py-0.5 text-label-sm text-info">Dibagikan · {{ ACCESS[item.access] }}</span>
          </span>
          <h3 class="mt-1.5 break-words font-heading text-headline-sm leading-tight">
            <!-- Seluruh kartu bisa diklik lewat tautan judul; tombol hapus berada di atas lapisan tautan. -->
            <RouterLink :to="{ name: 'AdminStudioVideoDetail', params: { id: item.id } }" class="rounded-md after:absolute after:inset-0 after:rounded-3xl after:content-[''] focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-offset-2 focus-visible:after:outline-primary">{{ item.title }}</RouterLink>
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
