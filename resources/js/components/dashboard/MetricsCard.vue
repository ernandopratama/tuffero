<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AdminIcon from '../AdminIcon.vue';
import { formatDate } from '../../utils/datetime';
import { rupiahCompact } from '../../utils/orderLabels';

// Kartu "Metrik utama" halaman Laporan (D-259): kotak angka yang bisa dicentang (paling banyak 2) dan grafik garis dengan garis
// pembanding putus-putus. Dua satuan memakai dua skala: metrik pertama di kiri, kedua di kanan (keputusan pengguna 23 Des 2026).
// Dua metrik bersatuan sama memakai satu skala. Nilai null memutus garis (belum terjadi atau tidak dicatat).
const props = defineProps({
    metrics: { type: Object, required: true },
    periodText: { type: String, required: true },
    updatedAt: { type: String, required: true },
});

const INTERVALS = 4;
const SLOTS = [
    { line: 'text-accent', dot: 'bg-accent', tile: 'border-accent bg-accent-tint-12', chip: 'bg-accent text-primary' },
    { line: 'text-info', dot: 'bg-info', tile: 'border-info bg-info/8', chip: 'bg-info text-surface' },
];
const ICONS = { revenue: 'wallet', units: 'box', orders: 'receipt', average: 'tag', visitors: 'eye', conversion: 'chart', net: 'document', refunded: 'undo', shipping_subsidy: 'truck' };
const slotOf = (key) => SLOTS[picked.value.indexOf(key)];
// Naik belum tentu baik untuk dua metrik ini, jadi perubahannya tanpa warna hijau atau merah.
const NEUTRAL = ['refunded', 'shipping_subsidy'];

// Tiap slot (warna) menyimpan satu metrik; metrik yang bertahan tidak berganti warna saat pasangannya diganti.
const picked = ref([]);
let latest = 0;
watch(() => props.metrics.items.map((m) => m.key).join(), () => {
    const keys = props.metrics.items.map((m) => m.key);
    if (!picked.value.length || picked.value.some((k) => k && !keys.includes(k))) picked.value = keys.slice(0, 2);
}, { immediate: true });

function toggle(key) {
    const slot = picked.value.indexOf(key);
    const next = [picked.value[0] ?? null, picked.value[1] ?? null];
    if (slot >= 0) {
        if (next[1 - slot] === null) return; // minimal satu metrik tampil
        next[slot] = null;
        latest = 1 - slot;
    } else {
        const free = next.indexOf(null);
        const target = free >= 0 ? free : 1 - latest; // sudah dua: ganti yang lebih dulu dipilih
        next[target] = key;
        latest = target;
    }
    picked.value = next;
}

const nf = (v, digits = 0) => Number(v).toLocaleString('id-ID', { maximumFractionDigits: digits });
const rupiah = (v) => `${v < 0 ? '-' : ''}Rp${nf(Math.abs(v))}`;
const full = (v, format) => (v === null || v === undefined ? '–' : format === 'rupiah' ? rupiah(v) : format === 'percent' ? `${nf(v, 2)}%` : nf(v));
const short = (v, format) => (format === 'rupiah' ? (v === 0 ? 'Rp0' : rupiahCompact(v)) : format === 'percent' ? `${nf(v, 2)}%` : nf(v));

function delta(m) {
    const plain = 'bg-secondary-tint-12 text-secondary';
    if (m.total === null || m.previous_total === null) return { text: 'Tanpa pembanding', tone: plain };
    if (m.previous_total <= 0 || m.total < 0) return { text: `Sebelumnya ${full(m.previous_total, m.format)}`, tone: plain };
    const change = ((m.total - m.previous_total) / m.previous_total) * 100;
    const text = `${change > 0 ? '▲' : change < 0 ? '▼' : ''} ${nf(Math.abs(change), 1)}%`.trim();
    const spoken = `${change > 0 ? 'naik' : change < 0 ? 'turun' : 'tetap'} ${nf(Math.abs(change), 1)} persen dari periode sebelumnya`;
    return { text, spoken, tone: change === 0 || NEUTRAL.includes(m.key) ? plain : change > 0 ? 'bg-success-surface text-success' : 'bg-error-surface text-error' };
}

const series = computed(() => picked.value
    .map((key, slot) => ({ slot, metric: props.metrics.items.find((m) => m.key === key) }))
    .filter((s) => s.metric)
    .map(({ slot, metric }) => ({ ...metric, ...SLOTS[slot] })));

