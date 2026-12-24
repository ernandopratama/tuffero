<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import AppModal from '../../components/ui/AppModal.vue';
import CtaButton from '../../components/ui/CtaButton.vue';
import IconAction from '../../components/ui/IconAction.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';

// D-188 tahap 5a: metrik @alurkisahcerita, disalin manual dari Insights Instagram. Hanya Admin AKC, Pemilik, dan Super Admin
// yang melihat; Pemilik tidak mencatat. Kosong berarti tidak tersedia, bukan 0. Tarikan otomatis lewat Instagram Login menyusul (tahap 5b).
const ACCOUNT_FIELDS = { followers_total: 'Total followers', followers_gained: 'Followers baru', views: 'Views', accounts_reached: 'Akun dijangkau', accounts_engaged: 'Akun berinteraksi', interactions: 'Interaksi', profile_visits: 'Kunjungan profil' };
const STORY_FIELDS = { views: 'Views', reach: 'Jangkauan', likes: 'Suka', comments: 'Komentar', shares: 'Dibagikan', saves: 'Disimpan' };
const FORMATS = { carousel: 'Carousel', reels: 'Reels', narrated_video: 'Video narasi', long_caption: 'Caption panjang' };

const num = new Intl.NumberFormat('id-ID');
const day = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
const fmt = (value) => (value === null || value === undefined ? '-' : num.format(value));
const fmtDay = (value) => day.format(new Date(`${value}T00:00:00`));
const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

