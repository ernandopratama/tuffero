<script setup>
// Ringkasan dan rincian refund/retur di tab "Retur & batal" (D-279). Semua angka dihitung server (ReportService::refundDetail).
import { computed } from 'vue';

const props = defineProps({ detail: { type: Object, required: true } });

const rupiah = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 });
const number = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 });

const duration = computed(() => {
    const hours = props.detail.average_hours;
    if (hours === null) return '-';
    return hours < 48 ? `${number.format(hours)} jam` : `${number.format(hours / 24)} hari`;
});

const statuses = computed(() => {
    const t = props.detail.totals;
    return [
        ['Pengajuan', t.submitted], ['Menunggu keputusan', t.pending], ['Disetujui belum selesai', t.approved],
        ['Selesai', t.done], ['Ditolak', t.rejected], ['Dibatalkan', t.cancelled],
    ];
});

const results = computed(() => {
    const m = props.detail.money;
    const r = props.detail.ratio;
    return [
        ['Dana dikembalikan', rupiah.format(m.total), `Midtrans ${rupiah.format(m.midtrans)} · manual ${rupiah.format(m.manual)}`],
        ['Ongkir kirim balik', rupiah.format(m.return_fee_store + m.return_fee_customer), `Ditanggung Tuffero ${rupiah.format(m.return_fee_store)} · dipotong dari pelanggan ${rupiah.format(m.return_fee_customer)}`],
        ['Voucher pengganti', rupiah.format(m.voucher_value), `${m.voucher_count} pengajuan selesai`],
        ['Kirim ulang selesai', number.format(m.resend_count), 'Termasuk tukar produk'],
        ['Pesanan dengan pengajuan', r.percent === null ? '-' : `${number.format(r.percent)}%`, `${r.claim_orders} dari ${r.paid_orders} pesanan dibayar`],
        ['Rata-rata sampai selesai', duration.value, 'Dari diajukan sampai selesai'],
    ];
});

const COUNTS = [['submitted', 'Pengajuan'], ['pending', 'Menunggu'], ['approved', 'Disetujui'], ['done', 'Selesai'], ['rejected', 'Ditolak'], ['cancelled', 'Dibatalkan']];
const tables = computed(() => [
    { title: 'Per alasan', head: 'Alasan', rows: props.detail.reasons, columns: COUNTS },
    { title: 'Per penyelesaian', head: 'Penyelesaian', rows: props.detail.choices, columns: COUNTS },
    { title: 'Per produk', head: 'Produk', rows: props.detail.products, columns: [['submitted', 'Pengajuan'], ['qty', 'Jumlah barang'], ['done', 'Selesai'], ['rejected', 'Ditolak'], ['amount', 'Nilai diajukan']] },
]);
const cell = (key, value) => (key === 'amount' ? rupiah.format(value) : value);
</script>

<template>
  <div class="@container">
    <dl class="grid grid-cols-2 gap-2 @xl:grid-cols-3 @5xl:grid-cols-6">
      <div v-for="[label, value] in statuses" :key="label" class="rounded-2xl border border-border p-3">
        <dt class="text-body-sm text-secondary">{{ label }}</dt>
        <dd class="text-headline-sm font-bold tabular-nums">{{ value }}</dd>
      </div>
    </dl>
    <dl class="mt-2 grid grid-cols-1 gap-2 @md:grid-cols-2 @3xl:grid-cols-3">
      <div v-for="[label, value, note] in results" :key="label" class="rounded-2xl border border-border p-3">
        <dt class="text-body-sm text-secondary">{{ label }}</dt>
        <dd class="text-headline-sm font-bold tabular-nums">{{ value }}</dd>
        <dd class="text-body-sm text-secondary">{{ note }}</dd>
      </div>
    </dl>

    <p v-if="!detail.totals.submitted" class="mt-4 rounded-2xl border border-border p-4 text-center text-body-sm text-secondary">Belum ada pengajuan refund atau retur yang diajukan di periode ini.</p>
    <template v-else>
      <div v-for="table in tables" :key="table.title" class="mt-5">
        <h3 class="mb-2 text-label-md font-bold">{{ table.title }}</h3>
        <table class="w-full [--card-pad:0px] @max-3xl:card-table">
          <thead>
            <tr>
              <th scope="col" class="px-3 py-2 text-left text-label-md font-medium text-secondary">{{ table.head }}</th>
              <th v-for="[key, label] in table.columns" :key="key" scope="col" class="px-3 py-2 text-right text-label-md font-medium text-secondary">{{ label }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in table.rows" :key="row.name" class="border-t border-border">
              <th scope="row" data-card="title" class="px-3 py-2 text-left text-body-sm font-medium">{{ row.name }}</th>
              <td v-for="[key, label] in table.columns" :key="key" data-card="stat" :data-label="label" class="px-3 py-2 text-right text-body-sm tabular-nums">{{ cell(key, row[key]) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>
