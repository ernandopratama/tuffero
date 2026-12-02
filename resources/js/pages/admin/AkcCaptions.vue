<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import PressLoader from '../../components/ui/PressLoader.vue';
import StarLoader from '../../components/ui/StarLoader.vue';
import TrashButton from '../../components/ui/TrashButton.vue';
import { toast } from '../../composables/useToast';
import { useAuthStore } from '../../stores/auth';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// D-188: Generator Caption @alurkisahcerita. Bahan dari cerita AKC atau ditulis bebas, gaya dari Profil Niche, kuota AKC sendiri.
// Tidak ada data Tuffero. "Pakai di cerita" hanya untuk cerita Draf atau Ditolak; server mengecek ulang dan mencatat audit.
const auth = useAuthStore();
const canManage = computed(() => auth.can('akc.manage'));
const dateTime = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

const FORMATS = { carousel: 'Carousel', reels: 'Reels', narrated_video: 'Video narasi', long_caption: 'Caption panjang' };
const EDITABLE = ['draft', 'rejected'];
const MAX_BRIEF = 4000;
const maxFor = (format) => (format === 'long_caption' ? 2200 : 600);

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary disabled:opacity-60';
const btn = `inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;
const btnPrimary = `inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;

const form = reactive({ story: '', format: 'reels', brief: '' });
const busy = ref(false);
const applying = ref(-1);
const error = ref('');
const fieldErrors = ref({});
const aiEnabled = ref(true);
const loading = ref(true);
const loadError = ref('');
const result = ref(null);
const history = ref([]);
const stories = ref([]);
const target = ref('');

const briefLeft = computed(() => MAX_BRIEF - form.brief.length);
const editableStories = computed(() => stories.value.filter((s) => EDITABLE.includes(s.status)));
const targetStory = computed(() => stories.value.find((s) => s.id === target.value) || null);
const storyLabel = (s) => `#${s.number} ${s.title}`;

