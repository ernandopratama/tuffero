<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import StudioAssets from '../../components/marketing/StudioAssets.vue';
import VideoProductionPanel from '../../components/marketing/VideoProductionPanel.vue';
import StudioShareDialog from '../../components/marketing/StudioShareDialog.vue';
import StudioPreviewLinks from '../../components/marketing/StudioPreviewLinks.vue';
import { STUDIO_BUSY, STUDIO_STATE, studioDetailRoute, studioListRoute, studioStyleLabel, studioToolLabel } from '../../components/marketing/studioVideo';
import AppModal from '../../components/ui/AppModal.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { SUASANA } from '../../utils/storyboardAudio';

// Detail satu Studio Video (D-167): produksi (preview, revisi dengan lampiran acuan, setujui, final, caption, unduh) di kolom
// utama; prompt, bahan, dan info di samping. Alamatnya sendiri supaya bisa dibuka langsung dan tombol Kembali di HP berfungsi.
const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const btn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary bg-surface px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const card = 'rounded-3xl border border-border bg-surface p-space-md shadow-card';
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const route = useRoute();
const router = useRouter();
// Daftar tujuan tombol kembali: ruang AKC atau Tuffero, mengikuti rute yang sedang dibuka.
const listRoute = computed(() => (route.name === 'AdminStudioVideoAkcDetail' ? 'AdminStudioVideoAkc' : 'AdminStudioVideo'));
const item = ref(null);
// Link preview publik dan komentarnya (5 Des 2026).
const links = ref(null);
const panel = ref(null);
const tools = ref({});
const languages = ref({});
const platforms = ref({});
const brands = ref({});
const voices = ref({});
const voiceDefault = ref('velora');
const loading = ref(true);
const loadError = ref('');
const notFound = ref(false);

const busy = computed(() => (item.value ? STUDIO_BUSY.includes(item.value.video.state) : false));
// D-183: level akses akun ini untuk video ini (owner, edit, view). Mode lihat menyembunyikan semua aksi ubah.
const access = computed(() => item.value?.access ?? 'view');
const canEdit = computed(() => access.value !== 'view');
const editable = computed(() => (item.value ? canEdit.value && ['idle', 'failed'].includes(item.value.video.state) : false));
const shareDialog = ref(null);
const promptOpen = ref(false);

