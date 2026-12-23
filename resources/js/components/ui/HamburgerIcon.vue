<!--
  From Uiverse.io by talhabangyal - https://uiverse.io/talhabangyal/horrible-squid-21
  MIT License, Copyright (c) JulanDeAlb (JulanDeAlb), talhabangyal (Talha Abdullah Bangyal)
-->
<script setup>
// Ikon saja: tombol pemanggil yang memegang klik, label, dan aria-expanded (pengganti checkbox aslinya).
defineProps({ open: { type: Boolean, default: false } });
</script>

<template>
  <svg viewBox="0 0 32 32" class="tf-burger" :class="{ 'is-open': open }" aria-hidden="true">
    <path class="line line-top-bottom" d="M27 10 13 10C10.8 10 9 8.2 9 6 9 3.5 10.8 2 13 2 15.2 2 17 3.8 17 6L17 26C17 28.2 18.8 30 21 30 23.2 30 25 28.2 25 26 25 23.8 23.2 22 21 22L7 22" />
    <path class="line" d="M7 16 27 16" />
  </svg>
</template>

<style scoped>
.tf-burger { height: 2.5rem; width: 2.5rem; transition: transform 600ms cubic-bezier(0.4, 0, 0.2, 1); }
.line {
    fill: none;
    stroke: currentColor;
    stroke-linecap: round;
    stroke-linejoin: round;
    stroke-width: 3;
    transition: stroke-dasharray 600ms cubic-bezier(0.4, 0, 0.2, 1), stroke-dashoffset 600ms cubic-bezier(0.4, 0, 0.2, 1);
}
.line-top-bottom { stroke-dasharray: 12 63; }
.is-open { transform: rotate(-45deg); }
.is-open .line-top-bottom { stroke-dasharray: 20 300; stroke-dashoffset: -32.42; }

@media (prefers-reduced-motion: reduce) {
    .tf-burger, .line { transition: none; }
}
</style>
