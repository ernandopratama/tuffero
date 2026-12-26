<!-- Keadaan kosong bergambar di Chat Pelanggan; gaya sama dengan ilustrasi toko (store/partials/empty-art), tasnya diganti gelembung chat. -->
<script setup>
defineProps({ title: { type: String, required: true }, text: { type: String, default: '' }, small: Boolean });
</script>

<template>
  <div class="ces flex flex-col items-center px-4 text-center" :class="small ? 'py-6' : 'py-8'">
    <svg viewBox="0 0 240 220" :class="small ? 'w-40' : 'w-60'" fill="none" aria-hidden="true" focusable="false">
      <circle cx="120" cy="116" r="92" fill="#C6A15B" fill-opacity="0.12" />
      <circle cx="120" cy="116" r="70" class="fill-surface" stroke="#C6A15B" stroke-opacity="0.35" stroke-width="2" />
      <g class="ces-deco">
        <circle cx="46" cy="30" r="6" fill="#C6A15B" />
        <path d="M46 40c-8 14 14 22 6 40M198 36c10 16-14 26-4 46" stroke="#A8866F" stroke-width="2" stroke-linecap="round" stroke-dasharray="4 6" />
        <circle cx="198" cy="26" r="6" fill="#C6A15B" />
        <circle cx="26" cy="100" r="6" stroke="#C6A15B" stroke-width="2.5" />
        <path d="M30 152l10 10m0-10-10 10" stroke="#A8866F" stroke-width="3" stroke-linecap="round" />
        <circle cx="214" cy="128" r="6" stroke="#A8866F" stroke-width="2.5" />
        <path d="M204 170c1 7 3 9 10 10-7 1-9 3-10 10-1-7-3-9-10-10 7-1 9-3 10-10Z" fill="#C6A15B" />
      </g>
      <g class="ces-bubble" transform="rotate(-6 120 116)">
        <path d="M80 80h68a12 12 0 0 1 12 12v32a12 12 0 0 1-12 12h-42l-20 16v-16h-6a12 12 0 0 1-12-12V92a12 12 0 0 1 12-12Z" fill="#C6A15B" />
        <circle cx="94" cy="108" r="5.5" fill="#2B1B14" /><circle cx="114" cy="108" r="5.5" fill="#2B1B14" /><circle cx="134" cy="108" r="5.5" fill="#2B1B14" />
        <path d="M140 140h26a8 8 0 0 0 8-8v-18a8 8 0 0 0-8-8h-1v18a16 16 0 0 1-16 16h-9Z" fill="#6D4C3D" />
      </g>
    </svg>
    <p class="font-heading" :class="small ? 'mt-2 text-body-lg' : 'mt-3 text-headline-sm'">{{ title }}</p>
    <p v-if="text" class="mt-1 max-w-[34ch] text-body-sm text-secondary">{{ text }}</p>
  </div>
</template>

<style scoped>
.ces { animation: ces-rise 360ms cubic-bezier(0.23, 1, 0.32, 1) both; }
.ces-bubble { animation: ces-float 3.6s ease-in-out infinite alternate; }
@keyframes ces-rise { from { opacity: 0; translate: 0 8px; } }
@keyframes ces-float { to { translate: 0 -6px; } }
@media (prefers-reduced-motion: reduce) { .ces, .ces-bubble { animation: none; } }
</style>
