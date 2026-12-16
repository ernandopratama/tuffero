<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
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

// Generator Skrip VO: tim memilih gaya dan menulis satu prompt (termasuk arahan format dan alur narasi), AI membuat tiga naskah
// di antrean. Naskah terpilih bisa disunting atau direvisi lewat AI (gaya boleh diganti), dengan riwayat. Setelah ada revisi,
// hanya naskah terpilih yang tampil; dua lainnya tetap tersimpan dan bisa dibuka untuk dibaca. Status tersimpan di server, jadi halaman boleh ditutup.
// Bukan draf: tidak diajukan atau disetujui, dan tidak ada yang diposting otomatis (BR-19). Izin dijaga server.
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const DURATIONS = [45, 60, 90];
const WORDS_PER_SECOND = 2.3;
const MAX_PROMPT = 4000;
const MAX_SCRIPT = 4000;
const MAX_INSTRUCTION = 500;
const POLL_MS = 4000;
const KINDS = { ai: 'Revisi AI', manual: 'Suntingan langsung', restore: 'Dipulihkan' };
const BUSY = ['queued', 'running'];
const STATUS = { queued: ['Menunggu antrean', 'bg-info-surface text-info'], running: ['Sedang dibuat', 'bg-info-surface text-info'], failed: ['Gagal', 'bg-error-surface text-on-error-surface'], done: ['Selesai', 'bg-success-surface text-success'] };

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-60';
const btn = `inline-flex min-h-11 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;

const form = reactive({ brand: 'tuffero', product: '', duration_seconds: DURATIONS[0], style: 'santai', prompt: '' });
const revision = reactive({ instruction: '', style: '' });
const styles = ref([]);
const showOthers = ref(false);
const sending = ref(false);
const revising = ref(false);
const error = ref('');
const fieldErrors = ref({});
const reviseErrors = ref({});
const aiEnabled = ref(true);
const brands = ref([{ key: 'tuffero', label: 'Tuffero', products: [] }, { key: 'king-abdi', label: 'King Abdi', products: [] }]);
// Naskah yang sedang dibuka (dengan riwayat revisi), dan salinan yang disunting.
const result = ref(null);
const edited = ref(null);
const saving = ref(false);
const history = ref([]);
const loadError = ref('');

const products = computed(() => brands.value.find((brand) => brand.key === form.brand)?.products ?? []);
const brandLabel = (key) => brands.value.find((brand) => brand.key === key)?.label ?? key;
const styleLabel = (key) => styles.value.find((style) => style.key === key)?.label ?? '';
// Naskah yang sudah direvisi terkunci pada pilihannya; naskah lain disembunyikan, tidak dihapus.
const locked = computed(() => !!result.value?.locked);
const visible = (index) => !locked.value || showOthers.value || edited.value?.selected === index;

const isBusy = (item) => BUSY.includes(item?.status);
const generating = computed(() => isBusy(result.value));
const revisionBusy = computed(() => (result.value?.revisions ?? []).some(isBusy));
const ready = computed(() => result.value?.status === 'done' && !!edited.value);

const toEditable = ({ script }) => ({ versions: [...script.versions], selected: script.selected });
const dirty = computed(() => ready.value && JSON.stringify(edited.value) !== JSON.stringify(toEditable(result.value)));
const mayDiscard = () => !dirty.value || window.confirm('Suntingan skrip belum disimpan. Buang suntingan?');
useUnsavedGuard(dirty);

// Naskah yang disalin dan dicetak: hanya yang dipilih.
const fullScript = computed(() => edited.value?.versions[edited.value.selected] ?? '');
// Hanya kata yang berisi huruf atau angka (sama dengan penghitung server).
const countWords = (text) => text.split(/\s+/).filter((word) => /[\p{L}\p{N}]/u.test(word)).length;
// Naskah baru disimpan server sebagai hook, konteks, dan CTA dipisah baris kosong; naskah lama satu paragraf (null).
const PARTS = ['Hook', 'Konteks', 'CTA'];
const HOOK_MAX_WORDS = 8; // 3 detik pertama, sama dengan aturan di VoScriptGenerator.
const sections = (text) => {
    const parts = text.split('\n\n');
    return parts.length === 3 ? parts : null;
};
const hookLong = (text) => countWords(text) > HOOK_MAX_WORDS;
function setPart(index, part, value) {
    const parts = sections(edited.value.versions[index]);
    parts[part] = value.replace(/\s*\n\s*/g, ' ');
    edited.value.versions[index] = parts.join('\n\n');
}
// Riwayat revisi naskah yang sedang dipilih, terbaru di atas.
const selectedRevisions = computed(() => (result.value?.revisions ?? []).filter((item) => item.version === edited.value?.selected));
const original = computed(() => result.value?.script?.originals?.[edited.value?.selected] ?? null);

function show(item) {
    const previous = result.value;
    result.value = item;
    edited.value = item?.status === 'done' && item.script ? toEditable(item) : null;
    fieldErrors.value = {};
    if (item && item.id !== previous?.id) {
        Object.assign(revision, { instruction: '', style: '' });
        showOthers.value = false;
    }
}

// Perbarui satu baris di riwayat dan, bila sedang dibuka, di panel hasil (suntingan yang belum disimpan dipertahankan).
function apply(item) {
    history.value = history.value.some((row) => row.id === item.id) ? history.value.map((row) => (row.id === item.id ? item : row)) : [item, ...history.value].slice(0, 30);
    if (result.value?.id !== item.id) return;
    const keep = dirty.value ? edited.value : null;
    show(item);
    if (keep && item.status === 'done') edited.value = keep;
}

function fail(e, target = fieldErrors) {
    const { message, fields } = apiError(e);
    error.value = message;
    target.value = fields;
}

async function open(item) {
    if (!mayDiscard()) return;
    show(item);
    error.value = '';
    try {
        const { data } = await api.get(`/admin/vo-scripts/${item.id}`);
        apply(data.data);
    } catch (e) {
        fail(e);
    }
}

async function generate() {
    if (!mayDiscard()) return;
    sending.value = true;
    error.value = '';
    fieldErrors.value = {};
    try {
        const payload = { ...form, product: form.product || null };
        const { data } = await api.post('/admin/vo-scripts', payload, { toast: false });
        show(data.data);
        apply(data.data);
        schedule();
    } catch (e) {
        fail(e);
    } finally {
        sending.value = false;
    }
}

async function retry() {
    error.value = '';
    try {
        const { data } = await api.post(`/admin/vo-scripts/${result.value.id}/retry`, {}, { toast: false });
        apply(data.data);
        schedule();
    } catch (e) {
        fail(e);
    }
}

async function save() {
    saving.value = true;
    error.value = '';
    fieldErrors.value = {};
    try {
        const { selected, versions } = edited.value;
        const { data } = await api.patch(`/admin/vo-scripts/${result.value.id}`, { selected, text: versions[selected] }, { toast: 'Skrip disimpan.' });
        edited.value = null;
        apply(data.data);
    } catch (e) {
        fail(e);
    } finally {
        saving.value = false;
    }
}

async function revise() {
    if (!mayDiscard()) return;
    revising.value = true;
    error.value = '';
    reviseErrors.value = {};
    try {
        // Naskah yang direvisi adalah pilihan tersimpan; simpan dulu bila pilihan berubah.
        if (edited.value.selected !== result.value.script.selected) {
            await api.patch(`/admin/vo-scripts/${result.value.id}`, { selected: edited.value.selected }, { toast: false });
        }
        const { data } = await api.post(`/admin/vo-scripts/${result.value.id}/revisions`, { instruction: revision.instruction, style: revision.style || null }, { toast: false });
        Object.assign(revision, { instruction: '', style: '' });
        edited.value = null;
        apply(data.data);
        schedule();
    } catch (e) {
        fail(e, reviseErrors);
    } finally {
        revising.value = false;
    }
}

async function retryRevision(item) {
    error.value = '';
    try {
        const { data } = await api.post(`/admin/vo-scripts/${result.value.id}/revisions/${item.id}/retry`, {}, { toast: false });
        apply(data.data);
        schedule();
    } catch (e) {
        fail(e);
    }
}

async function restore(item) {
    if (!mayDiscard()) return;
    error.value = '';
    try {
        const { data } = await api.post(`/admin/vo-scripts/${result.value.id}/restore`, { version: edited.value.selected, revision: item?.id ?? null }, { toast: 'Naskah dipulihkan.' });
        edited.value = null;
        apply(data.data);
    } catch (e) {
        fail(e);
    }
}

// Pantau naskah yang masih di antrean. Berhenti saat tab tersembunyi; lanjut lagi saat tab terlihat.
let timer = null;
function schedule() {
    clearTimeout(timer);
    timer = null;
    const watching = history.value.some(isBusy) || generating.value || revisionBusy.value;
    if (watching && !document.hidden) timer = setTimeout(poll, POLL_MS);
}

async function poll() {
    const ids = new Set(history.value.filter(isBusy).map((item) => item.id));
    if (generating.value || revisionBusy.value) ids.add(result.value.id);
    await Promise.all([...ids].map(async (id) => {
        const before = history.value.find((row) => row.id === id) ?? result.value;
        try {
            const { data } = await api.get(`/admin/vo-scripts/${id}`, { toast: false });
            const wasBusy = isBusy(before) || (before?.revisions ?? []).some(isBusy);
            apply(data.data);
            const nowBusy = isBusy(data.data) || data.data.revisions.some(isBusy);
            if (wasBusy && !nowBusy) {
                const failed = data.data.status === 'failed' || data.data.revisions[0]?.status === 'failed';
                failed ? toast.error('Skrip VO gagal dibuat. Coba lagi.') : toast.success('Skrip VO selesai.');
            }
        } catch {
            // Jaringan putus sesaat: coba lagi di putaran berikutnya.
        }
    }));
    schedule();
}

const onVisibility = () => (document.hidden ? clearTimeout(timer) : schedule());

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
        styles.value = data.data.styles;
        history.value = data.data.items;
        // Naskah yang masih diproses saat halaman dibuka lagi langsung ditampilkan.
        const busy = history.value.find(isBusy);
        if (busy) await open(busy);
        schedule();
    } catch (e) {
        loadError.value = apiError(e).message;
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

// Bersihkan: isi formulir dan hasil dikosongkan. Brand dan durasi dibiarkan, karena biasanya sama.
function clearAll() {
    if (!mayDiscard()) return;
    Object.assign(form, { product: '', prompt: '' });
    show(null);
    error.value = '';
}

async function reuse(item) {
    if (!mayDiscard()) return;
    Object.assign(form, {
        brand: item.brand,
        product: item.product || '',
        duration_seconds: DURATIONS.includes(item.duration_seconds) ? item.duration_seconds : DURATIONS[0],
        style: item.style || form.style,
        prompt: item.prompt,
    });
    await open(item);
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

onMounted(() => {
    load();
    document.addEventListener('visibilitychange', onVisibility);
});
onBeforeUnmount(() => {
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', onVisibility);
});
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-space-md">
    <PageHeader title="Generator Skrip VO" description="Pilih gaya, lalu tulis topik, komentar pelanggan, fakta, serta format dan arah penutup dalam satu kolom. AI membuat tiga naskah di latar; halaman boleh ditutup. Pilih satu, revisi, lalu rekam." />
    <RouterLink :to="{ name: 'AdminVoKnowledge' }" :class="btn"><AdminIcon name="document" :size="16" />Data pelajaran AI</RouterLink>
  </div>

  <p v-if="!aiEnabled" role="alert" class="mt-space-md rounded-2xl bg-warning-surface px-4 py-3 text-body-sm text-warning">Pembuat AI belum aktif. Hubungi Super Admin.</p>
  <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>

  <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-2">
    <form class="min-w-0 space-y-space-md rounded-3xl border border-border bg-surface p-space-md shadow-card" @submit.prevent="generate">
      <p v-if="error && !result" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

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

      <fieldset>
        <legend class="mb-1 text-label-md">Gaya VO</legend>
        <div class="flex flex-wrap gap-2">
          <label v-for="style in styles" :key="style.key" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border px-4 text-label-md transition-colors duration-150 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary" :class="form.style === style.key ? 'border-primary bg-accent-tint-15' : 'border-border hover:border-secondary'">
            <input v-model="form.style" type="radio" name="gaya" :value="style.key" class="sr-only" />{{ style.label }}
          </label>
        </div>
        <span v-if="fieldErrors.style" class="mt-1 block text-body-sm text-error">{{ fieldErrors.style[0] }}</span>
      </fieldset>

      <!-- div, bukan label: klik di daftar opsi tidak boleh diteruskan lagi ke input. -->
      <div class="text-label-md">
        <span class="mb-1 block">Produk <span class="font-normal text-secondary">(opsional)</span></span>
        <SearchSelect v-model="form.product" :options="products" label="Produk" all-label="Semua produk brand ini" />
        <span v-if="fieldErrors.product" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.product[0] }}</span>
      </div>


      <label class="block text-label-md">
        Prompt
        <textarea v-model="form.prompt" rows="8" required :maxlength="MAX_PROMPT" placeholder="Topik, komentar pelanggan, fakta yang boleh disebut, format, dan arah penutup. Contoh:&#10;Banyak yang mengira Nastar Sultan kurang matang, padahal teksturnya memang chewy.&#10;Komentar: Kak, nastarnya kok peot ya?&#10;Fakta: pakai butter Wijsman, selai nanas masak sendiri.&#10;Format: jawab komentar dengan cerita dari dapur.&#10;Penutup: ajak datang ke toko." :class="`${field} resize-y`"></textarea>
        <span class="mt-1 flex justify-between gap-2 text-body-sm font-normal text-secondary">
          <span v-if="fieldErrors.prompt" class="text-error">{{ fieldErrors.prompt[0] }}</span>
          <span class="ml-auto tabular-nums">{{ form.prompt.length }}/{{ MAX_PROMPT }}</span>
        </span>
      </label>

      <p class="text-body-sm text-secondary">Tiap naskah dibagi Hook (3 detik pertama, paling banyak 8 kata), Konteks, dan CTA. Tanpa arahan format, alurnya hook, masalah, solusi, lalu ajakan penutup sesuai gaya. Harga, promo, ongkir, ketahanan, dan klaim lain hanya disebut kalau Anda tulis di prompt. Tetap periksa hasilnya sebelum direkam.</p>

      <div class="flex flex-wrap items-center gap-2">
        <button type="submit" :disabled="sending || !aiEnabled" :aria-busy="sending" :class="`${btnPrimary} min-w-40 justify-center`">
          <StarLoader v-if="sending" :size="22" />
          <AdminIcon v-else name="sparkles" :size="16" />
          <span :class="sending ? 'sr-only' : ''">{{ sending ? 'Mengirim...' : 'Buat skrip' }}</span>
        </button>
        <button v-if="form.prompt || result || error" type="button" :disabled="sending" :class="btn" @click="clearAll"><AdminIcon name="x" :size="16" />Bersihkan</button>
      </div>
    </form>

    <section aria-labelledby="hasil" class="min-w-0 space-y-space-md" aria-live="polite">
      <h2 id="hasil" class="flex items-center gap-2 font-heading text-headline-sm"><span class="size-3 rounded-full bg-success" aria-hidden="true"></span>Hasil</h2>
      <p v-if="!result" class="rounded-3xl border border-dashed border-border p-space-md text-center text-body-sm text-secondary">Skrip VO muncul di sini.</p>
      <template v-else-if="generating">
        <PressLoader label="Membuat skrip" :size="10" :height="320" />
        <p class="text-center text-body-sm text-secondary">{{ STATUS[result.status][0] }}. Boleh tutup atau pindah halaman; hasilnya tersimpan dan muncul di sini.</p>
      </template>
      <div v-else-if="result.status === 'failed'" class="space-y-3 rounded-3xl border border-border bg-surface p-space-md">
        <p role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ result.error || 'Gagal dibuat.' }}</p>
        <p v-if="error" role="alert" class="text-body-sm text-error">{{ error }}</p>
        <button type="button" :disabled="!aiEnabled" :class="btnPrimary" @click="retry"><AdminIcon name="redo" :size="16" />Coba lagi</button>
      </div>
      <template v-else-if="ready">
        <p v-if="error" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>
        <p v-if="result.style" class="text-body-sm"><span class="text-secondary">Gaya:</span> <b>{{ styleLabel(result.style) }}</b></p>
        <fieldset class="space-y-space-md" :disabled="revisionBusy">
          <legend class="mb-2 text-label-md">{{ locked ? 'Naskah terpilih. Naskah lain disimpan dan disembunyikan.' : 'Pilih satu naskah. Hanya yang dipilih bisa disunting dan direvisi.' }}</legend>
          <template v-for="(text, index) in edited.versions" :key="index">
          <div v-if="visible(index)" class="rounded-3xl border p-space-md" :class="edited.selected === index ? 'border-success bg-[#E6F4EA] shadow-card' : 'border-border bg-surface'">
            <label class="flex min-h-11 items-center gap-3" :class="locked ? '' : 'cursor-pointer'">
              <input v-if="!locked" v-model="edited.selected" type="radio" name="naskah" :value="index" class="size-5 shrink-0 accent-primary" />
              <span class="text-label-md">Hasil {{ index + 1 }}</span>
              <span class="ml-auto text-right text-body-sm tabular-nums text-secondary">{{ countWords(text) }} kata · ±{{ Math.round(countWords(text) / WORDS_PER_SECOND) }} detik</span>
            </label>
            <div v-if="sections(text) && edited.selected === index" class="space-y-3">
              <label v-for="(part, p) in sections(text)" :key="p" class="block text-label-md">
                <span class="flex flex-wrap items-center gap-2">
                  {{ PARTS[p] }}
                  <span v-if="p === 0" class="text-body-sm font-normal" :class="hookLong(part) ? 'text-error' : 'text-secondary'">3 detik pertama · {{ countWords(part) }}/{{ HOOK_MAX_WORDS }} kata</span>
                </span>
                <textarea :value="part" :rows="p === 1 ? 6 : 2" :maxlength="MAX_SCRIPT" :class="`${field} resize-y !py-3 !leading-loose field-sizing-content`" @input="setPart(index, p, $event.target.value)"></textarea>
                <span v-if="p === 0 && hookLong(part)" class="mt-1 block text-body-sm font-normal text-error">Hook lebih dari {{ HOOK_MAX_WORDS }} kata; bisa lewat 3 detik.</span>
              </label>
            </div>
            <textarea v-else-if="edited.selected === index" v-model="edited.versions[index]" rows="8" :maxlength="MAX_SCRIPT" :aria-label="`Teks hasil ${index + 1}`" :class="`${field} resize-y !py-3 !leading-loose field-sizing-content`"></textarea>
            <dl v-else-if="sections(text)" class="mt-2 space-y-2" :class="locked ? 'text-secondary' : 'cursor-pointer'" @click="!locked && !revisionBusy && (edited.selected = index)">
              <div v-for="(part, p) in sections(text)" :key="p">
                <dt class="text-label-sm uppercase tracking-wide text-secondary">{{ PARTS[p] }}<span v-if="p === 0" class="normal-case tracking-normal"> · 3 detik pertama</span></dt>
                <dd class="break-words text-body-md leading-loose">{{ part }}</dd>
              </div>
            </dl>
            <p v-else class="mt-2 whitespace-pre-line break-words text-body-md leading-loose" :class="locked ? 'text-secondary' : 'cursor-pointer'" @click="!locked && !revisionBusy && (edited.selected = index)">{{ text }}</p>
          </div>
          </template>
        </fieldset>
        <button v-if="locked && edited.versions.length > 1" type="button" :aria-expanded="showOthers" :class="btn" @click="showOthers = !showOthers"><AdminIcon :name="showOthers ? 'x' : 'eye'" :size="16" />{{ showOthers ? 'Sembunyikan naskah lain' : `Lihat ${edited.versions.length - 1} naskah lain` }}</button>

        <p v-if="fieldErrors.text" role="alert" class="text-body-sm text-error">{{ fieldErrors.text[0] }}</p>
        <span v-if="dirty" class="block text-body-sm text-secondary">Perubahan belum disimpan.</span>
        <div class="flex flex-wrap items-center gap-2">
          <button type="button" :disabled="!dirty || saving || revisionBusy" :aria-busy="saving" :class="btnPrimary" @click="save"><AdminIcon name="check" :size="16" />{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
          <button type="button" :class="btn" @click="copy(fullScript)"><AdminIcon name="copy" :size="16" />Salin skrip</button>
          <button type="button" :class="btn" @click="downloadPdf"><AdminIcon name="printer" :size="16" />Unduh PDF</button>
        </div>

        <form class="space-y-space-md rounded-3xl border border-border bg-surface p-space-md shadow-card" @submit.prevent="revise">
          <h3 class="text-label-lg">Revisi Hasil {{ edited.selected + 1 }} dengan AI</h3>
          <label class="block text-label-md">
            Apa yang perlu diubah
            <textarea v-model="revision.instruction" rows="3" required :maxlength="MAX_INSTRUCTION" :disabled="revisionBusy" placeholder="Contoh: lebih santai, ubah jadi format tips, tutup dengan ajakan follow." :class="`${field} resize-y`"></textarea>
            <span class="mt-1 flex justify-between gap-2 text-body-sm font-normal text-secondary">
              <span v-if="reviseErrors.instruction" class="text-error">{{ reviseErrors.instruction[0] }}</span>
              <span class="ml-auto tabular-nums">{{ revision.instruction.length }}/{{ MAX_INSTRUCTION }}</span>
            </span>
          </label>
          <label class="block text-label-md">
            Gaya <span class="font-normal text-secondary">(opsional)</span>
            <select v-model="revision.style" :disabled="revisionBusy" :class="field">
              <option value="">Tetap{{ result.style ? ` (${styleLabel(result.style)})` : '' }}</option>
              <option v-for="style in styles.filter((item) => item.key !== result.style)" :key="style.key" :value="style.key">Ganti ke {{ style.label }}</option>
            </select>
            <span v-if="reviseErrors.style" class="mt-1 block text-body-sm font-normal text-error">{{ reviseErrors.style[0] }}</span>
          </label>
          <p v-if="dirty" class="text-body-sm text-secondary">Suntingan yang belum disimpan tidak ikut direvisi.</p>
          <button type="submit" :disabled="revising || revisionBusy || !aiEnabled" :aria-busy="revising || revisionBusy" :class="`${btnPrimary} min-w-40 justify-center`">
            <StarLoader v-if="revising || revisionBusy" :size="22" />
            <AdminIcon v-else name="sparkles" :size="16" />
            <span :class="revising || revisionBusy ? 'sr-only' : ''">{{ revisionBusy ? 'Sedang direvisi...' : 'Revisi dengan AI' }}</span>
          </button>
          <p v-if="revisionBusy" class="text-body-sm text-secondary">Revisi berjalan di latar. Boleh tutup halaman; hasilnya tersimpan.</p>
        </form>

        <section v-if="selectedRevisions.length" aria-labelledby="riwayat-revisi" class="space-y-2">
          <h3 id="riwayat-revisi" class="text-label-lg">Riwayat revisi Hasil {{ edited.selected + 1 }}</h3>
          <ol class="space-y-2">
            <li v-for="item in selectedRevisions" :key="item.id" class="min-w-0 space-y-2 rounded-2xl border border-border bg-surface p-3">
              <div class="flex flex-wrap items-center gap-2 text-body-sm">
                <span class="text-label-md">{{ KINDS[item.kind] }}</span>
                <span v-if="item.style" class="rounded-full bg-accent-tint-15 px-2 py-0.5 text-label-sm">{{ styleLabel(item.style) }}</span>
                <span v-if="item.status !== 'done'" class="rounded-full px-2 py-0.5 text-label-sm" :class="STATUS[item.status][1]">{{ STATUS[item.status][0] }}</span>
                <span class="text-secondary">{{ item.author || 'Akun dihapus' }} · {{ dateTime.format(new Date(item.created_at)) }}</span>
              </div>
              <p v-if="item.instruction" class="break-words text-body-sm">"{{ item.instruction }}"</p>
              <p v-if="item.status === 'failed'" class="text-body-sm text-error">{{ item.error }}</p>
              <details v-if="item.text" class="text-body-sm">
                <summary class="flex min-h-11 cursor-pointer items-center text-label-md">Lihat teks</summary>
                <dl v-if="sections(item.text)" class="space-y-2">
                  <div v-for="(part, p) in sections(item.text)" :key="p">
                    <dt class="text-label-sm uppercase tracking-wide text-secondary">{{ PARTS[p] }}</dt>
                    <dd class="break-words leading-loose">{{ part }}</dd>
                  </div>
                </dl>
                <p v-else class="whitespace-pre-line break-words leading-loose">{{ item.text }}</p>
              </details>
              <button v-if="item.status === 'done' && item.text !== edited.versions[edited.selected]" type="button" :disabled="revisionBusy" :class="btn" @click="restore(item)"><AdminIcon name="undo" :size="16" />Pakai teks ini</button>
              <button v-if="item.status === 'failed' && item.kind === 'ai'" type="button" :disabled="revisionBusy || !aiEnabled" :class="btn" @click="retryRevision(item)"><AdminIcon name="redo" :size="16" />Coba lagi</button>
            </li>
          </ol>
          <button v-if="original && original !== edited.versions[edited.selected]" type="button" :disabled="revisionBusy" :class="btn" @click="restore(null)"><AdminIcon name="undo" :size="16" />Kembali ke teks asli AI</button>
        </section>
      </template>
    </section>
  </div>

  <section v-if="history.length" aria-labelledby="riwayat" class="mt-space-lg">
    <h2 id="riwayat" class="flex items-center gap-2 font-heading text-headline-sm"><span class="size-3 rounded-full bg-[#4338CA]" aria-hidden="true"></span>Riwayat</h2>
    <ul class="mt-space-md grid gap-space-md md:grid-cols-2">
      <li v-for="item in history" :key="item.id" class="flex min-w-0 flex-col gap-2 rounded-3xl border border-l-4 border-[#4338CA]/30 border-l-[#4338CA] bg-[#ECEEFB] p-space-md shadow-card">
        <div class="flex flex-wrap items-center gap-2">
          <span class="rounded-full bg-[#4338CA] px-2.5 py-1 text-label-sm text-surface">{{ brandLabel(item.brand) }}</span>
          <span v-if="item.style" class="rounded-full border border-[#4338CA]/40 px-2.5 py-1 text-label-sm">{{ styleLabel(item.style) }}</span>
          <span v-if="item.status !== 'done'" class="rounded-full px-2.5 py-1 text-label-sm" :class="STATUS[item.status][1]">{{ STATUS[item.status][0] }}</span>
          <span class="text-body-sm text-secondary">{{ item.duration_seconds }} detik · {{ item.author || 'Akun dihapus' }} · {{ dateTime.format(new Date(item.created_at)) }}</span>
        </div>
        <p class="line-clamp-3 break-words text-body-sm">{{ item.prompt }}</p>
        <div class="mt-auto flex items-center justify-between gap-2 pt-1">
          <button type="button" :class="btn" @click="reuse(item)">Lihat hasil</button>
          <TrashButton subject="riwayat skrip" icon-only @click="remove(item)" />
        </div>
      </li>
    </ul>
  </section>

  <!-- Lembar cetak: di luar aplikasi supaya menu admin tidak ikut tercetak. -->
  <Teleport to="body">
    <article v-if="ready" class="vo-print">
      <h1>Skrip VO {{ brandLabel(result.brand) }}</h1>
      <p class="vo-meta">{{ result.product || 'Semua produk' }} · {{ result.duration_seconds }} detik{{ result.style ? ` · ${styleLabel(result.style)}` : '' }} · {{ dateTime.format(new Date(result.created_at)) }}</p>
      <p class="vo-meta">Prompt: {{ result.prompt }}</p>
      <template v-if="sections(fullScript)">
        <template v-for="(part, p) in sections(fullScript)" :key="p">
          <h2>{{ PARTS[p] }}{{ p === 0 ? ' (3 detik pertama)' : '' }}</h2>
          <p class="vo-part">{{ part }}</p>
        </template>
      </template>
      <p v-else class="vo-script">{{ fullScript }}</p>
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
    .vo-print .vo-part { margin-top: 4pt; font-size: 13pt; line-height: 2.2; }
    .vo-print .vo-meta { font-size: 9.5pt; color: #444; }
}
</style>