// Skala rapi. Kedua sumbu memakai jumlah selang dan garis nol yang sama, supaya garis bantu berlaku untuk keduanya.
const niceStep = (raw, whole) => {
    const need = raw > 0 ? raw : whole ? 1 : 0.25;
    const pow = 10 ** Math.floor(Math.log10(need));
    return [1, 2, 2.5, 5, 10].map((m) => Number((m * pow).toPrecision(6))).find((s) => s >= need - 1e-9 && (!whole || Number.isInteger(s))) ?? 1;
};
const axes = computed(() => {
    const groups = [];
    for (const s of series.value) {
        let g = groups.find((x) => x.format === s.format);
        if (!g) groups.push(g = { format: s.format, keys: [], values: [0] });
        g.keys.push(s.key);
        g.values.push(...s.values, ...s.previous_values);
    }
    const ranges = groups.map((g) => {
        const values = g.values.filter((v) => v !== null);
        return { ...g, max: Math.max(...values), min: Math.min(...values), whole: g.format !== 'percent' };
    });
    // Jumlah selang di bawah nol yang membuang ruang paling sedikit.
    let best = null;
    for (let below = 0; below < INTERVALS; below++) {
        if (below === 0 && ranges.some((r) => r.min < 0)) continue;
        const steps = ranges.map((r) => niceStep(Math.max(r.max / (INTERVALS - below), below ? -r.min / below : 0), r.whole));
        const cost = steps.reduce((sum, s, i) => sum + s / Math.max(ranges[i].max - ranges[i].min, 1e-9), 0);
        if (!best || cost < best.cost) best = { below, steps, cost };
    }
    return ranges.map((r, i) => {
        const step = best.steps[i];
        const bottom = -best.below * step;
        return {
            ...r,
            y: (v) => 100 - ((v - bottom) / (INTERVALS * step)) * 100,
            ticks: Array.from({ length: INTERVALS + 1 }, (_, k) => short(Number((bottom + (INTERVALS - k) * step).toPrecision(12)), r.format)),
        };
    });
});
const axisOf = (s) => axes.value.find((a) => a.keys.includes(s.key));

const count = computed(() => props.metrics.labels.length);
const xOf = (i) => (count.value === 1 ? 50 : (i / (count.value - 1)) * 100);
const path = (values, y) => {
    let d = '';
    let open = false;
    values.forEach((v, i) => {
        if (v === null) { open = false; return; }
        const alone = !open && (values[i + 1] ?? null) === null;
        d += `${open ? 'L' : 'M'}${xOf(i).toFixed(3)},${y(v).toFixed(3)}${alone ? 'h0.01' : ''}`;
        open = true;
    });
    return d;
};
// Bidang tipis di bawah garis; tiap ruas yang terputus ditutup sendiri ke garis nol.
const area = (values, y) => {
    let d = '';
    let from = null;
    values.forEach((v, i) => {
        if (v === null) return;
        if (from === null) { from = i; d += `M${xOf(i).toFixed(3)},${y(0).toFixed(3)}`; }
        d += `L${xOf(i).toFixed(3)},${y(v).toFixed(3)}`;
        if ((values[i + 1] ?? null) === null) { d += `V${y(0).toFixed(3)}Z`; from = null; }
    });
    return d;
};
// Titik tanpa tetangga tidak membentuk garis, jadi digambar sebagai titik.
const loners = (values) => values.flatMap((v, i) => (v !== null && (values[i - 1] ?? null) === null && (values[i + 1] ?? null) === null ? [i] : []));
const lines = computed(() => series.value.map((s) => {
    const { y } = axisOf(s);
    return { ...s, y, now: path(s.values, y), before: path(s.previous_values, y), area: area(s.values, y), loners: loners(s.values) };
}));
// Grafik mini tiap kotak: skala sendiri, hanya bentuk naik turunnya.
const sparks = computed(() => Object.fromEntries(props.metrics.items.map((m) => {
    const values = m.values.filter((v) => v !== null);
    const [min, max] = [Math.min(0, ...values), Math.max(0, ...values)];
    return [m.key, max > min ? path(m.values, (v) => 94 - ((v - min) / (max - min)) * 88) : ''];
})));
const empty = computed(() => series.value.every((s) => [...s.values, ...s.previous_values].every((v) => !v)));

