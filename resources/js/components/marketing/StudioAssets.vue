<script setup>
// Bahan Studio Video (D-168): foto, video, PDF, atau catatan teks yang diunduh laptop editor ke folder kerja. Jenis berkas
// diperiksa server dari isinya; daftar terkunci selama video dibuat karena pekerja mengunduh bahan di awal pekerjaan.
import { computed, ref } from 'vue';
import { openAsset } from '../../composables/useMediaViewer';
import AdminIcon from '../AdminIcon.vue';
import AppModal from '../ui/AppModal.vue';
import TrashButton from '../ui/TrashButton.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

const props = defineProps({
    item: { type: Object, required: true },
    locked: { type: Boolean, default: false },
    // Akun yang hanya boleh melihat video (D-183): tidak bisa menambah atau menghapus bahan, dan diberi tahu alasannya.
    readOnly: { type: Boolean, default: false },
});
const emit = defineEmits(['changed']);
// Dua elemen akar (bagian + dialog): class dari halaman diteruskan ke bagian, bukan ke dialog.
defineOptions({ inheritAttrs: false });

const KIND = { image: ['image', 'Foto'], video: ['video', 'Video'], document: ['document', 'PDF'], text: ['document', 'Teks'], audio: ['video', 'Suara VO'] };
// Dua tombol: daftar jenis campuran (foto + video + PDF + teks) membuat pemilih file Chrome di sebagian HP Android (mis. Samsung)
// tidak terbuka sama sekali. Jenis yang diterima tetap diperiksa server dari isi berkas.
const ACCEPT_MEDIA = 'image/*,video/*';
const ACCEPT_DOC = 'application/pdf,text/plain,.pdf,.txt,.md';
// D-210: suara VO (satu per video) hanya untuk alat Rekaman staf.
const ACCEPT_AUDIO = 'audio/mpeg,audio/wav,audio/x-wav,audio/mp4,audio/x-m4a,.mp3,.wav,.m4a';
const isStaff = computed(() => props.item.video_tool === 'staff');
const hasAudio = computed(() => props.item.assets.some((asset) => asset.kind === 'audio'));
const BUTTONS = computed(() => [
    { accept: ACCEPT_MEDIA, icon: 'photos', text: 'Foto/Video' },
    { accept: ACCEPT_DOC, icon: 'document', text: 'Dokumen' },
    ...(isStaff.value && !hasAudio.value ? [{ accept: ACCEPT_AUDIO, icon: 'video', text: 'Suara VO' }] : []),
]);

const progress = ref(null);
const busyId = ref(null);
const error = ref('');
const full = computed(() => props.item.assets.length >= props.item.max_assets);

const deleteDate = computed(() => (props.item.assets_delete_at ? new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(props.item.assets_delete_at)) : ''));
const size = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

// Unggah satu berkas: dari tombol Foto/Video atau Dokumen, atau dari gambar yang ditempel (Ctrl+V).
function pick(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    upload(file);
}
async function upload(file) {
    if (!file) return;
    error.value = '';
    progress.value = 0;
    const body = new FormData();
    body.append('file', file);
    try {
        const { data } = await api.post(`/admin/studio-videos/${props.item.id}/assets`, body, {
            toast: 'Bahan ditambahkan.',
            onUploadProgress: (e) => { progress.value = e.total ? Math.round((e.loaded / e.total) * 100) : null; },
        });
        emit('changed', data.data.item);
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        progress.value = null;
    }
}

// Tempel tangkapan layar (Ctrl+V) saat bagian Bahan sedang aktif (diklik). Gambar dari clipboard selalu bernama "image.png",
// jadi diberi nama bertanggal; beberapa gambar sekaligus diunggah berurutan.
let pasteCount = 0;
async function paste(event) {
    if (props.locked || props.readOnly || full.value || progress.value !== null) return;
    const images = [...(event.clipboardData?.files ?? [])].filter((file) => ['image/png', 'image/jpeg'].includes(file.type));
    if (!images.length) return;
    event.preventDefault();
    const d = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const stamp = `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}-${pad(d.getHours())}${pad(d.getMinutes())}${pad(d.getSeconds())}`;
    for (const file of images.slice(0, props.item.max_assets - props.item.assets.length)) {
        await upload(new File([file], `tempel-${stamp}-${++pasteCount}.${file.type === 'image/png' ? 'png' : 'jpg'}`, { type: file.type }));
        if (error.value) break;
    }
}

// Hapus permanen lewat dialog konfirmasi (video besar mahal diunggah ulang).
const dialog = ref(null);
const removing = ref(null);
function askRemove(asset) {
    removing.value = asset;
    error.value = '';
    dialog.value.showModal();
}
async function remove() {
    const asset = removing.value;
    busyId.value = asset.id;
    try {
        const { data } = await api.delete(asset.url.replace('/api/v1', ''), { toast: 'Bahan dihapus.' });
        dialog.value.close();
        emit('changed', data.data.item);
    } catch (e) {
        error.value = apiError(e).message;
        dialog.value.close();
    } finally {
        busyId.value = null;
    }
}
</script>

