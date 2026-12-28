<script setup>
import { computed, ref } from 'vue';
import { openMedia } from '../../composables/useMediaViewer';
import AdminIcon from '../AdminIcon.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// Link preview Studio Video (5 Des 2026): link rahasia 7 hari untuk orang di luar dashboard, tanpa login, maksimal 5 komentar
// anonim per link (teks + gambar WebP). Komentar tidak otomatis jadi revisi: tim menekan "Jadikan revisi" lalu meninjau kotak revisi.
const props = defineProps({
    studioId: { type: String, required: true },
    links: { type: Object, required: true },
    // Kotak revisi sedang terbuka (preview siap ditinjau, butuh jawaban, atau gagal) dan akun ini boleh merevisi.
    canRevise: { type: Boolean, default: false },
});
const emit = defineEmits(['update:links', 'use']);

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const btn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary bg-surface px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const dateTime = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const fmt = (d) => dateTime.format(new Date(d));
const clock = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;

const active = computed(() => props.links.items.filter((l) => l.active));
const inactive = computed(() => props.links.items.filter((l) => !l.active));
const showOld = ref(false);
const error = ref('');
const creating = ref(false);
const confirmRevoke = ref(null);
const copied = ref(null);
const using = ref(null);

async function create() {
    creating.value = true;
    error.value = '';
    try {
        const { data } = await api.post(`/admin/studio-videos/${props.studioId}/links`, {}, { toast: 'Link preview dibuat.' });
        emit('update:links', data.data.links);
        const fresh = data.data.links.items.find((l) => l.active);
        if (fresh) copy(fresh);
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        creating.value = false;
    }
}

async function copy(link) {
    try {
        await navigator.clipboard.writeText(link.url);
        copied.value = link.id;
        setTimeout(() => { if (copied.value === link.id) copied.value = null; }, 1800);
    } catch {
        error.value = 'Tidak bisa menyalin otomatis. Pilih link lalu salin manual.';
    }
}

async function revoke(link) {
    // Dua langkah: tekan pertama minta konfirmasi di tempat, tekan kedua mencabut.
    if (confirmRevoke.value !== link.id) {
        confirmRevoke.value = link.id;
        return;
    }
    error.value = '';
    try {
        const { data } = await api.delete(`/admin/studio-videos/${props.studioId}/links/${link.id}`, { toast: 'Link dicabut.' });
        emit('update:links', data.data.links);
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        confirmRevoke.value = null;
    }
}

async function useComment(c) {
    using.value = c.id;
    error.value = '';
    try {
        const { data } = await api.post(`/admin/studio-videos/${props.studioId}/link-comments/${c.id}/use`);
        const where = [c.at_seconds !== null ? `detik ${clock(c.at_seconds)}` : null, c.video_label].filter(Boolean).join(', ');
        let text = `Komentar link preview${where ? ` (${where})` : ''}: ${c.body}`;
        if (data.data.asset) text += `\nGambar komentar (lihat bahan): ${data.data.asset}`;
        emit('use', { item: data.data.item, links: data.data.links, text });
    } catch (e) {
        error.value = apiError(e).message;
    } finally {
        using.value = null;
    }
}
</script>

