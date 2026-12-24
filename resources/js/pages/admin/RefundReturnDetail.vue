<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';
import { REFUND_REASON, RETURN_STATUS, TONE_CLASS } from '../../utils/orderLabels';

// Rincian satu barang retur untuk pemeriksa (Gudang dan Admin Toko), sebagai halaman. Tanpa nominal, kontak, dan alamat pelanggan
// (D-041); foto dan video bukti pelanggan ikut supaya kondisi barang bisa dicocokkan. Form pemeriksaan pindah ke sini dari daftar.
const route = useRoute();

const detail = ref(null);
const loadError = ref('');
const busy = ref(false);
const formError = ref('');
const form = reactive({ note: '' });

// Yang dicocokkan pemeriksa menurut alasan pengajuan (D-246: rusak dan tidak layak konsumsi juga dikirim balik).
const GUIDE = {
    wrong_item: 'Pastikan barang yang kembali adalah barang yang salah terkirim, dengan jumlah sesuai daftar.',
    damaged: 'Cocokkan kerusakan barang dengan foto dan video bukti pelanggan. Barang yang ternyata utuh atau berbeda dicatat bermasalah.',
    not_fit_for_consumption: 'Cocokkan kondisi produk dengan bukti pelanggan (bocor, berjamur, kemasan rusak, atau lewat tanggal). Jangan dicicipi; cukup periksa kemasan dan isi.',
    other: 'Cocokkan barang dengan cerita, foto, dan video bukti pelanggan, dengan jumlah sesuai daftar.',
    return_unopened: 'Retur produk utuh: produk harus utuh dan segel belum dibuka.',
};
const press = 'transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const card = 'rounded-3xl border border-border bg-surface p-space-md shadow-card sm:p-space-lg';

const checked = computed(() => !!detail.value?.received_at);
const tone = computed(() => (detail.value?.received_condition === 'good' ? 'ok' : detail.value?.received_condition === 'problem' ? 'bad' : detail.value?.status === 'delivered' ? 'warn' : 'neutral'));
const statusText = computed(() => {
    const d = detail.value;
    if (!d) return '';
    if (d.received_condition === 'good') return 'Sesuai';
    if (d.received_condition === 'problem') return 'Bermasalah';

    return RETURN_STATUS[d.status] || d.status;
});
const totalQty = computed(() => (detail.value?.items || []).reduce((sum, item) => sum + item.quantity, 0));

async function load() {
    loadError.value = '';
    try {
        const { data } = await api.get(`/admin/refund-returns/${route.params.number}`);
        detail.value = data.data;
    } catch (e) {
        loadError.value = apiError(e).message;
    }
}

watch(() => route.params.number, (number) => {
    if (!number) return;
    detail.value = null;
    form.note = '';
    formError.value = '';
    load();
}, { immediate: true });