async function load() {
    try {
        const { data } = await api.get('/admin/akc/captions');
        aiEnabled.value = data.data.ai_enabled;
        history.value = data.data.items;
        stories.value = data.data.stories;
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

// Memilih cerita mengisi format dan isi brief dari ceritanya; tim tetap boleh menyunting sebelum membuat caption.
watch(() => form.story, (id) => {
    const story = stories.value.find((s) => s.id === id);
    if (!story) return;
    form.format = story.format;
    form.brief = `${story.title}\n${story.body || ''}`.trim().slice(0, MAX_BRIEF);
});

// Cerita tujuan "Pakai": cerita sumber bila masih bisa disunting, kalau tidak dibiarkan kosong supaya dipilih sendiri.
function pickTarget(item) {
    const id = item?.story?.id;
    target.value = id && editableStories.value.some((s) => s.id === id) ? id : '';
}

async function generate() {
    busy.value = true;
    error.value = '';
    fieldErrors.value = {};
    try {
        const { data } = await api.post('/admin/akc/captions', { story: form.story || null, format: form.format, brief: form.brief }, { toast: false, timeout: 120000 });
        result.value = data.data;
        history.value = [data.data, ...history.value].slice(0, 30);
        pickTarget(data.data);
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
        toast.success('Caption disalin.');
    } catch {
        toast.error('Tidak bisa menyalin otomatis. Blok teksnya lalu salin manual.');
    }
}

async function apply(index) {
    if (!targetStory.value) return;
    applying.value = index;
    try {
        const { data } = await api.post(`/admin/akc/captions/${result.value.id}/apply`, { story: target.value, index }, { toast: false });
        stories.value = stories.value.map((s) => (s.id === data.data.id ? { ...s, caption: data.data.caption, status: data.data.status } : s));
        toast.success(`Caption dipasang ke cerita ${storyLabel(data.data)}.`);
    } catch (e) {
        toast.error(apiError(e).message);
    } finally {
        applying.value = -1;
    }
}

function clearAll() {
    result.value = null;
    Object.assign(form, { story: '', brief: '' });
    error.value = '';
    fieldErrors.value = {};
}

function reuse(item) {
    Object.assign(form, { story: '', format: item.format, brief: item.brief });
    result.value = item;
    pickTarget(item);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

async function remove(item) {
    try {
        await api.delete(`/admin/akc/captions/${item.id}`, { toast: 'Riwayat dihapus.' });
        history.value = history.value.filter((row) => row.id !== item.id);
        if (result.value?.id === item.id) result.value = null;
    } catch (e) {
        error.value = apiError(e).message;
    }
}

onMounted(load);
</script>

<template>
  <PageHeader title="Generator Caption" description="Pilih cerita atau tulis bebas, AI membuat tiga variasi caption dengan gaya dari Profil Niche. Salin, atau pasang ke cerita yang masih Draf atau Ditolak." />

  <p v-if="!aiEnabled" role="alert" class="mt-space-md rounded-2xl bg-warning-surface px-4 py-3 text-body-sm text-warning">Pembuat AI belum aktif. Hubungi Super Admin.</p>
  <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>

  <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-2">
    <form v-if="canManage" class="space-y-space-md rounded-3xl border border-border bg-surface p-space-md shadow-card" @submit.prevent="generate">
      <p v-if="error" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ error }}</p>

      <div class="grid gap-space-md sm:grid-cols-2">
        <label class="block text-label-md">
          Bahan
          <select v-model="form.story" :disabled="loading" :class="field">
            <option value="">Tulis bebas</option>
            <option v-for="s in stories" :key="s.id" :value="s.id">{{ storyLabel(s) }}</option>
          </select>
          <span v-if="fieldErrors.story" class="mt-1 block text-body-sm font-normal text-error">{{ fieldErrors.story[0] }}</span>
        </label>
        <label class="block text-label-md">
          Format
          <select v-model="form.format" :class="field"><option v-for="(label, key) in FORMATS" :key="key" :value="key">{{ label }}</option></select>
          <span class="mt-1 block text-label-sm font-normal text-secondary">Maksimal {{ maxFor(form.format).toLocaleString('id-ID') }} karakter per caption</span>
        </label>
      </div>

      <label class="block text-label-md">
        Isi cerita atau brief
        <textarea v-model="form.brief" rows="9" required minlength="10" :maxlength="MAX_BRIEF" placeholder="Contoh: Cerita misteri tentang penjaga kos yang setiap malam mendengar ketukan dari kamar kosong. Twist di akhir: ketukannya berasal dari dirinya sendiri di masa lalu." :class="`${field} resize-y`"></textarea>
        <span class="mt-1 block text-right text-label-sm font-normal tabular-nums text-secondary">{{ briefLeft }} karakter tersisa</span>
        <span v-if="fieldErrors.brief" class="block text-body-sm font-normal text-error">{{ fieldErrors.brief[0] }}</span>
      </label>

      <p class="text-body-sm text-secondary">Gaya bahasa, pembaca sasaran, dan daftar hindari diambil dari Profil Niche. Kuota AI dipakai bersama Riset AI (20 per hari).</p>

      <div class="flex flex-wrap items-center gap-2">
        <button type="submit" :disabled="busy || !aiEnabled" :aria-busy="busy" :class="`${btnPrimary} min-w-40 justify-center`">
          <StarLoader v-if="busy" :size="22" />
          <AdminIcon v-else name="sparkles" :size="16" />
          <span :class="busy ? 'sr-only' : ''">{{ busy ? 'Membuat caption...' : 'Buat caption' }}</span>
        </button>
        <button v-if="form.brief || result || error" type="button" :disabled="busy" :class="btn" @click="clearAll"><AdminIcon name="x" :size="16" />Bersihkan</button>
      </div>
    </form>
    <p v-else class="rounded-3xl border border-dashed border-border p-space-md text-body-sm text-secondary">Akun Anda hanya bisa melihat riwayat caption. Membuat caption dilakukan Admin AKC atau Super Admin.</p>

    <section aria-labelledby="hasil" class="space-y-space-md">
      <h2 id="hasil" class="flex items-center gap-2 font-heading text-headline-sm"><span class="size-3 rounded-full bg-success" aria-hidden="true"></span>Hasil</h2>
      <PressLoader v-if="busy" label="Membuat caption" :size="10" :height="380" />
      <p v-else-if="!result" class="rounded-3xl border border-dashed border-border p-space-md text-center text-body-sm text-secondary">Tiga variasi caption muncul di sini.</p>
      <template v-else>
        <label v-if="canManage" class="block text-label-md">
          Pasang ke cerita
          <select v-model="target" :class="field">
            <option value="">Pilih cerita Draf atau Ditolak</option>
            <option v-for="s in editableStories" :key="s.id" :value="s.id">{{ storyLabel(s) }}</option>
          </select>
          <span v-if="!editableStories.length" class="mt-1 block text-body-sm font-normal text-secondary">Belum ada cerita Draf atau Ditolak. Salin caption lalu tempel manual.</span>
          <span v-else-if="targetStory?.caption" class="mt-1 flex items-start gap-1.5 text-body-sm font-normal text-warning"><AdminIcon name="info" :size="16" class="mt-0.5 shrink-0" />Caption lama cerita ini akan diganti.</span>
        </label>
        <ol class="space-y-3">
          <li v-for="(caption, index) in result.captions" :key="index" class="rounded-3xl border border-l-4 border-success/30 border-l-[#2E6B3E] bg-[#E6F4EA] p-space-md shadow-card">
            <p class="inline-flex rounded-full bg-success px-2.5 py-0.5 text-label-sm uppercase tracking-wide text-surface">Variasi {{ index + 1 }}</p>
            <p class="mt-1 whitespace-pre-line break-words text-body-md">{{ caption }}</p>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
              <span class="text-body-sm tabular-nums text-secondary">{{ caption.length }} karakter</span>
              <div class="flex flex-wrap gap-2">
                <button type="button" :class="btn" @click="copy(caption)"><AdminIcon name="copy" :size="16" />Salin</button>
                <button v-if="canManage" type="button" :disabled="!targetStory || applying !== -1" :aria-busy="applying === index" :class="btnPrimary" @click="apply(index)"><AdminIcon name="check" :size="16" />{{ applying === index ? 'Memasang...' : 'Pakai di cerita' }}</button>
              </div>
            </div>
          </li>
        </ol>
      </template>
    </section>
  </div>

  <section v-if="history.length" aria-labelledby="riwayat" class="mt-space-lg">
    <h2 id="riwayat" class="flex items-center gap-2 font-heading text-headline-sm"><span class="size-3 rounded-full bg-[#4338CA]" aria-hidden="true"></span>Riwayat</h2>
    <ul class="mt-space-md grid gap-space-md md:grid-cols-2">
      <li v-for="item in history" :key="item.id" class="flex min-w-0 flex-col gap-2 rounded-3xl border border-l-4 border-[#4338CA]/30 border-l-[#4338CA] bg-[#ECEEFB] p-space-md shadow-card">
        <div class="flex flex-wrap items-center gap-2">
          <span class="rounded-full bg-[#C13584] px-2.5 py-1 text-label-sm text-surface">{{ FORMATS[item.format] }}</span>
          <span v-if="item.story" class="max-w-full truncate rounded-full bg-[#4338CA] px-2.5 py-1 text-label-sm text-surface">#{{ item.story.number }} {{ item.story.title }}</span>
          <span class="text-body-sm text-secondary">{{ item.author || 'Akun dihapus' }} · {{ dateTime.format(new Date(item.created_at)) }}</span>
        </div>
        <p class="line-clamp-3 break-words text-body-sm">{{ item.brief }}</p>
        <div class="mt-auto flex items-center justify-between gap-2 pt-1">
          <button type="button" :class="btn" @click="reuse(item)">Lihat hasil</button>
          <TrashButton v-if="canManage" subject="riwayat caption" icon-only @click="remove(item)" />
        </div>
      </li>
    </ul>
  </section>
  <p v-else-if="!loading && !canManage" class="mt-space-lg rounded-3xl border border-dashed border-border p-space-md text-center text-body-sm text-secondary">Belum ada caption yang dibuat.</p>
</template>
