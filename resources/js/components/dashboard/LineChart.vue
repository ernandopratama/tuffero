<script setup>
import { computed, ref, useId } from 'vue';

// Grafik area untuk Sistem dan Server (D-213). Area dan garis memakai SVG yang direntang (preserveAspectRatio none, garis tidak
// ikut menebal); label sumbu, titik, garis bidik, dan tooltip berupa HTML supaya tidak ikut gepeng dan tetap terbaca di HP.
// lines: [{ key, label, tone: 'accent'|'info'|'secondary', dash?, area? }], points: [{ t (ms), [key]: angka atau null }].
// Nilai null memutus garis (pencatat sempat mati). Garis kedua dan ketiga dibedakan juga lewat pola putus-putus, bukan warna saja.
const props = defineProps({
    title: { type: String, required: true },
    note: { type: String, default: '' },
    points: { type: Array, required: true },
    lines: { type: Array, required: true },
    max: { type: Number, default: 100 },
    unit: { type: String, default: '%' },
    range: { type: String, default: '30m' },
});

const TONE = { accent: 'text-accent', info: 'text-info', secondary: 'text-secondary' };
const BG = { accent: 'bg-accent', info: 'bg-info', secondary: 'bg-secondary' };
const uid = useId();

const t0 = computed(() => props.points[0]?.t ?? 0);
const span = computed(() => Math.max(1, (props.points.at(-1)?.t ?? 0) - t0.value));
const xOf = (p) => (props.points.length === 1 ? 100 : ((p.t - t0.value) / span.value) * 100);
const yOf = (v) => 100 - Math.min(100, Math.max(0, (v / props.max) * 100));
const fmt = (v) => (v === null || v === undefined ? '-' : `${Number(v).toLocaleString('id-ID', { maximumFractionDigits: props.unit === '%' ? 1 : 2 })}${props.unit}`);

// Kurva halus (Catmull-Rom ke Bezier), titik kendali dijepit 0..100 supaya kurva tidak melewati 0% atau batas atas.
const curve = (pts) => {
    let d = `M${pts[0][0]},${pts[0][1]}`;
    for (let i = 0; i < pts.length - 1; i++) {
        const [p0, p1, p2, p3] = [pts[i - 1] ?? pts[i], pts[i], pts[i + 1], pts[i + 2] ?? pts[i + 1]];
        const c = (a, b, c2) => Math.min(100, Math.max(0, a + (b - c2) / 6));
        d += ` C${p1[0] + (p2[0] - p0[0]) / 6},${c(p1[1], p2[1], p0[1])} ${p2[0] - (p3[0] - p1[0]) / 6},${c(p2[1], p1[1], p3[1])} ${p2[0]},${p2[1]}`;
    }
    return d;
};

const paths = computed(() => props.lines.map((line) => {
    const segments = [[]];
    for (const p of props.points) {
        const v = p[line.key];
        if (v === null || v === undefined) {
            if (segments.at(-1).length) segments.push([]);
            continue;
        }
        segments.at(-1).push([+xOf(p).toFixed(2), +yOf(v).toFixed(2)]);
    }
    return {
        ...line,
        segments: segments.filter((s) => s.length).map((s) => {
            const line_ = s.length === 1 ? `M${s[0][0]},${s[0][1]} h0.01` : curve(s);
            return { line: line_, area: `${line_} L${s.at(-1)[0]},100 L${s[0][0]},100 Z` };
        }),
    };
}));

const yTicks = computed(() => [4, 3, 2, 1, 0].map((i) => (props.max * i) / 4));
const timeLabel = (t, full = false) => new Date(t).toLocaleString('id-ID', ['7d', '30d'].includes(props.range) || full
    ? { day: 'numeric', month: 'short', ...(full ? { hour: '2-digit', minute: '2-digit' } : {}) }
    : { hour: '2-digit', minute: '2-digit' });
const xTicks = computed(() => (props.points.length < 2 ? [] : [0, 1, 2, 3].map((i) => timeLabel(t0.value + (span.value * i) / 3))));
const latest = (key) => [...props.points].reverse().find((p) => p[key] !== null && p[key] !== undefined)?.[key] ?? null;
const peak = (key) => Math.max(...props.points.map((p) => p[key] ?? 0));
const summary = computed(() => props.lines.map((l) => `${l.label}: terakhir ${fmt(latest(l.key))}, tertinggi ${fmt(peak(l.key))}`).join('. '));

// Garis bidik dan tooltip: mouse, sentuh, atau panah kiri/kanan saat grafik difokus.
const active = ref(null);
const point = computed(() => (active.value === null ? null : props.points[active.value]));
function pick(e) {
    const box = e.currentTarget.getBoundingClientRect();
    const x = ((e.clientX - box.left) / box.width) * 100;
    let best = 0;
    props.points.forEach((p, i) => { if (Math.abs(xOf(p) - x) < Math.abs(xOf(props.points[best]) - x)) best = i; });
    active.value = best;
}
function key(e) {
    if (!props.points.length) return;
    const last = props.points.length - 1;
    if (e.key === 'ArrowLeft') active.value = Math.max(0, (active.value ?? last + 1) - 1);
    else if (e.key === 'ArrowRight') active.value = Math.min(last, (active.value ?? -1) + 1);
    else if (e.key === 'Escape') active.value = null;
    else return;
    e.preventDefault();
}
</script>

