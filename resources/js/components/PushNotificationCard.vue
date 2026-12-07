<script setup>
import { onMounted, ref } from 'vue';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { currentSubscription, disablePush, enablePush, needsIosInstall, pushSupported } from '../utils/webPush';
import AdminIcon from './AdminIcon.vue';

// Notifikasi HP untuk perangkat ini (D-202). Kartu hanya tampil bila Super Admin menyalakan push.admin_enabled dan
// kunci VAPID sudah ada. Izin browser hanya diminta dari tombol, tidak pernah otomatis.
const enabled = ref(false);
const publicKey = ref('');
// unsupported | ios-install | blocked | off | on
const state = ref('off');
const busy = ref(false);
const error = ref('');
const info = ref('');

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';

async function refresh() {
    if (!pushSupported()) {
        state.value = needsIosInstall() ? 'ios-install' : 'unsupported';
        return;
    }
    if (Notification.permission === 'denied') {
        state.value = 'blocked';
        return;
    }
    state.value = (await currentSubscription()) ? 'on' : 'off';
}

onMounted(async () => {
    try {
        const { data } = await api.get('/admin/push');
        enabled.value = data.data.enabled;
        publicKey.value = data.data.public_key || '';
        if (enabled.value) await refresh();
    } catch {
        // Gagal memeriksa: kartu tetap tersembunyi.
    }
});

async function run(action) {
    busy.value = true;
    error.value = '';
    info.value = '';
    try {
        await action();
    } catch (e) {
        error.value = e?.response ? apiError(e).message : 'Browser menolak mengaktifkan notifikasi. Coba lagi, atau periksa izin notifikasi situs ini.';
    } finally {
        busy.value = false;
        await refresh();
    }
}

const enable = () => run(async () => {
    const result = await enablePush(publicKey.value);
    if (result === 'granted') info.value = 'Notifikasi aktif di perangkat ini.';
});
const disable = () => run(async () => {
    await disablePush();
    info.value = 'Notifikasi di perangkat ini dimatikan.';
});
const test = () => run(async () => {
    await api.post('/admin/push/test', {}, { toast: false });
    info.value = 'Notifikasi uji dikirim. Biasanya muncul dalam beberapa detik.';
});
</script>

<template>
  <section v-if="enabled" class="animate-rise rounded-card border border-border bg-surface p-6 shadow-card" style="animation-delay: 295ms" aria-labelledby="push-title">
    <div class="flex items-start gap-3">
      <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-accent-tint-15" aria-hidden="true"><AdminIcon name="bell" :size="18" /></span>
      <div>
        <h2 id="push-title" class="font-heading text-headline-sm">Notifikasi di perangkat ini</h2>
        <p class="text-body-sm text-secondary">Notifikasi lonceng muncul di HP atau laptop ini walaupun dashboard sedang ditutup. Jenis yang Anda matikan di bawah juga tidak dikirim ke sini.</p>
      </div>
    </div>

    <div class="mt-4 space-y-3" aria-live="polite">
      <p v-if="state === 'on'" class="flex items-center gap-2 rounded-2xl bg-success-surface px-4 py-3 text-body-sm text-success"><AdminIcon name="check" :size="16" />Aktif di perangkat ini.</p>
      <p v-else-if="state === 'ios-install'" class="rounded-2xl bg-accent-tint-15 px-4 py-3 text-body-sm">Di iPhone atau iPad (iOS 16.4 ke atas), pasang Tuffero Admin dulu: buka di Safari, ketuk <strong>Bagikan</strong>, pilih <strong>Tambahkan ke Layar Utama</strong>, lalu buka dari ikon itu dan aktifkan di sini.</p>
      <p v-else-if="state === 'unsupported'" class="rounded-2xl bg-accent-tint-15 px-4 py-3 text-body-sm">Browser ini tidak mendukung notifikasi. Buka di Chrome, Edge, Firefox, atau Safari versi terbaru.</p>
      <p v-else-if="state === 'blocked'" class="rounded-2xl bg-accent-tint-15 px-4 py-3 text-body-sm">Notifikasi untuk situs ini diblokir di pengaturan browser. Izinkan notifikasi untuk situs ini, lalu muat ulang halaman.</p>

      <p class="text-body-sm text-secondary">Yang tampil di layar kunci hanya judul singkat, tanpa ringkasan atau data pelanggan.</p>

      <div class="flex flex-wrap gap-2">
        <button v-if="state === 'off'" type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-primary px-5 text-label-md text-surface hover:bg-primary/90 ${press}`" @click="enable"><AdminIcon name="bell" :size="16" />Aktifkan notifikasi</button>
        <template v-if="state === 'on'">
          <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-primary px-5 text-label-md text-surface hover:bg-primary/90 ${press}`" @click="test"><AdminIcon name="play" :size="16" />Kirim notifikasi uji</button>
          <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full border border-secondary px-5 text-label-md hover:bg-accent-tint-15 ${press}`" @click="disable"><AdminIcon name="x" :size="16" />Matikan di perangkat ini</button>
        </template>
      </div>

      <p v-if="info" class="text-body-sm text-success">{{ info }}</p>
      <p v-if="error" role="alert" class="text-body-sm text-error">{{ error }}</p>
    </div>
  </section>
</template>
