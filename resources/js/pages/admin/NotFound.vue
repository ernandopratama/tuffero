<script setup>
// 404 area admin: alamat /admin/... yang tidak dikenal. Kerangka admin (menu samping) tetap tampil.
// Panggung maskot sama dengan halaman galat toko: gaya dari public/css/tuffero-error.css dan gerak dari
// public/js/tuffero-error.js (statis, dimuat sekali), supaya tidak ada dua salinan logika maskot.
import { onBeforeUnmount, onMounted, ref } from 'vue';

const scene = ref(null);
// Partikel "?" melayang, posisi sama dengan fx float di errors/partials/stage.blade.php.
const fx = [[-14, 52, 0, 1], [108, 36, 1.1, 0.9], [-6, 18, 2.2, 0.8], [112, 66, 3, 1], [18, -6, 1.6, 0.8], [86, -4, 2.7, 0.9], [-18, 78, 3.6, 0.85], [104, 8, 0.5, 0.8], [-22, 34, 0.8, 0.9], [118, 50, 1.9, 0.85]];
let destroy = () => {};

const loadOnce = (tag, attrs) => new Promise((resolve, reject) => {
    const key = attrs.src || attrs.href;
    if (document.querySelector(`[data-err-asset="${key}"]`)) return resolve();
    const el = Object.assign(document.createElement(tag), attrs);
    el.dataset.errAsset = key;
    el.onload = resolve;
    el.onerror = reject;
    document.head.append(el);
});

onMounted(async () => {
    await Promise.all([
        loadOnce('link', { rel: 'stylesheet', href: '/css/tuffero-error.css' }),
        loadOnce('script', { src: '/js/tuffero-error.js', defer: true }),
    ]).catch(() => {});
    if (scene.value && window.tfErrorMascot) destroy = window.tfErrorMascot(scene.value);
});
onBeforeUnmount(() => destroy());
</script>

<template>
  <div class="err err--inline" data-mood="breathe">
    <div ref="scene" class="err-scene">
      <p class="err-code" role="img" aria-label="Kode galat 404">
        <span aria-hidden="true" style="--i: 0">4</span><span aria-hidden="true" style="--i: 1">0</span><span aria-hidden="true" style="--i: 2">4</span>
      </p>
      <span class="err-floor" aria-hidden="true"></span>
      <div class="err-mascot" data-err-mascot aria-hidden="true">
        <div class="err-mascot-drop">
          <img class="err-mascot-img" src="/images/mascot/pose/tuffero-404.webp" alt="" width="389" height="640" decoding="async" draggable="false" />
        </div>
        <span class="err-fx" data-fx="float">
          <i v-for="(p, n) in fx" :key="n" :style="{ '--x': `${p[0]}%`, '--y': `${p[1]}%`, '--d': `${p[2]}s`, '--s': p[3], '--dx': n % 2 ? -1 : 1 }">?</i>
        </span>
      </div>
    </div>
    <section class="err-copy" aria-labelledby="admin-not-found-title">
      <h1 id="admin-not-found-title" class="font-heading text-headline-md text-primary">Halaman tidak ditemukan</h1>
      <p class="mx-auto mt-2 max-w-[42ch] text-secondary">Alamat admin yang Anda buka tidak ada atau sudah dipindahkan.</p>
      <RouterLink
        :to="{ name: 'Dashboard' }"
        class="mt-6 inline-flex min-h-12 items-center justify-center rounded-full bg-primary px-6 font-semibold text-background transition-transform duration-150 active:scale-[0.97] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
      >
        Ke Dashboard
      </RouterLink>
    </section>
  </div>
</template>