<template>
  <section class="rounded-3xl border border-border bg-surface p-space-md shadow-card" aria-labelledby="studio-links">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 id="studio-links" class="flex items-center gap-2 text-label-md"><AdminIcon name="eye" :size="18" />Link preview</h2>
      <button v-if="links.can_manage" type="button" :disabled="creating" :aria-busy="creating" :class="btn" @click="create">
        <AdminIcon name="plus" :size="16" />{{ creating ? 'Membuat...' : 'Buat link' }}
      </button>
    </div>
    <p class="mt-1 text-body-sm text-secondary">Siapa pun yang memegang link bisa menonton video terbaru tanpa login dan memberi {{ links.max_comments }} komentar dengan gambar. Berlaku {{ links.valid_days }} hari.</p>

    <p v-if="error" role="alert" class="mt-space-sm rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

    <!-- Link aktif -->
    <ul v-if="active.length" class="mt-space-sm space-y-2">
      <li v-for="link in active" :key="link.id" class="rounded-2xl bg-background px-3 py-2.5">
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
          <p class="text-label-md">Link {{ link.number }}</p>
          <p class="text-label-sm tabular-nums text-secondary">{{ link.comments }}/{{ links.max_comments }} komentar</p>
        </div>
        <p class="text-body-sm text-secondary">Sampai {{ fmt(link.expires_at) }}<template v-if="link.creator">, dibuat {{ link.creator }}</template></p>
        <div v-if="link.url" class="mt-2 flex flex-wrap gap-2">
          <button type="button" :class="`${btn} min-h-10`" @click="copy(link)">
            <AdminIcon :name="copied === link.id ? 'check' : 'copy'" :size="16" />{{ copied === link.id ? 'Tersalin' : 'Salin link' }}
          </button>
          <a :href="link.url" target="_blank" rel="noopener noreferrer" :class="`${btn} min-h-10`"><AdminIcon name="eye" :size="16" />Buka</a>
          <button type="button" :class="`${btn} min-h-10 ${confirmRevoke === link.id ? 'border-error bg-error-surface text-on-error-surface' : 'text-error'}`" @click="revoke(link)" @blur="confirmRevoke = null">
            <AdminIcon name="x" :size="16" />{{ confirmRevoke === link.id ? 'Yakin cabut?' : 'Cabut' }}
          </button>
        </div>
      </li>
    </ul>
    <p v-else class="mt-space-sm rounded-2xl border border-dashed border-border px-3 py-3 text-body-sm text-secondary">
      {{ links.can_manage ? 'Belum ada link aktif. Buat link lalu kirim ke orang yang ingin dimintai pendapat.' : 'Belum ada link aktif.' }}
    </p>

    <button v-if="inactive.length" type="button" :class="`${btn} mt-2 min-h-10 border-border`" :aria-expanded="showOld" @click="showOld = !showOld">
      <AdminIcon name="chevron-down" :size="16" :class="['transition-transform duration-200 ease-out-strong', showOld ? 'rotate-180' : '']" />{{ inactive.length }} link tidak aktif
    </button>
    <ul v-if="showOld" class="mt-2 space-y-1 text-body-sm text-secondary">
      <li v-for="link in inactive" :key="link.id">Link {{ link.number }}: {{ link.revoked_at ? `dicabut ${fmt(link.revoked_at)}` : `kedaluwarsa ${fmt(link.expires_at)}` }}, {{ link.comments }} komentar</li>
    </ul>

    <!-- Komentar dari semua link -->
    <div v-if="links.comments.length" class="mt-space-md border-t border-border pt-space-sm">
      <h3 class="flex items-center gap-2 text-label-md"><AdminIcon name="chat" :size="16" />Komentar ({{ links.comments.length }})</h3>
      <p v-if="!canRevise" class="mt-1 text-body-sm text-secondary">"Jadikan revisi" tersedia saat preview siap ditinjau.</p>
      <ol class="mt-2 space-y-2">
        <li v-for="c in links.comments" :key="c.id" class="rounded-2xl border border-border px-3 py-2.5" :class="c.used_at ? 'bg-background/60' : 'bg-surface'">
          <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-label-sm text-secondary">
            <span v-if="c.at_seconds !== null" class="rounded-full bg-primary px-2 py-0.5 tabular-nums text-surface">{{ clock(c.at_seconds) }}</span>
            <span>{{ [c.video_label, `link ${c.link}`, fmt(c.created_at)].filter(Boolean).join(', ') }}</span>
          </p>
          <p class="mt-1 whitespace-pre-line break-words text-body-sm">{{ c.body }}</p>
          <a v-if="c.attachment_url" :href="c.attachment_url" target="_blank" rel="noopener" @click.prevent="openMedia([{ url: c.attachment_url, label: 'Gambar lampiran komentar' }], 0, $event.currentTarget)" class="mt-2 block w-fit overflow-hidden rounded-xl border border-border focus-visible:outline-2 focus-visible:outline-primary">
            <img :src="c.attachment_url" alt="Gambar lampiran komentar" loading="lazy" class="max-h-40 w-auto object-contain" />
          </a>
          <p v-if="c.used_at" class="mt-2 flex items-center gap-1.5 text-label-sm text-success"><AdminIcon name="check" :size="14" />Dipakai untuk revisi{{ c.used_by ? ` oleh ${c.used_by}` : '' }}</p>
          <button v-else-if="canRevise" type="button" :disabled="using !== null" :aria-busy="using === c.id" :class="`${btn} mt-2 min-h-10`" @click="useComment(c)">
            <AdminIcon name="undo" :size="16" />{{ using === c.id ? 'Menyiapkan...' : 'Jadikan revisi' }}
          </button>
        </li>
      </ol>
    </div>
  </section>
</template>
