<script setup>
// Jam analog kecil di dock sidebar. Selalu WIB, sama dengan FlipClock.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const format = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
const now = ref(new Date());
const parts = computed(() => format.format(now.value).split(':').map(Number));
const hands = computed(() => {
    const [h, m, s] = parts.value;
    return { hour: (h % 12) * 30 + m / 2, minute: m * 6 + s / 10, second: s * 6 };
});
const label = computed(() => parts.value.slice(0, 2).map((n) => String(n).padStart(2, '0')).join('.'));

let timer;
// Dijadwalkan di pergantian detik; tab yang dibuka lagi langsung disamakan.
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
  <div class="mt-1 size-11 [@media(max-height:820px)]:size-10">
    <span class="sr-only">Jam {{ label }} WIB</span>
    <svg viewBox="0 0 100 100" class="size-full" aria-hidden="true">
      <circle cx="50" cy="50" r="48" class="fill-surface stroke-border" stroke-width="3" />
      <circle
        v-for="i in 12"
        :key="i"
        cx="50"
        cy="12"
        :r="(i - 1) === parts[0] % 12 ? 5 : 3"
        :class="(i - 1) === parts[0] % 12 ? 'fill-accent' : (i - 1) % 3 === 0 ? 'fill-primary/70' : 'fill-primary/30'"
        :transform="`rotate(${(i - 1) * 30} 50 50)`"
      />
      <g stroke-linecap="round">
        <line x1="50" y1="50" x2="50" y2="26" class="stroke-primary" stroke-width="7" :transform="`rotate(${hands.hour} 50 50)`" />
        <line x1="50" y1="50" x2="50" y2="18" class="stroke-secondary" stroke-width="5" :transform="`rotate(${hands.minute} 50 50)`" />
        <line x1="50" y1="50" x2="50" y2="14" class="stroke-accent" stroke-width="2.5" :transform="`rotate(${hands.second} 50 50)`" />
      </g>
      <circle cx="50" cy="50" r="5.5" class="fill-primary" />
    </svg>
  </div>
</template>
