<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { mediaRequest } from '../composables/useMediaViewer';
import AdminIcon from './AdminIcon.vue';
import AppModal from './ui/AppModal.vue';

// Penampil foto dan video area admin. Dibuka lewat v-zoom atau openMedia() (composables/useMediaViewer).
const modal = ref(null);
const player = ref(null);
const index = ref(null);
const failed = ref(false);
const files = computed(() => mediaRequest.value?.files ?? []);
// Kosong saat modal tertutup: elemen videonya dilepas dari halaman, jadi berhenti diputar.
const file = computed(() => files.value[index.value] ?? null);

const show = (i) => {
    failed.value = false;
    index.value = i;
};
const step = (by) => show((index.value + by + files.value.length) % files.value.length);
watch(mediaRequest, (request) => {
    show(request.index);
    modal.value.showModal();
}, { flush: 'post' });

// Event `close` bisa datang terlambat; `beforetoggle` langsung, jadi suara video berhenti saat itu juga.
const toggling = (event) => { if (event.newState === 'closed') player.value?.pause(); };
const closed = () => {
    // Sudah dibuka lagi sebelum event `close` yang lama datang.
    if (modal.value?.$el.open) return;
    index.value = null;
    // Safari tidak memfokuskan tombol yang diklik, jadi fokus dikembalikan sendiri.
    nextTick(() => {
        const opener = mediaRequest.value?.opener;
        // Modal menutup popover di bawahnya (mis. daftar produk pesanan): dibuka lagi supaya kembali ke tempat semula.
        const popover = opener?.closest('[popover]');
        if (popover && !popover.matches(':popover-open')) popover.showPopover();
        opener?.focus();
    });
};

const navBtn = 'inline-flex min-h-11 items-center gap-1.5 rounded-full border border-border bg-surface px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]';
</script>

<template>
  <AppModal ref="modal" size="4xl" :icon="file?.video ? 'video' : ''" :title="file?.label || 'Gambar'" @beforetoggle="toggling" @close="closed">
    <template v-if="file">
      <div v-if="failed" role="alert" class="rounded-2xl bg-error-surface p-4 text-body-sm text-on-error-surface">
        {{ file.label }} tidak bisa ditampilkan di browser ini. {{ file.hint }}
        <a v-if="file.link" :href="file.url" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center underline underline-offset-4">Buka di tab baru</a>
      </div>
      <video v-else-if="file.video" ref="player" :key="file.url" :src="file.url" controls autoplay playsinline class="mx-auto max-h-[65dvh] w-full rounded-xl bg-black" :aria-label="file.label" @error="failed = true"></video>
      <img v-else :key="file.url" :src="file.url" :alt="file.label" class="mx-auto max-h-[65dvh] max-w-full rounded-xl object-contain" @error="failed = true">
    </template>
    <template v-if="files.length > 1" #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <button type="button" :class="navBtn" aria-label="Berkas sebelumnya" @click="step(-1)"><AdminIcon name="chevron-left" :size="16" /><span class="max-sm:hidden">Sebelumnya</span></button>
        <span aria-live="polite" class="text-body-sm tabular-nums text-secondary">{{ (index ?? 0) + 1 }} dari {{ files.length }}</span>
        <button type="button" :class="navBtn" aria-label="Berkas berikutnya" @click="step(1)"><span class="max-sm:hidden">Berikutnya</span><AdminIcon name="chevron-right" :size="16" /></button>
      </div>
    </template>
  </AppModal>
</template>
