<script setup>
import { openMedia } from '../composables/useMediaViewer';
import AdminIcon from './AdminIcon.vue';

// Foto dan video bukti pelanggan di rincian refund dan retur: ditekan, terbuka besar di modal (pola foto bukti kurir, D-234).
const props = defineProps({
    files: { type: Array, required: true },
    // Diisi: tiap video punya tautan unduh dengan awalan nama ini. Kosong untuk Gudang, yang diminta tidak mengunduh bukti.
    downloadName: { type: String, default: '' },
});

const open = (index, opener) => openMedia(props.files.map((item, i) => ({
    url: item.url,
    label: `${item.video ? 'Video' : 'Foto'} bukti ${i + 1}`,
    video: item.video,
    hint: item.video && props.downloadName ? 'Tutup jendela ini, lalu pakai tautan Unduh video.' : '',
})), index, opener);
</script>

<template>
  <div>
    <ul class="grid gap-3 sm:grid-cols-2">
      <li v-for="(item, i) in files" :key="item.url" class="min-w-0">
        <button type="button" aria-haspopup="dialog" :aria-label="item.video ? `Putar video bukti ${i + 1}` : `Perbesar foto bukti ${i + 1}`" class="relative block w-full overflow-hidden rounded-2xl border border-border focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" :class="item.video ? 'cursor-pointer bg-black' : 'cursor-zoom-in'" @click="open(i, $event.currentTarget)">
          <template v-if="item.video">
            <!-- #t=0.1: Safari iPhone baru menampilkan gambar pertama video bila diberi waktu mulai. -->
            <video :src="`${item.url}#t=0.1`" preload="metadata" muted playsinline tabindex="-1" aria-hidden="true" class="pointer-events-none aspect-video w-full object-contain"></video>
            <span class="absolute inset-0 m-auto grid size-12 place-items-center rounded-full bg-accent text-primary shadow-float"><AdminIcon name="play" :size="22" /></span>
          </template>
          <img v-else :src="item.url" alt="" loading="lazy" class="aspect-video w-full object-cover">
        </button>
        <a v-if="item.video && downloadName" :href="item.url" :download="`${downloadName}-bukti-${i + 1}`" class="inline-flex min-h-10 items-center text-label-md underline underline-offset-4">Unduh video {{ i + 1 }} (bila tidak bisa diputar)</a>
      </li>
    </ul>
  </div>
</template>