<template>
  <section v-bind="$attrs" class="mt-4 rounded-3xl border border-border bg-accent-tint-12 p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" :tabindex="locked || readOnly ? undefined : 0" :aria-labelledby="`bahan-${item.id}`" @paste="paste">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h4 :id="`bahan-${item.id}`" class="flex items-center gap-2 text-label-md"><AdminIcon name="photos" :size="18" />Bahan <span class="text-body-sm text-secondary">({{ item.assets.length }}/{{ item.max_assets }})</span></h4>
      <div v-if="!locked && !readOnly && !full" class="flex flex-wrap gap-2">
        <label
          v-for="btn in BUTTONS"
          :key="btn.text"
          class="inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-full border border-secondary bg-surface px-4 text-label-md hover:bg-accent-tint-15 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
          :class="{ 'pointer-events-none opacity-60': progress !== null }"
        >
          <AdminIcon :name="btn.icon" :size="16" />{{ progress !== null ? `Mengunggah${progress ? ` ${progress}%` : '...'}` : btn.text }}
          <input type="file" class="sr-only" :accept="btn.accept" :disabled="progress !== null" :aria-label="`Tambah bahan: ${btn.text}`" @change="pick" />
        </label>
      </div>
    </div>
    <p class="mt-1 text-body-sm text-secondary">
      Foto JPG/PNG (maks 10 MB), video MP4/MOV/WebM (maks 50 MB), PDF (maks 20 MB), atau catatan TXT. Tangkapan layar bisa ditempel langsung: klik bagian ini lalu tekan Ctrl+V. Laptop editor memakainya sebagai visual atau sumber fakta.
      <template v-if="isStaff"> Rekaman staf: unggah klip dan foto tim (minimal satu) dan satu suara VO MP3/WAV/M4A (maks 20 MB). Tanpa suara VO, narasi dibacakan suara AI.</template>
      <template v-if="locked && !readOnly"> Bahan terkunci selama video dibuat.</template>
    </p>
    <p v-if="readOnly" class="mt-2 rounded-2xl bg-info-surface px-4 py-3 text-body-sm text-info">Anda hanya bisa melihat video ini, jadi tidak bisa menambah atau menghapus bahan. Minta pembuat video atau Super Admin memberi akses ubah.</p>
    <p v-if="item.assets_delete_at" class="mt-2 rounded-2xl bg-warning-surface px-4 py-3 text-body-sm text-warning">Video final sudah jadi. Bahan dihapus otomatis dari server pada {{ deleteDate }} (7 hari setelah final). Unduh dulu bila masih perlu.</p>
    <p v-if="error" role="alert" class="mt-2 rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>
    <ul v-if="item.assets.length" class="mt-3 space-y-2">
      <li v-for="asset in item.assets" :key="asset.id" class="flex min-w-0 flex-wrap items-center gap-3 rounded-2xl bg-surface p-2 pr-3">
        <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-accent-tint-15" aria-hidden="true"><AdminIcon :name="KIND[asset.kind]?.[0] ?? 'document'" :size="20" /></span>
        <a :href="asset.url" target="_blank" rel="noopener" @click="openAsset(asset, $event)" class="flex min-h-11 min-w-0 flex-1 flex-col justify-center rounded-lg focus-visible:outline-2 focus-visible:outline-primary">
          <span class="block truncate text-label-md underline-offset-2 hover:underline">{{ asset.name }}</span>
          <span class="block text-body-sm text-secondary">{{ KIND[asset.kind]?.[1] ?? asset.kind }} · {{ size(asset.size) }}</span>
        </a>
        <TrashButton v-if="!locked && !readOnly" icon-only :subject="`bahan ${asset.name}`" :class="{ 'pointer-events-none opacity-60': busyId === asset.id }" @click="askRemove(asset)" />
        <audio v-if="asset.kind === 'audio'" :src="asset.url" controls preload="none" class="h-10 w-full basis-full" :aria-label="`Putar suara VO ${asset.name}`"></audio>
      </li>
    </ul>
    <p v-else class="mt-3 text-body-sm text-secondary">Belum ada bahan. Tanpa bahan, laptop editor menyusun visual dan fakta dari prompt.</p>
  </section>

  <AppModal ref="dialog" variant="delete" size="md" title="Hapus bahan?" :subtitle="removing?.name">
    <p class="text-body-sm">Berkas ini dihapus permanen dari dashboard. Versi video yang sudah jadi tidak berubah.</p>
    <template #footer>
      <button type="button" :disabled="busyId !== null" class="inline-flex min-h-11 items-center justify-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15" @click="dialog.close()">Batal</button>
      <button type="button" :disabled="busyId !== null" :aria-busy="busyId !== null" class="inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:opacity-90 disabled:opacity-60" @click="remove"><AdminIcon name="trash" :size="16" />{{ busyId ? 'Menghapus...' : 'Hapus permanen' }}</button>
    </template>
  </AppModal>
</template>
