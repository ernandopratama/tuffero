<script setup>
import { computed } from 'vue';
import AdminIcon from '../AdminIcon.vue';
import { rupiahCompact } from '../../utils/orderLabels';
import { BUBBLE } from './tones';

const props = defineProps({
    kpi: { type: Object, required: true },
    index: { type: Number, default: 0 },
    // Kartu baris atas Ringkasan: permukaan berwarna per posisi (gayanya di Dashboard.vue).
    tinted: { type: Boolean, default: false },
});
const emit = defineEmits(['open']);

// Kartu dengan aksi (mis. "Perlu tindakan") menjadi tombol yang membuka rinciannya.
const clickable = computed(() => !!props.kpi.action);

const value = computed(() => (props.kpi.format === 'rupiah' ? rupiahCompact(props.kpi.value) : Number(props.kpi.value).toLocaleString('id-ID')));
const delta = computed(() => {
    const d = props.kpi.delta;
    if (d === null || d === undefined) return null;
    return { text: `${d > 0 ? '+' : ''}${d.toLocaleString('id-ID')}%`, cls: d >= 0 ? 'text-success' : 'text-error' };
});
// Nada peringatan hanya bermakna bila ada yang perlu ditangani; nol berarti tenang.
const tone = computed(() => (['bad', 'warn'].includes(props.kpi.tone) && Number(props.kpi.value) === 0 ? 'neutral' : props.kpi.tone));
const bars = computed(() => {
    const spark = props.kpi.spark;
    if (!spark?.length) return [];
    const max = Math.max(...spark, 1);
    return spark.map((v) => Math.max(4, Math.round((v / max) * 28)));
});
</script>

<template>
  <component
    :is="clickable ? 'button' : 'article'"
    :type="clickable ? 'button' : undefined"
    class="flex animate-rise flex-col sm:min-h-[11rem] gap-2.5 rounded-card border border-border bg-surface p-5 text-left shadow-card"
    :class="clickable ? 'group w-full cursor-pointer transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.98]' : ''"
    :data-tint="tinted ? (kpi.key === 'attention_total' ? 'attention' : index % 4) : undefined"
    :style="{ animationDelay: `${60 + index * 50}ms` }"
    :aria-label="clickable ? `${kpi.label}: ${value}. Buka rincian` : kpi.label"
    :aria-haspopup="clickable ? 'dialog' : undefined"
    @click="clickable && emit('open', kpi.action)"
  >
    <div class="flex items-start justify-between gap-2">
      <h3 class="text-body-sm font-medium text-secondary">{{ kpi.label }}</h3>
      <span class="flex size-8 shrink-0 items-center justify-center rounded-full" :class="BUBBLE[tone] || BUBBLE.neutral"><AdminIcon :name="kpi.icon" :size="16" /></span>
    </div>
    <p class="flex flex-wrap items-baseline gap-x-2 font-heading text-[2.25rem] font-semibold leading-none tracking-tight">
      {{ value }}
      <span v-if="delta" class="font-sans text-label-md tracking-normal" :class="delta.cls">{{ delta.text }}</span>
    </p>
    <div v-if="bars.length" class="flex h-7 items-end gap-1.5" aria-hidden="true">
      <span
        v-for="(h, i) in bars"
        :key="i"
        class="w-2 origin-bottom animate-grow rounded-[3px]"
        :class="i === bars.length - 1 ? 'bg-accent' : 'bg-accent-tint-20'"
        :style="{ height: `${h}px`, animationDelay: `${200 + i * 30}ms` }"
      ></span>
    </div>
    <!-- From Uiverse.io by alexmaracinaru - https://uiverse.io/alexmaracinaru/brown-bobcat-65
         MIT License, Copyright (c) alexmaracinaru (Alex Maracinaru)
         Kartunya sendiri yang menjadi tombol, jadi di sini span (tombol tidak boleh di dalam tombol). -->
    <p v-if="clickable" class="mt-auto text-body-sm">
      <span class="tf-cta">
        <span>{{ kpi.foot }}</span>
        <svg width="15" height="10" viewBox="0 0 13 10" aria-hidden="true"><path d="M1,5 L11,5" /><polyline points="8 1 12 5 8 9" /></svg>
      </span>
    </p>
    <p v-else class="mt-auto text-body-sm text-secondary">{{ kpi.foot }}</p>
  </component>
</template>

<style>
/* From Uiverse.io by alexmaracinaru - https://uiverse.io/alexmaracinaru/brown-bobcat-65
   MIT License, Copyright (c) alexmaracinaru (Alex Maracinaru) */
.tf-cta { --cta: color-mix(in srgb, var(--color-accent) 35%, transparent); --cta-ink: var(--color-primary); position: relative; isolation: isolate; display: inline-flex; min-height: 45px; align-items: center; justify-content: space-between; padding: 8px 12px; margin-inline: -12px; font-weight: 600; color: var(--cta-ink); }
.tf-cta::before { content: ''; position: absolute; z-index: -1; left: 0; top: 50%; translate: 0 -50%; width: 45px; height: 45px; border-radius: 24px; background: var(--cta); transition: width 0.3s ease, height 0.3s ease; }
.tf-cta svg { flex-shrink: 0; margin-left: 8px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; transform: translateX(-5px); transition: transform 0.3s ease; }
[data-tint='attention'] .tf-cta { --cta: #F6C7A8; --cta-ink: #4A2208; }
html[data-theme='dark'] [data-tint='attention'] .tf-cta { --cta: rgb(242 163 58 / 0.34); --cta-ink: #FFE6C2; }
.group:focus-visible .tf-cta::before { width: 100%; height: 100%; }
.group:focus-visible .tf-cta svg { transform: none; }
@media (hover: hover) {
    .group:hover .tf-cta::before { width: 100%; height: 100%; }
    .group:hover .tf-cta svg { transform: none; }
}
@media (prefers-reduced-motion: reduce) {
    .tf-cta::before, .tf-cta svg { transition: none; }
}
</style>
