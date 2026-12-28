<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../utils/api';
import { apiError } from '../utils/apiError';
import { formatDate } from '../utils/datetime';
import { useAuthStore } from '../stores/auth';
import AdminIcon from './AdminIcon.vue';
import StatusBadge from './ui/StatusBadge.vue';

// Template balasan CS (hanya pemegang izin templates.manage). Server mengisi variabel dari data pesanan; teks bisa disunting
// sebelum dipakai. CS membuka WhatsApp dengan teks terisi, menyalin teksnya, atau (pemegang izin emails.send) mengirim email
// ke pelanggan dengan menekan Kirim. Email buatan CS tidak terkirim tanpa tindakan CS; daftar "Pesan otomatis" di bawah adalah
// email sistem (pembatalan dan refund, D-149) dengan status kirim sebenarnya, dan CS boleh mengirim ulang.
// url = endpoint template untuk satu data, mis. /admin/refunds/1/reply-templates.
const props = defineProps({ url: { type: String, required: true } });

const auth = useAuthStore();
const templates = ref([]);
const whatsapp = ref(null);
const chosen = ref('');
const text = ref('');
const loading = ref(false);
const error = ref('');
const loadFailed = ref(false); // galat memuat bisa dicoba lagi; galat menyalin tidak
const copied = ref(false);

// Tamu hanya menerima empat pesan otomatis, WhatsApp atau email (D-160, D-208); kabar lain dikirim CS lewat templat, lalu CS menandainya di sini.
// Penanda hanya dicatat (audit log), tidak mengirim pesan.
const informed = ref([]);
const marking = ref(false);
const informedError = ref('');
const informedUrl = computed(() => props.url.replace(/reply-templates$/, 'customer-informed'));

// Email: alamat tujuan selalu dari server (disamarkan di sini); isi email tidak disimpan, hanya jejak kirimnya.
const emailUrl = computed(() => props.url.replace(/reply-templates$/, 'customer-emails'));
const emailTo = ref(null);
const sentEmails = ref([]);
const autoMessages = ref([]);
const resendingId = ref('');
const autoError = ref('');
const AUTO_STATUS = { pending: 'Menunggu', queued: 'Dalam antrean', sent: 'Terkirim', failed: 'Gagal', skipped: 'Dilewati (tanpa email sah)' };
const AUTO_TONE = { pending: 'warn', queued: 'info', sent: 'ok', failed: 'bad' };
// Satu daftar dari tiga sumber (otomatis, email CS, dikabari manual), terbaru di atas.
const sentLog = computed(() => [
    ...autoMessages.value.map((m) => ({ key: `auto-${m.id}`, title: m.subject, label: AUTO_STATUS[m.status] || m.status, tone: AUTO_TONE[m.status], via: `Otomatis lewat ${m.channel === 'mail' ? 'email' : 'WhatsApp'}`, at: m.created_at, message: m.can_resend ? m : null })),
    ...sentEmails.value.map((m) => ({ key: `email-${m.id}`, title: m.subject, label: m.status === 'sent' ? 'Terkirim' : 'Gagal', tone: m.status === 'sent' ? 'ok' : 'bad', via: `Email oleh ${m.sent_by}`, at: m.created_at })),
    ...informed.value.map((m, i) => ({ key: `informed-${i}`, title: m.template, label: 'Dikabari manual', tone: 'neutral', via: m.by, at: m.at })),
].sort((a, b) => new Date(b.at) - new Date(a.at)));
const emailOpen = ref(false);
const subject = ref('');
const sending = ref(false);
const emailError = ref('');
const emailOk = ref('');

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60';
const unfinished = computed(() => /\{[a-z_]+\}|\(isi [^)]*\)/.test(text.value));

