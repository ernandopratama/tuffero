<!--
From Uiverse.io by chase2k25 - https://uiverse.io/chase2k25/bitter-dragon-32
MIT License, Copyright (c) chase2k25 (chandu.exe)

Diadaptasi untuk dashboard Tuffero (D-166): kelas diberi awalan `vl-` dan dibatasi `scoped`, warna memakai token design system
(krem, cokelat, emas) sebagai ganti oranye/neon, huruf Be Vietnam Pro sebagai ganti Arial Black. Bentuk kubus, lompatan panggung,
putaran, kilatan kata, dan bayangan lantai tetap sama. Enam sisi kubus = enam tahap produksi; tahap aktif ditulis di bawahnya
untuk pembaca layar (aria-live). Pengguna yang mematikan animasi melihat kubus diam.
-->
<script setup>
import { computed } from 'vue';

const props = defineProps({
    stage: { type: String, default: 'antre' },
    message: { type: String, default: '' },
    progress: { type: Number, default: 0 },
    title: { type: String, default: 'Video sedang dibuat' },
});

// Urutan sama dengan MarketingVideoJob::STAGES.
const STAGES = [
    { key: 'antre', num: '01', label: 'Antre' },
    { key: 'naskah', num: '02', label: 'Naskah' },
    { key: 'gambar', num: '03', label: 'Gambar' },
    { key: 'suara', num: '04', label: 'Suara' },
    { key: 'render', num: '05', label: 'Render' },
    { key: 'unggah', num: '06', label: 'Unggah' },
];
const current = computed(() => STAGES.find((s) => s.key === props.stage) ?? STAGES[0]);
const percent = computed(() => Math.max(0, Math.min(100, Math.round(props.progress))));
</script>

<template>
  <div class="vl-wrap" role="status" aria-live="polite">
    <div class="vl-container" aria-hidden="true">
      <div class="vl-pop-burst"><div class="vl-word">{{ current.label }}</div></div>
      <div class="vl-stage">
        <div class="vl-cube">
          <div v-for="(face, i) in STAGES" :key="face.key" :class="['vl-face', `vl-f-${i + 1}`, { 'vl-on': face.key === current.key }]">
            <span class="vl-panel-num">{{ face.num }}</span>
            <span class="vl-panel-label">{{ face.label }}</span>
          </div>
        </div>
        <div class="vl-shadow-floor"></div>
      </div>
    </div>
    <div class="mt-space-md w-full max-w-sm text-center">
      <p class="text-label-md">{{ title }} · {{ current.num }} {{ current.label }}</p>
      <p class="mt-1 min-h-5 break-words text-body-sm text-secondary">{{ message || 'Menunggu laporan dari laptop editor.' }}</p>
      <div class="mt-space-sm h-2 overflow-hidden rounded-full bg-accent-tint-12" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100" :aria-label="`Progres ${percent}%`">
        <div class="h-full rounded-full bg-accent transition-[width] duration-500 ease-out" :style="{ width: `${percent}%` }"></div>
      </div>
      <p class="mt-1 text-label-sm tabular-nums text-secondary">{{ percent }}%</p>
    </div>
  </div>
</template>

<style scoped>
.vl-wrap {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 8px 0 4px;
}

.vl-container {
  --vl-ink: var(--color-primary);
  --vl-paper: var(--color-surface);
  --vl-accent-1: var(--color-accent);
  --vl-accent-2: var(--color-accent-hover);
  --vl-accent-3: var(--color-background);
  --vl-size: 110px;
  --vl-half: 55px;
  --vl-smooth-snap: cubic-bezier(0.85, 0, 0.15, 1);

  position: relative;
  margin: 0;
  height: 260px;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  perspective: 1500px;
  border-radius: 1.5rem;
  background: var(--color-background);
}

/* titik halftone halus di latar, seperti sumbernya */
.vl-container::after {
  content: "";
  position: absolute;
  inset: 0;
  background-image: radial-gradient(var(--vl-ink) 1px, transparent 1px);
  background-size: 15px 15px;
  opacity: 0.1;
  pointer-events: none;
}

.vl-stage {
  position: relative;
  width: var(--vl-size);
  height: var(--vl-size);
  transform-style: preserve-3d;
  animation: vl-stage-jump 4s var(--vl-smooth-snap) infinite;
}

