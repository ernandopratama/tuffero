<!--
  From Uiverse.io by dexter-st - https://uiverse.io/dexter-st/chatty-bear-80
  MIT License, Copyright (c) dexter-st
  (tombol "Kembali ke Super Admin")
-->
<script setup>
import AdminIcon from './AdminIcon.vue';

defineProps({
    name: { type: String, required: true },
    role: { type: String, required: true },
    failed: { type: Boolean, default: false },
});
defineEmits(['back']);

const LABEL = 'Kembali ke Super Admin';
// "Super Admin" ditebalkan; --i mengatur urutan huruf menyala.
const letters = [...LABEL].map((char, i) => ({ char: char === ' ' ? '\u00a0' : char, bold: i >= LABEL.indexOf('Super'), i }));
const CORNERS = ['top left rot-270', 'top right', 'bottom left rot-180', 'bottom right rot-90'];
</script>

<template>
  <!-- D-285: selalu tampil selama Super Admin memakai akun staf. -->
  <div class="px-3 pt-3 lg:px-5 lg:pt-4">
    <section class="banner" aria-label="Mode masuk sebagai staf">
      <div class="who">
        <span class="avatar" aria-hidden="true"><AdminIcon name="user" :size="20" /></span>
        <div class="min-w-0">
          <p role="status">
            <span class="eyebrow">Mode Admin · Anda masuk sebagai</span>
            <span class="name">{{ name }}</span>
            <span class="role">{{ role }}</span>
          </p>
          <p v-if="failed" role="alert" class="mt-1 text-body-sm">Gagal kembali. Coba lagi, atau keluar lalu masuk lagi.</p>
        </div>
      </div>

      <button type="button" class="back" :aria-label="LABEL" @click="$emit('back')">
        <span class="txt" aria-hidden="true">
          <span v-for="letter in letters" :key="letter.i" class="letter" :class="{ bold: letter.bold }" :style="{ '--i': letter.i }">{{ letter.char }}</span>
        </span>
        <svg v-for="corner in CORNERS" :key="corner" class="corner" :class="corner" viewBox="0 0 29 29" fill="none" aria-hidden="true">
          <path fill-rule="evenodd" d="M11.4381 1L0 1V0L11.4381 1.78814e-07C12.6316 -2.98023e-07 13.7762 0.474106 14.6201 1.31802L27.1577 13.8555C28.0016 14.6995 28.4757 15.8441 28.4757 17.0375V28.4757H27.4757V17.0375C27.4757 16.1093 27.1069 15.219 26.4505 14.5627L13.913 2.02513C13.2566 1.36875 12.3664 1 11.4381 1Z" />
        </svg>
      </button>
    </section>
  </div>
</template>

<style scoped>
/* Warna teks putih di atas merah, hitam, dan hijau gelap: kontras minimal 4,5:1. Warnanya tetap di mode terang dan gelap. */
.banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 1.25rem;
  padding: 0.875rem 1.25rem 0.875rem 0.875rem;
  color: #fff;
  border: 2px solid transparent;
  border-radius: 1rem;
  background:
    linear-gradient(90deg, #be123c, #4c0a18, #0c0507, #064e3b, #047857, #064e3b, #0c0507, #4c0a18, #be123c) padding-box,
    linear-gradient(90deg, #f43f5e, #3f0d14, #10b981, #3f0d14, #f43f5e) border-box;
  background-size: 300% 100%;
  animation: banner-flow 12s linear infinite;
}
/* Ujung gradasi sama dengan awalnya, jadi pengulangan tidak terlihat melompat. */
@keyframes banner-flow {
  from { background-position: 0% 0; }
  to { background-position: 150% 0; }
}

.who {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 0.75rem;
}
.avatar {
  display: grid;
  flex: none;
  width: 2.75rem;
  height: 2.75rem;
  place-items: center;
  border: 1px solid #ffffff40;
  border-radius: 999px;
  background: #ffffff1f;
}
.eyebrow {
  display: block;
  font-size: 0.75rem;
  line-height: 1.4;
  opacity: 0.85;
}
.name {
  margin-right: 0.5rem;
  font-size: 1.125rem;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.role {
  display: inline-block;
  padding: 0.0625rem 0.625rem;
  border: 1px solid #ffffff40;
  border-radius: 999px;
  background: #ffffff1f;
  font-size: 0.75rem;
  font-weight: 600;
  vertical-align: text-bottom;
}

/* ---- tombol Uiverse ---- */
.back {
  --button-col: #e8e8e8;
  --border-size: 3px;
  --rad: 8px;
  --corner-size: 14px;
  --corner-dist: 10px;
  /* Aslinya satu warna gelap; di latar gelap ini sudut dan bingkai dibuat terang, teks tetap gelap. */
  --corner-col: #fffc;
  --text-col: #000c;

  position: relative;
  isolation: isolate;
  cursor: pointer;
  margin: 0.25rem 0.5rem 0.25rem auto;
  min-height: 2.75rem;
  padding: 0.5rem 1rem;
  background-color: var(--button-col);
  border-radius: var(--rad);
  border: 1px solid color-mix(in oklab, var(--corner-col) 20%, #0000 80%);
  transition: 0.15s ease;
}
.back::before {
  pointer-events: none;
  content: "";
  position: absolute;
  inset: calc(-1 * var(--border-size));
  z-index: -1;
  border-radius: calc(var(--border-size) + var(--rad));
  background-color: color-mix(in oklab, var(--corner-col) 10%, #0000 90%);
  box-shadow:
    0 0 0 1px color-mix(in oklab, var(--corner-col) 30%, #0000 70%),
    inset 0 1px 2px -1px var(--corner-col);
}
.back:focus-visible {
  outline: 2px solid #fff;
  outline-offset: 8px;
}
.txt {
  display: inline-flex;
  white-space: nowrap;
  font-size: 0.875rem;
  font-family: "Inter", "Segoe UI", sans-serif;
  color: var(--text-col);
}
/* Aslinya redup (0,4) sampai di-hover; dibuat penuh supaya terbaca (permintaan pemilik 28 Des 2026). */
.letter {
  transform: rotateX(0);
}
.letter.bold {
  font-weight: bold;
}
.corner {
  pointer-events: none;
  position: absolute;
  height: var(--corner-size);
  width: var(--corner-size);
  fill: var(--corner-col);
  transition: 0.15s ease;
}
.corner.top { top: calc(-1 * var(--corner-dist)); }
.corner.bottom { bottom: calc(-1 * var(--corner-dist)); }
.corner.left { left: calc(-1 * var(--corner-dist)); }
.corner.right { right: calc(-1 * var(--corner-dist)); }
.rot-90 { rotate: 90deg; }
.rot-180 { rotate: 180deg; }
.rot-270 { rotate: 270deg; }

.back:hover,
.back:focus-visible {
  --corner-dist: 8px;
}
.back:hover .letter,
.back:focus-visible .letter {
  animation: letter-flip ease 0.1s forwards;
  animation-delay: calc(0.03s * var(--i));
}
.back:active {
  --corner-dist: 6px;
}
@keyframes letter-flip {
  50% { transform: rotateX(60deg); }
}

/* HP: identitas di atas, tombol selebar kartu di bawahnya. */
@media (max-width: 639px) {
  .back {
    width: 100%;
    margin: 0 0.25rem 0.25rem;
  }
  .banner { padding-right: 0.875rem; }
}

@media (prefers-reduced-motion: reduce) {
  .banner { animation: none; }
  .letter { animation: none !important; }
  .back, .corner { transition: none; }
}
</style>
