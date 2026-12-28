<script setup>
import { computed, ref } from 'vue';
import AdminIcon from './AdminIcon.vue';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { formatDate } from '../utils/datetime';
import { TONE_CLASS } from '../utils/orderLabels';

// Keterangan dana kembali (D-290): metode, status, waktu tiap langkah, dan cara mengecek. Dipakai di rincian refund dan di dialog
// Pembatalan. "Cek status" hanya bertanya ke Midtrans, tidak pernah mengirim refund.
const props = defineProps({
    payout: { type: Object, required: true },
    checkUrl: { type: String, required: true },
    allowed: { type: Boolean, default: false },
});
const emit = defineEmits(['checked']);

const METHOD = { credit_card: 'Kartu', qris: 'QRIS', gopay: 'GoPay', shopeepay: 'ShopeePay' };
const STATE = {
    review: ['Menunggu keputusan', 'neutral'],
    waiting_goods: ['Menunggu barang', 'info'],
    ready: ['Siap diproses', 'info'],
    failed: ['Gagal', 'bad'],
    check: ['Perlu dicek', 'warn'],
    done: ['Berhasil', 'ok'],
};
const STEP = { approved: 'Disetujui', goods: 'Barang diperiksa', sent: 'Dikirim ke Midtrans', done: 'Dana dikembalikan' };
const ARRIVAL = {
    credit_card: '7-14 hari, kartu luar negeri sampai 45 hari',
    qris: 'sampai 20 hari kerja, tergantung aplikasi yang dipakai membayar',
    qris_on: 'sampai 1x24 jam',
    qris_off: '15-20 hari kerja',
    gopay: 'sampai 1x24 jam',
    shopeepay: 'sampai 20 hari',
    manual: 'tergantung bank pelanggan setelah ditransfer',
};
const TX_STATUS = { settlement: 'Settlement (belum ada refund)', capture: 'Capture (belum ada refund)', refund: 'Refund penuh', partial_refund: 'Refund sebagian', cancel: 'Dibatalkan (void)' };
const OUTCOME = {
    completed: ['ok', 'Dana sudah tercatat kembali di Midtrans. Pengajuan ditandai selesai, jangan transfer lagi.'],
    returned: ['ok', 'Midtrans mencatat dana ini sudah kembali.'],
    double: ['bad', 'Dana ini tercatat kembali lewat Midtrans, padahal juga ditandai transfer manual. Kemungkinan ganda: periksa mutasi bank dan dashboard Midtrans.'],
    not_found: ['warn', 'Belum tercatat di Midtrans. Tunggu beberapa menit, lalu cek lagi. Jangan transfer manual sebelum dipastikan di dashboard Midtrans.'],
    unknown: ['warn', 'Midtrans tidak bisa dihubungi atau tidak mengenali transaksi ini. Coba lagi, atau lihat dashboard Midtrans.'],
};

const midtrans = computed(() => props.payout.method === 'midtrans');
const state = computed(() => STATE[props.payout.state]);
const guide = computed(() => ({
    review: 'Dana baru diproses setelah pengajuan disetujui.',
    waiting_goods: 'Dana terkunci sampai barang diterima dan dinyatakan sesuai.',
    ready: midtrans.value ? 'Kembalikan lewat Midtrans, tanpa meminta rekening pelanggan.' : 'Minta rekening atas nama pemesan, transfer, lalu catat sebagai selesai.',
    failed: midtrans.value
        ? 'Midtrans menolak permintaan ini. Coba lagi lewat Midtrans, atau transfer manual setelah memastikan refund tidak tercatat di dashboard. Pilih salah satu.'
        : 'Midtrans menolak permintaan ini. Pastikan refund tidak tercatat di dashboard, lalu transfer manual.',
    check: `Dana mungkin sudah keluar. Jangan transfer manual dulu. ${props.allowed ? 'Tekan Cek status.' : 'Minta petugas yang mengembalikan dana menekan Cek status.'} Bila belum tercatat, tunggu beberapa menit lalu cek lagi, atau pastikan di dashboard Midtrans.`,
    done: midtrans.value ? 'Midtrans sudah menerima refund ini. Dana tiba di pelanggan menurut perkiraan di atas.' : 'Dana dicatat sudah dikembalikan lewat transfer manual.',
}[props.payout.state]));

const busy = ref(false);
const outcome = ref(null);
const error = ref('');