<template>
  <section class="min-w-0 rounded-card border border-border bg-surface p-5 shadow-card max-sm:p-4" :aria-label="title">
    <div class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <h3 class="text-label-md text-secondary">{{ title }}</h3>
        <p class="font-heading text-headline-sm">{{ fmt(latest(lines[0].key)) }} <span class="text-label-md font-normal text-secondary">sekarang</span></p>
      </div>
      <span v-if="note" class="shrink-0 rounded-full bg-secondary-tint-12 px-2.5 py-1 text-label-md text-secondary">{{ note }}</span>
    </div>

    <p v-if="points.length === 0" class="grid h-44 place-items-center text-body-sm text-secondary">Belum ada data untuk rentang ini.</p>
    <div v-else class="mt-4 grid grid-cols-[auto_minmax(0,1fr)] gap-x-2">
      <div class="flex h-44 flex-col justify-between text-right text-label-sm text-secondary" aria-hidden="true">
        <span v-for="tick in yTicks" :key="tick" class="-my-1.5">{{ fmt(tick) }}</span>
      </div>
      <div
        class="relative h-44 cursor-crosshair touch-pan-y rounded-sm focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary"
        tabindex="0"
        role="img"
        :aria-label="`${title}. ${summary}. Panah kiri dan kanan untuk membaca tiap titik.`"
        @pointermove="pick"
        @pointerdown="pick"
        @pointerleave="(e) => { if (e.pointerType !== 'touch') active = null; }"
        @keydown="key"
        @blur="active = null"
      >
        <div class="absolute inset-0 flex flex-col justify-between" aria-hidden="true">
          <span v-for="(tick, i) in yTicks" :key="tick" class="border-t" :class="i === yTicks.length - 1 ? 'border-border' : 'border-dashed border-border/60'"></span>
        </div>
        <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="absolute inset-0 size-full overflow-visible" aria-hidden="true">
          <defs>
            <linearGradient v-for="line in paths" :id="`${uid}-${line.key}`" :key="line.key" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="currentColor" stop-opacity="0.32" :class="TONE[line.tone]" />
              <stop offset="100%" stop-color="currentColor" stop-opacity="0" :class="TONE[line.tone]" />
            </linearGradient>
          </defs>
          <template v-for="line in paths" :key="line.key">
            <template v-for="(seg, i) in line.segments" :key="i">
              <path v-if="line.area !== false" :d="seg.area" :fill="`url(#${uid}-${line.key})`" />
              <path :d="seg.line" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" :stroke-dasharray="line.dash" vector-effect="non-scaling-stroke" :class="TONE[line.tone]" />
            </template>
          </template>
        </svg>

        <template v-if="point">
          <span class="pointer-events-none absolute inset-y-0 w-px bg-secondary/50" :style="{ left: `${xOf(point)}%` }" aria-hidden="true"></span>
          <template v-for="line in lines" :key="line.key">
            <span
              v-if="point[line.key] !== null && point[line.key] !== undefined"
              class="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full ring-2 ring-surface"
              :class="BG[line.tone]"
              :style="{ left: `${xOf(point)}%`, top: `${yOf(point[line.key])}%` }"
              aria-hidden="true"
            ></span>
          </template>
          <div
            class="pointer-events-none absolute top-1 z-10 min-w-36 rounded-xl border border-border bg-surface px-3 py-2 text-label-sm shadow-card"
            :class="xOf(point) > 55 ? '-translate-x-[calc(100%+10px)]' : 'translate-x-2.5'"
            :style="{ left: `${xOf(point)}%` }"
            role="status"
          >
            <p class="text-secondary">{{ timeLabel(point.t, true) }}</p>
            <p v-for="line in lines" :key="line.key" class="mt-0.5 flex items-center justify-between gap-3">
              <span class="flex items-center gap-1.5"><i class="size-2 rounded-full" :class="BG[line.tone]" aria-hidden="true"></i>{{ line.label }}</span>
              <span class="font-semibold">{{ fmt(point[line.key]) }}</span>
            </p>
          </div>
        </template>
      </div>
      <span></span>
      <div class="mt-1.5 flex justify-between text-label-sm text-secondary" aria-hidden="true">
        <span v-for="(label, i) in xTicks" :key="i">{{ label }}</span>
      </div>
    </div>

    <ul v-if="lines.length > 1" class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-label-md">
      <li v-for="line in lines" :key="line.key" class="flex items-center gap-1.5">
        <svg width="18" height="6" aria-hidden="true" :class="TONE[line.tone]"><line x1="1" y1="3" x2="17" y2="3" stroke="currentColor" stroke-width="2" stroke-linecap="round" :stroke-dasharray="line.dash" /></svg>
        {{ line.label }} <span class="text-secondary">{{ fmt(latest(line.key)) }}</span>
      </li>
    </ul>
  </section>
</template>
