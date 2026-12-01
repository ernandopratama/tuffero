<script setup>
// Satu kartu angka jam papan balik, diadaptasi dari desain flip clock yang dipilih pengguna (kartu depan = angka lama, kartu belakang = angka baru).
// Saat angka berubah: separuh atas kartu depan berputar setengah putaran ke bawah dan memperlihatkan angka baru.
import { onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({ value: { type: String, required: true } });

const DURATION = 600;
const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const front = ref(props.value);
const back = ref(props.value);
const running = ref(false);
let timer;

watch(() => props.value, (next, old) => {
    clearTimeout(timer);
    if (reduceMotion.matches) {
        front.value = next;
        back.value = next;
        return;
    }
    front.value = old;
    back.value = next;
    running.value = false;
    // Satu bingkai jeda supaya animasi mulai ulang bila angka berubah lagi sebelum lipatan selesai.
    requestAnimationFrame(() => {
        running.value = true;
        timer = setTimeout(() => {
            running.value = false;
            front.value = next;
        }, DURATION);
    });
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
  <span class="tff" :class="{ running }">
    <span class="tff-digital tff-front" :data-number="front"></span>
    <span class="tff-digital tff-back" :data-number="back"></span>
  </span>
</template>

<style scoped>
.tff {
    position: relative;
    display: block;
    width: var(--tfc-card-w, 26px);
    height: var(--tfc-card-h, 44px);
    margin: 2px;
    font: 700 var(--tfc-size, 28px) / var(--tfc-card-h, 44px) ui-monospace, SFMono-Regular, Consolas, monospace;
    text-align: center;
    background: var(--tfc-card);
    border: 1px solid var(--tfc-edge);
    border-radius: 6px;
    box-shadow: 0 0 6px rgb(0 0 0 / 0.35);
    perspective: 160px;
}

.tff-digital::before,
.tff-digital::after {
    position: absolute;
    left: 0;
    right: 0;
    content: attr(data-number);
    overflow: hidden;
    color: var(--tfc-digit);
    background: var(--tfc-card);
}
.tff-digital::before {
    top: 0;
    bottom: 50%;
    border-bottom: 1px solid var(--tfc-fold);
    border-radius: 6px 6px 0 0;
}
.tff-digital::after {
    top: 50%;
    bottom: 0;
    line-height: 0;
    border-radius: 0 0 6px 6px;
}

/* Tumpukan: belakang-atas dan depan-bawah di dasar, belakang-bawah di tengah, depan-atas paling atas. */
.tff-back::before,
.tff-front::after { z-index: 1; }
.tff-back::after { z-index: 2; transform-origin: center top; transform: rotateX(0.5turn); }
.tff-front::before { z-index: 3; }

.running .tff-front::before {
    transform-origin: center bottom;
    animation: tff-front-down 0.6s ease-in-out;
    box-shadow: 0 -2px 6px rgb(255 255 255 / 0.3);
    backface-visibility: hidden;
}
.running .tff-back::after { animation: tff-back-down 0.6s ease-in-out; }

@keyframes tff-front-down { to { transform: rotateX(0.5turn); } }
@keyframes tff-back-down { to { transform: rotateX(0); } }

@media (prefers-reduced-motion: reduce) {
    .running .tff-front::before,
    .running .tff-back::after { animation: none; }
}
</style>