const card = 'rounded-3xl border border-border bg-surface p-space-md shadow-card max-sm:p-4';
const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 block min-h-11 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal tabular-nums focus:outline-2 focus:outline-primary disabled:opacity-70';
const btn = `inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;

const accounts = ref([]);
const stories = ref([]);
const periods = ref([1, 7, 30]);
const canRecord = ref(false);
const loading = ref(true);
const loadError = ref('');

async function load() {
    loadError.value = '';
    try {
        const { data } = await api.get('/admin/akc/metrics');
        accounts.value = data.data.accounts;
        stories.value = data.data.stories;
        periods.value = data.data.periods;
        canRecord.value = data.data.can_record;
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}
onMounted(load);

// Ringkasan: catatan terbaru dan selisih followers dengan catatan sebelumnya pada periode yang sama.
const latest = computed(() => accounts.value[0] ?? null);
const followerDelta = computed(() => {
    if (!latest.value) return null;
    const previous = accounts.value.find((row) => row !== latest.value && row.period_days === latest.value.period_days);
    return previous ? latest.value.followers_total - previous.followers_total : null;
});
const measured = computed(() => stories.value.filter((story) => story.latest));
const ranked = computed(() => [...stories.value].sort((a, b) => (b.latest?.views ?? -1) - (a.latest?.views ?? -1)));

// Formulir akun.
const blankAccount = () => ({ period_days: 7, period_end: today(), ...Object.fromEntries(Object.keys(ACCOUNT_FIELDS).map((key) => [key, ''])) });
const account = reactive(blankAccount());
const accountBusy = ref(false);
const accountError = ref('');
const accountFields = ref({});
const toNumbers = (obj, keys) => Object.fromEntries(keys.map((key) => [key, obj[key] === '' || obj[key] === null ? null : Number(obj[key])]));

async function saveAccount() {
    accountBusy.value = true;
    accountError.value = '';
    accountFields.value = {};
    try {
        await api.post('/admin/akc/metrics/account', { period_days: account.period_days, period_end: account.period_end, ...toNumbers(account, Object.keys(ACCOUNT_FIELDS)) }, { toast: 'Performa akun disimpan.' });
        Object.assign(account, blankAccount());
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        accountError.value = message;
        accountFields.value = fields;
    } finally {
        accountBusy.value = false;
    }
}

// Catat metrik satu cerita lewat modal.
const storyDialog = ref(null);
const target = ref(null);
const storyForm = reactive({});
const storyBusy = ref(false);
const storyError = ref('');
const storyFields = ref({});

function openStory(story) {
    target.value = story;
    Object.assign(storyForm, { measured_on: today(), post_url: story.latest?.post_url ?? '', ...Object.fromEntries(Object.keys(STORY_FIELDS).map((key) => [key, ''])) });
    storyError.value = '';
    storyFields.value = {};
    storyDialog.value.showModal();
}

async function saveStory() {
    storyBusy.value = true;
    storyError.value = '';
    storyFields.value = {};
    try {
        await api.post(`/admin/akc/stories/${target.value.id}/metrics`, { measured_on: storyForm.measured_on, post_url: storyForm.post_url.trim() || null, ...toNumbers(storyForm, Object.keys(STORY_FIELDS)) }, { toast: 'Metrik cerita disimpan.' });
        storyDialog.value.close();
        await load();
    } catch (e) {
        const { message, fields } = apiError(e);
        storyError.value = message;
        storyFields.value = fields;
    } finally {
        storyBusy.value = false;
    }
}

const deleteDialog = ref(null);
const toDelete = ref(null);
const deleteBusy = ref(false);

function askDelete(kind, id, label) {
    toDelete.value = { kind, id, label };
    deleteDialog.value.showModal();
}

async function confirmDelete() {
    deleteBusy.value = true;
    try {
        const path = toDelete.value.kind === 'account' ? `/admin/akc/metrics/account/${toDelete.value.id}` : `/admin/akc/story-metrics/${toDelete.value.id}`;
        await api.delete(path, { toast: 'Catatan metrik dihapus.' });
        deleteDialog.value.close();
        await load();
    } catch (e) {
        loadError.value = apiError(e).message;
        deleteDialog.value.close();
    } finally {
        deleteBusy.value = false;
    }
}
</script>

<template>
  <PageHeader title="Metrik" description="Performa Instagram @alurkisahcerita, disalin manual dari Insights. Hanya Admin AKC, Pemilik, dan Super Admin yang bisa melihat. Kosong berarti tidak tersedia." />

  <div v-if="loading" role="status" aria-label="Memuat metrik" class="mt-space-lg grid gap-space-md md:grid-cols-3">
    <div v-for="n in 3" :key="n" class="h-28 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
  </div>

  <div v-else-if="loadError && !accounts.length && !stories.length" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`rounded-full border border-on-error-surface px-4 py-1.5 pointer-coarse:min-h-11 text-label-md hover:bg-error/10 ${press}`" @click="load">Muat ulang</button>
  </div>

  <template v-else>
    <p v-if="loadError" role="alert" class="mt-space-md rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ loadError }}</p>

    <ul class="mt-space-lg grid grid-cols-2 gap-3 md:grid-cols-3 md:gap-space-md" aria-label="Ringkasan">
      <li :class="card">
        <span class="block text-body-sm text-secondary">Total followers</span>
        <span class="block font-heading text-headline-sm tabular-nums">{{ fmt(latest?.followers_total) }}</span>
        <span class="block text-body-sm text-secondary">{{ latest ? `per ${fmtDay(latest.period_end)}` : 'Belum ada catatan' }}</span>
      </li>
      <li :class="card">
        <span class="block text-body-sm text-secondary">Perubahan followers</span>
        <span class="block font-heading text-headline-sm tabular-nums" :class="followerDelta > 0 ? 'text-success' : followerDelta < 0 ? 'text-error' : ''">{{ followerDelta === null ? '-' : `${followerDelta > 0 ? '+' : ''}${num.format(followerDelta)}` }}</span>
        <span class="block text-body-sm text-secondary">Dibanding catatan {{ latest ? `${latest.period_days} hari` : '' }} sebelumnya</span>
      </li>
      <li :class="`${card} max-md:col-span-2`">
        <span class="block text-body-sm text-secondary">Cerita terukur</span>
        <span class="block font-heading text-headline-sm tabular-nums">{{ measured.length }}/{{ stories.length }}</span>
        <span class="block text-body-sm text-secondary">Cerita diposting yang punya catatan metrik</span>
      </li>
    </ul>

    <section aria-labelledby="akun-title" :class="`${card} mt-space-md`">
      <h2 id="akun-title" class="font-heading text-headline-sm">Performa akun</h2>
      <form v-if="canRecord" class="mt-space-md space-y-space-md" @submit.prevent="saveAccount">
        <p v-if="accountError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ accountError }}</p>
        <fieldset :disabled="accountBusy" class="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-5">
          <label class="block text-label-md">
            Periode
            <select v-model.number="account.period_days" :class="field"><option v-for="p in periods" :key="p" :value="p">{{ p }} hari</option></select>
          </label>
          <label class="block text-label-md">
            Sampai tanggal
            <input v-model="account.period_end" type="date" required :max="today()" :class="field">
            <span v-if="accountFields.period_end" class="block text-body-sm font-normal text-error">{{ accountFields.period_end[0] }}</span>
          </label>
          <label v-for="(label, key) in ACCOUNT_FIELDS" :key="key" class="block text-label-md">
            {{ label }}<span v-if="key !== 'followers_total'" class="font-normal text-secondary"> (opsional)</span>
            <input v-model="account[key]" type="number" min="0" inputmode="numeric" :required="key === 'followers_total'" :class="field">
            <span v-if="accountFields[key]" class="block text-body-sm font-normal text-error">{{ accountFields[key][0] }}</span>
          </label>
        </fieldset>
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p class="text-body-sm text-secondary">Periode dan tanggal yang sama memperbarui catatan lama.</p>
          <!-- mr/mb: ruang untuk bayangan tombol miring -->
          <CtaButton type="submit" :busy="accountBusy" class="mb-1.5 mr-2">{{ accountBusy ? 'Menyimpan...' : 'Simpan' }}</CtaButton>
        </div>
      </form>

      <p v-if="!accounts.length" class="mt-space-md rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Belum ada catatan performa akun.</p>
      <div v-else class="@container relative mt-space-md overflow-x-auto">
        <table class="w-full min-w-[44rem] text-left text-body-sm tabular-nums [--card-pad:0px] @max-xl:card-table">
          <thead class="text-label-sm text-secondary">
            <tr><th scope="col" class="py-2 pr-3">Periode</th><th v-for="(label, key) in ACCOUNT_FIELDS" :key="key" scope="col" class="py-2 pr-3 text-right">{{ label }}</th><th v-if="canRecord" scope="col" class="py-2"><span class="sr-only">Aksi</span></th></tr>
          </thead>
          <tbody class="divide-y divide-border">
            <tr v-for="row in accounts" :key="row.id">
              <td data-card="title" class="py-2 pr-3 whitespace-nowrap">{{ row.period_days }} hari s.d. {{ fmtDay(row.period_end) }}</td>
              <td v-for="(label, key) in ACCOUNT_FIELDS" :key="key" :data-label="label" data-card="stat" class="py-2 pr-3 text-right">{{ fmt(row[key]) }}</td>
              <td v-if="canRecord" data-card="actions" class="py-1 text-right"><IconAction icon="trash" tone="danger" label="Hapus" :subject="`catatan ${row.period_days} hari ${fmtDay(row.period_end)}`" @click="askDelete('account', row.id, `${row.period_days} hari s.d. ${fmtDay(row.period_end)}`)" /></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section aria-labelledby="cerita-title" :class="`${card} mt-space-md`">
      <h2 id="cerita-title" class="font-heading text-headline-sm">Performa cerita</h2>
      <p class="mt-1 text-body-sm text-secondary">Cerita berstatus "Sudah diposting", diurutkan dari views catatan terakhir.</p>
      <p v-if="!stories.length" class="mt-space-md rounded-2xl bg-background px-4 py-6 text-center text-body-sm text-secondary">Belum ada cerita yang ditandai sudah diposting.</p>
      <ul v-else class="mt-space-md divide-y divide-border">
        <li v-for="story in ranked" :key="story.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3">
          <div class="min-w-0 flex-1 basis-60">
            <p class="text-label-md break-words">#{{ story.number }} {{ story.title }} <span class="font-normal text-secondary">· {{ FORMATS[story.format] ?? story.format }}</span></p>
            <p v-if="story.latest" class="text-body-sm text-secondary tabular-nums">
              {{ Object.entries(STORY_FIELDS).filter(([key]) => story.latest[key] !== null).map(([key, label]) => `${label} ${fmt(story.latest[key])}`).join(' · ') || 'Tanpa angka' }} · per {{ fmtDay(story.latest.measured_on) }}
              <a v-if="story.latest.post_url" :href="story.latest.post_url" target="_blank" rel="noopener noreferrer nofollow" class="ml-1 underline underline-offset-2 hover:text-primary">Buka postingan</a>
            </p>
            <p v-else class="text-body-sm text-secondary">Belum ada catatan metrik.</p>
          </div>
          <div v-if="canRecord" class="flex items-center gap-1">
            <IconAction v-if="story.latest" icon="trash" tone="danger" label="Hapus catatan terakhir" :subject="story.title" @click="askDelete('story', story.latest.id, `${story.title}, ${fmtDay(story.latest.measured_on)}`)" />
            <button type="button" :class="btn" @click="openStory(story)"><AdminIcon name="chart" :size="16" />Catat</button>
          </div>
        </li>
      </ul>
    </section>
  </template>

  <AppModal ref="storyDialog" variant="create" size="xl" icon="chart" title="Catat metrik cerita" :subtitle="target ? `#${target.number} ${target.title}` : ''">
    <form id="akc-story-metric-form" class="space-y-space-md" @submit.prevent="saveStory">
      <p v-if="storyError" role="alert" class="rounded-2xl bg-error-surface px-4 py-3 text-body-sm text-on-error-surface">{{ storyError }}</p>
      <fieldset :disabled="storyBusy" class="grid grid-cols-2 gap-3 md:grid-cols-3">
        <label class="col-span-2 block text-label-md md:col-span-1">
          Tanggal ukur
          <input v-model="storyForm.measured_on" type="date" required :max="today()" :class="field">
          <span v-if="storyFields.measured_on" class="block text-body-sm font-normal text-error">{{ storyFields.measured_on[0] }}</span>
        </label>
        <label class="col-span-2 block text-label-md">
          Tautan postingan <span class="font-normal text-secondary">(opsional)</span>
          <input v-model="storyForm.post_url" type="url" maxlength="500" placeholder="https://www.instagram.com/p/..." :class="field">
          <span v-if="storyFields.post_url" class="block text-body-sm font-normal text-error">{{ storyFields.post_url[0] }}</span>
        </label>
        <label v-for="(label, key) in STORY_FIELDS" :key="key" class="block text-label-md">
          {{ label }}
          <input v-model="storyForm[key]" type="number" min="0" inputmode="numeric" :class="field">
          <span v-if="storyFields[key]" class="block text-body-sm font-normal text-error">{{ storyFields[key][0] }}</span>
        </label>
      </fieldset>
      <p class="text-body-sm text-secondary">Angka kumulatif sampai tanggal ukur. Tanggal yang sama memperbarui catatan lama. Kosongkan yang tidak tersedia.</p>
    </form>
    <template #footer>
      <button type="button" :disabled="storyBusy" :class="btn" @click="storyDialog.close()">Batal</button>
      <!-- ml/mr/mb: jarak dari tombol sebelah dan ruang untuk sisi serta bayangan tombol miring -->
      <CtaButton type="submit" form="akc-story-metric-form" :busy="storyBusy" class="mb-1.5 ml-3 mr-2">{{ storyBusy ? 'Menyimpan...' : 'Simpan' }}</CtaButton>
    </template>
  </AppModal>

  <AppModal ref="deleteDialog" variant="delete" size="md" title="Hapus catatan metrik?" :subtitle="toDelete?.label">
    <p class="text-body-sm">Catatan ini hilang dari daftar. Penghapusan tercatat di Audit Log.</p>
    <template #footer>
      <button type="button" :disabled="deleteBusy" :class="btn" @click="deleteDialog.close()">Batal</button>
      <button type="button" :disabled="deleteBusy" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="confirmDelete"><AdminIcon name="trash" :size="16" />{{ deleteBusy ? 'Menghapus...' : 'Hapus' }}</button>
    </template>
  </AppModal>
</template>