// Label sumbu mengikuti lebar grafik, supaya tidak bertumpuk di HP.
const plot = ref(null);
const plotWidth = ref(0);
const strip = ref(null);
const canPrev = ref(false);
const canNext = ref(false);
const updateArrows = () => {
    const el = strip.value;
    if (!el) return;
    canPrev.value = el.scrollLeft > 4;
    canNext.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
};
const slide = (dir) => strip.value.scrollBy({ left: dir * strip.value.clientWidth * 0.8, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
let observer;
onMounted(() => {
    observer = new ResizeObserver(() => { plotWidth.value = plot.value?.clientWidth ?? 0; updateArrows(); });
    observer.observe(plot.value);
    observer.observe(strip.value);
    plotWidth.value = plot.value.clientWidth;
    updateArrows();
});
onBeforeUnmount(() => observer?.disconnect());
watch(() => props.metrics, () => nextTick(updateArrows));
const every = computed(() => Math.ceil(count.value / Math.max(2, Math.min(12, Math.floor(plotWidth.value / 64) || 6))));

// Garis bidik dan tooltip: mouse, sentuh, atau panah kiri/kanan saat grafik difokus.
const active = ref(null);
watch(() => props.metrics, () => { active.value = null; });
function pick(e) {
    const box = e.currentTarget.getBoundingClientRect();
    active.value = Math.min(count.value - 1, Math.max(0, Math.round(((e.clientX - box.left) / box.width) * (count.value - 1))));
}
function onKey(e) {
    const last = count.value - 1;
    if (e.key === 'ArrowLeft') active.value = Math.max(0, (active.value ?? last + 1) - 1);
    else if (e.key === 'ArrowRight') active.value = Math.min(last, (active.value ?? -1) + 1);
    else if (e.key === 'Escape') active.value = null;
    else return;
    e.preventDefault();
}
const dateFmt = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
const compareText = computed(() => {
    const [from, to] = [props.metrics.compare.from, props.metrics.compare.to].map((d) => dateFmt.format(new Date(`${d}T00:00:00Z`)));
    return from === to ? from : `${from} – ${to}`;
});
const sinceText = computed(() => props.metrics.visitors_since && dateFmt.format(new Date(`${props.metrics.visitors_since}T00:00:00Z`)));
const spoken = computed(() => (active.value === null ? '' : `${props.metrics.labels[active.value]}. ${series.value.map((s) => `${s.name} ${full(s.values[active.value], s.format)}, sebelumnya ${full(s.previous_values[active.value], s.format)}`).join('. ')}`));
</script>

<template>
  <section class="min-w-0 rounded-card border border-border bg-surface p-6 shadow-card max-sm:p-4" aria-labelledby="metrics-title">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 id="metrics-title" class="font-heading text-headline-sm">Metrik utama</h2>
        <p class="text-body-sm text-secondary">{{ periodText }} · dibandingkan dengan {{ compareText }}</p>
        <p class="text-body-sm text-secondary">Diperbarui {{ formatDate(updatedAt) }}</p>
      </div>
      <slot name="action"></slot>
    </div>
    <p v-if="$slots.error" role="alert" class="mt-2 text-body-sm text-error"><slot name="error"></slot></p>

    <div class="mt-5 flex min-h-9 items-center justify-between gap-3">
      <p id="metrics-hint" class="text-body-sm text-secondary">Pilih paling banyak 2 metrik untuk grafik</p>
      <div v-if="canPrev || canNext" class="flex shrink-0 gap-2">
        <button type="button" class="grid size-9 cursor-pointer place-items-center rounded-full border border-border bg-surface transition-[background-color,scale] duration-150 ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-40 pointer-coarse:size-11" aria-label="Metrik sebelumnya" :disabled="!canPrev" @click="slide(-1)"><AdminIcon name="chevron-left" :size="16" /></button>
        <button type="button" class="grid size-9 cursor-pointer place-items-center rounded-full border border-border bg-surface transition-[background-color,scale] duration-150 ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-40 pointer-coarse:size-11" aria-label="Metrik berikutnya" :disabled="!canNext" @click="slide(1)"><AdminIcon name="chevron-right" :size="16" /></button>
      </div>
    </div>
    <!-- Lebar kotak dibagi rata dari lebar kartu, jadi tidak ada kotak yang terpotong di tablet dan desktop. -->
    <div class="@container mt-3">
      <div ref="strip" class="relative grid snap-x snap-mandatory auto-cols-[13rem] grid-flow-col gap-3 overflow-x-auto [scrollbar-width:none] @xl:auto-cols-[calc((100%-1.5rem)/3)] @3xl:auto-cols-[calc((100%-2.25rem)/4)]" role="group" aria-labelledby="metrics-hint" @scroll.passive="updateArrows">
        <button
          v-for="m in metrics.items"
          :key="m.key"
          type="button"
          role="checkbox"
          :aria-checked="picked.includes(m.key)"
          class="flex min-w-0 cursor-pointer snap-start flex-col rounded-2xl border p-4 text-left transition-[background-color,border-color] duration-[160ms] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
          :class="slotOf(m.key)?.tile ?? 'border-border bg-surface hover:border-secondary/50 hover:bg-background'"
          @click="toggle(m.key)"
        >
          <span class="flex items-center justify-between gap-2" aria-hidden="true">
            <span class="grid size-9 place-items-center rounded-xl transition-colors duration-[160ms]" :class="slotOf(m.key)?.chip ?? 'bg-secondary-tint-12 text-secondary'"><AdminIcon :name="ICONS[m.key] ?? 'chart'" :size="18" /></span>
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="h-6 w-20 overflow-visible" :class="slotOf(m.key)?.line ?? 'text-secondary/50'" fill="none"><path :d="sparks[m.key]" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" /></svg>
            <span class="grid size-5 place-items-center rounded-full border transition-colors duration-[160ms]" :class="slotOf(m.key) ? ['border-transparent', slotOf(m.key).chip] : 'border-secondary/50'"><AdminIcon v-if="slotOf(m.key)" name="check" :size="12" /></span>
          </span>
          <span class="mt-3 block truncate text-body-sm text-secondary">{{ m.name }}</span>
          <span class="mt-0.5 block truncate text-headline-sm tabular-nums">{{ full(m.total, m.format) }}</span>
          <span class="mt-2 flex">
            <span class="shrink-0 whitespace-nowrap rounded-full px-2 py-0.5 text-body-sm font-medium tabular-nums" :class="delta(m).tone"><span :aria-hidden="delta(m).spoken ? 'true' : undefined">{{ delta(m).text }}</span><span v-if="delta(m).spoken" class="sr-only">{{ delta(m).spoken }}</span></span>
          </span>
        </button>
      </div>
    </div>

    <ul class="mt-5 flex flex-wrap gap-x-5 gap-y-1 text-body-sm text-secondary" aria-label="Keterangan grafik">
      <li v-for="s in series" :key="s.key" class="flex items-center gap-1.5"><i class="size-2.5 rounded-full" :class="s.dot" aria-hidden="true"></i>{{ s.name }}</li>
      <li class="flex items-center gap-1.5"><svg width="18" height="6" aria-hidden="true"><path d="M1 3h16" stroke="currentColor" stroke-width="2" stroke-dasharray="4 3" /></svg>Periode sebelumnya</li>
    </ul>

    <div class="mt-4 grid gap-x-2" :class="axes.length > 1 ? 'grid-cols-[auto_minmax(0,1fr)_auto]' : 'grid-cols-[auto_minmax(0,1fr)] pr-4'">
      <div class="flex h-60 flex-col justify-between text-right text-body-sm tabular-nums text-secondary" aria-hidden="true">
        <span v-for="(tick, i) in axes[0].ticks" :key="i" class="-my-2.5 whitespace-nowrap leading-5">{{ tick }}</span>
      </div>
      <div
        ref="plot"
        class="relative h-60 cursor-crosshair touch-pan-y rounded-sm focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary"
        tabindex="0"
        role="group"
        :aria-label="`Grafik ${series.map((s) => s.name).join(' dan ')} per ${metrics.by}. Panah kiri dan kanan untuk membaca tiap titik.`"
        @pointermove="pick"
        @pointerdown="pick"
        @pointerleave="(e) => { if (e.pointerType !== 'touch') active = null; }"
        @keydown="onKey"
        @blur="active = null"
      >
        <div class="absolute inset-0 flex flex-col justify-between" aria-hidden="true">
          <span v-for="i in INTERVALS + 1" :key="i" class="h-px bg-border" :class="{ 'opacity-60': i <= INTERVALS }"></span>
        </div>
        <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="absolute inset-0 size-full overflow-visible" fill="none" aria-hidden="true">
          <g v-for="l in lines" :key="l.key" :class="l.line" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">
            <path :d="l.area" fill="currentColor" stroke="none" opacity="0.1" />
            <path :d="l.before" stroke-width="2" stroke-dasharray="4 4" opacity="0.7" vector-effect="non-scaling-stroke" />
            <path :d="l.now" stroke-width="2.5" vector-effect="non-scaling-stroke" />
          </g>
        </svg>
        <template v-for="l in lines" :key="l.key"><span v-for="i in l.loners" :key="i" class="pointer-events-none absolute size-2 -translate-x-1/2 -translate-y-1/2 rounded-full" :class="l.dot" :style="{ left: `${xOf(i)}%`, top: `${l.y(l.values[i])}%` }" aria-hidden="true"></span></template>
        <p v-if="empty" class="pointer-events-none absolute inset-0 grid place-items-center text-body-sm text-secondary"><span class="bg-surface px-2">Belum ada data untuk grafik ini.</span></p>

        <template v-if="active !== null">
          <span class="pointer-events-none absolute inset-y-0 w-px bg-secondary/50" :style="{ left: `${xOf(active)}%` }" aria-hidden="true"></span>
          <template v-for="l in lines" :key="l.key">
            <span v-if="l.values[active] !== null" class="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full ring-2 ring-surface" :class="l.dot" :style="{ left: `${xOf(active)}%`, top: `${l.y(l.values[active])}%` }" aria-hidden="true"></span>
          </template>
          <div
            class="pointer-events-none absolute top-1 z-10 w-max max-w-56 rounded-xl border border-border bg-surface px-3 py-2 text-body-sm shadow-pop"
            :class="xOf(active) > 50 ? '-translate-x-[calc(100%+10px)]' : 'translate-x-2.5'"
            :style="{ left: `${xOf(active)}%` }"
            aria-hidden="true"
          >
            <p class="text-label-md">{{ metrics.labels[active] }}</p>
            <p v-for="s in series" :key="s.key" class="mt-1 flex items-center justify-between gap-3"><span class="flex items-center gap-1.5 text-secondary"><i class="size-2 shrink-0 rounded-full" :class="s.dot"></i>{{ s.name }}</span><span class="whitespace-nowrap font-semibold">{{ full(s.values[active], s.format) }}</span></p>
            <p class="mt-2 border-t border-border pt-1.5 text-secondary">{{ metrics.previous_labels[active] }}</p>
            <p v-for="s in series" :key="s.key" class="mt-0.5 flex items-center justify-between gap-3 text-secondary"><span class="flex items-center gap-1.5"><i class="size-2 shrink-0 rounded-full opacity-60" :class="s.dot"></i>{{ s.name }}</span><span class="whitespace-nowrap">{{ full(s.previous_values[active], s.format) }}</span></p>
          </div>
        </template>
      </div>
      <div v-if="axes.length > 1" class="flex h-60 flex-col justify-between text-body-sm tabular-nums text-secondary" aria-hidden="true">
        <span v-for="(tick, i) in axes[1].ticks" :key="i" class="-my-2.5 whitespace-nowrap leading-5">{{ tick }}</span>
      </div>
      <span></span>
      <div class="relative mt-3 h-5 text-body-sm text-secondary" aria-hidden="true">
        <template v-for="(label, i) in metrics.axis_labels" :key="i"><span v-if="i % every === 0" class="absolute -translate-x-1/2 whitespace-nowrap" :style="{ left: `${xOf(i)}%` }">{{ label }}</span></template>
      </div>
    </div>
    <p class="sr-only" aria-live="polite">{{ spoken }}</p>

    <p v-if="axes.length > 1" class="mt-3 text-body-sm text-secondary">Skala kiri untuk {{ series[0].name }}, skala kanan untuk {{ series[1].name }}.</p>
    <p v-if="sinceText" class="mt-1 text-body-sm text-secondary">Pengunjung baru dicatat sejak {{ sinceText }}; tingkat pembelian dihitung dari tanggal itu.</p>

    <details class="mt-3 text-body-sm">
      <summary class="inline-flex min-h-9 cursor-pointer list-none items-center rounded-full border border-border px-4 text-label-md text-secondary transition-colors duration-[160ms] hover:border-secondary hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary pointer-coarse:min-h-11 [&::-webkit-details-marker]:hidden">Lihat sebagai tabel</summary>
      <div class="relative mt-2 max-h-80 overflow-auto">
        <table class="w-full">
          <caption class="sr-only">Metrik per {{ metrics.by }}</caption>
          <thead><tr><th scope="col" class="sticky left-0 bg-surface px-3 py-2 text-left text-label-md text-secondary">Periode</th><template v-for="s in series" :key="s.key"><th scope="col" class="px-3 py-2 text-right text-label-md text-secondary">{{ s.name }}</th><th scope="col" class="px-3 py-2 text-right text-label-md text-secondary">Sebelumnya</th></template></tr></thead>
          <tbody>
            <tr v-for="(label, i) in metrics.labels" :key="i" class="border-t border-border">
              <th scope="row" class="sticky left-0 whitespace-nowrap bg-surface px-3 py-2 text-left font-medium">{{ label }}</th>
              <template v-for="s in series" :key="s.key"><td class="px-3 py-2 text-right tabular-nums">{{ full(s.values[i], s.format) }}</td><td class="px-3 py-2 text-right tabular-nums text-secondary">{{ full(s.previous_values[i], s.format) }}</td></template>
            </tr>
          </tbody>
        </table>
      </div>
    </details>
  </section>
</template>
