<!--
From Uiverse.io by mobinkakei - https://uiverse.io/mobinkakei/strong-lizard-79
MIT License, Copyright (c) Benjamin Réthoré - https://codepen.io/bnthor/pen/WQBNxO, mobinkakei (Mobeen)
-->
<script setup>
// Saklar tema siang/malam. Diubah dari aslinya: tanpa teks AM/PM dan posisi tengah layar, matahari lebih cerah, nama class diberi awalan.
import { useTheme } from '../../composables/useTheme';

const { isDark, setDark } = useTheme();
</script>

<template>
  <label class="tfs">
    <input type="checkbox" role="switch" class="tfs-input" :checked="isDark" aria-label="Mode gelap" @change="setDark($event.target.checked)">
    <span class="tfs-box" aria-hidden="true">
      <span class="tfs-track">
        <span class="tfs-handler"><span v-for="n in 3" :key="n" class="tfs-crater" :class="`tfs-crater-${n}`"></span></span>
        <span v-for="n in 6" :key="n" class="tfs-star" :class="`tfs-star-${n}`"></span>
      </span>
    </span>
  </label>
</template>

<style scoped>
/* --tfs-scale mengecilkan saklar 90x50 tanpa mengubah bentuk dan animasinya; label menjaga area sentuh minimal 44px. */
.tfs { --tfs-scale: 0.56; position: relative; display: inline-flex; align-items: center; justify-content: center; min-width: 44px; min-height: 44px; cursor: pointer; }
.tfs-input { position: absolute; inset: 0; z-index: 2; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; }
.tfs-box { display: block; width: calc(90px * var(--tfs-scale)); height: calc(50px * var(--tfs-scale)); border-radius: 84px; }
.tfs-input:focus-visible + .tfs-box { outline: 2px solid var(--color-primary); outline-offset: 2px; }
.tfs-track { display: block; position: relative; width: 90px; height: 50px; background-color: #83d8ff; border-radius: 84px; overflow: hidden; transform: scale(var(--tfs-scale)); transform-origin: top left; transition: background-color 200ms cubic-bezier(0.445, 0.05, 0.55, 0.95); }

.tfs-handler { display: inline-block; position: absolute; z-index: 1; top: 3px; left: 3px; width: 44px; height: 44px; background-color: #ffd43b; border-radius: 50px; box-shadow: 0 0 10px 2px rgba(255, 212, 59, 0.85), 0 2px 6px rgba(0, 0, 0, 0.2); transition: transform 400ms cubic-bezier(0.68, -0.55, 0.265, 1.55), background-color 400ms ease, box-shadow 400ms ease; transform: rotate(-45deg); }
.tfs-crater { position: absolute; background-color: #e8cda5; opacity: 0; border-radius: 100%; transition: opacity 200ms ease-in-out; }
.tfs-crater-1 { top: 18px; left: 10px; width: 4px; height: 4px; }
.tfs-crater-2 { top: 28px; left: 22px; width: 6px; height: 6px; }
.tfs-crater-3 { top: 10px; left: 25px; width: 8px; height: 8px; }

.tfs-star { position: absolute; background-color: #fff; border-radius: 50%; transition-property: width, height, transform, opacity; transition-duration: 300ms; transition-timing-function: cubic-bezier(0.445, 0.05, 0.55, 0.95); }
.tfs-star-1 { top: 10px; left: 35px; z-index: 0; width: 30px; height: 3px; }
.tfs-star-2 { top: 18px; left: 28px; z-index: 1; width: 30px; height: 3px; }
.tfs-star-3 { top: 27px; left: 40px; z-index: 0; width: 30px; height: 3px; }
.tfs-star-4, .tfs-star-5, .tfs-star-6 { opacity: 0; transform: translate3d(3px, 0, 0); }
.tfs-star-4 { top: 16px; left: 11px; width: 2px; height: 2px; }
.tfs-star-5 { top: 32px; left: 17px; width: 3px; height: 3px; }
.tfs-star-6 { top: 36px; left: 28px; width: 2px; height: 2px; }

.tfs-input:checked + .tfs-box .tfs-track { background-color: #749dd6; }
.tfs-input:checked + .tfs-box .tfs-handler { background-color: #ffe5b5; box-shadow: 0 2px 6px rgba(0, 0, 0, 0.3); transform: translate3d(40px, 0, 0) rotate(0); }
.tfs-input:checked + .tfs-box .tfs-crater { opacity: 1; }
.tfs-input:checked + .tfs-box .tfs-star-1 { width: 2px; height: 2px; }
.tfs-input:checked + .tfs-box .tfs-star-2 { width: 4px; height: 4px; transform: translate3d(-5px, 0, 0); }
.tfs-input:checked + .tfs-box .tfs-star-3 { width: 2px; height: 2px; transform: translate3d(-7px, 0, 0); }
.tfs-input:checked + .tfs-box :is(.tfs-star-4, .tfs-star-5, .tfs-star-6) { opacity: 1; transform: translate3d(0, 0, 0); }
.tfs-input:checked + .tfs-box .tfs-star-4 { transition-delay: 200ms; }
.tfs-input:checked + .tfs-box .tfs-star-5 { transition-delay: 300ms; }
.tfs-input:checked + .tfs-box .tfs-star-6 { transition-delay: 400ms; }

@media (prefers-reduced-motion: reduce) {
    .tfs-track, .tfs-handler, .tfs-crater, .tfs-star { transition: none; transition-delay: 0ms; }
}
</style>
