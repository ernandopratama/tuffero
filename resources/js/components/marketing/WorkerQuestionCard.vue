<!--
From Uiverse.io by ilkhoeri - https://uiverse.io/ilkhoeri/smooth-quail-87
MIT License, Copyright (c) ilkhoeri (ilkhoeri)
Diadaptasi: kartu "terminal" untuk pertanyaan laptop editor, tanpa kotak luar; warna kepala abu gelap dan badan hitam dari aslinya
(tema terang); tema gelap admin memakai kartu putih-abu; baris "- editor" hijau terminal; kelas berawalan wq-.
-->
<script setup>
import { ref } from 'vue';
import TidyText from '../TidyText.vue';

const props = defineProps({
  question: { type: String, required: true },
  version: { type: Number, required: true },
});

const copied = ref(false);
const copyError = ref('');
async function copy() {
  try {
    await navigator.clipboard.writeText(props.question);
    copyError.value = '';
    copied.value = true;
    setTimeout(() => (copied.value = false), 1600);
  } catch {
    copyError.value = 'Tidak bisa menyalin. Pilih teks lalu salin manual.';
  }
}
</script>

<template>
  <section class="wq-wrap" aria-label="Pertanyaan laptop editor">
    <header class="wq-head">
      <p class="wq-title">
        <svg width="16" height="16" aria-hidden="true" viewBox="0 0 24 24" stroke-linejoin="round" stroke-linecap="round" stroke-width="2" stroke="currentColor" fill="none">
          <path d="M7 15L10 12L7 9M13 15H17M7.8 21H16.2C17.8802 21 18.7202 21 19.362 20.673C19.9265 20.3854 20.3854 19.9265 20.673 19.362C21 18.7202 21 17.8802 21 16.2V7.8C21 6.11984 21 5.27976 20.673 4.63803C20.3854 4.07354 19.9265 3.6146 19.362 3.32698C18.7202 3 17.8802 3 16.2 3H7.8C6.11984 3 5.27976 3 4.63803 3.32698C4.07354 3.6146 3.6146 4.07354 3.32698 4.63803C3 5.27976 3 6.11984 3 7.8V16.2C3 17.8802 3 18.7202 3.32698 19.362C3.6146 19.9265 4.07354 20.3854 4.63803 20.673C5.27976 21 6.11984 21 7.8 21Z" />
        </svg>
        <span class="wq-title-text">Laptop editor butuh jawaban</span>
        <span class="wq-version">v{{ version }}</span>
      </p>
      <button type="button" class="wq-copy" :class="{ 'is-copied': copied }" :aria-label="copied ? 'Pertanyaan tersalin' : 'Salin pertanyaan'" :title="copied ? 'Tersalin' : 'Salin pertanyaan'" @click="copy">
        <svg width="16" height="16" aria-hidden="true" viewBox="0 0 24 24" stroke-linejoin="round" stroke-linecap="round" stroke-width="2" stroke="currentColor" fill="none">
          <path d="M9 5h-2a2 2 0 0 0 -2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2 -2v-12a2 2 0 0 0 -2 -2h-2" />
          <path d="M9 3m0 2a2 2 0 0 1 2 -2h2a2 2 0 0 1 2 2v0a2 2 0 0 1 -2 2h-2a2 2 0 0 1 -2 -2z" />
        </svg>
      </button>
    </header>
    <div class="wq-body">
      <p class="wq-pre" aria-hidden="true"><code>-&nbsp;</code><code>editor&nbsp;</code><code class="wq-cmd" data-cmd="menunggu jawaban" /></p>
      <TidyText :text="question" class="text-body-md" />
      <p v-if="copyError" role="alert" class="wq-error mt-2 text-body-sm">{{ copyError }}</p>
      <span class="sr-only" aria-live="polite">{{ copied ? 'Pertanyaan tersalin' : '' }}</span>
    </div>
  </section>
</template>