async function load() {
    if (!auth.can('templates.manage')) return;
    loading.value = true;
    error.value = '';
    loadFailed.value = false;
    chosen.value = '';
    text.value = '';
    emailOpen.value = false;
    emailOk.value = '';
    try {
        const { data } = await api.get(props.url);
        templates.value = data.data.items;
        whatsapp.value = data.data.whatsapp;
        informed.value = data.data.informed ?? [];
        await loadEmails();
    } catch (e) {
        error.value = apiError(e).message;
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
}

async function loadEmails() {
    if (!auth.can('emails.send')) return;
    try {
        const { data } = await api.get(emailUrl.value);
        emailTo.value = data.data.to;
        sentEmails.value = data.data.items;
        autoMessages.value = data.data.notifications ?? [];
    } catch {
        emailTo.value = null; // tanpa riwayat, tombol email disembunyikan; WhatsApp tetap bisa dipakai
    }
}

async function markInformed() {
    marking.value = true;
    informedError.value = '';
    try {
        const { data } = await api.post(informedUrl.value, { template: subject.value || 'Kabar manual' });
        informed.value = data.data.informed;
    } catch (e) {
        informedError.value = apiError(e).message;
    } finally {
        marking.value = false;
    }
}

async function resendAuto(message) {
    resendingId.value = message.id;
    autoError.value = '';
    try {
        await api.post(`${emailUrl.value.replace(/customer-emails$/, 'customer-notifications')}/${message.id}/resend`);
        await loadEmails();
    } catch (e) {
        autoError.value = apiError(e).message;
    } finally {
        resendingId.value = '';
    }
}

function pick() {
    const template = templates.value.find((t) => String(t.id) === chosen.value);
    text.value = template?.text || '';
    subject.value = template?.title || '';
    copied.value = false;
    emailOpen.value = false;
    emailOk.value = '';
}

async function copy() {
    try {
        await navigator.clipboard.writeText(text.value);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 2000);
    } catch {
        error.value = 'Teks belum bisa disalin. Pilih teksnya lalu salin manual.';
    }
}

async function sendEmail() {
    sending.value = true;
    emailError.value = '';
    emailOk.value = '';
    try {
        await api.post(emailUrl.value, { subject: subject.value, text: text.value });
        emailOk.value = `Email terkirim ke ${emailTo.value}.`;
        emailOpen.value = false;
        await loadEmails();
    } catch (e) {
        const { message, fields } = apiError(e);
        emailError.value = fields.subject?.[0] || fields.text?.[0] || message;
    } finally {
        sending.value = false;
    }
}

const waHref = () => `https://wa.me/${whatsapp.value}?text=${encodeURIComponent(text.value)}`;

watch(() => props.url, load);
onMounted(load);
</script>

