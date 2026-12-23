<script setup>
import { computed, ref, watch } from 'vue';
import AdminIcon from '../AdminIcon.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// Kotak laporan AI (D-260): merangkum angka periode yang sudah diterapkan. Hasil tidak disimpan di server.
const props = defineProps({
    status: { type: Object, required: true },
    params: { type: Object, required: true },
    periodText: { type: String, required: true },
});

const MAX = 300;
const EXAMPLES = ['Ringkas performa periode ini', 'Produk mana yang naik dan turun?', 'Apa yang perlu saya perhatikan?'];
const prompt = ref('');
const busy = ref(false);
const error = ref('');
const result = ref(null);
const remaining = ref(props.status.remaining);
const copied = ref(false);
watch(() => props.status, (s) => { remaining.value = s.remaining; });
const blocked = computed(() => !props.status.enabled || remaining.value < 1);

async function send(text = prompt.value) {
    const request = text.trim() || EXAMPLES[0];
    if (busy.value || blocked.value) return;
    prompt.value = request;
    busy.value = true;
    error.value = '';
    copied.value = false;
    const period = props.periodText;
    try {
        const { data } = await api.post('/admin/reports/ai', { ...props.params, prompt: request }, { toast: false });
        result.value = { ...data.data.report, request, period };
        remaining.value = data.data.ai.remaining;
    } catch (e) {
        const err = apiError(e);
        // 503 dari kotak ini membawa alasan yang aman dibaca staf (batas harian, Claude gagal); selain itu pesan umum.
        const reason = e.response?.status === 503 && e.response.data?.success === false ? e.response.data.message : '';
        error.value = Object.values(err.fields).flat()[0] || reason || err.message;
    } finally {
        busy.value = false;
    }
}

async function copy() {
    const r = result.value;
    const list = (title, items) => (items.length ? `\n\n${title}\n${items.map((i) => `- ${i}`).join('\n')}` : '');
    try {
        await navigator.clipboard.writeText(`Laporan ${r.period}\n\n${r.summary}${list('Temuan', r.findings)}${list('Saran', r.suggestions)}`);
        copied.value = true;
    } catch {
        error.value = 'Teks tidak bisa disalin otomatis. Pilih teksnya lalu salin manual.';
    }
}
</script>

<template>
  <section class="min-w-0 rounded-card border border-border bg-surface p-4 shadow-card" aria-label="Laporan AI">
    <form class="flex flex-col gap-2 sm:flex-row sm:items-center" @submit.prevent="send()">
      <label class="flex min-w-0 flex-1 items-center gap-2">
        <AdminIcon name="sparkles" :size="20" class="shrink-0" />
        <span class="sr-only">Permintaan laporan AI</span>
        <input v-model="prompt" type="text" :maxlength="MAX" :disabled="busy || blocked" placeholder="Ringkas performa periode ini" class="h-11 w-full min-w-0 rounded-full border border-border bg-surface px-4 text-body-md disabled:cursor-not-allowed disabled:opacity-60" />
      </label>
      <button type="submit" class="inline-flex h-11 shrink-0 cursor-pointer items-center justify-center rounded-full bg-accent px-5 text-label-md text-primary transition-colors duration-[160ms] hover:bg-accent-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:cursor-not-allowed disabled:opacity-60" :disabled="busy || blocked">{{ busy ? 'Menulis...' : 'Buat laporan' }}</button>
    </form>

    <p v-if="!status.enabled" class="mt-2 text-body-sm text-secondary">Laporan AI belum aktif di server ini.</p>
    <template v-else>
      <div v-if="!result && !busy && !blocked" class="mt-3 flex flex-wrap gap-2">
        <button v-for="text in EXAMPLES" :key="text" type="button" class="min-h-9 rounded-full border border-border px-3 text-left text-body-sm text-secondary hover:border-secondary hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary pointer-coarse:min-h-11" @click="send(text)">{{ text }}</button>
      </div>
      <p class="mt-2 text-body-sm text-secondary">Memakai angka {{ periodText }}. Jangan menulis data pelanggan. Sisa hari ini {{ remaining }} dari {{ status.limit }}.</p>
    </template>
    <p v-if="error" role="alert" class="mt-2 text-body-sm text-error">{{ error }}</p>

    <div aria-live="polite" :aria-busy="busy">
      <div v-if="busy" class="mt-3 h-24 animate-pulse-soft rounded-xl bg-secondary-tint-12"><span class="sr-only">AI sedang menulis laporan</span></div>
      <article v-else-if="result" class="mt-3 rounded-xl bg-background p-4 text-body-md">
        <p class="text-body-sm text-secondary">{{ result.request }} · {{ result.period }}</p>
        <p class="mt-2 break-words">{{ result.summary }}</p>
        <template v-for="[title, items] in [['Temuan', result.findings], ['Saran', result.suggestions]]" :key="title">
          <template v-if="items.length">
            <h3 class="mt-3 text-label-md">{{ title }}</h3>
            <ul class="mt-1 list-disc space-y-1 break-words pl-5"><li v-for="(item, i) in items" :key="i">{{ item }}</li></ul>
          </template>
        </template>
        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-body-sm text-secondary">
          <span>Ditulis AI. Cocokkan dengan angka di atas sebelum mengambil keputusan.</span>
          <button type="button" class="inline-flex min-h-9 items-center gap-1.5 text-label-md text-primary underline underline-offset-4 pointer-coarse:min-h-11" @click="copy"><AdminIcon :name="copied ? 'check' : 'copy'" :size="16" />{{ copied ? 'Tersalin' : 'Salin teks' }}</button>
        </div>
      </article>
    </div>
  </section>
</template>