async function check(condition) {
    busy.value = true;
    formError.value = '';
    try {
        await api.post(`/admin/refunds/${detail.value.id}/received`, { condition, note: form.note || null }, { toast: condition === 'good' ? 'Barang dicatat sesuai.' : 'Barang dicatat bermasalah, Admin Toko dikabari.' });
        form.note = '';
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        formError.value = Object.values(fields)[0]?.[0] || message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
  <RouterLink :to="{ name: 'AdminRefundReturns' }" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full border border-border bg-surface px-4 text-label-md hover:bg-accent-tint-15 ${press}`">
    <AdminIcon name="chevron-down" :size="16" class="rotate-90" />Kembali ke Retur Masuk
  </RouterLink>

  <div v-if="!detail && !loadError" role="status" aria-label="Memuat barang retur" class="mt-space-lg space-y-space-md">
    <div class="h-14 w-2/3 animate-pulse-soft rounded-2xl bg-secondary-tint-12"></div>
    <div class="grid gap-space-lg lg:grid-cols-[minmax(0,1fr)_minmax(20rem,24rem)]">
      <div class="h-80 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
      <div class="h-56 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
    </div>
  </div>

  <div v-else-if="loadError" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`min-h-10 rounded-full border border-on-error-surface px-4 text-label-md hover:bg-error/10 ${press}`" @click="load">Coba lagi</button>
  </div>

  <template v-else>
    <div class="mt-space-md flex flex-wrap items-end justify-between gap-space-md">
      <PageHeader :title="detail.refund_number" icon="box" group="Retur Masuk">
        Pesanan <span class="font-mono text-primary">{{ detail.order_number }}</span> atas nama {{ detail.customer_name }}
      </PageHeader>
      <div class="flex flex-wrap items-center gap-2">
        <span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1.5 text-label-md" :class="TONE_CLASS[tone]">{{ statusText }}</span>
        <RouterLink v-if="detail.can_view_refund" :to="{ name: 'AdminRefundDetail', params: { number: detail.refund_number } }" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`">
          <AdminIcon name="undo" :size="16" />Buka rincian refund
        </RouterLink>
      </div>
    </div>

    <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-[minmax(0,1fr)_minmax(20rem,24rem)]">
      <!-- kanan: pemeriksaan. Di layar sempit tampil paling atas. -->
      <aside class="order-first space-y-space-md lg:sticky lg:top-24 lg:order-none lg:col-start-2 lg:row-start-1" aria-label="Pemeriksaan barang">
        <section :class="card" aria-labelledby="rt-check" :aria-busy="busy">
          <h2 id="rt-check" class="font-heading text-headline-sm">{{ checked ? 'Hasil pemeriksaan' : 'Periksa barang' }}</h2>

          <div v-if="checked" class="mt-space-sm rounded-2xl p-3 text-body-sm" :class="TONE_CLASS[tone]">
            <p class="flex items-center gap-1.5 text-label-md"><AdminIcon :name="detail.received_condition === 'good' ? 'check' : 'alert'" :size="16" />{{ statusText }}</p>
            <p class="mt-1">{{ formatDate(detail.received_at) }}{{ detail.received_by ? `, oleh ${detail.received_by}` : '' }}.</p>
            <p v-if="detail.received_note" class="mt-1">{{ detail.received_note }}</p>
          </div>

          <form v-if="detail.can_check" class="mt-space-md space-y-3" @submit.prevent>
            <p class="text-body-sm">{{ GUIDE[detail.reason_type] || 'Cocokkan jumlah dan kondisi barang dengan daftar.' }} Stok tidak berubah otomatis.</p>
            <p v-if="checked" class="text-body-sm text-secondary">Barang ditandai bermasalah. Admin Toko bisa memeriksa ulang dan menyatakannya sesuai.</p>
            <label class="block text-label-md">Catatan (wajib bila bermasalah)<input v-model="form.note" maxlength="200" placeholder="Contoh: segel sudah terbuka" class="mt-1 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md focus:outline-2 focus:outline-primary"></label>
            <div class="flex flex-col gap-2">
              <button type="button" :disabled="busy" :class="`inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="check('good')"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : 'Barang sesuai' }}</button>
              <button v-if="!checked" type="button" :disabled="busy || !form.note.trim()" :class="`inline-flex min-h-11 items-center justify-center rounded-full border border-error px-4 text-label-md text-error hover:bg-error-surface ${press}`" @click="check('problem')">Bermasalah</button>
            </div>
            <p v-if="formError" role="alert" class="flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ formError }}</p>
          </form>
          <p v-else-if="!checked" class="mt-space-sm text-body-sm text-secondary">Pemeriksaan belum bisa dicatat karena pengajuan sudah tidak menunggu barang.</p>
        </section>

        <section :class="card" aria-labelledby="rt-ship">
          <h2 id="rt-ship" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="truck" :size="18" />Pengiriman</h2>
          <dl class="mt-space-sm grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-body-sm">
            <dt class="text-secondary">Kurir</dt><dd>{{ detail.courier_label }}</dd>
            <dt class="text-secondary">Resi</dt><dd class="break-all font-mono">{{ detail.waybill_id || 'Belum ada' }}</dd>
            <dt class="text-secondary">Status paket</dt><dd>{{ RETURN_STATUS[detail.status] || detail.status }}</dd>
            <template v-if="detail.issued_at"><dt class="text-secondary">Resi terbit</dt><dd>{{ formatDate(detail.issued_at) }}</dd></template>
            <template v-if="detail.expires_at && !checked"><dt class="text-secondary">Berlaku sampai</dt><dd>{{ formatDate(detail.expires_at) }}</dd></template>
            <dt class="text-secondary">Ongkir</dt><dd>{{ detail.payer === 'customer' ? 'Ditanggung pelanggan' : 'Ditanggung Tuffero' }}</dd>
          </dl>
        </section>
      </aside>

      <!-- kiri: barang dan bukti -->
      <div class="min-w-0 space-y-space-lg lg:col-start-1 lg:row-start-1">
        <section :class="card" aria-labelledby="rt-items">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="rt-items" class="font-heading text-headline-sm">Barang yang harus kembali</h2>
            <span class="text-body-sm text-secondary">{{ totalQty }} barang</span>
          </div>
          <p class="mt-1 text-body-sm text-secondary">Alasan: {{ REFUND_REASON[detail.reason_type] || detail.reason_type }}. Diajukan {{ formatDate(detail.created_at) }}.</p>
          <ul class="mt-space-sm divide-y divide-border">
            <li v-for="item in detail.items" :key="item.name + item.variant" class="flex items-center justify-between gap-4 py-3">
              <span class="min-w-0"><span class="block text-label-md">{{ item.name }}</span><span class="block text-body-sm text-secondary">{{ item.variant }}</span></span>
              <span class="grid size-11 shrink-0 place-items-center rounded-2xl bg-accent-tint-15 font-heading text-headline-sm tabular-nums" :aria-label="`${item.quantity} buah`">{{ item.quantity }}</span>
            </li>
          </ul>
        </section>

        <section :class="card" aria-labelledby="rt-evidence">
          <h2 id="rt-evidence" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="video" :size="18" />Bukti dari pelanggan</h2>
          <p v-if="!detail.evidence_files.length" class="mt-1 text-body-sm text-secondary">Pelanggan tidak mengunggah bukti di form. Bukti yang dikirim lewat WhatsApp atau email ada di Customer Service.</p>
          <template v-else>
            <p class="mt-1 text-body-sm text-secondary">Untuk mencocokkan kondisi barang saja. Jangan diunduh ke perangkat pribadi.</p>
            <ul class="mt-space-md grid gap-3 sm:grid-cols-2">
              <li v-for="(file, i) in detail.evidence_files" :key="file.url" class="min-w-0">
                <video v-if="file.video" :src="file.url" controls preload="metadata" playsinline class="aspect-video w-full rounded-2xl border border-border bg-black" :aria-label="`Video bukti ${i + 1}`"></video>
                <a v-else :href="file.url" target="_blank" rel="noopener" class="block overflow-hidden rounded-2xl border border-border focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"><img :src="file.url" :alt="`Foto bukti ${i + 1}`" loading="lazy" class="aspect-video w-full object-cover"></a>
              </li>
            </ul>
          </template>
        </section>
      </div>
    </div>
  </template>
</template>
