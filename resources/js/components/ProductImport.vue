<script setup>
import { computed, ref } from 'vue';
import AdminIcon from './AdminIcon.vue';
import AppModal from './ui/AppModal.vue';
import { toast } from '../composables/useToast';
import api from '../utils/api';
import { apiError } from '../utils/apiError';

// Unggah Excel isian produk (D-242): berkas diperiksa server dulu, lalu dikirim lagi untuk disimpan sebagai draf.
const emit = defineEmits(['done']);
const rupiah = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 });

const dialog = ref(null);
const file = ref(null);
const plan = ref(null);
const busy = ref('');
const error = ref('');

const variants = computed(() => plan.value?.products.flatMap((product) => product.variants) ?? []);
const pending = computed(() => variants.value.filter((variant) => variant.needs_approval).length);
const ready = computed(() => Boolean(plan.value && !plan.value.errors.length && plan.value.products.length));

function open() {
    file.value = null;
    plan.value = null;
    error.value = '';
    dialog.value.showModal();
}

function send(confirm) {
    const body = new FormData();
    body.append('file', file.value);
    if (confirm) body.append('confirm', '1');
    return api.post('/admin/products/import', body, { toast: false });
}

function fail(e) {
    const { message, fields } = apiError(e);
    // Chrome menolak mengirim berkas yang berubah sejak dipilih; galatnya tanpa respons server.
    error.value = fields.file?.[0] || (e.response ? message : 'Berkas tidak terkirim. Bila baru saja diubah, simpan dan tutup Excel, lalu pilih berkasnya lagi.');
}

async function pick(event) {
    const [picked] = event.target.files;
    // Dikosongkan supaya berkas dengan nama sama bisa dipilih lagi setelah diperbaiki.
    event.target.value = '';
    if (!picked) return;
    file.value = picked;
    plan.value = null;
    error.value = '';
    busy.value = 'check';
    try {
        plan.value = (await send(false)).data.data;
    } catch (e) {
        fail(e);
    } finally {
        busy.value = '';
    }
}

async function save() {
    busy.value = 'save';
    error.value = '';
    try {
        const { products, variants: count, pending: waiting } = (await send(true)).data.data;
        dialog.value.close();
        toast.success(`${products} produk (${count} varian) tersimpan sebagai draf.${waiting ? ` Stok ${waiting} varian menunggu persetujuan.` : ''}`);
        emit('done');
    } catch (e) {
        fail(e);
    } finally {
        busy.value = '';
    }
}

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
</script>

<template>
  <button type="button" :class="`inline-flex min-h-11 items-center gap-2 whitespace-nowrap rounded-full border border-secondary bg-surface px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="open">
    <AdminIcon name="document" :size="16" />Unggah Excel
  </button>

  <AppModal ref="dialog" variant="create" icon="document" size="2xl" title="Unggah produk dari Excel" subtitle="Diperiksa dulu, lalu tersimpan sebagai draf" :guard="false">
    <div class="space-y-space-md">
      <p class="text-body-sm text-secondary">Pakai berkas Isian Produk Toko Tuffero (.xlsx, maksimal 2 MB, 300 baris). Produk atau SKU yang sudah ada di toko dilewati dan tidak diubah. Foto ditambahkan sesudahnya di halaman produk.</p>

      <div class="flex flex-wrap items-center gap-3">
        <label
          class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border border-secondary bg-surface px-4 text-label-md hover:bg-accent-tint-15 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary"
          :class="{ 'pointer-events-none opacity-60': busy }"
        >
          <AdminIcon name="document" :size="16" />{{ file ? 'Ganti berkas' : 'Pilih berkas' }}
          <input type="file" class="sr-only" accept=".xlsx" :disabled="Boolean(busy)" @change="pick">
        </label>
        <span v-if="file" class="min-w-0 break-all text-body-sm">{{ file.name }}</span>
      </div>

      <p v-if="busy === 'check'" role="status" class="text-body-sm text-secondary">Memeriksa berkas...</p>
      <p v-if="error" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

      <template v-if="plan">
        <section v-if="plan.errors.length" aria-labelledby="impor-galat" class="rounded-2xl bg-error-surface px-4 py-3 text-on-error-surface">
          <h3 id="impor-galat" role="alert" class="text-label-md">{{ plan.errors.length }} isian perlu diperbaiki</h3>
          <p class="text-body-sm">Belum ada yang disimpan. Perbaiki di Excel, simpan, lalu pilih berkasnya lagi.</p>
          <ul class="mt-2 max-h-60 space-y-1 overflow-y-auto text-body-sm" tabindex="0" aria-label="Daftar isian yang salah">
            <li v-for="(item, index) in plan.errors" :key="index" class="break-words"><strong>Baris {{ item.row }}, {{ item.column }}:</strong> {{ item.message }}</li>
          </ul>
        </section>

        <p v-else-if="!plan.products.length" role="status" class="rounded-2xl bg-info-surface px-4 py-3 text-body-sm text-info">Tidak ada produk baru di berkas ini.</p>

        <section v-else aria-labelledby="impor-siap">
          <h3 id="impor-siap" role="status" class="text-label-md">{{ plan.products.length }} produk ({{ variants.length }} varian) siap disimpan</h3>
          <p v-if="pending" class="mt-2 rounded-2xl bg-warning-surface px-4 py-3 text-body-sm text-warning">Stok {{ pending }} varian lebih dari 50 pcs, jadi menunggu persetujuan akun lain. Produknya tetap tersimpan.</p>
          <ul class="mt-2 max-h-72 divide-y divide-border overflow-y-auto rounded-2xl border border-border" tabindex="0" aria-label="Produk yang akan disimpan">
            <li v-for="product in plan.products" :key="product.name" class="px-4 py-3">
              <p class="break-words text-label-md">{{ product.name }}</p>
              <p class="text-body-sm text-secondary">{{ [product.category, product.type].filter(Boolean).join(' · ') }}</p>
              <p v-for="variant in product.variants" :key="variant.sku" class="mt-1 flex flex-wrap justify-between gap-x-4 text-body-sm tabular-nums">
                <span class="min-w-0 break-all">{{ variant.name }} · {{ variant.sku }}</span>
                <span>{{ rupiah.format(variant.price) }} · stok {{ variant.stock }}</span>
              </p>
            </li>
          </ul>
        </section>

        <details v-if="plan.skipped.length" class="rounded-2xl border border-border px-4 py-3 text-body-sm">
          <summary class="cursor-pointer text-label-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ plan.skipped.length }} baris dilewati</summary>
          <ul class="mt-2 max-h-48 space-y-1 overflow-y-auto">
            <li v-for="item in plan.skipped" :key="item.row" class="break-words"><strong>Baris {{ item.row }}<template v-if="item.sku"> ({{ item.sku }})</template>:</strong> {{ item.reason }}</li>
          </ul>
        </details>
      </template>
    </div>
    <template #footer>
      <button type="button" :disabled="busy === 'save'" :class="`inline-flex min-h-11 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="dialog.close()">Batal</button>
      <button type="button" :disabled="!ready || Boolean(busy)" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="save"><AdminIcon name="check" :size="16" />{{ busy === 'save' ? 'Menyimpan...' : 'Simpan sebagai draf' }}</button>
    </template>
  </AppModal>
</template>
