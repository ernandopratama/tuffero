<script setup>
// D-188 tahap 1: ringkasan modul Alur Kisah Cerita (Instagram @alurkisahcerita). Data modul ini terpisah total dari Tuffero.
// Bagian di bawah dibangun bertahap; yang belum ada hanya menjelaskan isinya nanti (lencana Segera).
import AdminIcon from '../../components/AdminIcon.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const card = 'rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4';

const SECTIONS = [
    { title: 'Cerita', icon: 'edit', to: { name: 'AdminAkcStories' }, text: 'Susun naskah carousel, Reels, video narasi, dan caption panjang. Pemilik atau Super Admin menyetujui sebelum diposting manual.' },
    { title: 'Profil Niche', icon: 'user', to: { name: 'AdminAkcProfile' }, text: 'Arah konten: niche, pembaca sasaran, gaya bahasa, dan yang dihindari. Menjadi bahan riset AI.' },
    { title: 'Riset AI', icon: 'sparkles', to: { name: 'AdminAkcResearch' }, text: 'Ide dan tren untuk niche @alurkisahcerita, lengkap dengan sumber dan periode. Otomatis tiap Senin. Tidak memakai data Tuffero.' },
    { title: 'Studio Video', icon: 'video', to: { name: 'AdminStudioVideo', query: { ruang: 'akc' } }, text: 'Video khusus Alur Kisah Cerita, terpisah dari video Tuffero.' },
    { title: 'Metrik', icon: 'chart', to: { name: 'AdminAkcMetrics' }, text: 'Performa akun dan postingan @alurkisahcerita. Hanya Admin AKC, Pemilik, dan Super Admin yang bisa melihat.' },
];
</script>

<template>
  <PageHeader title="Alur Kisah Cerita" description="Modul untuk Instagram @alurkisahcerita. Semua data di sini terpisah dari data Tuffero." />

  <ul class="mt-space-md grid gap-4 md:grid-cols-2" aria-label="Bagian modul Alur Kisah Cerita">
    <li v-for="section in SECTIONS" :key="section.title" :class="card">
      <div class="flex items-start justify-between gap-3">
        <div class="flex items-center gap-3">
          <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-accent-tint-15 text-primary" aria-hidden="true">
            <AdminIcon :name="section.icon" />
          </span>
          <h2 class="font-heading text-headline-sm">{{ section.title }}</h2>
        </div>
        <RouterLink v-if="section.to" :to="section.to" class="inline-flex min-h-10 shrink-0 items-center rounded-full bg-accent px-4 text-label-md transition-transform duration-150 hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]" :aria-label="`Buka ${section.title}`">Buka</RouterLink>
        <span v-else class="shrink-0 rounded-full bg-secondary-tint-12 px-3 py-1 text-label-md text-secondary">Segera</span>
      </div>
      <p class="mt-3 text-body-sm text-secondary">{{ section.text }}</p>
    </li>
  </ul>
</template>
