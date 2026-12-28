<script setup>
// Tanggal dan status buka toko; di bilah atas pada layar lebar, di atas isi halaman pada layar kecil.
import { onBeforeUnmount, ref } from 'vue';
import AdminIcon from './AdminIcon.vue';
import api from '../utils/api';

const today = ref(new Date());
const format = (options) => new Intl.DateTimeFormat('id-ID', options).format(today.value);
const hours = ref(null);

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
  <p class="inline-flex h-10 items-center gap-2 whitespace-nowrap rounded-full border border-accent bg-accent-tint-15 pl-1 pr-4 xl:max-[1439px]:px-3">
    <span class="flex size-8 items-center justify-center rounded-full bg-accent xl:max-[1439px]:hidden" aria-hidden="true"><AdminIcon name="calendar" :size="16" /></span>
    <span class="text-left">
      <span class="block text-label-sm leading-tight text-secondary">{{ format({ weekday: 'long' }) }}</span>
      <span class="block text-label-md leading-tight tabular-nums">{{ format({ day: 'numeric', month: 'long', year: 'numeric' }) }}</span>
    </span>
  </p>
  <p v-if="hours" class="inline-flex h-10 items-center gap-2 whitespace-nowrap rounded-full border pl-1 pr-4 xl:max-[1439px]:px-3" :class="hours.open ? 'border-success/50 bg-success/10' : 'border-border bg-background'" role="status">
    <span class="flex size-8 items-center justify-center rounded-full xl:max-[1439px]:hidden" :class="hours.open ? 'bg-success/20' : 'bg-secondary-tint-12'" aria-hidden="true">
      <span class="relative flex size-2.5">
        <span v-if="hours.open" class="absolute inline-flex size-full rounded-full bg-success opacity-60 motion-safe:animate-ping [animation-duration:2s]"></span>
        <span class="relative inline-flex size-2.5 rounded-full" :class="hours.open ? 'bg-success' : 'bg-secondary'"></span>
      </span>
    </span>
    <span class="text-left">
      <span class="block text-label-md leading-tight">{{ hours.text.split(', ')[0] }}</span>
      <span v-if="hours.text.includes(', ')" class="block text-label-sm leading-tight text-secondary">{{ hours.text.split(', ').slice(1).join(', ') }}</span>
    </span>
  </p>
</template>
