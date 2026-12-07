<script setup>
import { computed, ref } from 'vue';
import AdminIcon from '../AdminIcon.vue';
import FaIcon from '../FaIcon.vue';
import AppModal from '../ui/AppModal.vue';
import { sourceLinks, trendReport } from '../../utils/sourceLinks';

// Baca riset tren (D-202): tampilan bacaan, bukan formulir. Menyetujui dan mengubah hanya untuk pemegang `marketing_trends.manage`;
// server tetap menjaga izinnya, tombol di sini hanya mengikuti.
const props = defineProps({
    row: { type: Object, default: null },
    canManage: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
    error: { type: String, default: '' },
});
const emit = defineEmits(['approve', 'edit']);

const modal = ref(null);
const dateTime = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const dateOnly = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });

const approved = computed(() => props.row?.status === 'approved');
const blocks = computed(() => trendReport(props.row?.body));
const findingCount = computed(() => blocks.value.filter((block) => block.kind === 'finding').length);
// Blok teks pertama yang berisi kalimat menjadi ringkasan pembuka (kotak bergaris biru).
const leadIndex = computed(() => blocks.value.findIndex((block) => block.kind === 'text' && block.text));

// Label sumber dari isi riset ("Instagram (https://...)") dipakai di daftar samping; sisanya memakai nama domain.
const labels = computed(() => new Map(blocks.value.flatMap((block) => (block.sources ?? []).filter((s) => s.label).map((s) => [s.url, s.label]))));
const sources = computed(() => sourceLinks(props.row?.sources).map((source) => {
    let path = '';
    try {
        path = source.url ? decodeURIComponent(new URL(source.url).pathname).replace(/\/$/, '') : '';
    } catch {
        path = '';
    }
    return { ...source, title: (source.url && labels.value.get(source.url)) || source.host || source.label, path };
}));
const author = computed(() => (props.row?.origin === 'hermes' ? 'Hermes (riset terjadwal)' : props.row?.creator || 'Akun yang sudah dihapus'));

