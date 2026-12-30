<script setup>
// Tanggal dan status buka toko; di bilah atas pada layar lebar, di atas isi halaman pada layar kecil.
import { computed, onBeforeUnmount, ref } from 'vue';
import AdminIcon from './AdminIcon.vue';
import api from '../utils/api';

const today = ref(new Date());
const format = (options) => new Intl.DateTimeFormat('id-ID', options).format(today.value);
const hours = ref(null);
// Bagian ganjil (" pukul", " WIB") disembunyikan di HP supaya kedua lencana muat sebaris.
const detail = computed(() => hours.value.text.split(', ').slice(1).join(', ').split(/( pukul| WIB)/));

async function load() {
    if (document.hidden) return;
    today.value = new Date();
    try {
        const { data: body } = await api.get('/admin/store-hours');
        hours.value = body.data.store_hours;
    } catch {
        // Badge hanya pelengkap: halaman tetap jalan bila gagal.
    }
}

load();
const timer = setInterval(load, 60000);
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
  <p class="inline-flex h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-full border max-md:h-9 max-md:gap-1.5 max-md:pr-2.5 border-accent bg-accent-tint-15 pl-1 pr-4 max-[359px]:pl-2.5 xl:max-[1439px]:px-3">
    <span class="flex size-8 shrink-0 items-center max-md:size-[26px] max-[359px]:hidden justify-center rounded-full bg-accent xl:max-[1439px]:hidden" aria-hidden="true"><AdminIcon name="calendar" :size="14" /></span>
    <span class="min-w-0 text-left">
      <span class="block truncate text-label-sm leading-tight text-secondary max-md:text-[10px] max-md:tracking-normal">{{ format({ weekday: 'long' }) }}</span>
      <span class="block truncate text-label-md leading-tight max-md:text-[12px] tabular-nums">{{ format({ day: 'numeric', month: 'long', year: 'numeric' }) }}</span>
    </span>
  </p>
  <p v-if="hours" class="inline-flex h-10 min-w-0 items-center gap-2 whitespace-nowrap rounded-full border max-md:h-9 max-md:gap-1.5 max-md:pr-2.5 pl-1 pr-4 max-[359px]:pl-2.5 xl:max-[1439px]:px-3" :class="hours.open ? 'border-success/50 bg-success/10' : 'border-border bg-background'" role="status">
    <span class="flex size-8 shrink-0 items-center max-md:size-[26px] max-[359px]:hidden justify-center rounded-full xl:max-[1439px]:hidden" :class="hours.open ? 'bg-success/20' : 'bg-secondary-tint-12'" aria-hidden="true">
      <span class="relative flex size-2.5">
        <span v-if="hours.open" class="absolute inline-flex size-full rounded-full bg-success opacity-60 motion-safe:animate-ping [animation-duration:2s]"></span>
        <span class="relative inline-flex size-2.5 rounded-full" :class="hours.open ? 'bg-success' : 'bg-secondary'"></span>
      </span>
    </span>
    <span class="min-w-0 text-left">
      <span class="block truncate text-label-md leading-tight max-md:text-[12px]">{{ hours.text.split(', ')[0] }}</span>
      <span v-if="hours.text.includes(', ')" class="block truncate text-label-sm leading-tight text-secondary max-md:text-[10px] max-md:tracking-normal"><span v-for="(part, i) in detail" :key="i" class="whitespace-pre" :class="{ 'max-md:hidden': i % 2 }">{{ part }}</span></span>
    </span>
  </p>
</template>
