<script setup>
// Rekap per periode di tab "Retur & batal": kotak total, lalu tanggal dan kolom yang ada datanya saja; "Tampilkan semua" membuka sisanya.
import { computed, ref } from 'vue';

const props = defineProps({
    rows: { type: Array, required: true }, // { label, <kunci>: number }
    columns: { type: Array, required: true }, // [kunci, judul, rupiah?]
    totals: { type: Array, required: true }, // [kunci, judul, rupiah?]
    name: { type: String, required: true }, // hari, minggu, bulan, atau tahun
});

const rupiah = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 });
const all = ref(false);
const active = computed(() => props.rows.filter((row) => Object.entries(row).some(([key, value]) => key !== 'label' && value !== 0)));
const rows = computed(() => (all.value ? props.rows : active.value));
const columns = computed(() => (all.value ? props.columns : props.columns.filter(([key]) => active.value.some((row) => row[key] !== 0))));
const sum = (key) => props.rows.reduce((total, row) => total + row[key], 0);
const show = (value, money) => (value === 0 ? '-' : money ? rupiah.format(value) : value);
</script>

<template>
  <div class="@container">
    <dl class="mb-4 grid grid-cols-2 gap-2 @3xl:grid-cols-4">
      <div v-for="[key, label, money] in totals" :key="key" class="rounded-2xl bg-secondary-tint-12 p-3">
        <dt class="text-body-sm text-secondary">{{ label }}</dt>
        <dd class="text-headline-sm font-bold tabular-nums">{{ money ? rupiah.format(sum(key)) : sum(key) }}</dd>
      </div>
    </dl>

    <p v-if="!rows.length" class="rounded-2xl border border-border p-4 text-center text-body-sm text-secondary">Tidak ada data di periode ini.</p>
    <div v-else class="overflow-x-auto">
    <table class="w-full [--card-pad:0px] @max-3xl:card-table">
      <thead>
        <tr>
          <th scope="col" class="px-3 py-2 text-left text-label-md font-medium text-secondary">Periode</th>
          <th v-for="[key, label] in columns" :key="key" scope="col" class="px-3 py-2 text-right text-label-md font-medium text-secondary">{{ label }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.label" class="border-t border-border @3xl:hover:bg-accent-tint-15">
          <th scope="row" data-card="title" class="whitespace-nowrap px-3 py-3 text-left text-body-sm font-medium">{{ row.label }}</th>
          <td v-for="[key, label, money] in columns" :key="key" data-card="stat" :data-label="label" class="px-3 py-3 text-right text-body-sm tabular-nums" :class="row[key] === 0 && 'text-secondary'">{{ show(row[key], money) }}</td>
        </tr>
      </tbody>
    </table>
    </div>

    <div v-if="active.length < props.rows.length" class="mt-3 flex justify-center">
      <button type="button" :aria-pressed="all" class="min-h-11 cursor-pointer rounded-full border border-secondary/35 px-4 text-label-md text-secondary hover:bg-accent-tint-15 hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="all = !all">
        {{ all ? `Hanya ${name} yang ada datanya` : `Tampilkan semua ${name} (${props.rows.length})` }}
      </button>
    </div>
  </div>
</template>