// Kekuatan bukti dari Hermes ("kuat", "sedang", "lemah", "belum terverifikasi") diberi warna supaya cepat dipindai.
const evidenceTone = (value) => {
    if (/kuat|tinggi/i.test(value)) return 'bg-success-surface text-success';
    if (/sedang/i.test(value)) return 'bg-warning-surface text-warning';
    if (/lemah/i.test(value)) return 'bg-error-surface text-on-error-surface';
    return 'bg-secondary-tint-12 text-secondary';
};
const sentence = (text) => (text ? text[0].toUpperCase() + text.slice(1) : '');

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const btn = `inline-flex min-h-10 pointer-coarse:min-h-11 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnApprove = `inline-flex min-h-10 pointer-coarse:min-h-11 items-center gap-1.5 rounded-full bg-success px-4 text-label-md text-surface hover:bg-success/90 ${press}`;
const chip = 'inline-flex min-h-8 max-w-full items-center gap-1.5 rounded-full bg-info-surface px-3 text-label-sm text-info ring-1 ring-inset ring-info/20 transition-colors duration-200 hover:bg-info hover:text-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

defineExpose({ showModal: () => modal.value.showModal(), close: () => modal.value.close() });
</script>

<template>
  <AppModal ref="modal" variant="read" size="4xl" icon="chart" :title="row ? `Riset tren, Draf #${row.number}` : 'Riset tren'" :subtitle="row?.source_period ? `Data ${row.source_period}` : ''">
    <article v-if="row" class="text-body-sm" aria-label="Isi riset tren">
      <!-- Kepala: status persetujuan menentukan siapa yang bisa melihat, jadi berada paling atas. -->
      <header class="rounded-3xl bg-info-surface/60 p-5 ring-1 ring-inset ring-info/15 sm:p-6">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
          <span v-if="approved" class="inline-flex items-center gap-1.5 rounded-full bg-success px-3 py-1 text-label-sm text-surface"><FaIcon name="check" :size="12" />Disetujui</span>
          <span v-else class="inline-flex items-center gap-1.5 rounded-full bg-warning-surface px-3 py-1 text-label-sm text-warning ring-1 ring-inset ring-warning/30"><FaIcon name="clock" :size="12" />Menunggu persetujuan</span>
          <p class="text-body-sm text-secondary">
            <template v-if="approved">Oleh {{ row.reviewer || 'akun yang sudah dihapus' }}<template v-if="row.reviewed_at">, {{ dateTime.format(new Date(row.reviewed_at)) }}</template>. Terlihat oleh semua tim Draf Konten.</template>
            <template v-else>Sampai disetujui, hanya terlihat oleh Marketing, Admin Toko, dan Super Admin.</template>
          </p>
        </div>
        <h3 class="mt-3 max-w-3xl break-words font-heading text-headline-md leading-tight text-balance">{{ row.title }}</h3>
        <dl class="mt-4 flex flex-wrap gap-2">
          <div v-if="row.source_period" class="inline-flex items-center gap-1.5 rounded-full bg-surface px-3 py-1.5 ring-1 ring-inset ring-border"><dt class="sr-only">Periode data</dt><FaIcon name="calendar-check" :size="13" class="text-info" /><dd class="text-label-md">{{ row.source_period }}</dd></div>
          <div class="inline-flex items-center gap-1.5 rounded-full bg-surface px-3 py-1.5 ring-1 ring-inset ring-border"><dt class="sr-only">Jumlah temuan</dt><FaIcon name="lightbulb" :size="13" class="text-info" /><dd class="text-label-md tabular-nums">{{ findingCount }} temuan</dd></div>
          <div class="inline-flex items-center gap-1.5 rounded-full bg-surface px-3 py-1.5 ring-1 ring-inset ring-border"><dt class="sr-only">Jumlah sumber</dt><FaIcon name="link" :size="13" class="text-info" /><dd class="text-label-md tabular-nums">{{ sources.length }} sumber</dd></div>
        </dl>
      </header>

      <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-[minmax(0,1fr)_17rem]">
        <section aria-label="Isi riset" class="min-w-0 space-y-3">
          <template v-for="(block, index) in blocks" :key="index">
            <!-- Judul bagian: baris pendek tanpa isi di bawahnya ("5 ide", "Momen musiman") -->
            <h4 v-if="block.kind === 'text' && !block.text" class="flex items-center gap-2.5 pt-3 font-heading text-headline-sm first:pt-0">
              <span class="h-5 w-1 shrink-0 rounded-full bg-info" aria-hidden="true"></span>{{ block.heading }}
            </h4>

            <!-- Paragraf: yang pertama menjadi ringkasan pembuka, sisanya catatan berlabel ("Pola umum:") -->
            <div v-else-if="block.kind === 'text'" class="rounded-2xl p-4 sm:p-5" :class="index === leadIndex ? 'border-l-4 border-info bg-surface shadow-card ring-1 ring-inset ring-border' : 'bg-secondary-tint-12'">
              <p v-if="block.heading" class="mb-1 text-body-md font-semibold">{{ block.heading }}</p>
              <p class="whitespace-pre-line break-words text-body-md leading-relaxed" :class="index === leadIndex ? 'text-primary' : 'text-secondary'">
                <span v-if="block.label" class="font-semibold text-primary">{{ block.label }}: </span>{{ block.text }}
              </p>
              <div v-if="block.links.length" class="mt-3 flex flex-wrap gap-1.5">
                <a v-for="link in block.links" :key="link.url" :href="link.url" target="_blank" rel="noopener noreferrer" :title="link.url" :class="chip"><FaIcon name="link" :size="11" />{{ link.host }}</a>
              </div>
            </div>

            <!-- Temuan bernomor: judul, isi, lencana periode dan bukti, pelajaran, sumber -->
            <article v-else-if="block.kind === 'finding'" class="rounded-2xl bg-surface p-4 shadow-card ring-1 ring-inset ring-border motion-safe:animate-rise sm:p-5" :style="{ animationDelay: `${Math.min(index, 8) * 35}ms` }">
              <div class="flex items-start gap-3.5">
                <span class="grid size-8 shrink-0 place-items-center rounded-xl bg-info text-label-md tabular-nums text-surface" aria-hidden="true">{{ block.number }}</span>
                <div class="min-w-0 flex-1">
                  <h4 class="break-words text-body-lg font-semibold leading-snug text-pretty"><span class="sr-only">Temuan {{ block.number }}: </span>{{ block.title }}</h4>
                  <p v-if="block.text" class="mt-1.5 break-words text-body-md leading-relaxed text-secondary">{{ block.text }}</p>
                  <ul v-if="block.meta.length" class="mt-3 flex flex-wrap gap-1.5" aria-label="Keterangan">
                    <li v-for="item in block.meta" :key="item.key" class="inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-1 text-label-sm" :class="item.key === 'Bukti' ? evidenceTone(item.value) : 'bg-secondary-tint-12 text-secondary'">
                      <FaIcon :name="item.key === 'Bukti' ? 'scale-balanced' : 'clock'" :size="11" class="shrink-0" /><span class="break-words">{{ item.key }}: {{ item.value }}</span>
                    </li>
                  </ul>
                  <p v-for="takeaway in block.takeaways" :key="takeaway.text" class="mt-3 flex gap-2.5 rounded-xl bg-accent-tint-15 px-3.5 py-2.5 text-body-md leading-relaxed">
                    <FaIcon name="lightbulb" :size="14" class="mt-1 shrink-0 text-primary" />
                    <span class="min-w-0 break-words"><span class="font-semibold">{{ takeaway.label }}.</span> {{ sentence(takeaway.text) }}</span>
                  </p>
                  <div v-if="block.sources.length" class="mt-3 flex flex-wrap gap-1.5">
                    <a v-for="source in block.sources" :key="source.url" :href="source.url" target="_blank" rel="noopener noreferrer" :title="source.url" :class="chip"><FaIcon name="link" :size="11" />{{ source.label || source.host }}</a>
                  </div>
                </div>
              </div>
            </article>

            <!-- Daftar berbutir ("- Natal: 25 Des ...") -->
            <ul v-else-if="block.kind === 'list'" class="divide-y divide-border rounded-2xl bg-surface px-4 ring-1 ring-inset ring-border sm:px-5">
              <li v-for="(item, i) in block.items" :key="i" class="flex gap-3 py-3">
                <span class="mt-2 size-1.5 shrink-0 rounded-full bg-info" aria-hidden="true"></span>
                <div class="min-w-0 flex-1">
                  <p class="break-words text-body-md leading-relaxed text-secondary"><span v-if="item.label" class="font-semibold text-primary">{{ item.label }}: </span>{{ item.text }}</p>
                  <div v-if="item.links.length" class="mt-2 flex flex-wrap gap-1.5">
                    <a v-for="link in item.links" :key="link.url" :href="link.url" target="_blank" rel="noopener noreferrer" :title="link.url" :class="chip"><FaIcon name="link" :size="11" />{{ link.host }}</a>
                  </div>
                </div>
              </li>
            </ul>
          </template>
          <p v-if="!blocks.length" class="rounded-2xl border border-dashed border-border px-4 py-8 text-center text-secondary">Riset ini belum punya isi.</p>
        </section>

        <aside class="min-w-0 space-y-space-md lg:sticky lg:top-0">
          <section aria-labelledby="trend-sources" class="rounded-2xl bg-surface p-2 ring-1 ring-inset ring-border">
            <h4 id="trend-sources" class="flex items-center justify-between px-2.5 pb-1 pt-2 text-label-md">Sumber<span class="rounded-full bg-info-surface px-2 text-label-sm tabular-nums text-info">{{ sources.length }}</span></h4>
            <ul v-if="sources.length">
              <li v-for="(source, index) in sources" :key="index">
                <a v-if="source.url" :href="source.url" target="_blank" rel="noopener noreferrer" :title="source.url" class="flex min-h-12 items-center gap-3 rounded-xl px-2.5 py-2 transition-colors duration-200 hover:bg-info-surface focus-visible:outline-2 focus-visible:outline-primary">
                  <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-info-surface text-label-md uppercase text-info" aria-hidden="true">{{ (source.host || '?')[0] }}</span>
                  <span class="min-w-0 flex-1">
                    <span class="block truncate text-label-md">{{ source.title }}</span>
                    <span class="block truncate text-label-sm text-secondary">{{ source.host }}{{ source.path }}</span>
                  </span>
                </a>
                <p v-else class="px-2.5 py-2 text-body-sm">{{ source.label }}</p>
              </li>
            </ul>
            <p v-else class="px-2.5 pb-2.5 text-secondary">Belum ada sumber.</p>
          </section>

          <dl class="grid gap-3 rounded-2xl bg-secondary-tint-12 p-4">
            <div class="flex items-start gap-2.5"><FaIcon name="users" :size="14" class="mt-1 shrink-0 text-secondary" /><div><dt class="text-label-sm text-secondary">Disusun oleh</dt><dd class="text-label-md">{{ author }}</dd></div></div>
            <div class="flex items-start gap-2.5"><FaIcon name="calendar-check" :size="14" class="mt-1 shrink-0 text-secondary" /><div><dt class="text-label-sm text-secondary">Dibuat</dt><dd class="text-label-md">{{ dateOnly.format(new Date(row.created_at)) }}</dd></div></div>
            <div v-if="row.scheduled_on" class="flex items-start gap-2.5"><FaIcon name="clock" :size="14" class="mt-1 shrink-0 text-secondary" /><div><dt class="text-label-sm text-secondary">Jadwal tinjau</dt><dd class="text-label-md">{{ dateOnly.format(new Date(`${row.scheduled_on}T00:00:00`)) }}</dd></div></div>
          </dl>
        </aside>
      </div>
    </article>

    <template #footer>
      <p v-if="error" role="alert" class="mr-auto self-center text-body-sm text-on-error-surface">{{ error }}</p>
      <button type="button" :class="btn" @click="modal.close()">Tutup</button>
      <button v-if="canManage && row" type="button" :class="btn" @click="emit('edit', row)"><AdminIcon name="edit" :size="16" />Ubah</button>
      <button v-if="canManage && row && !approved" type="button" :disabled="busy" :aria-busy="busy" :class="btnApprove" @click="emit('approve', row)"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyetujui…' : 'Setujui' }}</button>
    </template>
  </AppModal>
</template>
