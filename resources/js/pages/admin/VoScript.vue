<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import PressLoader from '../../components/ui/PressLoader.vue';
import SearchSelect from '../../components/ui/SearchSelect.vue';
import StarLoader from '../../components/ui/StarLoader.vue';
import TrashButton from '../../components/ui/TrashButton.vue';
import { toast } from '../../composables/useToast';
import { useUnsavedGuard } from '../../composables/useUnsavedGuard';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// Generator Skrip VO: tim mengisi topik dan fakta, AI membalas tiga naskah utuh; hanya naskah terpilih yang disunting.
// Bukan draf: tidak diajukan atau disetujui, dan tidak ada yang diposting otomatis (BR-19). Izin dijaga server.
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const DURATIONS = [45, 60, 90];
const WORDS_PER_SECOND = 2.3;
const MAX_TEXT = 2000;
const MAX_SCRIPT = 4000;
// Tanda bantu baca yang ditulis AI di dalam naskah (sama dengan aturan di VoScriptGenerator).
const MARKS = [['↑', 'nada tinggi'], ['↓', 'nada rendah'], ['→', 'nada biasa'], ['/', 'jeda pendek'], ['//', 'jeda panjang'], ['KAPITAL', 'ditekan']];

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-60';
const btn = `inline-flex min-h-11 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;

const form = reactive({ brand: 'tuffero', product: '', duration_seconds: DURATIONS[0], brief: '', comment: '', facts: '' });
const busy = ref(false);
const error = ref('');
const fieldErrors = ref({});
const aiEnabled = ref(true);
const brands = ref([{ key: 'tuffero', label: 'Tuffero', products: [] }, { key: 'king-abdi', label: 'King Abdi', products: [] }]);
const result = ref(null);
// Salinan hasil yang disunting; `result` tetap versi tersimpan di server.
const edited = ref(null);
const saving = ref(false);
const history = ref([]);
const loadError = ref('');

const products = computed(() => brands.value.find((brand) => brand.key === form.brand)?.products ?? []);
const brandLabel = (key) => brands.value.find((brand) => brand.key === key)?.label ?? key;

const toEditable = ({ script }) => ({ versions: [...script.versions], selected: script.selected });
const dirty = computed(() => !!edited.value && JSON.stringify(edited.value) !== JSON.stringify(toEditable(result.value)));
const mayDiscard = () => !dirty.value || window.confirm('Suntingan skrip belum disimpan. Buang suntingan?');
useUnsavedGuard(dirty);

// Naskah yang disalin dan dicetak: hanya yang dipilih.
const fullScript = computed(() => edited.value?.versions[edited.value.selected] ?? '');
// Tanda nada dan jeda bukan kata.
const countWords = (text) => text.split(/\s+/).filter((word) => /[\p{L}\p{N}]/u.test(word)).length;

function show(item) {
    result.value = item;
    edited.value = item ? toEditable(item) : null;
    fieldErrors.value = {};
}

async function save() {
    saving.value = true;
    error.value = '';
    fieldErrors.value = {};
    try {
        const { data } = await api.patch(`/admin/vo-scripts/${result.value.id}`, { script: edited.value }, { toast: 'Skrip disimpan.' });
        history.value = history.value.map((row) => (row.id === data.data.id ? data.data : row));
        show(data.data);
    } catch (e) {
        const { message, fields } = apiError(e);
        error.value = message;
        fieldErrors.value = fields;
    } finally {
        saving.value = false;
    }
}

// Unduh PDF lewat dialog cetak browser (pilih "Simpan sebagai PDF"), seperti label pesanan. Judul tab dipakai sebagai nama berkas.
function downloadPdf() {
    const title = document.title;
    document.title = `Skrip VO ${brandLabel(result.value.brand)} ${result.value.created_at.slice(0, 10)}`;
    window.print();
    document.title = title;
}

async function load() {
    try {
        const { data } = await api.get('/admin/vo-scripts');
        aiEnabled.value = data.data.ai_enabled;
        brands.value = data.data.brands;
        history.value = data.data.items;
    } catch (e) {
        loadError.value = apiError(e).message;
    }
}

async function generate() {
    if (!mayDiscard()) return;
    busy.value = true;
    error.value = '';
    fieldErrors.value = {};
    try {
        const payload = { ...form, product: form.product || null, comment: form.comment || null, facts: form.facts || null };
        const { data } = await api.post('/admin/vo-scripts', payload, { toast: false, timeout: 300000 });
        show(data.data);
        history.value = [data.data, ...history.value].slice(0, 30);
    } catch (e) {
        const { message, fields } = apiError(e);
        error.value = message;
        fieldErrors.value = fields;
    } finally {
        busy.value = false;
    }
}

async function copy(text) {
    try {
        await navigator.clipboard.writeText(text);
        toast.success('Skrip disalin.');
    } catch {
        toast.error('Tidak bisa menyalin otomatis. Blok teksnya lalu salin manual.');
    }
}

// Bersihkan: isi formulir dan hasil dikosongkan. Brand dan durasi dibiarkan, karena biasanya sama untuk skrip berikutnya.
function clearAll() {
    if (!mayDiscard()) return;
    Object.assign(form, { product: '', brief: '', comment: '', facts: '' });
    show(null);
    error.value = '';
}

function reuse(item) {
    if (!mayDiscard()) return;
    Object.assign(form, { brand: item.brand, product: item.product || '', duration_seconds: DURATIONS.includes(item.duration_seconds) ? item.duration_seconds : DURATIONS[0], brief: item.brief, comment: item.comment || '', facts: item.facts || '' });
    show(item);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

async function remove(item) {
    try {
        await api.delete(`/admin/vo-scripts/${item.id}`, { toast: 'Riwayat dihapus.' });
        history.value = history.value.filter((row) => row.id !== item.id);
        if (result.value?.id === item.id) show(null);
    } catch (e) {
        error.value = apiError(e).message;
    }
}

onMounted(load);
</script>

<template>
  <PageHeader title="Generator Skrip VO" description="Isi topik dan fakta, AI membuat tiga naskah utuh (hook, context, solusi, CTA), masing-masing minimal 100 kata. Pilih satu, sunting, lalu rekam. Tidak perlu persetujuan." />

  <p v-if="!aiEnabled" role="alert" class="mt-space-md rounded-2xl bg-warning-surface px-4 py-3 text-body-sm text-warning">Pembuat AI belum aktif. Hubungi Super Admin.</p>
  <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>

  <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-2">
    <form class="min-w-0 space-y-space-md rounded-3xl border border-border bg-surface p-space-md shadow-card" @submit.prevent="generate">
      <p v-if="error" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

      <div class="grid gap-space-md sm:grid-cols-2">
        <label class="block text-label-md">
          Brand
          <select v-model="form.brand" :class="field" @change="form.product = ''"><option v-for="brand in brands" :key="brand.key" :value="brand.key">{{ brand.label }}</option></select>
          <span v-if="fieldErrors.brand" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.brand[0] }}</span>
        </label>
        <label class="block text-label-md">
          Durasi
          <select v-model.number="form.duration_seconds" :class="field"><option v-for="seconds in DURATIONS" :key="seconds" :value="seconds">{{ seconds }} detik</option></select>
          <span v-if="fieldErrors.duration_seconds" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.duration_seconds[0] }}</span>
        </label>
      </div>

      <!-- div, bukan label: klik di daftar opsi tidak boleh diteruskan lagi ke input. -->
      <div class="text-label-md">
        <span class="mb-1 block">Produk <span class="font-normal text-secondary">(opsional)</span></span>
        <SearchSelect v-model="form.product" :options="products" label="Produk" all-label="Semua produk brand ini" />
        <span v-if="fieldErrors.product" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.product[0] }}</span>
      </div>

      <label class="block text-label-md">
        Topik atau isi video
        <textarea v-model="form.brief" rows="5" required :maxlength="MAX_TEXT" placeholder="Contoh: Banyak yang mengira Nastar Sultan kurang matang, padahal teksturnya memang lembut dan chewy." :class="`${field} resize-y`"></textarea>
        <span v-if="fieldErrors.brief" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.brief[0] }}</span>
      </label>

      <label class="block text-label-md">
        Komentar pelanggan yang dibalas <span class="font-normal text-secondary">(opsional)</span>
        <textarea v-model="form.comment" rows="2" maxlength="500" placeholder="Contoh: Kak, nastarnya kok peot ya?" :class="`${field} resize-y`"></textarea>
        <span v-if="fieldErrors.comment" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.comment[0] }}</span>
      </label>

      <label class="block text-label-md">
        Fakta yang boleh disebut <span class="font-normal text-secondary">(opsional)</span>
        <textarea v-model="form.facts" rows="4" :maxlength="MAX_TEXT" placeholder="Satu fakta per baris. Contoh:&#10;Pakai butter Wijsman&#10;Selai nanas masak sendiri&#10;Gratis ongkir selama live" :class="`${field} resize-y`"></textarea>
        <span v-if="fieldErrors.facts" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.facts[0] }}</span>
      </label>

      <p class="text-body-sm text-secondary">Harga, promo, ongkir, ketahanan, dan klaim lain hanya disebut kalau Anda tulis di kolom fakta. Tetap periksa hasilnya sebelum direkam.</p>

      <div class="flex flex-wrap items-center gap-2">
        <!-- Saat memproses hanya animasi yang tampil; teks tetap ada untuk pembaca layar. Lebar minimum menjaga tombol tidak menyusut. -->
        <button type="submit" :disabled="busy || !aiEnabled" :aria-busy="busy" :class="`${btnPrimary} min-w-40 justify-center`">
          <StarLoader v-if="busy" :size="22" />
          <AdminIcon v-else name="sparkles" :size="16" />
          <span :class="busy ? 'sr-only' : ''">{{ busy ? 'Membuat skrip...' : 'Buat skrip' }}</span>
        </button>
        <button v-if="form.brief || form.comment || form.facts || result || error" type="button" :disabled="busy" :class="btn" @click="clearAll"><AdminIcon name="x" :size="16" />Bersihkan</button>
      </div>
    </form>

    <section aria-labelledby="hasil" class="min-w-0 space-y-space-md">
      <h2 id="hasil" class="flex items-center gap-2 font-heading text-headline-sm"><span class="size-3 rounded-full bg-success" aria-hidden="true"></span>Hasil</h2>
      <PressLoader v-if="busy" label="Membuat skrip" :size="10" :height="380" />
      <p v-else-if="!result" class="rounded-3xl border border-dashed border-border p-space-md text-center text-body-sm text-secondary">Skrip VO muncul di sini.</p>
      <template v-else>
        <p v-if="error" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>
        <ul aria-label="Arti tanda baca VO" class="flex flex-wrap gap-2">
          <li v-for="[mark, meaning] in MARKS" :key="mark" class="rounded-full border border-border bg-surface px-3 py-1 text-body-sm"><b>{{ mark }}</b> {{ meaning }}</li>
        </ul>
        <fieldset class="space-y-space-md">
          <legend class="mb-2 text-label-md">Pilih satu naskah. Hanya yang dipilih bisa disunting.</legend>
          <div v-for="(text, index) in edited.versions" :key="index" class="rounded-3xl border p-space-md" :class="edited.selected === index ? 'border-success bg-[#E6F4EA] shadow-card' : 'border-border bg-surface'">
            <label class="flex min-h-11 cursor-pointer items-center gap-3">
              <input v-model="edited.selected" type="radio" name="naskah" :value="index" class="size-5 shrink-0 accent-primary" />
              <span class="text-label-md">Hasil {{ index + 1 }}</span>
              <span class="ml-auto text-right text-body-sm tabular-nums text-secondary">{{ countWords(text) }} kata · ±{{ Math.round(countWords(text) / WORDS_PER_SECOND) }} detik</span>
            </label>
            <textarea v-if="edited.selected === index" v-model="edited.versions[index]" rows="8" :maxlength="MAX_SCRIPT" :aria-label="`Teks hasil ${index + 1}`" :class="`${field} resize-y !py-3 !leading-loose field-sizing-content`"></textarea>
            <p v-else class="mt-2 cursor-pointer whitespace-pre-line break-words text-body-md leading-loose" @click="edited.selected = index">{{ text }}</p>
          </div>
        </fieldset>

        <p v-if="Object.keys(fieldErrors).length" role="alert" class="text-body-sm text-error">Naskah wajib diisi, maksimal 4000 karakter.</p>
        <span v-if="dirty" class="block text-body-sm text-secondary">Perubahan belum disimpan.</span>
        <div class="flex flex-wrap items-center gap-2">
          <button type="button" :disabled="!dirty || saving" :aria-busy="saving" :class="btnPrimary" @click="save"><AdminIcon name="check" :size="16" />{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
          <button type="button" :class="btn" @click="copy(fullScript)"><AdminIcon name="copy" :size="16" />Salin skrip</button>
          <button type="button" :class="btn" @click="downloadPdf"><AdminIcon name="printer" :size="16" />Unduh PDF</button>
        </div>
      </template>
    </section>
  </div>

  <section v-if="history.length" aria-labelledby="riwayat" class="mt-space-lg">
    <h2 id="riwayat" class="flex items-center gap-2 font-heading text-headline-sm"><span class="size-3 rounded-full bg-[#4338CA]" aria-hidden="true"></span>Riwayat</h2>
    <ul class="mt-space-md grid gap-space-md md:grid-cols-2">
      <li v-for="item in history" :key="item.id" class="flex min-w-0 flex-col gap-2 rounded-3xl border border-l-4 border-[#4338CA]/30 border-l-[#4338CA] bg-[#ECEEFB] p-space-md shadow-card">
        <div class="flex flex-wrap items-center gap-2">
          <span class="rounded-full bg-[#4338CA] px-2.5 py-1 text-label-sm text-surface">{{ brandLabel(item.brand) }}</span>
          <span class="text-body-sm text-secondary">{{ item.duration_seconds }} detik · {{ item.author || 'Akun dihapus' }} · {{ dateTime.format(new Date(item.created_at)) }}</span>
        </div>
        <p class="line-clamp-3 break-words text-body-sm">{{ item.brief }}</p>
        <div class="mt-auto flex items-center justify-between gap-2 pt-1">
          <button type="button" :class="btn" @click="reuse(item)">Lihat hasil</button>
          <TrashButton subject="riwayat skrip" icon-only @click="remove(item)" />
        </div>
      </li>
    </ul>
  </section>

  <!-- Lembar cetak: di luar aplikasi supaya menu admin tidak ikut tercetak. -->
  <Teleport to="body">
    <article v-if="edited" class="vo-print">
      <h1>Skrip VO {{ brandLabel(result.brand) }}</h1>
      <p class="vo-meta">{{ result.product || 'Semua produk' }} · {{ result.duration_seconds }} detik · {{ dateTime.format(new Date(result.created_at)) }}</p>
      <p class="vo-meta">Topik: {{ result.brief }}</p>
      <p class="vo-script">{{ fullScript }}</p>
      <p class="vo-meta vo-legend">{{ MARKS.map(([mark, meaning]) => `${mark} = ${meaning}`).join(' · ') }}</p>
    </article>
  </Teleport>
</template>

<style>
.vo-print { display: none; }

@media print {
    @page { size: A4; margin: 18mm; }
    html:has(.vo-print), body:has(> .vo-print) { background: #fff !important; min-height: 0 !important; }
    body:has(> .vo-print) > :not(.vo-print) { display: none !important; }
    .vo-print { display: block; color: #000; font-size: 12pt; line-height: 1.6; }
    .vo-print h1 { font-size: 18pt; font-weight: 700; }
    .vo-print h2 { margin-top: 14pt; font-size: 9pt; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; break-after: avoid; }
    .vo-print p { white-space: pre-line; overflow-wrap: anywhere; }
    .vo-print .vo-script { margin-top: 14pt; font-size: 13pt; line-height: 2.2; }
    .vo-print .vo-legend { margin-top: 14pt; }
    .vo-print .vo-meta { font-size: 9.5pt; color: #444; }
}
</style>