async function load() {
    try {
        const { data } = await api.get(`/admin/studio-videos/${route.params.id}`);
        item.value = data.data.item;
        links.value = data.data.links ?? null;
        // Tautan lama atau notifikasi: video dibuka di halaman ruangnya sendiri supaya menu yang aktif sesuai.
        if (route.name !== studioDetailRoute(item.value.workspace)) router.replace({ name: studioDetailRoute(item.value.workspace), params: route.params, query: route.query });
        tools.value = data.data.tools;
        languages.value = data.data.languages;
        platforms.value = data.data.platforms;
        brands.value = data.data.brands ?? {};
        voices.value = data.data.voices ?? {};
        voiceDefault.value = data.data.voice_default ?? 'velora';
        loadError.value = '';
        notFound.value = false;
    } catch (e) {
        if (e.response?.status === 404) notFound.value = true;
        else loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
watch(() => route.params.id, (id) => {
    if (!id) return;
    loading.value = true;
    item.value = null;
    load();
}, { immediate: true });

// Bahan berubah dari bagian Bahan: pakai data terbaru dari server tanpa memuat ulang semuanya.
const replace = (updated) => { item.value = updated; };

// "Jadikan revisi": gambar komentar sudah masuk Bahan di server; teksnya diisikan ke kotak revisi untuk ditinjau sebelum dikirim.
function useComment({ item: updated, links: fresh, text }) {
    item.value = updated;
    links.value = fresh;
    panel.value?.prefill(text);
}

const deleteDialog = ref(null);
const deleteBusy = ref(false);
const deleteError = ref('');
async function confirmDelete() {
    deleteBusy.value = true;
    deleteError.value = '';
    try {
        await api.delete(`/admin/studio-videos/${item.value.id}`, { toast: 'Video dihapus.' });
        deleteDialog.value.close();
        router.replace({ name: studioListRoute(item.value.workspace) });
    } catch (e) {
        deleteError.value = apiError(e).message;
    } finally {
        deleteBusy.value = false;
    }
}
</script>

<template>
  <RouterLink :to="{ name: listRoute }" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full border border-border bg-surface px-4 text-label-md hover:bg-accent-tint-15 ${press}`">
    <AdminIcon name="chevron-left" :size="16" />Kembali ke {{ listRoute === 'AdminStudioVideoAkc' ? 'Studio Video AKC' : 'Studio Video' }}
  </RouterLink>

  <!-- Memuat: kerangka seukuran isi supaya halaman tidak melompat -->
  <div v-if="loading" class="mt-space-lg space-y-space-md" aria-busy="true" aria-label="Memuat video">
    <div class="h-14 w-2/3 animate-pulse rounded-2xl bg-accent-tint-12 motion-reduce:animate-none"></div>
    <div class="grid gap-space-lg lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
      <div class="h-96 animate-pulse rounded-3xl bg-accent-tint-12 motion-reduce:animate-none"></div>
      <div class="h-64 animate-pulse rounded-3xl bg-accent-tint-12 motion-reduce:animate-none"></div>
    </div>
  </div>

  <div v-else-if="notFound" class="mt-space-lg rounded-3xl border border-dashed border-border p-space-lg text-center">
    <p class="font-heading text-headline-sm">Video tidak ditemukan</p>
    <p class="mt-1 text-body-sm text-secondary">Mungkin sudah dihapus. Buka daftar Studio Video untuk melihat video yang ada.</p>
  </div>

  <p v-else-if="loadError" role="alert" class="mt-space-lg flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">
    {{ loadError }}<button type="button" :class="`${btn} border-on-error-surface`" @click="loading = true; load()">Coba lagi</button>
  </p>

  <template v-else-if="item">
    <div class="mt-space-md flex flex-wrap items-start justify-between gap-space-md">
      <PageHeader :title="item.title" icon="video" :group="listRoute === 'AdminStudioVideoAkc' ? 'Studio Video AKC' : 'Studio Video'">
        <span class="inline-flex flex-wrap items-center gap-x-2 gap-y-1">
          <span class="rounded-full px-2.5 py-0.5 text-label-sm" :class="STUDIO_STATE[item.video.state]?.[1]">{{ STUDIO_STATE[item.video.state]?.[0] ?? item.video.state }}</span>
          <span>{{ item.creator || 'Akun dihapus' }}, {{ dateTime.format(new Date(item.created_at)) }}</span>
        </span>
      </PageHeader>
      <div class="flex flex-wrap gap-2">
        <RouterLink v-if="editable" :to="{ name: listRoute, query: { ubah: item.id } }" :class="btn"><AdminIcon name="edit" :size="16" />Ubah isian</RouterLink>
        <button v-if="access === 'owner' && item.workspace !== 'akc'" type="button" :class="btn" @click="shareDialog.open()"><AdminIcon name="users" :size="16" />Bagikan</button>
        <button v-if="access === 'owner' && !busy" type="button" :class="`${btn} text-error`" @click="deleteError = ''; deleteDialog.showModal()"><AdminIcon name="trash" :size="16" />Hapus</button>
      </div>
    </div>

    <!-- D-210: video brand adalah video tim; render final menunggu Pemilik, Admin Toko, atau Super Admin. -->
    <p v-if="item.needs_approval && access !== 'owner'" class="mt-space-md flex items-start gap-2 rounded-2xl bg-info-surface px-4 py-3 text-body-sm text-info"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Video brand {{ brands[item.brand] ?? item.brand }} dari {{ item.creator || 'akun lain' }}. Anda bisa merevisi dan menambah bahan{{ item.can_approve ? ', serta menyetujui render final' : '; render final disetujui Pemilik, Admin Toko, atau Super Admin' }}.</p>
    <p v-else-if="access !== 'owner'" class="mt-space-md flex items-start gap-2 rounded-2xl bg-info-surface px-4 py-3 text-body-sm text-info"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />{{ item.workspace === 'akc' ? `Video Alur Kisah Cerita dari ${item.creator || 'akun lain'}. Hak` : `Dibagikan oleh ${item.creator || 'akun lain'} dengan hak` }} {{ access === 'edit' ? 'Edit: Anda bisa merevisi, menambah bahan, dan menyetujui, tapi tidak menghapus atau membagikan.' : 'Lihat: Anda bisa menonton preview, mengunduh hasil, dan menyalin caption.' }}</p>

    <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
      <!-- Produksi: preview, revisi + lampiran acuan, setujui, final, caption -->
      <div class="min-w-0">
        <VideoProductionPanel
          ref="panel"
          :draft="item"
          :tools="tools"
          :can-manage="canEdit"
          :can-approve="item.can_approve"
          :can-approve-storyboard="item.can_approve_storyboard"
          :creator="item.creator"
          :ready="true"
          :api-base="`/admin/studio-videos/${item.id}/video`"
          :file-name="`studio-${item.id}`"
          :attach-url="`/admin/studio-videos/${item.id}/assets`"
          :attach-slots="item.max_assets - item.assets.length"
          idle-text="Laptop editor membuat video dari prompt dengan alat di atas. Tambahkan bahan acuan di samping bila perlu, lalu tekan Buat video. Preview setengah resolusi muncul di sini untuk ditinjau."
          class="!mt-0"
          @changed="load"
        />
      </div>

      <aside class="min-w-0 space-y-space-md lg:sticky lg:top-28">
        <section :class="card" aria-labelledby="studio-prompt">
          <h2 id="studio-prompt" class="flex items-center gap-2 text-label-md"><AdminIcon name="document" :size="18" />Prompt</h2>
          <p class="mt-2 whitespace-pre-line break-words text-body-sm" :class="promptOpen ? '' : 'line-clamp-6'">{{ item.prompt }}</p>
          <button v-if="item.prompt.length > 280" type="button" :class="`${btn} mt-2 min-h-10 border-border`" :aria-expanded="promptOpen" @click="promptOpen = !promptOpen">
            <AdminIcon name="chevron-down" :size="16" :class="['transition-transform duration-200 ease-out-strong', promptOpen ? 'rotate-180' : '']" />{{ promptOpen ? 'Ringkas' : 'Baca semua' }}
          </button>
          <dl class="mt-space-sm grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 border-t border-border pt-space-sm text-body-sm">
            <dt class="text-secondary">Alat</dt><dd>{{ studioToolLabel(tools, item) }}<template v-if="studioStyleLabel(tools, item)">, {{ studioStyleLabel(tools, item) }}</template></dd>
            <dt class="text-secondary">Narasi</dt><dd>{{ item.narration ? languages[item.narration_language] ?? item.narration_language : 'Tanpa narasi' }}</dd>
            <template v-if="item.narration"><dt class="text-secondary">Suara</dt><dd>{{ voices[item.voice ?? voiceDefault]?.label }}, {{ voices[item.voice ?? voiceDefault]?.gender.toLowerCase() }} ({{ voices[item.voice ?? voiceDefault]?.provider }})</dd></template>
            <dt class="text-secondary">Caption</dt><dd>{{ platforms[item.platform] ?? item.platform }}</dd>
            <template v-if="item.brand"><dt class="text-secondary">Brand</dt><dd>{{ brands[item.brand] ?? item.brand }}</dd></template>
            <dt class="text-secondary">Format</dt><dd>{{ item.aspect_ratio }}</dd>
            <template v-if="item.suasana"><dt class="text-secondary">Suasana</dt><dd>{{ SUASANA[item.suasana] ?? item.suasana }}</dd></template>
            <template v-if="item.musik_mulai != null"><dt class="text-secondary">Lagu mulai</dt><dd>detik {{ item.musik_mulai }}</dd></template>
            <template v-if="item.source_draft?.id"><dt class="text-secondary">Dari draf</dt><dd><RouterLink :to="{ name: 'AdminMarketingDrafts', query: { draf: item.source_draft.id } }" class="underline underline-offset-2">#{{ item.source_draft.number }}</RouterLink></dd></template>
            <template v-if="item.workspace === 'akc'"><dt class="text-secondary">Logo MLT</dt><dd>{{ item.mlt_logo ? 'Tampil di pojok kiri atas' : 'Tidak ditampilkan' }}</dd></template>
          </dl>
          <details v-if="item.narration && item.narration_text" class="mt-space-sm border-t border-border pt-space-sm text-body-sm">
            <summary class="cursor-pointer text-label-md">Teks narasi</summary>
            <p class="mt-2 whitespace-pre-line break-words">{{ item.narration_text }}</p>
          </details>
        </section>

        <StudioPreviewLinks v-if="links" v-model:links="links" :studio-id="item.id" :can-revise="!!panel?.canRevise" @use="useComment" />

        <StudioAssets :item="item" :locked="busy" :read-only="!canEdit" class="!mt-0 !bg-surface shadow-card" @changed="replace" />
      </aside>
    </div>
  </template>

  <StudioShareDialog v-if="item" ref="shareDialog" :studio-id="item.id" :title="item.title" />

  <AppModal ref="deleteDialog" variant="delete" size="md" title="Hapus video?" :subtitle="item?.title">
    <p class="text-body-sm">Semua versi, preview, video final, cover, bahan, dan caption video ini dihapus permanen dan tidak bisa dikembalikan. Unduh dulu bila masih perlu.</p>
    <p v-if="deleteError" role="alert" class="mt-3 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ deleteError }}</p>
    <template #footer>
      <button type="button" :disabled="deleteBusy" :class="btn" @click="deleteDialog.close()">Batal</button>
      <button type="button" :disabled="deleteBusy" :aria-busy="deleteBusy" :class="`inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:opacity-90 ${press}`" @click="confirmDelete"><AdminIcon name="trash" :size="16" />{{ deleteBusy ? 'Menghapus...' : 'Hapus permanen' }}</button>
    </template>
  </AppModal>
</template>
