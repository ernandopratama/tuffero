<script setup>
// Perubahan peringkat dari periode pembanding: positif = naik, 0 = tetap, null = belum terjual di periode sebelumnya.
defineProps({ change: { type: Number, default: null } });
</script>

<template>
  <span v-if="change === null" class="shrink-0 rounded-full bg-secondary-tint-12 px-2 py-0.5 text-label-md text-secondary">Baru</span>
  <span v-else-if="change === 0" class="shrink-0 whitespace-nowrap text-secondary"><span aria-hidden="true">–</span><span class="sr-only">Tetap</span></span>
  <span v-else class="shrink-0 whitespace-nowrap font-semibold tabular-nums" :class="change > 0 ? 'text-success' : 'text-error'">
    <span aria-hidden="true">{{ change > 0 ? '▲' : '▼' }}</span><span class="sr-only">{{ change > 0 ? 'Naik' : 'Turun' }}</span> {{ Math.abs(change) }}
  </span>
</template>
