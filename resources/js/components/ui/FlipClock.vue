<script setup>
// Jam papan balik di kepala sidebar: enam kartu angka (jam, menit, detik). Selalu WIB, sama dengan waktu toko dan Audit Log.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import FlipTile from './FlipTile.vue';

const format = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
const now = ref(new Date());
const parts = computed(() => format.format(now.value).split(':'));

let timer;
// Dijadwalkan tepat di pergantian detik supaya tidak melenceng. Tab yang baru dibuka lagi langsung disamakan.
function tick() {
    clearTimeout(timer);
    now.value = new Date();
    timer = setTimeout(tick, 1000 - (Date.now() % 1000) + 10);
}
const resync = () => { if (!document.hidden) tick(); };

onMounted(() => {
    tick();
    document.addEventListener('visibilitychange', resync);
});
onBeforeUnmount(() => {
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', resync);
});
</script>

<template>
  <time class="tfc" :datetime="parts.join(':')">
    <span class="sr-only">Jam {{ parts.join('.') }} WIB</span>
    <template v-for="(pair, index) in parts" :key="index">
      <em v-if="index" class="tfc-divider" aria-hidden="true">:</em>
      <span class="tfc-pair" aria-hidden="true">
        <FlipTile v-for="(digit, d) in pair" :key="d" :value="digit" />
      </span>
    </template>
  </time>
</template>

<style scoped>
/* Kartu cokelat tua beraksen emas di tema terang; kartu cokelat di tema gelap. */
.tfc {
    --tfc-card: #2B1B14;
    --tfc-digit: #F6F0E5;
    --tfc-edge: #C6A15B;
    --tfc-fold: #6D4C3D;
    --tfc-divider: #2B1B14;
    --tfc-card-w: 26px;
    --tfc-card-h: 44px;
    --tfc-size: 28px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 1;
    min-width: 0;
}
.tfc-pair { display: flex; }
.tfc-divider {
    width: 10px;
    color: var(--tfc-divider);
    font: 700 var(--tfc-size) / var(--tfc-card-h) ui-monospace, SFMono-Regular, Consolas, monospace;
    font-style: normal;
    text-align: center;
}

@media (max-height: 820px) {
    .tfc { --tfc-card-h: 38px; --tfc-size: 24px; }
}

:global(html[data-theme='dark'] .tfc) {
    --tfc-card: #32251E;
    --tfc-digit: #F5F5F5;
    --tfc-edge: #A48069;
    --tfc-fold: #0B0B0B;
    --tfc-divider: #F5F5F5;
}
</style>
