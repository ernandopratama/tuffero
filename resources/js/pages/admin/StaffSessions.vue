<script setup>
import { onMounted, ref } from 'vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import { toast } from '../../composables/useToast';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { roleLabel } from '../../utils/adminMenu';
import { timeAgo } from '../../utils/datetime';

// Sesi aktif semua staf (D-185): hanya Super Admin. Data dari /admin/staff-sessions.
const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';
const items = ref([]);
const supported = ref(true);
const loading = ref(true);
const error = ref('');
const busy = ref('');

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const { data: body } = await api.get('/admin/staff-sessions');
        items.value = body.data.items;
        supported.value = body.data.supported;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
onMounted(load);

async function revoke(item) {
    busy.value = item.token;
    try {
        await api.delete(`/admin/staff-sessions/${item.token}`);
        toast.success(`Sesi ${item.user} di ${item.browser} dikeluarkan.`);
        items.value = items.value.filter((row) => row.token !== item.token);
    } catch (e) {
        toast.error(apiError(e).message);
    } finally {
        busy.value = '';
    }
}
</script>

<template>
  <PageHeader title="Sesi Aktif Staf" description="Siapa yang sedang masuk ke dashboard, dari perangkat dan IP apa. Mengeluarkan sesi tidak mengganti password; pakai Keluarkan dari semua perangkat di halaman Pengguna bila akun dicurigai." />

  <div v-if="loading" class="mt-space-md h-72 animate-pulse-soft rounded-card bg-secondary-tint-12" role="status" aria-label="Memuat sesi staf"></div>

  <div v-else-if="error" role="alert" :class="`${card} mt-space-md`">
    <h2 class="font-heading text-headline-sm">Sesi staf belum bisa dimuat</h2>
    <p class="mt-1 text-secondary">{{ error }}</p>
    <button type="button" class="mt-4 inline-flex h-10 cursor-pointer items-center rounded-full bg-accent px-5 text-label-md hover:bg-accent-hover" @click="load">Coba lagi</button>
  </div>

  <section v-else :class="`${card} mt-space-md`" aria-labelledby="sessions-title">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h2 id="sessions-title" class="font-heading text-headline-sm">{{ items.length }} sesi</h2>
      <button type="button" class="inline-flex min-h-10 cursor-pointer items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-primary" @click="load">Muat ulang</button>
    </div>
    <p v-if="!supported" class="mt-4 rounded-2xl bg-background p-4 text-body-sm text-secondary">Sesi tidak disimpan di database (SESSION_DRIVER bukan database), jadi daftar ini tidak tersedia.</p>
    <p v-else-if="!items.length" class="mt-4 rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Tidak ada sesi staf.</p>
    <ul v-else class="mt-4 divide-y divide-border">
      <li v-for="item in items" :key="item.token" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
        <div class="min-w-0 flex-1">
          <p class="text-label-md">{{ item.user || 'Akun terhapus' }} <span class="font-normal text-secondary">· {{ roleLabel(item.role) }}</span></p>
          <p class="text-body-sm text-secondary">{{ item.browser }} di {{ item.os }} · <span class="break-all font-mono">{{ item.ip || '-' }}</span> · aktif {{ timeAgo(item.last_active) }}</p>
        </div>
        <span v-if="item.current" class="rounded-full bg-success-surface px-3 py-1 text-label-md text-success">Sesi ini</span>
        <button v-else type="button" :disabled="busy === item.token" class="inline-flex min-h-11 cursor-pointer items-center rounded-full border border-secondary px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] hover:bg-accent-tint-15 active:scale-[0.97] disabled:opacity-60" :aria-label="`Keluarkan sesi ${item.user} di ${item.browser}`" @click="revoke(item)">{{ busy === item.token ? 'Mengeluarkan...' : 'Keluarkan' }}</button>
      </li>
    </ul>
  </section>
</template>
