<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AdminIcon from '../../components/AdminIcon.vue';
import AdminComments from '../../components/AdminComments.vue';
import CustomerHistory from '../../components/CustomerHistory.vue';
import FollowUps from '../../components/FollowUps.vue';
import ReplyPicker from '../../components/ReplyPicker.vue';
import EvidenceFiles from '../../components/EvidenceFiles.vue';
import RefundPayout from '../../components/RefundPayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate, timeAgo } from '../../utils/datetime';
import { REFUND_CHOICE, REFUND_REASON, REFUND_STATUS, REFUND_STATUS_TONE, RETURN_STATUS, TONE_CLASS, refundStatusLabel, rupiah } from '../../utils/orderLabels';
import { useAuthStore } from '../../stores/auth';

// Rincian satu pengajuan refund sebagai halaman (sebelumnya modal). Dua kolom: kiri isi pengajuan (masalah, barang, bukti, komunikasi,
// riwayat); kanan menempel saat digulir: tahap, nilai, dan tindakan menurut izin. Di bawah 1024 px satu kolom, tindakan paling atas.
// Sistem tidak menyimpan nomor rekening (D-031). Bukti dari form tampil di sini (D-244). Alamat memakai nomor refund.
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

const detail = ref(null);
const loading = ref(false);
const loadError = ref('');
const busy = ref(false);
const actionError = ref('');
// Refund sudah disetujui, tetapi Biteship menolak membuat resi: alasannya tampil di panel retur.
const labelProblem = ref('');
const mode = ref(null);

const form = reactive({ choice: 'refund', result: 'received', channel: 'whatsapp', checks: [false, false, false, false], note: '', amount: 0, shipping: true, reason: '', reference: '' });

// Pedoman pemeriksaan bukti unboxing (BUSINESS_RULES): mulai dari nomor resi, paket tersegel, sampai isi paket.
const CHECKLIST = [
    'Nomor resi terlihat jelas di awal video',
    'Paket masih tersegel saat mulai direkam',
    'Isi paket dan kondisi produk terlihat jelas',
    'Video utuh, tidak terpotong',
];
const CURRENT_STEP = { submitted: 1, awaiting_evidence: 1, under_review: 2, approved: 3, refunded: 4 };
const DOT = { ok: 'bg-success', warn: 'bg-warning', info: 'bg-info', bad: 'bg-error', neutral: 'bg-secondary' };
const CHANNEL = { website: 'form website', whatsapp: 'WhatsApp', email: 'email' };
const press = 'transition-[transform,translate,scale,background-color,color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';
const field = 'mt-1 w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md focus:outline-2 focus:outline-primary';
const card = 'rounded-3xl border border-border bg-surface p-space-md shadow-card sm:p-space-lg';
// Blok bersama (juga dipakai di modal Pesanan dan Pembatalan) disamakan dengan kartu halaman ini.
const block = 'rounded-3xl! bg-surface p-space-md! shadow-card sm:p-space-lg!';
const primaryBtn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`;
const outlineBtn = `inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`;

const canProcess = computed(() => auth.can('refunds.process'));
const canDecide = computed(() => auth.can('refunds.decide'));
const canReceive = computed(() => auth.can('refunds.receive'));
// Pengiriman balik barang (D-239). Dana baru bisa diselesaikan setelah barang diperiksa dan sesuai.
const shipBack = computed(() => detail.value?.return ?? null);
const waitingGoods = computed(() => detail.value?.sending_back === true);
// Resi otomatis saat diajukan (D-294): barang diperiksa lebih dulu, baru Admin Toko memutuskan.
const goodsFirst = computed(() => shipBack.value?.early || (!!shipBack.value?.received_at && !!detail.value.decided_at && new Date(shipBack.value.received_at) < new Date(detail.value.decided_at)));
const awaitsReturn = computed(() => (shipBack.value && !detail.value.goods_waived_at) || detail.value?.awaiting_goods === true);
const goodsProblem = computed(() => shipBack.value?.received_condition === 'problem');
const canCheck = computed(() => waitingGoods.value && canReceive.value && shipBack.value && (!shipBack.value.received_at || (goodsProblem.value && canDecide.value)));
const open = computed(() => ['submitted', 'awaiting_evidence', 'under_review'].includes(detail.value?.status));
// Setelah disetujui, pengajuan retur masih bisa ditutup selama barangnya belum dinyatakan sesuai; server menolak bila paket di jalan.
const closable = computed(() => open.value || waitingGoods.value);
const tone = computed(() => REFUND_STATUS_TONE[detail.value?.status] || 'neutral');
const closed = computed(() => ['rejected', 'cancelled'].includes(detail.value?.status));
const allChecked = computed(() => form.checks.every(Boolean));
const isReturn = computed(() => detail.value?.reason_type === 'return_unopened');
const actionable = computed(() => open.value || detail.value?.status === 'approved');
// D-249: pilihan pelanggan menentukan menunya. Refund = dana kembali; Retur & Tukar = kirim ulang, tukar produk, voucher.
const isReplacement = computed(() => detail.value?.customer_choice !== 'refund');
const section = computed(() => (isReplacement.value
    ? { list: 'AdminReplacements', detail: 'AdminReplacementDetail', title: 'Retur & Tukar', icon: 'redo' }
    : { list: 'AdminRefunds', detail: 'AdminRefundDetail', title: 'Refund', icon: 'undo' }));
// Kata untuk keputusan: Refund = uang kembali; Retur & Tukar = barang atau voucher, tanpa uang.
const words = computed(() => {
    const d = detail.value;
    if (d?.customer_choice === 'voucher') return { name: 'Voucher', approve: 'Setujui voucher', amount: 'Nilai voucher (Rp)', ready: 'voucher siap diberikan', ask: 'pengajuan retur' };
    if (d?.customer_choice === 'resend') {
        return d.reason_type === 'wrong_item'
            ? { name: 'Tukar produk', approve: 'Setujui tukar produk', amount: 'Nilai produk pengganti (Rp)', ready: 'produk pengganti siap dikirim', ask: 'pengajuan retur' }
            : { name: 'Kirim ulang', approve: 'Setujui kirim ulang', amount: 'Nilai barang dikirim ulang (Rp)', ready: 'barang siap dikirim ulang', ask: 'pengajuan retur' };
    }
    return { name: 'Refund', approve: 'Setujui refund', amount: 'Total dana dikembalikan (Rp)', ready: 'dana siap dikembalikan', ask: 'pengajuan refund' };
});
const lastStep = computed(() => ({ refund: 'Dana kembali', voucher: 'Voucher diberikan' }[detail.value?.customer_choice] || (detail.value?.reason_type === 'wrong_item' ? 'Produk ditukar' : 'Pengganti dikirim')));
// Tautan lama, notifikasi, atau pilihan yang baru diubah: alamat dan menu aktif mengikuti pilihan sekarang.
watch(() => detail.value && section.value.detail, (name) => {
    if (name && route.name !== name) router.replace({ name, params: { number: detail.value.refund_number } });
});

const steps = computed(() => {
    let current = CURRENT_STEP[detail.value?.status] ?? 0;
    const labels = awaitsReturn.value ? ['Diajukan', 'Bukti', ...(goodsFirst.value ? ['Barang tiba', 'Keputusan'] : ['Keputusan', 'Barang tiba']), lastStep.value] : ['Diajukan', 'Bukti', 'Keputusan', lastStep.value];
    if (awaitsReturn.value && (current === 4 || (current === 3 && !waitingGoods.value) || (current === 2 && goodsFirst.value && !waitingGoods.value))) current += 1;

    return labels.map((label, i) => ({ label, state: i < current ? 'done' : i === current ? 'now' : 'next' }));
});

// Sisa waktu proses sampai dana diterima pelanggan (7 hari sejak pengajuan, D-043). Hanya penanda.
const sla = computed(() => {
    if (!detail.value || !['submitted', 'awaiting_evidence', 'under_review', 'approved'].includes(detail.value.status)) return null;
    const days = Math.ceil((new Date(detail.value.due_at) - Date.now()) / 86400000);

    return days < 0 ? { text: `Lewat batas ${Math.abs(days)} hari`, late: true } : { text: days === 0 ? 'Batas hari ini' : `Sisa ${days} hari`, late: false };
});

// Tautan hubungi pelanggan lewat kanal pilihannya; hanya membuka aplikasi, tidak mengirim apa pun dari sistem.
const contactLink = computed(() => {
    const d = detail.value;
    if (!d) return null;
    if (d.contact_preference === 'email') return { href: `mailto:${d.requester_email}?subject=${encodeURIComponent(`${isReplacement.value ? 'Retur' : 'Refund'} ${d.refund_number}`)}`, label: 'Email pelanggan', icon: 'mail' };
    const digits = String(d.requester_phone || '').replace(/\D/g, '').replace(/^0/, '62');

    return digits ? { href: `https://wa.me/${digits}?text=${encodeURIComponent(`Halo, terkait ${words.value.ask} ${d.refund_number}.`)}`, label: 'WhatsApp pelanggan', icon: 'chat' } : null;
});