<template>
  <section v-if="auth.can('templates.manage') && (loading || templates.length || error)" class="rounded-2xl border border-border p-4" aria-labelledby="reply-title">
    <h3 id="reply-title" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="mail" :size="18" />Balas pelanggan</h3>
    <p class="mt-1 text-body-sm text-secondary">Pilih template dan periksa teksnya. Pesan hanya terkirim setelah Anda menekan tombolnya.</p>

    <p v-if="loading" role="status" class="mt-space-md text-body-sm text-secondary">Memuat template...</p>
    <label v-else-if="templates.length" class="mt-space-md block text-label-md">
      Template
      <select v-model="chosen" class="mt-1 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary" :disabled="loading" @change="pick">
        <option value="">Pilih template...</option>
        <option v-for="t in templates" :key="t.id" :value="String(t.id)">{{ t.title }}</option>
      </select>
    </label>

    <template v-if="chosen">
      <label class="mt-space-sm block text-label-md">
        Teks balasan
        <textarea v-model="text" rows="6" maxlength="2000" class="mt-1 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary"></textarea>
      </label>
      <p v-if="unfinished" role="status" class="mt-1 text-body-sm text-warning">Masih ada bagian yang perlu dilengkapi, misalnya yang berada dalam tanda kurung atau kurung kurawal.</p>
      <div class="mt-space-sm flex flex-wrap gap-2">
        <a v-if="whatsapp" :href="waHref()" target="_blank" rel="noopener noreferrer" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`"><AdminIcon name="chat" :size="16" />Buka WhatsApp</a>
        <button v-if="emailTo" type="button" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" :aria-expanded="emailOpen" @click="emailOpen = !emailOpen"><AdminIcon name="mail" :size="16" />Kirim email</button>
        <button type="button" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="copy"><AdminIcon :name="copied ? 'check' : 'copy'" :size="16" />{{ copied ? 'Tersalin' : 'Salin teks' }}</button>
        <button type="button" :disabled="marking" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="markInformed"><AdminIcon name="check" :size="16" />Tandai sudah dikabari</button>
      </div>

      <!-- Konfirmasi kirim email: alamat disamarkan, isi tampil di kolom teks di atas -->
      <form v-if="emailOpen && emailTo" class="mt-space-sm space-y-2 rounded-2xl bg-background/70 p-3" @submit.prevent="sendEmail">
        <p class="text-body-sm">Email akan dikirim ke <strong>{{ emailTo }}</strong> dengan isi seperti kolom "Teks balasan" di atas, ditambah tanda tangan Tim Customer Service Tuffero.</p>
        <label class="block text-label-md">
          Subjek
          <input v-model="subject" required maxlength="150" class="mt-1 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary">
        </label>
        <p v-if="unfinished" role="alert" class="text-body-sm text-warning">Lengkapi dulu bagian yang masih dalam tanda kurung sebelum mengirim.</p>
        <div class="flex flex-wrap gap-2">
          <button :disabled="sending || unfinished || !text.trim()" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`"><AdminIcon name="check" :size="16" />{{ sending ? 'Mengirim...' : 'Kirim sekarang' }}</button>
          <button type="button" :class="`inline-flex min-h-10 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="emailOpen = false">Batal</button>
        </div>
        <p v-if="emailError" role="alert" class="text-body-sm text-error">{{ emailError }}</p>
      </form>
      <p v-if="emailOk" role="status" class="mt-2 flex items-center gap-1 text-body-sm text-success"><AdminIcon name="check" :size="14" />{{ emailOk }}</p>
    </template>

    <p v-if="informedError" role="alert" class="mt-2 text-body-sm text-error">{{ informedError }}</p>
    <div v-if="sentLog.length" class="mt-space-md border-t border-border pt-space-md">
      <h4 id="reply-log" class="text-label-md">Pesan ke pelanggan <span class="text-secondary">({{ sentLog.length }})</span></h4>
      <ul class="mt-1 divide-y divide-border" aria-labelledby="reply-log">
        <li v-for="entry in sentLog" :key="entry.key" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-3 text-body-sm">
          <span class="min-w-0 flex-1 basis-56">
            <span class="block break-words text-label-md">{{ entry.title }}</span>
            <span class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-secondary"><StatusBadge :tone="entry.tone" size="sm">{{ entry.label }}</StatusBadge>{{ entry.via }} · {{ formatDate(entry.at) }}</span>
          </span>
          <button v-if="entry.message" type="button" :disabled="resendingId === entry.message.id" :aria-label="`Kirim ulang ${entry.title}`" :class="`inline-flex min-h-9 pointer-coarse:min-h-11 shrink-0 items-center rounded-full border border-secondary px-3 text-label-md hover:bg-accent-tint-15 ${press}`" @click="resendAuto(entry.message)">{{ resendingId === entry.message.id ? 'Mengirim...' : 'Kirim ulang' }}</button>
        </li>
      </ul>
    </div>
    <p v-if="autoError" role="alert" class="mt-2 text-body-sm text-error">{{ autoError }}</p>

    <p v-if="error" role="alert" class="mt-2 text-body-sm text-error">{{ error }}<button v-if="loadFailed" type="button" class="ml-2 inline-flex min-h-9 pointer-coarse:min-h-11 items-center rounded-full border border-error px-3 text-label-md hover:bg-error-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" @click="load">Coba lagi</button></p>
  </section>
</template>
