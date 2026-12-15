<script setup>
import { onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import FaIcon from '../FaIcon.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { PLATFORMS, PLATFORM_ICON, PLATFORM_SOLID, formatDay } from '../../utils/contentMetrics';

// Koneksi API resmi Instagram dan TikTok (OQ-31, D-216), hanya untuk Super Admin (`settings.manage`, dijaga server).
// Hubungkan adalah navigasi halaman penuh ke platform; server mengembalikan ke halaman ini dengan ?sosial=...
const route = useRoute();
const router = useRouter();

const ORDER = ['instagram', 'tiktok'];
const RESULT = {
    terhubung: { tone: 'bg-success-surface text-success', text: (name) => `${name} terhubung. Angka akun diambil otomatis setiap pagi pukul 06.00 WIB.` },
    gagal: { tone: 'bg-error-surface text-error', text: (name) => `${name} gagal dihubungkan. Coba lagi; bila berulang, periksa pengaturan app.` },
    'belum-diatur': { tone: 'bg-warning-surface text-warning', text: (name) => `App ${name} belum diatur di server. Isi kredensial app di .env lebih dulu.` },
};
const STATUS = {
    active: { label: 'Terhubung', cls: 'bg-success-surface text-success' },
    error: { label: 'Gagal sinkron', cls: 'bg-warning-surface text-warning' },
    expired: { label: 'Perlu dihubungkan ulang', cls: 'bg-error-surface text-error' },
};

const data = ref(null);
const loading = ref(true);
const error = ref('');
const notice = ref(null);
const confirming = ref('');
const busy = ref(false);

const action = 'inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-60';

async function load() {
    error.value = '';
    try {
        data.value = (await api.get('/admin/social-connections')).data.data;
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

async function disconnect(platform) {
    busy.value = true;
    try {
        await api.delete(`/admin/social-connections/${platform}`, { toast: `${PLATFORMS[platform]} diputuskan.` });
        confirming.value = '';
        await load();
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        busy.value = false;
    }
}

onMounted(() => {
    const { sosial, platform } = route.query;
    if (RESULT[sosial] && PLATFORMS[platform]) {
        notice.value = { tone: RESULT[sosial].tone, text: RESULT[sosial].text(PLATFORMS[platform]) };
        // Hapus parameter supaya pesan tidak muncul lagi saat halaman dimuat ulang.
        router.replace({ query: { ...route.query, sosial: undefined, platform: undefined } });
    }
    load();
});
</script>

<template>
  <section class="rounded-card border border-border bg-surface p-5 shadow-card" aria-labelledby="social-connections-title">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <h2 id="social-connections-title" class="flex items-center gap-2 font-heading text-headline-sm"><FaIcon name="link" :size="16" class="text-secondary" />Koneksi API akun</h2>
        <p class="mt-1 text-body-sm text-secondary">Ambil angka akun otomatis dari API resmi, hanya membaca. Catatan manual di hari yang sama tidak ditimpa.</p>
      </div>
    </div>

    <p v-if="notice" role="status" :class="['mt-space-md rounded-2xl px-4 py-3 text-body-sm', notice.tone]">{{ notice.text }}</p>
    <p v-if="error" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-error">{{ error }}</p>

    <div v-if="loading" role="status" aria-label="Memuat koneksi akun" class="mt-space-md grid gap-3 md:grid-cols-2">
      <div v-for="n in 2" :key="n" class="h-24 animate-pulse-soft rounded-2xl bg-secondary-tint-12"></div>
    </div>

    <ul v-else-if="data" class="mt-space-md grid gap-3 md:grid-cols-2">
      <li v-for="name in ORDER" :key="name" class="flex flex-col gap-3 rounded-2xl border border-border p-4">
        <div class="flex items-center gap-3">
          <span :class="['grid size-10 shrink-0 place-items-center rounded-full text-surface', PLATFORM_SOLID[name]]" aria-hidden="true"><FaIcon :name="PLATFORM_ICON[name]" :size="18" /></span>
          <div class="min-w-0 flex-1">
            <p class="font-heading text-title-md">{{ PLATFORMS[name] }}</p>
            <p v-if="data[name].connected" class="truncate text-body-sm text-secondary">{{ data[name].username ? '@' + data[name].username : 'Akun terhubung' }}</p>
            <p v-else-if="data[name].configured" class="text-body-sm text-secondary">Belum terhubung</p>
            <p v-else class="text-body-sm text-secondary">App belum diatur di server</p>
          </div>
          <span v-if="data[name].connected" :class="['shrink-0 rounded-full px-3 py-1 text-label-sm', STATUS[data[name].status]?.cls]">{{ STATUS[data[name].status]?.label }}</span>
        </div>

        <dl v-if="data[name].connected" class="grid grid-cols-2 gap-2 text-body-sm">
          <div><dt class="text-secondary">Sinkron terakhir</dt><dd>{{ data[name].last_synced_at ? formatDay(data[name].last_synced_at.slice(0, 10)) : 'Belum pernah' }}</dd></div>
          <div><dt class="text-secondary">Token berlaku sampai</dt><dd>{{ data[name].token_expires_at ? formatDay(data[name].token_expires_at.slice(0, 10)) : '-' }}</dd></div>
          <div v-if="data[name].last_error" class="col-span-2"><dt class="text-secondary">Galat terakhir</dt><dd class="text-error">{{ data[name].last_error }}</dd></div>
        </dl>

        <div class="flex flex-wrap gap-2">
          <a v-if="data[name].configured && (!data[name].connected || data[name].status === 'expired')" :href="`/api/v1/admin/social-connections/${name}/connect`" :class="[action, 'bg-accent hover:bg-accent-hover']">
            <FaIcon name="link" :size="13" />{{ data[name].connected ? 'Hubungkan ulang' : 'Hubungkan' }}
          </a>
          <template v-if="data[name].connected">
            <template v-if="confirming === name">
              <button type="button" :disabled="busy" :class="[action, 'bg-error text-surface hover:bg-error/90']" @click="disconnect(name)">Ya, putuskan</button>
              <button type="button" :class="[action, 'hover:bg-accent-tint-15']" @click="confirming = ''">Batal</button>
            </template>
            <button v-else type="button" :class="[action, 'text-error hover:bg-error-surface']" @click="confirming = name">Putuskan</button>
          </template>
        </div>
        <p v-if="confirming === name" class="text-body-sm text-secondary">Token dihapus dari server. Cabut juga akses app di pengaturan akun {{ PLATFORMS[name] }}.</p>
      </li>
    </ul>
  </section>
</template>