async function load({ quiet = false } = {}) {
    loading.value = true;
    if (!quiet) loadError.value = '';
    try {
        const { data } = await api.get(`/admin/refunds/${route.params.number}`);
        detail.value = data.data;
        form.channel = data.data.evidence_files.length ? 'website' : data.data.contact_preference;
        form.shipping = true;
        form.amount = data.data.customer_choice === 'refund' ? (data.data.estimate?.total ?? 0) : data.data.requested_amount;
        form.choice = data.data.customer_choice;
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

// Pindah ke nomor lain (riwayat pelanggan, notifikasi) memakai komponen yang sama: muat ulang dari awal.
watch(() => route.params.number, (number) => {
    if (!number) return;
    detail.value = null;
    labelProblem.value = '';
    mode.value = null;
    load();
}, { immediate: true });

function choose(next) {
    mode.value = mode.value === next ? null : next;
    actionError.value = '';
}

// Satu pintu untuk semua tindakan: kirim, muat ulang rincian, tutup panel. Pesan galat tampil di panelnya.
async function act(path, body, toast) {
    busy.value = true;
    actionError.value = '';
    try {
        const { data } = await api.post(`/admin/refunds/${detail.value.id}/${path}`, body, { toast });
        labelProblem.value = '';
        mode.value = null;
        form.note = '';
        form.reason = '';
        form.reference = '';
        form.checks = [false, false, false, false];
        await load({ quiet: true });

        return data.data;
    } catch (e) {
        const { message, fields } = apiError(e);
        actionError.value = Object.values(fields)[0]?.[0] || message;
    } finally {
        busy.value = false;
    }
}

const contacted = () => act('contacted', { note: form.note || null }, 'Pelanggan ditandai sudah dihubungi.');
const evidence = (result) => act('evidence', { result, channel: form.channel, note: form.note }, result === 'received' ? 'Bukti lengkap, diteruskan ke Admin Toko.' : 'Bukti ditandai kurang lengkap.');
const approve = async () => {
    const data = await act('approve', { ...amountBody(), note: form.note || null }, `${words.value.name} disetujui.`);
    if (data?.label_problem) labelProblem.value = data.label_problem;
};
// Refund diisi sebagai total dana dan bisa tanpa ongkir (D-289); kirim ulang, tukar, dan voucher tetap sebagai nilai barang.
const amountBody = () => (isReplacement.value ? { approved_amount: Number(form.amount) } : { total_amount: Number(form.amount), include_shipping: form.shipping ? 1 : 0 });
const most = computed(() => {
    const d = detail.value;
    if (!d?.estimate || isReplacement.value) return d?.requested_amount ?? 0;
    return form.shipping ? d.estimate.total : d.estimate.total - d.estimate.shipping;
});
// Dana lebih kecil dari yang diminta, atau ongkir tidak dikembalikan, wajib beralasan.
const lowered = computed(() => Number(form.amount) < most.value || (!isReplacement.value && !form.shipping));
// Rincian untuk nilai yang diketik, dari server (rumus yang sama dengan persetujuan). Nilai penuh sudah ada di `estimate`.
const typed = reactive({ key: '', data: null, error: '' });
const typedKey = computed(() => `${form.amount}|${form.shipping}`);
const preview = computed(() => {
    const d = detail.value;
    if (!d?.estimate) return null;
    if (form.shipping && Number(form.amount) === d.estimate.total) return d.estimate;
    return typed.key === typedKey.value ? typed.data : null;
});
const amountValid = computed(() => Number.isInteger(Number(form.amount)) && Number(form.amount) >= 1 && Number(form.amount) <= most.value);
let typing;
watch(() => [mode.value, typedKey.value], () => {
    clearTimeout(typing);
    typed.error = '';
    if (mode.value !== 'approve' || isReplacement.value || !amountValid.value || preview.value) return;
    typing = setTimeout(async () => {
        const key = typedKey.value;
        try {
            const { data } = await api.get(`/admin/refunds/${detail.value.id}/amounts`, { params: amountBody() });
            if (typedKey.value === key) Object.assign(typed, { key, data: data.data });
        } catch (e) {
            const { message, fields } = apiError(e);
            if (typedKey.value === key) typed.error = Object.values(fields)[0]?.[0] || message;
        }
    }, 300);
});
onBeforeUnmount(() => clearTimeout(typing));
// Kotak Nilai: sebelum keputusan memakai perkiraan, sesudahnya angka yang disimpan.
const money = computed(() => {
    const d = detail.value;
    if (d?.estimate) return { ...d.estimate, estimated: true };
    return d ? { shipping: d.shipping_amount, return_fee: d.return_fee, total: d.approved_amount === null ? null : d.total_refund } : null;
});
const waiveGoods = () => act('waive-goods', { note: form.note }, 'Kirim balik dikecualikan.');
const issueLabel = () => act('return-label', {}, 'Resi retur dibuat.');
const received = (condition) => act('received', { condition, note: form.note || null }, condition === 'good' ? `Barang sesuai, ${words.value.ready}.` : 'Barang ditandai bermasalah.');
const reject = () => act('reject', { reason: form.reason }, `${words.value.name} ditolak.`);
const cancel = () => act('cancel', { note: form.note }, 'Pengajuan dibatalkan.');
// Pilihan pelanggan: dana kembali, kirim ulang, atau voucher. CS bisa mengubahnya; Admin Toko tetap memutuskan.
const saveChoice = () => act('choice', { choice: form.choice, note: form.note || null }, 'Pilihan pelanggan dicatat.');

// Cara menyelesaikan menurut pilihan pelanggan: kata tombol dan isian referensi menyesuaikan.
const FINISH = {
    refund: { button: 'Dana sudah dikembalikan', field: 'Referensi transfer (wajib)', hint: 'Bukan nomor rekening. Rekening tidak disimpan di sistem.', placeholder: 'Nomor referensi bukti transfer' },
    resend: { button: 'Kirim ulang sudah dikirim', field: 'Nomor resi kirim ulang (wajib)', hint: 'Barang dikirim ulang tanpa transfer dana.', placeholder: 'Nomor resi pengiriman ulang' },
    voucher: { button: 'Voucher sudah diberikan', field: 'Kode voucher (wajib)', hint: 'Voucher dibuat di halaman Voucher; tanpa transfer dana.', placeholder: 'Kode voucher pengganti' },
};
const finish = computed(() => FINISH[detail.value?.customer_choice] || FINISH.refund);

const refunded = () => act('refunded', { reference: form.reference, note: form.note || null }, 'Penyelesaian dicatat.');
// D-246: dana kembali ke metode bayar pelanggan lewat Midtrans (kartu, QRIS, GoPay, ShopeePay). Gagal = transfer manual seperti biasa.
const autoRefund = async () => {
    await act('auto-refund', {}, 'Dana dikembalikan lewat Midtrans.');
    // Gagal pun mengubah status dana (gagal atau perlu dicek), jadi kartu dana dimuat ulang.
    if (actionError.value) await load({ quiet: true });
};
// Untuk salah kirim, kirim ulang berarti tukar ke produk yang benar (D-246).
const choiceLabel = (choice) => (choice === 'resend' && detail.value?.reason_type === 'wrong_item' ? 'Tukar produk' : REFUND_CHOICE[choice]);

const doneText = computed(() => {
    const d = detail.value;
    if (!d || d.status !== 'refunded') return '';
    const goods = rupiah(d.approved_amount - d.return_fee);
    const what = { midtrans: `Dana ${rupiah(d.total_refund)} dikembalikan lewat Midtrans`, manual_transfer: `Dana ${rupiah(d.total_refund)} dikembalikan`, resend: `Kirim ulang senilai ${goods} dikirim` }[d.refund_method] || `Voucher senilai ${goods} diberikan`;

    return `${what} ${formatDate(d.refunded_at)}. Referensi: ${d.refund_reference}.`;
});
</script>

<template>
  <RouterLink :to="{ name: detail ? section.list : route.meta.menu }" :class="`inline-flex min-h-10 items-center gap-1.5 rounded-full border border-border bg-surface px-4 text-label-md hover:bg-accent-tint-15 ${press}`">
    <AdminIcon name="chevron-down" :size="16" class="rotate-90" />Kembali ke {{ detail ? section.title : (route.meta.menu === 'AdminReplacements' ? 'Retur & Tukar' : 'Refund') }}
  </RouterLink>

  <!-- memuat: kerangka seukuran isi supaya halaman tidak melompat -->
  <div v-if="!detail && !loadError" role="status" aria-label="Memuat rincian pengajuan" class="mt-space-lg space-y-space-md">
    <div class="h-14 w-2/3 animate-pulse-soft rounded-2xl bg-secondary-tint-12"></div>
    <div class="h-20 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
    <div class="grid gap-space-lg lg:grid-cols-[minmax(0,1fr)_minmax(20rem,24rem)]">
      <div class="h-80 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
      <div class="h-56 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
    </div>
  </div>

  <div v-else-if="loadError && !detail" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`min-h-10 rounded-full border border-on-error-surface px-4 text-label-md hover:bg-error/10 ${press}`" @click="load()">Coba lagi</button>
  </div>

  <template v-else>
    <div class="mt-space-md flex flex-wrap items-end justify-between gap-space-md">
      <PageHeader :title="detail.refund_number" :icon="section.icon" :group="section.title">
        Pesanan <span class="font-mono text-primary">{{ detail.order_number }}</span> atas nama {{ detail.customer_name }}
      </PageHeader>
      <div class="flex flex-wrap items-center gap-2">
        <span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1.5 text-label-md" :class="TONE_CLASS[tone]">
          <i class="size-1.5 rounded-full" :class="DOT[tone]" aria-hidden="true"></i>{{ refundStatusLabel(detail.status, detail.refund_method) }}
        </span>
        <span v-if="sla" class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-label-md" :class="sla.late ? 'border-error text-error' : 'border-border text-secondary'">
          <AdminIcon name="clock" :size="14" />{{ sla.text }}
        </span>
      </div>
    </div>

    <!-- alur: tahapan sungguhan, jadi berangka -->
    <ol v-if="!closed" :class="`mt-space-lg grid gap-2 ${card}`" :style="{ gridTemplateColumns: `repeat(${steps.length}, minmax(0, 1fr))` }" aria-label="Tahapan pengajuan">
      <li v-for="(step, i) in steps" :key="step.label" class="relative flex min-w-0 flex-col items-center gap-1.5 text-center" :aria-current="step.state === 'now' ? 'step' : undefined">
        <span v-if="i > 0" class="absolute right-1/2 top-4 h-px w-full -translate-y-1/2" :class="step.state === 'next' ? 'bg-border' : 'bg-success'" aria-hidden="true"></span>
        <span
          class="relative flex size-8 items-center justify-center rounded-full border text-label-md transition-colors duration-200 ease-out"
          :class="step.state === 'done' ? 'border-success bg-success text-surface' : step.state === 'now' ? 'border-primary bg-accent text-primary ring-4 ring-accent-tint-20' : 'border-border bg-surface text-secondary'"
        >
          <AdminIcon v-if="step.state === 'done'" name="check" :size="16" />
          <template v-else>{{ i + 1 }}</template>
        </span>
        <span class="break-words text-label-sm" :class="step.state === 'next' ? 'text-secondary' : ''">{{ step.label }}</span>
      </li>
    </ol>
    <p v-else class="mt-space-lg rounded-3xl p-space-md text-body-md" :class="TONE_CLASS[tone]">
      <strong>{{ refundStatusLabel(detail.status, detail.refund_method) }}.</strong> {{ detail.rejection_reason || detail.admin_note }}
    </p>

    <div class="mt-space-lg grid items-start gap-space-lg lg:grid-cols-[minmax(0,1fr)_minmax(20rem,24rem)]">
      <!-- kanan: tindakan dan nilai. Di layar sempit tampil paling atas. -->
      <aside class="order-first space-y-space-md lg:sticky lg:top-24 lg:order-none lg:col-start-2 lg:row-start-1 lg:max-h-[calc(100dvh-7rem)] lg:overflow-y-auto lg:overscroll-contain" aria-label="Tindakan dan nilai">
        <section :class="card" aria-labelledby="rf-actions" :aria-busy="busy">
          <h2 id="rf-actions" class="font-heading text-headline-sm">Tindakan</h2>

          <p v-if="detail.status === 'refunded'" class="mt-space-sm flex items-start gap-2 rounded-2xl bg-success-surface p-3 text-body-sm text-success"><AdminIcon name="check" :size="16" class="mt-0.5 shrink-0" />{{ doneText }}</p>
          <p v-else-if="!actionable" class="mt-space-sm text-body-sm text-secondary">Pengajuan sudah ditutup. Tidak ada tindakan lagi.</p>

          <template v-else>
            <div class="mt-space-sm flex flex-col gap-2">
              <button v-if="detail.status === 'submitted' && canProcess" type="button" :disabled="busy" :aria-expanded="mode === 'contacted'" :class="mode === 'contacted' ? outlineBtn : primaryBtn" @click="choose('contacted')"><AdminIcon name="chat" :size="16" />Sudah hubungi pelanggan</button>
              <button v-if="['submitted', 'awaiting_evidence'].includes(detail.status) && canProcess" type="button" :disabled="busy" :aria-expanded="mode === 'evidence'" :class="detail.status === 'submitted' ? outlineBtn : primaryBtn" @click="choose('evidence')"><AdminIcon name="video" :size="16" />Periksa bukti</button>
              <button v-if="detail.status === 'under_review' && canDecide && !detail.decision_problem" type="button" :disabled="busy" :aria-expanded="mode === 'approve'" :class="primaryBtn" @click="choose('approve')"><AdminIcon name="check" :size="16" />Setujui</button>
              <button v-if="detail.status === 'approved' && canProcess && !waitingGoods" type="button" :disabled="busy" :aria-expanded="mode === 'refunded'" :class="primaryBtn" @click="choose('refunded')"><AdminIcon name="wallet" :size="16" />{{ detail.auto_refund_available ? 'Kembalikan dana' : finish.button }}</button>
              <button v-if="waitingGoods && shipBack?.can_issue && canDecide" type="button" :disabled="busy" :class="primaryBtn" @click="issueLabel"><AdminIcon name="truck" :size="16" />{{ busy ? 'Membuat...' : 'Buat resi retur' }}</button>
              <button v-if="canCheck" type="button" :disabled="busy" :aria-expanded="mode === 'received'" :class="outlineBtn" @click="choose('received')"><AdminIcon name="box" :size="16" />Periksa barang</button>
              <button v-if="detail.can_waive_goods && canDecide" type="button" :disabled="busy" :aria-expanded="mode === 'waive'" :class="outlineBtn" @click="choose('waive')">Kecualikan kirim balik</button>
              <div class="flex flex-wrap gap-2">
                <button v-if="detail.status === 'under_review' && canProcess" type="button" :disabled="busy" :aria-expanded="mode === 'choice'" :class="`${outlineBtn} flex-1`" @click="choose('choice')">Ubah pilihan</button>
                <button v-if="closable && canDecide" type="button" :disabled="busy" :aria-expanded="mode === 'reject'" :class="`inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-full border border-error px-4 text-label-md text-error hover:bg-error-surface ${press}`" @click="choose('reject')"><AdminIcon name="x" :size="16" />Tolak</button>
                <button v-if="closable && canProcess" type="button" :disabled="busy" :aria-expanded="mode === 'cancel'" :class="`${outlineBtn} flex-1`" @click="choose('cancel')">Batalkan</button>
              </div>
            </div>
            <p v-if="detail.decision_problem && (canProcess || canDecide)" class="mt-space-sm text-body-sm text-secondary">Resi terbit otomatis saat diajukan. {{ goodsProblem ? detail.decision_problem : 'Admin Toko bisa menyetujui setelah barang diterima dan diperiksa gudang.' }}</p>
            <p v-else-if="waitingGoods && canProcess" class="mt-space-sm text-body-sm text-secondary">{{ goodsProblem ? 'Barang bermasalah. Penyelesaian terkunci sampai Admin Toko memutuskan.' : 'Penyelesaian terkunci sampai barang retur diterima dan diperiksa.' }}</p>
            <p v-if="detail.status === 'approved' && !waitingGoods && !canProcess" class="mt-space-sm text-body-sm text-secondary">Menunggu Customer Service mencatat penyelesaian.</p>
            <p v-if="!(canProcess || canDecide || canCheck)" class="mt-space-sm text-body-sm text-secondary">Akun ini hanya boleh melihat.</p>
            <p v-if="actionError && !mode" role="alert" class="mt-space-sm flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ actionError }}</p>

            <!-- panel isian per tindakan: satu terbuka sekali waktu; muncul dari tombol yang ditekan -->
            <Transition
              enter-from-class="opacity-0 -translate-y-1 motion-reduce:translate-y-0"
              enter-active-class="transition-[opacity,translate] duration-200 ease-out-strong"
              leave-active-class="transition-opacity duration-150 ease-out"
              leave-to-class="opacity-0"
              mode="out-in"
            >
              <form v-if="mode" :key="mode" class="mt-space-md space-y-3 rounded-2xl border border-border bg-background/60 p-4" @submit.prevent>
                <template v-if="mode === 'contacted'">
                  <p class="text-body-sm">{{ isReturn ? 'Untuk retur produk utuh, konfirmasi ke CS wajib sebelum barang dikembalikan.' : 'Tandai setelah Anda menghubungi pelanggan dan menjelaskan cara mengirim bukti unboxing.' }}</p>
                  <label class="block text-label-md">Catatan (opsional)<input v-model="form.note" maxlength="300" :class="field"></label>
                  <button type="button" :disabled="busy" :class="primaryBtn" @click="contacted"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : 'Tandai sudah dihubungi' }}</button>
                </template>

                <template v-else-if="mode === 'evidence'">
                  <fieldset>
                    <legend class="text-label-md">Centang yang terpenuhi</legend>
                    <label v-for="(item, i) in CHECKLIST" :key="item" class="mt-1 flex min-h-10 cursor-pointer items-center gap-2 text-body-sm"><input v-model="form.checks[i]" type="checkbox" class="size-4 shrink-0 accent-[var(--color-primary)]">{{ item }}</label>
                  </fieldset>
                  <label class="block text-label-md">Diterima lewat<select v-model="form.channel" :class="field"><option value="website">Form website</option><option value="whatsapp">WhatsApp</option><option value="email">Email</option></select></label>
                  <label class="block text-label-md">Catatan (wajib)<input v-model="form.note" required maxlength="200" placeholder="Contoh: resi terlihat, segel utuh, kue hancur" :class="field"></label>
                  <div class="flex flex-col gap-2">
                    <button type="button" :disabled="busy || !allChecked || !form.note.trim()" :class="primaryBtn" @click="evidence('received')"><AdminIcon name="check" :size="16" />Bukti lengkap, teruskan ke Admin Toko</button>
                    <button type="button" :disabled="busy || !form.note.trim()" :class="outlineBtn" @click="evidence('insufficient')">Bukti kurang lengkap</button>
                  </div>
                  <p v-if="!allChecked" class="text-label-sm text-secondary">"Bukti lengkap" aktif setelah keempat poin dicentang. Bila ada yang kurang, pilih "Bukti kurang lengkap" dan tulis kekurangannya.</p>
                </template>

                <template v-else-if="mode === 'approve'">
                  <label class="block text-label-md">{{ words.amount }}<input v-model="form.amount" type="number" min="1" :max="most" step="1" required inputmode="numeric" :class="field"><span class="mt-1 block text-label-sm font-normal text-secondary">Paling banyak {{ rupiah(most) }}</span></label>
                  <label v-if="!isReplacement && detail.estimate?.shipping > 0" class="flex min-h-11 cursor-pointer items-center gap-2.5 text-body-sm">
                    <input v-model="form.shipping" type="checkbox" class="size-4 shrink-0 accent-primary" @change="form.amount = most">
                    <span>Kembalikan ongkir kirim ({{ rupiah(detail.estimate.shipping) }})</span>
                  </label>
                  <div v-if="!isReplacement && detail.estimate" class="rounded-2xl bg-accent-tint-15 p-3">
                    <table class="w-full text-body-sm">
                      <caption class="pb-1.5 text-left text-label-sm text-secondary">Untuk barang yang diajukan</caption>
                      <thead><tr class="text-label-sm text-secondary"><td></td><th scope="col" class="pb-1 text-right font-normal">Dibayar</th><th scope="col" class="pb-1 pl-2 text-right font-normal">Kembali</th></tr></thead>
                      <tbody class="[&_td]:text-right [&_td]:tabular-nums [&_td]:align-top [&_th]:text-left [&_th]:font-normal">
                        <tr><th scope="row">Barang</th><td>{{ rupiah(detail.estimate.goods) }}</td><td class="pl-2">{{ preview ? rupiah(preview.goods) : '-' }}</td></tr>
                        <tr><th scope="row" class="pt-1">Ongkir kirim</th><td class="pt-1">{{ rupiah(detail.estimate.shipping) }}</td><td class="pl-2 pt-1">{{ preview ? rupiah(preview.shipping) : '-' }}</td></tr>
                        <tr v-if="detail.estimate.return_fee > 0"><th scope="row" class="pt-1">Ongkir retur</th><td class="pt-1">-</td><td class="pl-2 pt-1">-{{ rupiah(detail.estimate.return_fee) }}</td></tr>
                      </tbody>
                      <tfoot class="border-t border-border text-label-md [&_td]:text-right [&_td]:tabular-nums"><tr><th scope="row" class="pt-1.5 text-left">Total</th><td class="pt-1.5">{{ rupiah(detail.estimate.goods + detail.estimate.shipping) }}</td><td class="pl-2 pt-1.5">{{ preview ? rupiah(preview.total) : '-' }}</td></tr></tfoot>
                    </table>
                    <p aria-live="polite" class="text-body-sm" :class="typed.error ? 'mt-2 text-error' : !amountValid || !preview ? 'mt-2' : ''">{{ !amountValid ? `Isi total antara Rp1 dan ${rupiah(most)}.` : typed.error || (preview ? '' : 'Menghitung...') }}</p>
                  </div>
                  <label class="block text-label-md">{{ lowered ? (!isReplacement && !form.shipping ? 'Alasan ongkir tidak dikembalikan (wajib)' : 'Alasan nilai diturunkan (wajib)') : 'Catatan (opsional)' }}<input v-model="form.note" :required="lowered" maxlength="300" :class="field"></label>
                  <p v-if="detail.awaiting_goods && !shipBack" class="text-label-sm text-secondary">Pengajuan ini tanpa resi Tuffero, jadi pelanggan mengirim barang sendiri. Dana baru bisa diproses setelah barang diperiksa.</p>
                  <p v-if="shipBack && !detail.goods_waived_at" class="text-label-sm text-secondary">Resi {{ shipBack.courier_label }} dibuat di Biteship saat disetujui.{{ shipBack.payer === 'customer' ? ` ${isReplacement ? 'Nilai penyelesaian' : 'Dana pelanggan'} dipotong ongkir retur ${rupiah(shipBack.fee)}.` : '' }}</p>
                  <button type="button" :disabled="busy || !amountValid || (lowered && !form.note.trim())" :class="primaryBtn" @click="approve"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : words.approve }}</button>
                </template>

                <template v-else-if="mode === 'waive'">
                  <p class="text-body-sm">Untuk makanan rusak atau basi yang tidak praktis dikirim. Pastikan buktinya jelas: dana atau pengganti bisa diproses tanpa barang kembali{{ detail.status === 'approved' ? ', dan resi yang belum diambil kurir dibatalkan' : '' }}. Tidak bisa dibatalkan.</p>
                  <label class="block text-label-md">Alasan pengecualian (wajib)<input v-model="form.note" required maxlength="200" placeholder="Contoh: kue berjamur, bukti video jelas" :class="field"></label>
                  <button type="button" :disabled="busy || !form.note.trim()" :class="primaryBtn" @click="waiveGoods"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : 'Kecualikan kirim balik' }}</button>
                </template>

                <template v-else-if="mode === 'received'">
                  <p class="text-body-sm">Cocokkan jumlah dan kondisi barang dengan daftar barang. "Sesuai" membuka penyelesaian; "Bermasalah" menguncinya sampai Admin Toko memutuskan.</p>
                  <label class="block text-label-md">Catatan (wajib bila bermasalah)<input v-model="form.note" maxlength="200" :class="field"></label>
                  <div class="flex flex-col gap-2">
                    <button type="button" :disabled="busy" :class="primaryBtn" @click="received('good')"><AdminIcon name="check" :size="16" />Barang sesuai</button>
                    <button v-if="!goodsProblem" type="button" :disabled="busy || !form.note.trim()" :class="outlineBtn" @click="received('problem')">Barang bermasalah</button>
                  </div>
                </template>

                <template v-else-if="mode === 'reject'">
                  <label class="block text-label-md">Alasan penolakan (wajib)<textarea v-model="form.reason" rows="3" required maxlength="255" :class="field + ' resize-none'"></textarea><span class="mt-1 block text-right text-label-sm font-normal text-secondary">{{ form.reason.length }}/255</span></label>
                  <button type="button" :disabled="busy || !form.reason.trim()" :class="`inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full bg-error px-4 text-label-md text-surface hover:bg-error/90 ${press}`" @click="reject"><AdminIcon name="x" :size="16" />{{ busy ? 'Menolak...' : 'Tolak refund' }}</button>
                </template>

                <template v-else-if="mode === 'cancel'">
                  <label class="block text-label-md">Alasan pembatalan (wajib)<input v-model="form.note" required maxlength="300" placeholder="Contoh: pelanggan menarik pengajuan" :class="field"></label>
                  <button type="button" :disabled="busy || !form.note.trim()" :class="outlineBtn" @click="cancel">{{ busy ? 'Menyimpan...' : 'Batalkan pengajuan' }}</button>
                </template>

                <template v-else-if="mode === 'choice'">
                  <p class="text-body-sm">Ubah bila pelanggan memilih lain setelah bicara dengan CS. Dana kembali ada di menu Refund; kirim ulang, tukar, dan voucher di menu Retur &amp; Tukar, jadi pengajuan ikut pindah. Setelah Admin Toko memutuskan, pilihan terkunci. Ongkir hanya untuk pengembalian dana.</p>
                  <label class="block text-label-md">Pilihan pelanggan<select v-model="form.choice" :class="field"><option v-for="(label, value) in REFUND_CHOICE" :key="value" :value="value">{{ label }}</option></select></label>
                  <label class="block text-label-md">Catatan (opsional)<input v-model="form.note" maxlength="300" :class="field"></label>
                  <button type="button" :disabled="busy" :class="primaryBtn" @click="saveChoice"><AdminIcon name="check" :size="16" />{{ busy ? 'Menyimpan...' : 'Catat pilihan' }}</button>
                </template>

                <template v-else-if="mode === 'refunded'">
                  <div v-if="detail.auto_refund_available" class="grid gap-2 rounded-2xl bg-accent-tint-15 p-3">
                    <p class="text-body-sm">Dibayar dengan metode yang bisa direfund otomatis. Kembalikan <strong>{{ rupiah(detail.total_refund) }}</strong> ke metode bayar pelanggan lewat Midtrans, tanpa meminta rekening.</p>
                    <p v-if="detail.auto_refund_status === 'failed'" role="alert" class="text-body-sm text-error">Percobaan terakhir gagal: {{ detail.auto_refund_error }}. {{ detail.payout?.state === 'check' ? 'Tekan Cek status di kartu Pengembalian dana dulu. Jangan transfer manual sebelum dipastikan.' : 'Coba lagi, atau transfer manual di bawah bila refund ini tidak tercatat di Midtrans.' }}</p>
                    <button type="button" :disabled="busy" :class="primaryBtn" @click="autoRefund"><AdminIcon name="wallet" :size="16" />{{ busy ? 'Memproses...' : 'Kembalikan lewat Midtrans' }}</button>
                  </div>
                  <p v-if="detail.customer_choice === 'refund'" class="text-body-sm">Transfer <strong>{{ rupiah(detail.total_refund) }}</strong>{{ detail.shipping_amount > 0 ? ' (termasuk ongkir)' : '' }}{{ detail.return_fee > 0 ? ' (sudah dipotong ongkir retur)' : '' }} ke rekening atas nama pemesan (minta datanya lewat {{ detail.contact_preference === 'email' ? 'email' : 'WhatsApp' }}). Tandai hanya setelah dana dikirim. Tidak bisa dibatalkan dari dashboard.</p>
                  <p v-else class="text-body-sm">Pelanggan memilih <strong>{{ choiceLabel(detail.customer_choice).toLowerCase() }}</strong> senilai {{ rupiah(detail.approved_amount - detail.return_fee) }}, tanpa transfer dana. Tandai hanya setelah diberikan. Tidak bisa dibatalkan dari dashboard.</p>
                  <label class="block text-label-md">{{ finish.field }}<input v-model="form.reference" required maxlength="100" :placeholder="finish.placeholder" :class="field"><span class="mt-1 block text-label-sm font-normal text-secondary">{{ finish.hint }}</span></label>
                  <label class="block text-label-md">Catatan (opsional)<input v-model="form.note" maxlength="300" :class="field"></label>
                  <button type="button" :disabled="busy || !form.reference.trim()" :class="primaryBtn" @click="refunded"><AdminIcon name="wallet" :size="16" />{{ busy ? 'Menyimpan...' : finish.button }}</button>
                </template>

                <p v-if="actionError" role="alert" class="flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ actionError }}</p>
              </form>
            </Transition>
          </template>
        </section>

        <!-- nilai: angka yang diputuskan, dibaca dari atas ke bawah -->
        <section :class="card" aria-labelledby="rf-amount">
          <h2 id="rf-amount" class="font-heading text-headline-sm">{{ detail.payout ? 'Pengembalian dana' : 'Nilai' }}</h2>
          <dl class="mt-space-sm grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 text-body-sm">
            <dt class="text-secondary">Diminta (barang)</dt><dd class="tabular-nums">{{ rupiah(detail.requested_amount) }}</dd>
            <template v-if="detail.approved_amount !== null"><dt class="text-secondary">Disetujui (barang)</dt><dd class="tabular-nums">{{ rupiah(detail.approved_amount) }}</dd></template>
            <template v-if="money.shipping > 0"><dt class="text-secondary">Ongkir ikut dikembalikan</dt><dd class="tabular-nums">{{ rupiah(money.shipping) }}</dd></template>
            <template v-if="money.return_fee > 0"><dt class="text-secondary">Ongkir retur (pelanggan)</dt><dd class="tabular-nums">-{{ rupiah(money.return_fee) }}</dd></template>
          </dl>
          <div v-if="money.total !== null" class="mt-space-sm flex items-baseline justify-between gap-4 border-t border-border pt-space-sm">
            <span class="text-label-md">{{ money.estimated ? 'Perkiraan ' : '' }}{{ detail.customer_choice === 'refund' ? (money.estimated ? 'total dana kembali' : 'Total dikembalikan') : (money.estimated ? 'nilai penyelesaian' : 'Nilai penyelesaian') }}</span>
            <span class="font-heading text-headline-sm tabular-nums">{{ rupiah(money.total) }}</span>
          </div>
          <p class="mt-space-sm text-label-sm text-secondary">Nilai = yang dibayar pelanggan untuk barang ini, setelah bagian potongan voucher. Admin Toko bisa menyetujui lebih kecil, tidak lebih besar.</p>
          <RefundPayout v-if="detail.payout" :key="detail.id" class="mt-space-md border-t border-border pt-space-md" :payout="detail.payout" :check-url="`/admin/refunds/${detail.id}/refund-status`" :allowed="canProcess" @checked="load({ quiet: true })" />
        </section>
      </aside>

      <!-- kiri: isi pengajuan -->
      <div class="min-w-0 space-y-space-lg lg:col-start-1 lg:row-start-1">
        <section :class="card" aria-labelledby="rf-problem">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
              <h2 id="rf-problem" class="font-heading text-headline-sm">{{ REFUND_REASON[detail.reason_type] || detail.reason_type }}</h2>
              <p class="mt-1 text-body-sm text-secondary">Pelanggan memilih <span class="text-label-md text-primary">{{ choiceLabel(detail.customer_choice) }}</span></p>
            </div>
            <a v-if="contactLink && (canProcess || canDecide)" :href="contactLink.href" target="_blank" rel="noopener noreferrer" :class="outlineBtn">
              <AdminIcon :name="contactLink.icon" :size="16" />{{ contactLink.label }}
            </a>
          </div>
          <blockquote class="mt-space-md whitespace-pre-line border-l-2 border-accent pl-4 text-body-md">{{ detail.description }}</blockquote>
          <dl class="mt-space-md grid gap-x-6 gap-y-3 text-body-sm sm:grid-cols-2">
            <div><dt class="text-secondary">Pemesan</dt><dd>{{ detail.customer_name }}</dd></div>
            <div v-if="detail.complaint_number"><dt class="text-secondary">Dari laporan</dt><dd><RouterLink :to="{ name: 'AdminComplaints', query: { cari: detail.complaint_number } }" class="font-mono underline underline-offset-2">{{ detail.complaint_number }}</RouterLink></dd></div>
            <div><dt class="text-secondary">Kanal pilihan</dt><dd>{{ detail.contact_preference === 'email' ? 'Email' : 'WhatsApp' }}</dd></div>
            <div><dt class="text-secondary">Email</dt><dd class="break-all">{{ detail.requester_email }}</dd></div>
            <div><dt class="text-secondary">HP</dt><dd>{{ detail.requester_phone || '-' }}</dd></div>
            <div><dt class="text-secondary">Paket diterima</dt><dd>{{ detail.received_at ? formatDate(detail.received_at) : 'Tidak tercatat' }}</dd></div>
            <div><dt class="text-secondary">Diajukan</dt><dd>{{ formatDate(detail.created_at) }}</dd></div>
            <div><dt class="text-secondary">S&amp;K disetujui</dt><dd>Versi {{ detail.terms_version }}</dd></div>
          </dl>
        </section>

        <section :class="card" aria-labelledby="rf-items">
          <h2 id="rf-items" class="font-heading text-headline-sm">Barang diajukan</h2>
          <ul class="mt-space-sm divide-y divide-border text-body-sm">
            <li v-for="line in detail.items" :key="line.name + line.variant" class="flex items-start justify-between gap-3 py-3">
              <span class="min-w-0"><span class="block text-label-md">{{ line.name }}</span><span class="block text-secondary">{{ line.variant }}, {{ line.quantity }} × {{ rupiah(line.unit_price) }}</span></span>
              <span class="shrink-0 tabular-nums">{{ rupiah(line.line_amount) }}</span>
            </li>
          </ul>
          <p v-if="!isReplacement" class="mt-space-sm text-label-sm text-secondary">Ongkir pesanan yang dibayar pelanggan {{ rupiah(detail.order_shipping_fee) }}, ikut dikembalikan sebanding nilai barang yang disetujui.</p>
        </section>

        <section :class="card" aria-labelledby="rf-evidence">
          <h2 id="rf-evidence" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="video" :size="18" />Foto dan video bukti</h2>
          <p class="mt-1 text-body-sm">
            <template v-if="detail.evidence_status === 'received'">Lengkap, diterima lewat {{ CHANNEL[detail.evidence_channel] }} {{ timeAgo(detail.evidence_received_at) }}. {{ detail.evidence_note }}</template>
            <template v-else-if="detail.evidence_status === 'insufficient'">Kurang lengkap ({{ CHANNEL[detail.evidence_channel] }}): {{ detail.evidence_note }}</template>
            <template v-else-if="detail.evidence_files.length">{{ detail.evidence_files.length }} berkas diunggah pelanggan, belum diperiksa.</template>
            <template v-else>Belum ada. Pelanggan tidak mengunggah bukti di form; minta lewat WhatsApp atau email dengan menyebut {{ detail.refund_number }}.</template>
          </p>
          <EvidenceFiles v-if="detail.evidence_files.length" class="mt-space-md" :files="detail.evidence_files" :download-name="detail.refund_number" />
        </section>

        <p v-if="detail.goods_waived_at" class="rounded-3xl bg-warning-surface p-space-md text-body-sm"><strong>Dikecualikan dari kirim balik</strong> {{ formatDate(detail.goods_waived_at) }}. {{ detail.goods_waived_note }}</p>

        <!-- pengiriman balik barang (D-239) -->
        <section v-if="shipBack && !detail.goods_waived_at" :class="card" aria-labelledby="rf-return">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <h2 id="rf-return" class="flex items-center gap-2 font-heading text-headline-sm"><AdminIcon name="truck" :size="18" />Pengiriman balik barang</h2>
            <RouterLink v-if="canReceive" :to="{ name: 'AdminRefundReturnDetail', params: { number: detail.refund_number } }" :class="outlineBtn"><AdminIcon name="box" :size="16" />Buka di Retur Masuk</RouterLink>
          </div>
          <dl class="mt-space-sm grid gap-x-6 gap-y-3 text-body-sm sm:grid-cols-2">
            <div><dt class="text-secondary">Kurir</dt><dd>{{ shipBack.courier_label }}</dd></div>
            <div v-if="shipBack.status !== 'self_sent'"><dt class="text-secondary">Ongkir</dt><dd>{{ rupiah(shipBack.fee) }}, {{ shipBack.payer === 'customer' ? 'dipotong dari dana pelanggan' : 'ditanggung Tuffero' }}</dd></div>
            <div><dt class="text-secondary">Status paket</dt><dd>{{ RETURN_STATUS[shipBack.status] || shipBack.status }}</dd></div>
            <div v-if="shipBack.waybill_id"><dt class="text-secondary">Resi</dt><dd class="break-all font-mono">{{ shipBack.waybill_id }}</dd></div>
            <div v-if="shipBack.expires_at && !shipBack.received_at"><dt class="text-secondary">Berlaku sampai</dt><dd>{{ formatDate(shipBack.expires_at) }}</dd></div>
            <div v-if="shipBack.send_by && !shipBack.received_at"><dt class="text-secondary">Batas kirim balik</dt><dd>{{ formatDate(shipBack.send_by) }}</dd></div>
            <div v-if="shipBack.received_at" class="sm:col-span-2"><dt class="text-secondary">Hasil periksa</dt><dd :class="goodsProblem ? 'text-error' : 'text-success'">{{ goodsProblem ? 'Bermasalah' : 'Sesuai' }}, {{ formatDate(shipBack.received_at) }}. {{ shipBack.received_note }}</dd></div>
          </dl>
          <p v-if="labelProblem" role="alert" class="mt-space-sm rounded-2xl bg-error-surface p-3 text-body-sm text-on-error-surface">Pengajuan sudah disetujui, tetapi resi belum terbuat: {{ labelProblem }}</p>
          <p v-if="open && !shipBack.early" class="mt-space-sm text-label-sm text-secondary">Resi dibuat otomatis setelah pengajuan disetujui, lalu pelanggan mengunduhnya di halaman pesanan.</p>
          <p v-else-if="waitingGoods && !shipBack.can_issue && !shipBack.received_at && !shipBack.waybill_id && shipBack.status !== 'self_sent'" class="mt-space-sm text-label-sm text-secondary">Order kurir sudah dibuat. Nomor resi menyusul dari Biteship.</p>
        </section>

        <!-- yang dikerjakan staf dulu, lalu yang hanya dibaca -->
        <ReplyPicker :class="block" :url="`/admin/refunds/${detail.id}/reply-templates`" />
        <FollowUps :class="block" :url="`/admin/refunds/${detail.id}/follow-ups`" />
        <AdminComments class="rounded-3xl! p-space-md! shadow-card sm:p-space-lg!" :url="`/admin/refunds/${detail.id}/comments`" />
        <CustomerHistory :class="block" :url="`/admin/refunds/${detail.id}/customer-history`" />

        <section :class="card" aria-labelledby="rf-history">
          <h2 id="rf-history" class="font-heading text-headline-sm">Riwayat status</h2>
          <ol class="mt-space-md space-y-3 border-l border-border pl-5">
            <li v-for="(entry, i) in detail.history" :key="i" class="relative text-body-sm">
              <i class="absolute -left-[1.6rem] top-1.5 size-2.5 rounded-full ring-4 ring-surface" :class="DOT[REFUND_STATUS_TONE[entry.to] || 'neutral']" aria-hidden="true"></i>
              <span class="text-label-md">{{ REFUND_STATUS[entry.to] || entry.to }}</span>
              <span class="block text-secondary">{{ entry.by || (entry.source === 'customer' ? 'Pelanggan' : 'Sistem') }}, {{ formatDate(entry.at) }}</span>
              <span v-if="entry.reason" class="mt-0.5 block">{{ entry.reason }}</span>
            </li>
          </ol>
        </section>
      </div>
    </div>
  </template>
</template>
