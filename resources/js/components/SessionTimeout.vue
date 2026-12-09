<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import AdminIcon from './AdminIcon.vue';
import api from '../utils/api';
import { useAuthStore } from '../stores/auth';

// D-205: peringatan 2 menit sebelum keluar otomatis. Server yang memutuskan (EnforceSessionLimits); komponen ini hanya membaca sisa
// waktu lewat GET /auth/session (tidak dihitung aktivitas) dan memperpanjang lewat POST ("Tetap masuk"). Aktivitas di tab lain ikut
// terbaca karena sisa waktu selalu diminta ulang ke server sebelum peringatan tampil.
const WARN = 120;
const router = useRouter();
const auth = useAuthStore();
const dialog = ref(null);
const reason = ref('idle');
const left = ref(0);
const busy = ref(false);
let checkTimer = null;
let tick = null;

const clock = computed(() => `${Math.floor(left.value / 60)}:${String(left.value % 60).padStart(2, '0')}`);

function schedule(seconds) {
    clearTimeout(checkTimer);
    // setTimeout tidak andal untuk jeda sangat panjang atau saat laptop tidur; periksa ulang paling lambat tiap jam.
    checkTimer = setTimeout(check, Math.min(Math.max(seconds, 5), 3600) * 1000);
}

function closeDialog() {
    clearInterval(tick);
    if (dialog.value?.open) dialog.value.close();
}

function openDialog(seconds) {
    left.value = seconds;
    clearInterval(tick);
    tick = setInterval(() => {
        left.value = Math.max(0, left.value - 1);
        if (left.value === 0) check();
    }, 1000);
    if (!dialog.value.open) dialog.value.showModal();
}

async function check() {
    try {
        const { data } = await api.get('/auth/session');
        const idle = data.data.idle_seconds_left;
        if (idle === null) {
            closeDialog();
            schedule(3600);
            return;
        }
        const max = data.data.max_seconds_left ?? Infinity;
        const soonest = Math.min(idle, max);
        reason.value = max <= idle ? 'max' : 'idle';
        if (soonest <= WARN) {
            openDialog(soonest);
            schedule(soonest + 2);
        } else {
            closeDialog();
            schedule(soonest - WARN);
        }
    } catch (e) {
        // 401: interceptor API sudah membawa ke halaman masuk beserta alasannya.
        if (e.response?.status === 401) closeDialog();
        else schedule(60);
    }
}

async function stay() {
    busy.value = true;
    try {
        await api.post('/auth/session');
        await check();
    } catch { /* 401 ditangani interceptor */ } finally {
        busy.value = false;
    }
}

async function leave() {
    closeDialog();
    clearTimeout(checkTimer);
    try {
        await auth.logout();
    } finally {
        router.push({ name: 'Login' });
    }
}

const onVisible = () => { if (document.visibilityState === 'visible') check(); };

onMounted(() => {
    check();
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    clearTimeout(checkTimer);
    clearInterval(tick);
    document.removeEventListener('visibilitychange', onVisible);
});
</script>

<template>
  <dialog
    ref="dialog"
    role="alertdialog"
    aria-labelledby="session-timeout-title"
    aria-describedby="session-timeout-text"
    class="m-auto w-[calc(100%-2rem)] max-w-md overflow-hidden rounded-3xl border border-border bg-surface p-0 text-primary shadow-float backdrop:bg-primary/40 backdrop:backdrop-blur-[2px]"
    @cancel.prevent
  >
    <div class="bg-background px-5 pb-4 pt-5 sm:px-6">
      <div class="flex items-center gap-3">
        <span class="flex size-10 shrink-0 items-center justify-center rounded-2xl bg-primary text-accent shadow-[inset_0_-2px_0_0_rgb(0_0_0/0.25)]" aria-hidden="true"><AdminIcon name="clock" :size="18" /></span>
        <h2 id="session-timeout-title" class="font-heading text-headline-sm">{{ reason === 'max' ? 'Batas login hampir habis' : 'Masih di sini?' }}</h2>
      </div>
    </div>
    <div class="px-5 py-4 sm:px-6">
      <p class="font-heading text-headline-lg tabular-nums" aria-hidden="true">{{ clock }}</p>
      <p id="session-timeout-text" class="mt-1 text-body-sm text-secondary">
        <template v-if="reason === 'max'">Akun ini sudah mencapai batas lama login dari role Anda dan akan keluar otomatis. Simpan pekerjaan Anda, lalu masuk lagi.</template>
        <template v-else>Tidak ada aktivitas beberapa waktu. Anda akan keluar otomatis kecuali memilih Tetap masuk.</template>
      </p>
    </div>
    <div class="flex flex-wrap justify-end gap-2 border-t border-border bg-background px-5 py-3 sm:px-6">
      <button type="button" class="inline-flex min-h-11 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]" @click="leave">
        <AdminIcon name="logout" :size="16" />Keluar sekarang
      </button>
      <button v-if="reason === 'idle'" type="button" :disabled="busy" class="inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-5 text-label-md text-primary transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60" autofocus @click="stay">
        <AdminIcon name="check" :size="16" />Tetap masuk
      </button>
      <button v-else type="button" class="inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-5 text-label-md text-primary transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97]" autofocus @click="closeDialog">
        Mengerti
      </button>
    </div>
  </dialog>
</template>