async function check() {
    busy.value = true;
    error.value = '';
    outcome.value = null;
    try {
        const { data } = await api.post(props.checkUrl, {}, { toast: false });
        outcome.value = data.data.outcome;
        emit('checked', outcome.value);
    } catch (e) {
        error.value = e.response?.status === 429 ? 'Terlalu sering mengecek. Coba lagi dalam 1 menit.' : apiError(e).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
  <div class="space-y-3 text-body-sm">
    <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5">
      <dt class="text-secondary">Status dana</dt>
      <dd class="text-right"><span class="inline-block rounded-full px-2.5 py-0.5 text-label-sm" :class="TONE_CLASS[state[1]]">{{ state[0] }}</span></dd>
      <dt class="text-secondary">Cara kembali</dt>
      <dd class="text-right">{{ midtrans ? `Midtrans, ke ${METHOD[payout.midtrans?.payment_type] || 'metode bayar'}` : 'Transfer manual' }}</dd>
      <dt class="text-secondary">Perkiraan tiba</dt>
      <dd class="text-right">{{ ARRIVAL[payout.arrival] || '-' }}</dd>
      <template v-if="payout.reference"><dt class="text-secondary">Referensi</dt><dd class="break-words text-right">{{ payout.reference }}</dd></template>
    </dl>

    <ol class="space-y-1.5 border-t border-border pt-3" aria-label="Waktu proses dana">
      <li v-for="step in payout.steps" :key="step.key" class="flex items-baseline gap-2">
        <i class="size-2 shrink-0 rounded-full" :class="step.at ? 'bg-success' : 'border border-secondary'" aria-hidden="true"></i>
        <span class="min-w-0 flex-1" :class="step.at ? '' : 'text-secondary'">{{ STEP[step.key] }}</span>
        <span class="text-right text-secondary">{{ step.at ? formatDate(step.at) : 'Belum' }}</span>
      </li>
    </ol>

    <p class="rounded-2xl p-3" :class="{ check: 'bg-warning-surface text-warning', failed: 'bg-error-surface text-on-error-surface' }[payout.state] || 'bg-background/70'">
      {{ guide }}
      <span v-if="payout.error && ['check', 'failed'].includes(payout.state)" class="mt-1 block break-words">Pesan terakhir: {{ payout.error }}</span>
    </p>

    <template v-if="payout.midtrans">
      <dl class="space-y-2 border-t border-border pt-3">
        <div><dt class="text-secondary">Order ID di Midtrans</dt><dd class="select-all break-all font-mono">{{ payout.midtrans.order_id }}</dd></div>
        <div><dt class="text-secondary">Nomor transaksi</dt><dd class="select-all break-all font-mono">{{ payout.midtrans.transaction_id }}</dd></div>
        <div><dt class="text-secondary">Nomor refund (refund key)</dt><dd class="select-all break-all font-mono">{{ payout.midtrans.refund_key }}</dd></div>
        <div v-if="payout.last_check">
          <dt class="text-secondary">Status transaksi terakhir dicek</dt>
          <dd>{{ TX_STATUS[payout.last_check.status] || payout.last_check.status || 'Tidak terjawab' }}, {{ formatDate(payout.last_check.at) }}</dd>
        </div>
      </dl>
      <button v-if="payout.can_check && allowed" type="button" :disabled="busy" class="inline-flex min-h-11 w-full items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md transition-[scale,background-color] duration-[160ms] ease-out-strong hover:bg-accent-tint-15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100" @click="check">
        <AdminIcon name="search" :size="16" />{{ busy ? 'Mengecek...' : 'Cek status' }}
      </button>
      <div role="status" aria-live="polite">
        <p v-if="outcome" class="rounded-2xl p-3" :class="TONE_CLASS[OUTCOME[outcome][0]]">{{ OUTCOME[outcome][1] }}</p>
        <p v-if="error" class="text-error">{{ error }}</p>
      </div>
      <details class="border-t border-border pt-2">
        <summary class="flex min-h-11 cursor-pointer items-center text-label-md focus-visible:outline-2 focus-visible:outline-primary">Cara cek di dashboard Midtrans</summary>
        <ol class="list-decimal space-y-1 pl-5">
          <li>Masuk ke dashboard Midtrans, lalu buka menu Transaksi.</li>
          <li>Cari Order ID di atas dan buka rinciannya.</li>
          <li>Lihat riwayat transaksi: Refund (penuh) atau Partial Refund (sebagian). Kartu yang dibatalkan sebelum settlement tampil sebagai Cancel.</li>
          <li>Cocokkan jumlah dan nomor refund dengan pengajuan ini.</li>
        </ol>
      </details>
    </template>
  </div>
</template>