<style scoped>
/* Tema terang: terminal gelap. Tema gelap admin: kartu putih-abu supaya menonjol dari halaman gelap. */
.wq-wrap {
  --wq-line: #525252;
  --wq-head: #202425;
  --wq-body: #000000;
  --wq-text: #ffffff;
  --wq-muted: #8e8e8e;
  --wq-icon: #006adc;
  --wq-btn-line: #c1c2c5;
  --wq-green: #39ff14;
  --wq-error: #ff8a80;
}
:global(html[data-theme='dark'] .wq-wrap) {
  --wq-line: #d4d4d4;
  --wq-head: #e5e7eb;
  --wq-body: #ffffff;
  --wq-text: #111111;
  --wq-muted: #4b5563;
  --wq-icon: #0057b8;
  --wq-btn-line: #9ca3af;
  --wq-green: #15803d;
  --wq-error: #b91c1c;
}
.wq-wrap {
  display: flex;
  flex-direction: column;
  margin-top: var(--spacing-space-md, 1rem);
  border: 0.5px solid var(--wq-line);
  border-radius: 0.75rem;
  overflow: hidden;
}
.wq-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  min-height: 44px;
  padding-inline: 12px;
  background-color: var(--wq-head);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
}
.wq-title {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  user-select: none;
  font-size: 0.875rem;
  font-weight: 600;
  color: var(--wq-muted);
}
.wq-title > svg {
  flex-shrink: 0;
  width: 18px;
  height: 18px;
  margin-top: 2px;
  color: var(--wq-icon);
}
.wq-title-text {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.wq-version {
  flex-shrink: 0;
  padding: 0 6px;
  border: 1px solid currentColor;
  border-radius: 999px;
  font-size: 0.75rem;
}
.wq-copy {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  margin-left: auto;
  border: 0.65px solid var(--wq-btn-line);
  border-radius: 6px;
  background-color: var(--wq-head);
  color: var(--wq-muted);
  cursor: pointer;
  transition: background-color 200ms ease, color 200ms ease;
}
.wq-copy:hover {
  color: var(--wq-text);
}
.wq-copy:focus-visible {
  outline: 2px solid var(--wq-text);
  outline-offset: 2px;
}
.wq-copy > svg {
  width: 20px;
  height: 20px;
}
.wq-copy.is-copied > svg > path {
  animation: wq-clipboard-check 500ms linear forwards;
}
.wq-body {
  padding: 1rem;
  background-color: var(--wq-body);
  color: var(--wq-text);
}
.wq-body :deep(a:hover) {
  color: var(--wq-text);
}
.wq-error {
  color: var(--wq-error);
}
.wq-pre {
  display: flex;
  align-items: center;
  height: 19px;
  margin-bottom: 0.75rem;
  overflow: hidden;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.875rem;
  line-height: 19px;
  white-space: pre;
}
.wq-pre code:nth-child(1) {
  color: var(--wq-green);
}
.wq-pre code:nth-child(2) {
  color: var(--wq-green);
  font-weight: 600;
}
.wq-cmd {
  position: relative;
  display: flex;
  align-items: center;
  height: 19px;
  color: var(--wq-muted);
}
.wq-cmd::before {
  content: attr(data-cmd);
  position: relative;
  display: block;
  white-space: nowrap;
  overflow: hidden;
  animation: wq-inputs 8s steps(16) infinite;
}
.wq-cmd::after {
  content: "";
  position: relative;
  display: block;
  height: 100%;
  border-right: 0.15em solid var(--wq-green);
  animation: wq-cursor 0.5s step-end infinite alternate, wq-blinking 0.5s infinite;
}
@media (prefers-reduced-motion: reduce) {
  .wq-cmd::before,
  .wq-cmd::after,
  .wq-copy.is-copied > svg > path {
    animation: none;
  }
}

@keyframes wq-blinking {
  20%,
  80% {
    transform: scaleY(1);
  }
  50% {
    transform: scaleY(0);
  }
}
@keyframes wq-cursor {
  50% {
    border-right-color: transparent;
  }
}
@keyframes wq-inputs {
  0%,
  100% {
    width: 0;
  }
  10%,
  90% {
    width: 4ch;
  }
  30%,
  70% {
    width: 16ch;
  }
}
@keyframes wq-clipboard-check {
  100% {
    stroke: var(--wq-green);
    d: path("M 9 5 H 7 a 2 2 0 0 0 -2 2 v 12 a 2 2 0 0 0 2 2 h 10 a 2 2 0 0 0 2 -2 V 7 a 2 2 0 0 0 -2 -2 h -2 M 9 5 a 2 2 0 0 0 2 2 h 2 a 2 2 0 0 0 2 -2 M 9 5 a 2 2 0 0 1 2 -2 h 2 a 2 2 0 0 1 2 2 m -6 9 l 2 2 l 4 -4");
  }
}
</style>
