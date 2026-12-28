<script setup>
// From Uiverse.io by Li-Deheng - https://uiverse.io/Li-Deheng/shy-moth-10
// MIT License, Copyright (c) Li-Deheng (李德恒)
// Disesuaikan: warna biru supaya menonjol di bilah atas; tampilan hover aslinya dipakai saat ada chat yang belum dibalas.
import AdminIcon from './AdminIcon.vue';

defineProps({ unanswered: { type: Number, default: 0 } });
</script>

<template>
  <router-link :to="{ name: 'AdminSupportChats' }" class="chat-flow" :class="{ 'is-waiting': unanswered }" :aria-label="unanswered ? `Pesan pembeli, ${unanswered} belum dibalas` : 'Pesan pembeli'">
    <AdminIcon name="headset" :size="18" />
    <span class="max-lg:!hidden">Pesan pembeli</span>
    <svg class="chat-flow-arrows max-sm:!hidden" viewBox="0 0 66 43" aria-hidden="true">
      <polygon points="39.58,4.46 44.11,0 66,21.5 44.11,43 39.58,38.54 56.94,21.5" />
      <polygon points="19.79,4.46 24.32,0 46.21,21.5 24.32,43 19.79,38.54 37.15,21.5" />
      <polygon points="0,4.46 4.53,0 26.42,21.5 4.53,43 0,38.54 17.36,21.5" />
    </svg>
    <span v-if="unanswered" class="chat-flow-badge" aria-hidden="true">{{ unanswered > 99 ? '99+' : unanswered }}</span>
  </router-link>
</template>

<style scoped>
/* Tanpa bayangan. Putih berbingkai biru bila tidak ada chat menunggu; biru penuh dan beranimasi bila ada. */
.chat-flow { position: relative; display: flex; align-items: center; justify-content: center; gap: 0.5em; min-height: 40px; min-width: 40px; padding: 0 0.75em; border: 2px solid #2F6FDB; border-radius: 999px; font-size: 14px; font-weight: 600; white-space: nowrap; color: #2F6FDB; background: #fff; transition: background-color 0.3s, color 0.3s, transform 160ms var(--ease-out-strong); }
@media (pointer: coarse) { .chat-flow { min-height: 44px; min-width: 44px; } }
.chat-flow:active { transform: scale(0.95); }
.chat-flow:focus-visible { outline: 2px solid var(--color-primary); outline-offset: 2px; }
.chat-flow-arrows { height: 0.8em; width: auto; margin-right: -0.16em; fill: currentColor; transition: 0.5s; }
.chat-flow-arrows polygon:nth-child(1) { transform: translateX(-60%); transition: 0.4s; }
.chat-flow-arrows polygon:nth-child(2) { transform: translateX(-30%); transition: 0.5s; }
.chat-flow-badge { position: absolute; top: -8px; right: -8px; display: flex; align-items: center; justify-content: center; min-width: 20px; height: 20px; padding: 0 4px; border: 2px solid var(--color-surface); border-radius: 999px; background: var(--color-error); color: var(--color-surface); font-size: 11px; line-height: 1; font-variant-numeric: tabular-nums; }
@media (hover: hover) { .chat-flow:hover { background: #EAF1FC; } .chat-flow.is-waiting:hover { background: #2560C4; } }

.chat-flow.is-waiting { color: #fff; background: #2F6FDB; animation: chat-colorize 1s infinite; }
.is-waiting .chat-flow-arrows { margin-right: 0.3em; }
.is-waiting .chat-flow-arrows polygon { transform: translateX(0); }
.is-waiting .chat-flow-arrows polygon:nth-child(1) { animation: chat-blink 1s infinite 0.6s; }
.is-waiting .chat-flow-arrows polygon:nth-child(2) { animation: chat-blink 1s infinite 0.4s; }
.is-waiting .chat-flow-arrows polygon:nth-child(3) { animation: chat-blink 1s infinite 0.2s; }

@keyframes chat-blink { 50% { opacity: 0; } }
@keyframes chat-colorize { 50% { background: #2560C4; } }

@media (prefers-reduced-motion: reduce) {
  .chat-flow, .chat-flow *, .is-waiting .chat-flow-arrows polygon { animation: none !important; transition: none; }
}
</style>