@keyframes vl-stage-jump {
  0%,
  100% {
    transform: scale(1) rotateX(-20deg) rotateY(0deg);
  }
  50% {
    transform: scale(1.3) rotateX(160deg) rotateY(180deg);
  }
}

.vl-cube {
  position: absolute;
  inset: 0;
  transform-style: preserve-3d;
  animation: vl-auto-rotate 8s linear infinite;
}

@keyframes vl-auto-rotate {
  to {
    transform: rotateY(360deg) rotateZ(360deg);
  }
}

.vl-face {
  position: absolute;
  width: 100%;
  height: 100%;
  background: var(--vl-paper);
  border: 5px solid var(--vl-ink);
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  backface-visibility: visible;
  overflow: hidden;
  box-shadow: 12px 12px 0 var(--vl-ink);
}

.vl-f-1 { transform: rotateY(0deg) translateZ(var(--vl-half)); background: var(--vl-accent-1); }
.vl-f-2 { transform: rotateY(180deg) translateZ(var(--vl-half)); background: var(--vl-accent-2); }
.vl-f-3 { transform: rotateY(90deg) translateZ(var(--vl-half)); background: var(--vl-accent-3); }
.vl-f-4 { transform: rotateY(-90deg) translateZ(var(--vl-half)); background: var(--vl-paper); }
.vl-f-5 { transform: rotateX(90deg) translateZ(var(--vl-half)); background: var(--color-border); }
.vl-f-6 { transform: rotateX(-90deg) translateZ(var(--vl-half)); background: var(--vl-accent-1); }

/* sisi tahap yang sedang berjalan: tinta terbalik supaya terbaca saat kubus berputar */
.vl-on { background: var(--vl-ink); }
.vl-on .vl-panel-num { color: var(--vl-accent-1); }
.vl-on .vl-panel-label { background: var(--vl-accent-1); color: var(--vl-ink); }

.vl-face::before {
  content: "";
  position: absolute;
  width: 150%;
  height: 20px;
  background: var(--vl-ink);
  transform: rotate(-45deg) translateY(-40px);
  opacity: 0.2;
}

.vl-panel-num {
  font-family: var(--font-sans, "Be Vietnam Pro", sans-serif);
  font-weight: 800;
  font-size: 40px;
  color: var(--vl-ink);
  line-height: 1;
  margin: 0;
  transform: skew(-10deg);
  z-index: 2;
}

.vl-panel-label {
  font-family: var(--font-sans, "Be Vietnam Pro", sans-serif);
  font-weight: 800;
  font-size: 12px;
  background: var(--vl-ink);
  color: var(--vl-paper);
  padding: 2px 8px;
  margin-top: 5px;
  text-transform: uppercase;
  z-index: 2;
}

.vl-pop-burst {
  position: absolute;
  width: 100%;
  height: 100%;
  pointer-events: none;
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 10;
}

.vl-word {
  position: absolute;
  font-family: var(--font-sans, "Be Vietnam Pro", sans-serif);
  font-weight: 800;
  font-size: 44px;
  text-transform: uppercase;
  color: var(--vl-paper);
  -webkit-text-stroke: 3px var(--vl-ink);
  text-shadow: 8px 8px 0 var(--vl-accent-1);
  opacity: 0;
  animation: vl-comic-flash 4s var(--vl-smooth-snap) infinite;
}

@keyframes vl-comic-flash {
  0%,
  48%,
  52%,
  100% {
    opacity: 0;
    transform: scale(0.5) rotate(-20deg);
  }
  50% {
    opacity: 1;
    transform: scale(1.4) rotate(5deg);
  }
}

.vl-shadow-floor {
  position: absolute;
  bottom: -100px;
  width: 150px;
  height: 40px;
  background: rgba(43, 27, 20, 0.3);
  border-radius: 50%;
  filter: blur(10px);
  animation: vl-shadow-pulse 4s var(--vl-smooth-snap) infinite;
}

@keyframes vl-shadow-pulse {
  0%,
  100% {
    transform: scale(1);
    opacity: 0.5;
  }
  50% {
    transform: scale(0.4);
    opacity: 0.1;
  }
}

@media (prefers-reduced-motion: reduce) {
  .vl-stage, .vl-cube, .vl-word, .vl-shadow-floor { animation: none; }
  .vl-stage { transform: rotateX(-20deg) rotateY(-30deg); }
}
</style>
