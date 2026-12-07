<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import AdminIcon from '../../components/AdminIcon.vue';
import api from '../../utils/api';
import { apiError } from '../../utils/apiError';
import { formatDate } from '../../utils/datetime';
import PageHeader from '../../components/ui/PageHeader.vue';
import AppModal from '../../components/ui/AppModal.vue';
import SegmentedControl from '../../components/ui/SegmentedControl.vue';
import { useAuthStore } from '../../stores/auth';
import { toast } from '../../composables/useToast';

const auth = useAuthStore();

// Nama layanan untuk toast hasil "Cek ke API sekarang", sesuai kunci hasil dari server.
const CHECK_NAMES = { midtrans: 'Midtrans', doku: 'DOKU', biteship: 'Biteship', mail: 'Email', whatsapp: 'OTP WhatsApp', turnstile: 'Turnstile', claude: 'Claude API' };

// Integrasi pembayaran dan pengiriman: hanya Super Admin (settings.manage). Rahasia tidak pernah dikirim ke sini.
const STATUS = {
    ok: { text: 'Siap', chip: 'bg-success-surface text-success' },
    warn: { text: 'Periksa', chip: 'bg-accent-tint-20 text-primary' },
    bad: { text: 'Bermasalah', chip: 'bg-error-surface text-on-error-surface' },
    off: { text: 'Tidak dipakai', chip: 'bg-secondary-tint-12 text-secondary' },
};
const GUIDE = {
    midtrans: {
        icon: 'wallet',
        steps: [
            'Isi MIDTRANS_SERVER_KEY dan MIDTRANS_CLIENT_KEY di file .env server. MIDTRANS_IS_PRODUCTION=false untuk sandbox, true untuk produksi; kunci harus sesuai modenya.',
            'Di dashboard Midtrans (Settings, Configuration), isi Payment Notification URL dengan alamat webhook di atas.',
            'Setelah mengubah .env, jalankan php artisan config:clear di server, lalu tekan Cek ke API sekarang.',
        ],
    },
    doku: {
        icon: 'wallet',
        steps: [
            'Isi DOKU_CLIENT_ID dan DOKU_SECRET_KEY di file .env server. DOKU_IS_PRODUCTION=false untuk sandbox, true untuk produksi; kunci harus sesuai modenya.',
            'Di dashboard DOKU (Settings, Payment Settings), pilih Configure pada tiap metode bayar yang aktif, lalu isi Notification URL dengan alamat webhook di atas.',
            'Nyalakan Order Cancellation (Settings, Checkout Appearance, System Settings, Order Settings).',
            'Setelah mengubah .env, jalankan php artisan config:clear di server, lalu tekan Cek ke API sekarang.',
        ],
    },
    biteship: {
        icon: 'truck',
        steps: [
            'Isi BITESHIP_API_KEY, BITESHIP_ORIGIN_POSTAL_CODE, dan BITESHIP_WEBHOOK_SECRET (acak, minimal 16 karakter) di file .env server.',
            'Di dashboard Biteship, daftarkan webhook dengan alamat di atas dan header X-Biteship-Secret berisi rahasia yang sama.',
            'Setelah mengubah .env, jalankan php artisan config:clear di server, lalu tekan Cek ke API sekarang.',
        ],
    },
};

const securityChecks = ref([]);
const stuckOrders = ref([]);
const services = ref([]);
const servicesCheckedAt = ref(null);
const systemChecks = ref([]);
const systemCheckedAt = ref('');
const systemError = ref('');
const systemBusy = ref(false);

// `manual`: dipicu tombol "Periksa ulang", jadi hasilnya diumumkan lewat toast. Muat awal halaman tetap diam.
// Menandai galat log yang ada sekarang sebagai sudah ditangani. Berkas log tidak diubah; hanya galat baru yang dihitung lagi.
async function acknowledgeLog() {
    systemBusy.value = true;
    try {
        await api.post('/admin/system-health/log-ack', null, { toast: 'Galat log ditandai sudah ditangani.' });
    } catch (e) {
        systemError.value = apiError(e).message;
        toast.error(systemError.value);
    }
    await loadSystemHealth();
}

async function loadSystemHealth(manual = false) {
    if (!auth.can('settings.manage')) return;
    systemBusy.value = true;
    systemError.value = '';
    try {
        const { data } = await api.get('/admin/system-health');
        systemChecks.value = data.data.checks;
        stuckOrders.value = data.data.stuck_orders;
        securityChecks.value = data.data.security;
        systemCheckedAt.value = data.data.generated_at;

        if (manual === true) {
            const bad = systemChecks.value.filter((check) => check.status === 'bad').length;
            const warn = systemChecks.value.filter((check) => check.status === 'warn').length;
            if (bad) toast.error(`Pemeriksaan selesai: ${bad} bermasalah${warn ? `, ${warn} perlu dicek` : ''}.`);
            else if (warn) toast.info(`Pemeriksaan selesai: ${warn} perlu dicek.`);
            else toast.success('Pemeriksaan selesai. Semua siap.');
        }
    } catch (e) {
        systemError.value = apiError(e).message;
        if (manual === true) toast.error(systemError.value);
    } finally {
        systemBusy.value = false;
    }
}

const integrations = ref([]);
const webhookSource = ref('app_url');
const webhookReachable = ref(true);
const tunnelUrl = ref(null);
const isLocal = ref(false);
const integrationError = ref('');
const checking = ref(false);
// Tombol cek hanya bisa ditekan bila data sudah dimuat, tidak sedang memeriksa, dan server tidak sedang menahan (429).
const cooldown = ref(0);
let cooldownTimer = null;
const canCheck = computed(() => !checking.value && !cooldown.value && integrations.value.length > 0);
const checkLabel = computed(() => {
    if (checking.value) return 'Memeriksa...';
    return cooldown.value ? `Tunggu ${cooldown.value} detik` : 'Cek ke API sekarang';
});
function startCooldown(seconds) {
    cooldown.value = seconds;
    clearInterval(cooldownTimer);
    cooldownTimer = setInterval(() => {
        cooldown.value -= 1;
        if (cooldown.value <= 0) {
            cooldown.value = 0;
            integrationError.value = '';
            clearInterval(cooldownTimer);
        }
    }, 1000);
}
onUnmounted(() => clearInterval(cooldownTimer));
const copied = ref('');

async function loadIntegrations() {
    if (!auth.can('settings.manage')) return;
    try {
        const { data } = await api.get('/admin/integrations');
        integrations.value = data.data.integrations;
        services.value = data.data.services;
        servicesCheckedAt.value = data.data.checked_at;
        webhookSource.value = data.data.webhook_source;
        webhookReachable.value = data.data.webhook_reachable;
        tunnelUrl.value = data.data.tunnel_url;
        isLocal.value = data.data.local;
    } catch (e) {
        integrationError.value = apiError(e).message;
    }
}

async function checkNow() {
    if (!canCheck.value) return;
    checking.value = true;
    integrationError.value = '';
    try {
        // { toast: false }: toast bawaan untuk setiap POST admin berbunyi "Perubahan tersimpan", padahal ini pengecekan.
        const { data } = await api.post('/admin/integrations/check', null, { toast: false });
        await loadIntegrations();

        // Hanya layanan yang benar-benar diuji; yang tidak dipakai berstatus skipped dan dilewati.
        const named = (status) => Object.entries(CHECK_NAMES).filter(([key]) => data.data[key]?.status === status).map(([, name]) => name);
        const bad = named('bad');
        const unknown = named('unknown');
        if (bad.length) toast.error(`Ditolak penyedia: ${bad.join(', ')}.`);
        else if (unknown.length) toast.info(`Tidak bisa dihubungi: ${unknown.join(', ')}.`);
        else toast.success('Semua kunci yang diuji diterima penyedia.');
    } catch (e) {
        integrationError.value = apiError(e).message;
        toast.error(integrationError.value);
        if (e.response?.status === 429) startCooldown(Number(e.response.headers?.['retry-after']) || 60);
    } finally {
        checking.value = false;
    }
}

async function copyUrl(url) {
    try {
        await navigator.clipboard.writeText(url);
        copied.value = url;
        toast.success('Alamat webhook disalin.');
        setTimeout(() => { if (copied.value === url) copied.value = ''; }, 2000);
    } catch {
        integrationError.value = 'Alamat tidak bisa disalin otomatis. Salin dari kolom di atasnya.';
    }
}

const GROUPS = {
    access: { label: 'Kunci situs', icon: 'shield', text: 'Toko hanya bisa dibuka dengan password. Halaman admin tidak ikut terkunci. Hanya Super Admin yang bisa mengubahnya.' },
    admin_access: { label: 'Batas akses dashboard staf', icon: 'shield', text: 'Batasi dari mana dan kapan staf bisa membuka dashboard (D-185). Super Admin tidak pernah dibatasi; pelanggan tidak terpengaruh. Hanya Super Admin yang bisa mengubahnya.' },
    payment: { label: 'Gateway pembayaran', icon: 'wallet', text: 'Pilih penyedia untuk pembayaran baru. Setting keduanya tetap tersimpan. Hanya Super Admin yang bisa mengubahnya.' },
    contact: { label: 'Kontak', icon: 'chat', text: 'Kontak toko yang tampil ke pelanggan.' },
    security: { label: 'Keamanan akun', icon: 'shield', text: 'Tujuan pesan Lupa kata sandi admin. Hanya Super Admin yang bisa mengubahnya.' },
    reviews: { label: 'Ulasan toko', icon: 'sparkles', text: 'Rating dan jumlah ulasan di halaman produk.' },
    discount: { label: 'Diskon', icon: 'tag', text: 'Batas potongan harga.' },
    inventory: { label: 'Stok', icon: 'warehouse', text: 'Peringatan stok menipis.' },
    checkout: { label: 'Checkout', icon: 'wallet', text: 'Batas waktu bayar, tahan stok, dan cadangan verifikasi tamu. Hanya Super Admin yang bisa mengubahnya.' },
    antifraud: { label: 'Anti-penyalahgunaan', icon: 'shield', text: 'Pembatasan pesanan per nomor HP.' },
    loyalty: { label: 'Pelanggan setia', icon: 'sparkles', text: 'Tag repeat order di Pelanggan dan Pesanan.' },
    refund: { label: 'Refund', icon: 'undo', text: 'Batas waktu klaim dan proses refund.' },
    cancellation: { label: 'Pembatalan', icon: 'x', text: 'Batas proses pengajuan dan pembatalan langsung pesanan belum dibayar.' },
    marketing: { label: 'Konten marketing', icon: 'megaphone', text: 'Target frekuensi konten per minggu (D-062). Hanya Super Admin yang bisa mengubahnya.' },
    registration: { label: 'Pendaftaran pelanggan', icon: 'shield', text: 'Aturan verifikasi akun baru (D-146). Hanya Super Admin yang bisa mengubahnya.' },
    connection: { label: 'Master koneksi pelanggan', icon: 'chat', text: 'Saluran yang dipakai untuk tombol Hubungi CS dan pesan otomatis ke pelanggan. Pengaturan ini tersimpan per lingkungan (lokal, dev, production). Hanya Super Admin yang bisa mengubahnya.' },
    notifications: { label: 'Pesan otomatis pelanggan', icon: 'megaphone', text: 'Kabar pembatalan, refund, dan nomor resi. Saluran yang boleh dipakai diatur di Master koneksi pelanggan. Member lewat email; tamu dengan nomor terverifikasi lewat WhatsApp (email bila WhatsApp belum siap); tamu cadangan email lewat email. Hanya Super Admin yang bisa mengubahnya.' },
    pwa: { label: 'Aplikasi terpasang (PWA)', icon: 'sparkles', text: 'Pasang Tuffero di layar utama HP seperti aplikasi (D-144). Hanya Super Admin yang bisa mengubahnya.' },
};
const CHANNEL_LABEL = { both: 'WhatsApp dan email', whatsapp: 'WhatsApp saja', email: 'Email saja', off: 'Mati' };
const environment = ref({ name: '', connection_default: 'both' });
const channelOptions = computed(() => [
    { value: 'auto', label: `Ikuti lingkungan (${environment.value.name || 'server ini'}: ${CHANNEL_LABEL[environment.value.connection_default]})` },
    ...Object.entries(CHANNEL_LABEL).map(([value, label]) => ({ value, label })),
]);
// D-169: status tiap gateway dari server (siap atau belum, Sandbox atau Production); kunci tidak pernah dikirim.
const gateways = ref(null);
const gatewayDialog = ref(null);
const gatewayOptions = computed(() => Object.entries(gateways.value?.options ?? {}).map(([value, g]) => ({
    value,
    label: g.name,
    icon: 'wallet',
    hint: g.ready ? `Siap, mode ${g.production ? 'Production' : 'Sandbox'}` : 'Kunci belum lengkap di .env',
})));
const gatewayName = (value) => gateways.value?.options?.[value]?.name ?? value;
const origin = window.location.origin;
async function confirmGateway() {
    gatewayDialog.value[0].close();
    await save('payment.gateway');
    loadIntegrations();
    if (rows['payment.gateway'].error) rows['payment.gateway'].value = rows['payment.gateway'].saved;
}
const FIELDS = {
    'payment.gateway': { label: 'Gateway aktif', hint: 'Berlaku untuk pembayaran yang dibuat setelah disimpan. Pesanan yang pembayarannya sudah dibuat tetap diproses gateway asalnya. Refund pesanan DOKU dikerjakan manual.', input: 'gateway' },
    'connection.channels': { label: 'Saluran koneksi', hint: 'WhatsApp saja, email saja, keduanya, atau mati. Mengatur tombol Hubungi CS di halaman pesanan dan pesan otomatis pembatalan, refund, serta nomor resi. Mati: tombol disembunyikan dan tidak ada pesan otomatis. WhatsApp otomatis tetap butuh nama template dan kunci Meta. Ikuti lingkungan: bawaan menurut APP_ENV (production dan lokal WhatsApp dan email; dev email saja).', input: 'select' },
    'contact.whatsapp_number': { label: 'Nomor WhatsApp', hint: 'Format internasional, contoh +6281234567890. Tampil ke pelanggan.', input: 'tel' },
    'security.super_admin_whatsapp': { label: 'Nomor WhatsApp Super Admin', hint: 'Format internasional, contoh +6281234567890. Tampil di halaman Lupa kata sandi dan menjadi tujuan pesan permintaan atur ulang password staf.', input: 'tel' },
    'contact.admin_email': { label: 'Email admin', hint: 'Tampil ke pelanggan.', input: 'email' },
    'reviews.rating': { label: 'Rating toko (1 sampai 5)', hint: 'Contoh 4.6. Tampil di halaman produk bersama ulasan; samakan dengan sumbernya, mis. Google Maps.', input: 'number' },
    'reviews.count': { label: 'Jumlah ulasan toko', hint: 'Tampil bersama rating.', input: 'number' },
    'antifraud.review_min_total': { label: 'Tandai pesanan untuk ditinjau mulai total (Rp)', hint: 'Bawaan 1000000 (D-132). Pesanan tetap berjalan; Admin Toko diberi tanda dan tenggat tinjau.', input: 'number' },
    'antifraud.approval_min_unpaid': { label: 'Persetujuan Admin Toko mulai total belum dibayar per nomor HP (Rp)', hint: 'Bawaan 3000000 (D-132). Termasuk pesanan baru. Pesanan menunggu persetujuan sebelum bisa dibayar, dan stok ditahan sampai tenggat tinjau.', input: 'number' },
    'antifraud.review_open_hours': { label: 'Tenggat tinjau (jam buka toko)', hint: 'Bawaan 7 = 1 hari kerja (Senin sampai Sabtu 09.00 sampai 16.00 WIB). Waktu berhenti saat toko tutup dan hari Minggu.', input: 'number' },
    'antifraud.return_block_enabled': { label: 'Blokir otomatis retur berturut-turut', hint: 'D-122. Bawaan 0. Bisa dimatikan di sini, tetapi menyalakannya hanya lewat pengajuan di halaman Pelanggan Diblokir yang disetujui Pemilik (D-133). Hanya mengatur pembuatan blokir otomatis: bila aktif, nomor dan alamat pelanggan yang pesanan terakhirnya (jumlah di bawah) semua berujung retur produk utuh yang disetujui diblokir dari pesanan baru. Blokir yang sudah ada, termasuk yang ditambah manual, tetap berlaku walau ini 0. Admin Toko mencabut di Pelanggan Diblokir.', input: 'switch', lockOn: true },
    'antifraud.return_block_streak': { label: 'Jumlah pesanan berturut-turut untuk blokir otomatis', hint: 'Bawaan 3 (D-122). Dihitung dari pesanan terakhir yang sudah diterima atas nomor WhatsApp yang sama; satu pesanan tanpa retur memutus hitungan.', input: 'number' },
    'antifraud.max_orders_per_day': { label: 'Maksimal pesanan per nomor HP dalam 24 jam', hint: 'Dihitung bergulir 24 jam terakhir.', input: 'number' },
    'loyalty.repeat_order_count': { label: 'Tag repeat order mulai pesanan selesai ke-', hint: 'Bawaan 5 (D-135). Dihitung per nomor WhatsApp, termasuk pesanan tamu. Pesanan dengan retur atau refund yang disetujui tidak dihitung.', input: 'number' },
    'discount.max_percent': { label: 'Batas total diskon produk (% dari harga jual)', hint: 'Diskon produk yang berlaku bersamaan ditumpuk, tetapi totalnya tidak boleh melebihi batas ini. Contoh 50: harga Rp100.000 paling murah Rp50.000.', input: 'number' },
    'inventory.low_stock_threshold': { label: 'Batas peringatan stok menipis', hint: 'Admin Toko dan Gudang diberi tahu sekali saat stok tersedia sebuah varian turun ke di bawah angka ini. Bawaan 30 (D-120), sama dengan label menipis di Ringkasan dan daftar Stok. Varian bisa punya batas sendiri di halaman produk, dan batas itu yang dipakai.', input: 'number' },
    'checkout.reservation_minutes': { label: 'Batas bayar dan tahan stok (menit)', hint: 'Berlaku untuk pesanan baru. 60 menit = 1 jam.', input: 'number' },
    'checkout.max_unpaid_orders': { label: 'Maksimal pesanan belum dibayar sekaligus', hint: 'Bawaan 3 (D-161), 1 sampai 10. Per tamu (nomor WhatsApp terverifikasi) dan per member (akun). Dihitung: menunggu bayar yang belum lewat batas dan menunggu persetujuan. Pesanan berikutnya ditolak sampai salah satu dibayar, dibatalkan, atau kedaluwarsa.', input: 'number' },
    'refund.claim_window_hours': { label: 'Batas klaim refund (jam)', hint: 'Dihitung sejak barang diterima. 168 jam = 7 hari.', input: 'number' },
    'refund.return_window_days': { label: 'Batas retur produk utuh (hari kalender)', hint: 'Dihitung sejak paket diterima (D-097). Bawaan 3. Klaim barang rusak atau salah kirim memakai batas klaim di atas.', input: 'number' },
    'refund.review_sla_hours': { label: 'Batas tinjauan refund (jam)', hint: 'Boleh kosong sampai kebijakan refund disetujui.', input: 'number' },
    'refund.payout_days_max': { label: 'Batas proses refund (hari)', hint: 'Sejak pengajuan sampai dana diterima pelanggan.', input: 'number' },
    'refund.terms_version': { label: 'Versi syarat refund', hint: 'Diisi otomatis setiap Syarat dan Ketentuan diubah (menu Syarat dan Ketentuan). Tidak perlu diubah di sini.', input: 'text' },
    'cancellation.auto_unpaid_enabled': { label: 'Pembatalan langsung pesanan belum dibayar', hint: 'D-138. Bila aktif, pelanggan membatalkan sendiri pesanan yang belum dibayar tanpa persetujuan. Mati = harus lewat pengajuan ke CS.', input: 'switch' },
    'cancellation.auto_max_per_phone': { label: 'Batas pembatalan langsung per nomor HP (30 hari)', hint: 'Bawaan 2. Setelah batas ini, pembatalan harus lewat pengajuan ke CS.', input: 'number' },
    'cancellation.auto_refund_enabled': { label: 'Refund otomatis lewat Midtrans', hint: 'D-138 tahap 4. Bawaan 0. Hanya kartu dan QRIS, setelah ACC Admin Toko; virtual account tetap manual. Nyalakan hanya setelah akun produksi Midtrans, aktivasi refund, dan saldo terverifikasi.', input: 'switch' },
    'cancellation.process_days_max': { label: 'Batas proses pembatalan (hari)', hint: 'Sejak pengajuan sampai dana diterima pelanggan.', input: 'number' },
    'marketing.videos_per_week': { label: 'Target video per minggu', hint: 'Rencana video. Bawaan 2 (D-062: 1 sampai 2 video). Hanya target tampilan.', input: 'number' },
    'site.lock_enabled': { label: 'Kunci toko dengan password', hint: 'Bawaan mati. Aktif: semua halaman dan API toko meminta password situs, dan mesin pencari diminta tidak mengindeks. Simpan password dulu sebelum menyalakan. Foto dan berkas statis tetap bisa dibuka lewat alamat langsung.', input: 'switch' },
    'admin_access.ips': { label: 'Daftar IP yang diizinkan', hint: 'IP atau rentang CIDR, dipisah koma. Contoh 103.21.44.9, 182.253.0.0/16. Simpan daftar dulu sebelum menyalakan batas IP.', input: 'text' },
    'admin_access.ip_enabled': { label: 'Hanya dari IP di daftar', hint: 'Bawaan mati. Nyala: staf selain Super Admin hanya bisa masuk dan memakai dashboard dari IP di daftar. Di belakang Cloudflare, TRUSTED_PROXIES harus benar supaya IP asli terbaca.', input: 'switch' },
    'admin_access.hours_enabled': { label: 'Hanya di jam kerja', hint: 'Bawaan mati. Nyala: staf selain Super Admin hanya bisa masuk dan memakai dashboard pada hari dan jam di bawah (WIB). Di luar jam, permintaan ditolak walau sudah masuk.', input: 'switch' },
    'admin_access.hours_start': { label: 'Jam mulai (WIB)', hint: 'Format 24 jam, contoh 08:00.', input: 'time' },
    'admin_access.hours_end': { label: 'Jam selesai (WIB)', hint: 'Format 24 jam, contoh 17:00. Boleh lebih kecil dari jam mulai untuk shift malam (mis. 22:00 sampai 06:00).', input: 'time' },
    'admin_access.days': { label: 'Hari kerja', hint: 'Angka hari dipisah koma: 1 Senin, 2 Selasa, 3 Rabu, 4 Kamis, 5 Jumat, 6 Sabtu, 7 Minggu. Contoh 1,2,3,4,5,6.', input: 'text' },
    'pwa.store_enabled': { label: 'Aplikasi toko untuk pelanggan', hint: 'Bawaan 0. Bila aktif, pelanggan yang sudah masuk bisa memasang aplikasi Tuffero dari halaman Akun; tamu tidak. Mematikannya menghentikan pemasangan baru, tetapi aplikasi yang sudah terpasang di HP tidak ikut terhapus dan hanya membuka website biasa.', input: 'switch' },
    'registration.whatsapp_required': { label: 'Daftar wajib verifikasi WhatsApp', hint: 'Bawaan 0 (D-146). Mati: pelanggan baru cukup verifikasi email dan nomor tidak diminta. Nyala: email dan WhatsApp keduanya wajib (D-145). Hanya bisa dinyalakan setelah kunci WhatsApp dan Turnstile terisi di server. Akun yang sudah ada tidak terpengaruh.', input: 'switch' },
    'notifications.customer_whatsapp_template': { label: 'Nama template WhatsApp', hint: 'Nama template Meta (huruf kecil, angka, garis bawah). Isi template: {{1}} nomor pesanan dan {{2}} status. Satu nama untuk bahasa id dan en.', input: 'text' },
    'notifications.customer_whatsapp_shipped_template': { label: 'Nama template WhatsApp nomor resi', hint: 'Template Meta kategori utility untuk pesan pesanan diproses + resi. Isi: {{1}} nomor pesanan, {{2}} kurir, {{3}} nomor resi, {{4}} tautan cek pesanan. Satu nama untuk bahasa id dan en. Kosong = tamu menerima email.', input: 'text' },
    'pwa.admin_enabled': { label: 'Aplikasi admin untuk staf', hint: 'Bawaan 0. Bila aktif, semua role staf yang sudah masuk bisa memasang Tuffero Admin dari halaman Profil. Mematikannya menghentikan pemasangan baru; aplikasi yang sudah terpasang tidak ikut terhapus.', input: 'switch' },
    'push.admin_enabled': { label: 'Notifikasi HP untuk staf (Web Push)', hint: 'Bawaan 0. Bila aktif, staf bisa menyalakan notifikasi lonceng di HP atau laptop dari halaman Profil, walaupun dashboard sedang ditutup (D-202). Yang tampil di layar kunci hanya judul, tanpa data pelanggan. Butuh kunci VAPID di server dan pekerja antrean berjalan. Mematikannya langsung menghentikan semua kiriman.', input: 'switch' },
};

const press = 'transition-[transform,translate,scale,background-color] duration-[160ms] ease-out-strong focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary active:scale-[0.97] disabled:opacity-60 disabled:active:scale-100';

const settings = ref([]);
const lockForm = reactive({ password: '', password_confirmation: '', set: false, busy: false, error: '', success: false });

async function saveLockPassword() {
    Object.assign(lockForm, { busy: true, error: '', success: false });
    try {
        await api.put('/admin/site-lock/password', { password: lockForm.password, password_confirmation: lockForm.password_confirmation });
        Object.assign(lockForm, { password: '', password_confirmation: '', set: true, success: true });
    } catch (e) {
        const { message, fields } = apiError(e);
        lockForm.error = fields.password?.[0] || message;
    } finally {
        lockForm.busy = false;
    }
}
const loading = ref(true);
const loadError = ref('');
const rows = reactive({});

// D-178: cari pengaturan. Semua kata harus cocok dengan label, petunjuk, kunci, atau nama kelompoknya.
const query = ref('');
const words = computed(() => query.value.toLowerCase().split(/\s+/).filter(Boolean));
const matches = (text) => words.value.every((word) => text.toLowerCase().includes(word));

const groups = computed(() => Object.entries(GROUPS).map(([key, meta]) => ({
    key,
    ...meta,
    items: settings.value.filter((setting) => setting.group === key && FIELDS[setting.key]
        && matches(`${meta.label} ${FIELDS[setting.key].label} ${FIELDS[setting.key].hint} ${setting.key}`)),
})).filter((group) => group.items.length > 0));
const resultCount = computed(() => groups.value.reduce((sum, group) => sum + group.items.length, 0));

// D-178: riwayat perubahan per pengaturan, dimuat saat dibuka; hanya untuk pemegang akses Audit Log.
const histories = reactive({});

async function loadHistory(key) {
    const state = histories[key];
    state.loading = true;
    state.error = '';
    try {
        const { data } = await api.get(`/admin/settings/${encodeURIComponent(key)}/history`);
        state.items = data.data.items;
    } catch (e) {
        state.error = apiError(e).message;
    } finally {
        state.loading = false;
    }
}

function toggleHistory(key) {
    histories[key] ??= { open: false, loading: false, error: '', items: [] };
    histories[key].open = !histories[key].open;
    if (histories[key].open) loadHistory(key);
}

function historyValue(key, value) {
    if (value === null || value === '') return '(kosong)';
    if (FIELDS[key].input === 'switch') return value === '1' ? 'Aktif' : 'Mati';
    if (FIELDS[key].input === 'select') return value === 'auto' ? 'Ikuti lingkungan' : CHANNEL_LABEL[value] || value;
    if (FIELDS[key].input === 'gateway') return gatewayName(value);
    return value;
}

const isDirty = (key) => String(rows[key].value) !== String(rows[key].saved);

async function load() {
    loading.value = true;
    loadError.value = '';
    try {
        const { data } = await api.get('/admin/settings');
        settings.value = data.data.settings;
        gateways.value = data.data.payment_gateways ?? null;
        lockForm.set = !!data.data.site_lock_password_set;
        if (data.data.environment) environment.value = data.data.environment;
        settings.value.forEach((setting) => {
            rows[setting.key] = { value: setting.value ?? '', saved: setting.value ?? '', busy: false, error: '', success: false, updatedAt: setting.updated_at };
        });
    } catch (e) {
        loadError.value = apiError(e).message;
    } finally {
        loading.value = false;
    }
}

async function save(key) {
    const row = rows[key];
    row.busy = true;
    row.error = '';
    row.success = false;
    try {
        const value = row.value === '' ? null : row.value;
        const { data } = await api.patch(`/admin/settings/${encodeURIComponent(key)}`, { value });
        row.saved = data.data.value ?? '';
        row.value = row.saved;
        row.updatedAt = data.data.updated_at ?? new Date().toISOString();
        row.success = true;
        if (histories[key]?.open) loadHistory(key);
    } catch (e) {
        const { message, fields } = apiError(e);
        row.error = fields.value?.[0] || message;
    } finally {
        row.busy = false;
    }
}

async function toggle(key) {
    const row = rows[key];
    row.value = row.value === '1' ? '0' : '1';
    await save(key);
    if (row.error) row.value = row.saved;
}

onMounted(() => {
    load();
    loadIntegrations();
    loadSystemHealth();
});
</script>

<template>
  <PageHeader title="Pengaturan" description="Setiap perubahan tercatat di audit log. Admin Toko hanya melihat dan mengubah kontak." />

  <!-- memuat: kerangka seukuran isi supaya halaman tidak melompat -->
  <div v-if="loading" role="status" aria-label="Memuat pengaturan" class="mt-space-lg space-y-space-md">
    <div v-for="n in 3" :key="n" class="h-52 animate-pulse-soft rounded-3xl bg-secondary-tint-12"></div>
  </div>

  <div v-else-if="loadError" role="alert" class="mt-space-lg flex flex-wrap items-center gap-3 rounded-2xl bg-error-surface p-4 text-on-error-surface">
    <AdminIcon name="alert" />
    <span class="flex-1">{{ loadError }}</span>
    <button type="button" :class="`rounded-full border border-on-error-surface px-4 py-1.5 pointer-coarse:min-h-11 text-label-md hover:bg-error/10 ${press}`" @click="load">Coba lagi</button>
  </div>

  <div v-else class="mt-space-lg">
    <div class="mb-space-lg">
      <label class="relative block">
        <span class="sr-only">Cari pengaturan</span>
        <span class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-secondary"><AdminIcon name="search" :size="18" /></span>
        <input v-model="query" type="search" placeholder="Cari pengaturan, mis. refund, WhatsApp, stok" class="h-11 w-full rounded-full border border-secondary bg-surface pl-10 pr-4 text-body-md placeholder:text-secondary/70 focus:border-primary focus:outline-2 focus:outline-offset-1 focus:outline-primary" @keydown.esc="query = ''">
      </label>
      <p v-if="words.length" role="status" class="mt-2 text-body-sm text-secondary">
        <template v-if="resultCount">{{ resultCount }} pengaturan cocok. Panel pemeriksaan sistem disembunyikan selama pencarian.</template>
        <template v-else>Tidak ada pengaturan yang cocok dengan “{{ query.trim() }}”.</template>
      </p>
    </div>

    <div class="space-y-space-lg">
      <details v-show="!words.length" v-if="auth.can('settings.manage')" id="sistem" open class="group rounded-3xl border border-border bg-surface p-space-lg shadow-card" aria-labelledby="title-system">
        <summary class="flex cursor-pointer list-none [&::-webkit-details-marker]:hidden flex-wrap items-center justify-between gap-3">
          <div class="flex items-start gap-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-accent-tint-15" aria-hidden="true"><AdminIcon name="warehouse" :size="18" /></span>
            <div>
              <h2 id="title-system" class="font-heading text-headline-sm">Kesehatan sistem</h2>
              <p class="text-body-sm text-secondary">Database, cache, penyimpanan, disk, konfigurasi, penjadwal, dan antrean. Semua dicek di server ini.</p>
            </div>
          </div>
          <button type="button" :disabled="systemBusy" :class="`ml-auto inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click.prevent="loadSystemHealth(true)">
            <AdminIcon name="check" :size="16" />{{ systemBusy ? 'Memeriksa...' : 'Periksa ulang' }}
          </button>
          <AdminIcon name="chevron-down" :size="20" class="shrink-0 transition-transform duration-200 group-open:rotate-180" aria-hidden="true" />
        </summary>

        <p v-if="systemError" role="alert" class="mt-space-sm flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ systemError }}</p>

        <ul class="mt-space-md divide-y divide-border border-t border-border">
          <li v-for="check in systemChecks" :key="check.key" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-space-sm">
            <span class="w-28 shrink-0 text-label-md">{{ check.label }}</span>
            <span class="shrink-0 rounded-full px-2.5 py-1 text-label-md" :class="STATUS[check.status].chip">{{ STATUS[check.status].text }}</span>
            <span class="min-w-0 flex-1 basis-60 text-body-sm text-secondary">{{ check.detail }}</span>
            <button v-if="check.key === 'log_errors' && check.status !== 'ok'" type="button" :disabled="systemBusy" :class="`shrink-0 rounded-full border border-border px-3 py-1 pointer-coarse:min-h-11 text-label-md hover:bg-accent-tint-15 ${press}`" @click="acknowledgeLog">Tandai sudah ditangani</button>
          </li>
        </ul>
        <p v-if="systemCheckedAt" class="mt-space-sm text-label-sm text-secondary">Diperiksa {{ formatDate(systemCheckedAt) }}</p>
      </details>

      <details v-show="!words.length" v-if="auth.can('settings.manage') && securityChecks.length" id="keamanan" class="group rounded-3xl border border-border bg-surface p-space-lg shadow-card" aria-labelledby="title-security">
        <summary class="flex cursor-pointer list-none [&::-webkit-details-marker]:hidden items-start gap-3">
          <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-accent-tint-15" aria-hidden="true"><AdminIcon name="shield" :size="18" /></span>
          <div>
            <h2 id="title-security" class="font-heading text-headline-sm">Keamanan akun</h2>
            <p class="text-body-sm text-secondary">Hanya jumlah dan sebaran. Email, IP, dan password tidak ditampilkan. Batasnya usulan dan tidak memblokir apa pun.</p>
          </div>
          <AdminIcon name="chevron-down" :size="20" class="ml-auto mt-1 shrink-0 transition-transform duration-200 group-open:rotate-180" aria-hidden="true" />
        </summary>

        <ul class="mt-space-md divide-y divide-border border-t border-border">
          <li v-for="item in securityChecks" :key="item.key" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-space-sm">
            <span class="w-56 shrink-0 text-label-md">{{ item.label }}</span>
            <span class="shrink-0 rounded-full px-2.5 py-1 text-label-md" :class="STATUS[item.status].chip">{{ STATUS[item.status].text }}</span>
            <span class="min-w-0 flex-1 basis-60 text-body-sm text-secondary">{{ item.detail }}</span>
          </li>
        </ul>
        <router-link :to="{ name: 'AdminAudit' }" :class="`mt-space-sm inline-flex items-center rounded-full border border-border px-3 py-1 pointer-coarse:min-h-11 text-label-md hover:bg-accent-tint-15 ${press}`">Buka audit log</router-link>
      </details>

      <details v-show="!words.length" v-if="auth.can('settings.manage') && stuckOrders.length" id="macet" class="group rounded-3xl border border-border bg-surface p-space-lg shadow-card" aria-labelledby="title-stuck">
        <summary class="flex cursor-pointer list-none [&::-webkit-details-marker]:hidden items-start gap-3">
          <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-accent-tint-15" aria-hidden="true"><AdminIcon name="receipt" :size="18" /></span>
          <div>
            <h2 id="title-stuck" class="font-heading text-headline-sm">Pesanan macet</h2>
            <p class="text-body-sm text-secondary">Hanya menandai pesanan yang patut dilihat. Batas waktunya usulan dan belum diputuskan tim, jadi bukan SLA. Tidak ada yang diubah otomatis.</p>
          </div>
          <AdminIcon name="chevron-down" :size="20" class="ml-auto mt-1 shrink-0 transition-transform duration-200 group-open:rotate-180" aria-hidden="true" />
        </summary>

        <ul class="mt-space-md divide-y divide-border border-t border-border">
          <li v-for="item in stuckOrders" :key="item.key" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-space-sm">
            <span class="w-56 shrink-0 text-label-md">{{ item.label }}</span>
            <span class="shrink-0 rounded-full px-2.5 py-1 text-label-md" :class="STATUS[item.status].chip">{{ STATUS[item.status].text }}</span>
            <span class="min-w-0 flex-1 basis-60 text-body-sm text-secondary">{{ item.detail }}</span>
            <router-link v-if="item.count" :to="{ name: item.to }" :class="`inline-flex shrink-0 items-center rounded-full border border-border px-3 py-1 pointer-coarse:min-h-11 text-label-md hover:bg-accent-tint-15 ${press}`">Buka</router-link>
          </li>
        </ul>
      </details>

      <details v-show="!words.length" v-if="auth.can('settings.manage')" id="integrasi" class="group rounded-3xl border border-border bg-surface p-space-lg shadow-card" aria-labelledby="title-integrations">
        <summary class="flex cursor-pointer list-none [&::-webkit-details-marker]:hidden flex-wrap items-center justify-between gap-3">
          <div class="flex items-start gap-3">
            <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-accent-tint-15" aria-hidden="true"><AdminIcon name="shield" :size="18" /></span>
            <div>
              <h2 id="title-integrations" class="font-heading text-headline-sm">Integrasi pembayaran dan pengiriman</h2>
              <p class="text-body-sm text-secondary">Status Midtrans, DOKU, dan Biteship dari konfigurasi, riwayat webhook, dan cek API terakhir. Kunci dan rahasia tidak pernah ditampilkan.</p>
            </div>
          </div>
          <button type="button" :disabled="!canCheck" :class="`ml-auto disabled:cursor-not-allowed inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click.prevent="checkNow">
            <AdminIcon name="check" :size="16" />{{ checkLabel }}
          </button>
          <AdminIcon name="chevron-down" :size="20" class="shrink-0 transition-transform duration-200 group-open:rotate-180" aria-hidden="true" />
        </summary>

        <p v-if="integrationError" role="alert" class="mt-space-sm flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ integrationError }}</p>

        <!-- Tunnel hanya ada di environment lokal; backend mengirim tunnel_url = null di tempat lain. -->
        <p v-if="tunnelUrl" role="status" class="mt-space-sm flex flex-wrap items-center gap-x-2 gap-y-1 rounded-2xl bg-success-surface p-3 text-body-sm text-success">
          <i class="size-2 rounded-full bg-success" aria-hidden="true"></i>Tunnel lokal aktif: <strong class="break-all">{{ tunnelUrl }}</strong>
          <span class="w-full text-secondary">Alamatnya berganti setiap tunnel dijalankan ulang, jadi tempel ulang alamat webhook di dashboard Midtrans, DOKU, dan Biteship.</span>
        </p>
        <p v-else-if="isLocal" role="note" class="mt-space-sm flex items-start gap-1.5 rounded-2xl bg-accent-tint-15 p-3 text-body-sm"><AdminIcon name="alert" :size="14" class="mt-0.5 shrink-0" />Tunnel lokal tidak terdeteksi, jadi Midtrans, DOKU, dan Biteship tidak bisa mengirim webhook ke komputer ini. Jalankan php artisan dev:tunnel (atau composer dev), lalu muat ulang halaman ini.</p>
        <p v-else-if="!webhookReachable" role="note" class="mt-space-sm flex items-start gap-1.5 rounded-2xl bg-accent-tint-15 p-3 text-body-sm"><AdminIcon name="alert" :size="14" class="mt-0.5 shrink-0" />APP_URL masih menunjuk localhost, jadi Midtrans, DOKU, dan Biteship tidak bisa mengirim webhook ke alamat di bawah. Isi APP_URL dengan domain environment ini, lalu jalankan php artisan config:clear.</p>
        <p v-else class="mt-space-sm text-body-sm text-secondary">Alamat webhook mengikuti APP_URL environment ini (dev dan production masing-masing memakai domainnya sendiri).</p>

        <div v-for="item in integrations" :key="item.key" class="mt-space-md border-t border-border pt-space-md">
          <div class="flex flex-wrap items-center gap-2">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-secondary-tint-12" aria-hidden="true"><AdminIcon :name="GUIDE[item.key].icon" :size="16" /></span>
            <h3 class="font-heading text-title-md">{{ item.title }}</h3>
            <span class="rounded-full px-2.5 py-1 text-label-md" :class="STATUS[item.status].chip">{{ STATUS[item.status].text }}</span>
            <span v-if="item.active" class="rounded-full bg-accent-tint-20 px-2.5 py-1 text-label-md text-primary">Gateway aktif</span>
          </div>

          <ul v-if="item.issues.length" class="mt-space-sm space-y-1">
            <li v-for="issue in item.issues" :key="issue" class="flex items-start gap-1.5 text-body-sm"><AdminIcon name="alert" :size="14" class="mt-0.5 shrink-0" />{{ issue }}</li>
          </ul>
          <p v-else-if="item.status === 'off'" class="mt-space-sm text-body-sm text-secondary">Kunci belum diisi dan gateway ini tidak sedang dipilih.</p>
          <p v-else class="mt-space-sm flex items-center gap-1.5 text-body-sm text-success"><AdminIcon name="check" :size="14" />Kunci, mode, dan webhook siap.</p>

          <dl class="mt-space-sm grid gap-1 text-body-sm sm:grid-cols-[12rem_1fr]">
            <dt class="text-secondary">Cek API terakhir</dt>
            <dd>{{ item.checked_at ? `${formatDate(item.checked_at)}: ${item.live?.message}` : 'Belum pernah. Tekan Cek ke API sekarang.' }}</dd>
            <dt class="text-secondary">{{ item.last_label }}</dt>
            <dd>{{ item.last_at ? formatDate(item.last_at) : 'Belum ada' }}</dd>
            <dt class="text-secondary">Webhook ditolak (24 jam)</dt>
            <dd>{{ item.rejected_24h }}</dd>
          </dl>

          <div class="mt-space-sm">
            <label :for="`webhook-${item.key}`" class="block text-label-md">Alamat webhook</label>
            <div class="mt-1 flex gap-2">
              <input :id="`webhook-${item.key}`" :value="item.webhook_url" readonly class="block min-w-0 flex-1 rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md">
              <button type="button" :class="`inline-flex min-h-11 shrink-0 items-center rounded-full border border-border px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="copyUrl(item.webhook_url)">{{ copied === item.webhook_url ? 'Tersalin' : 'Salin' }}</button>
            </div>
          </div>

          <details class="mt-space-sm text-body-sm">
            <summary class="cursor-pointer text-label-md pointer-coarse:py-3.5">Cara menangani</summary>
            <ol class="mt-1 list-decimal space-y-1 pl-5 text-secondary">
              <li v-for="step in GUIDE[item.key].steps" :key="step">{{ step }}</li>
            </ol>
          </details>
        </div>

        <div v-if="services.length" class="mt-space-md border-t border-border pt-space-md">
          <h3 class="font-heading text-title-md">Layanan pendukung</h3>
          <p class="text-body-sm text-secondary">Email, OTP WhatsApp, Turnstile, dan Claude API. Layanan yang memang belum dipakai tidak dihitung masalah.</p>
          <ul class="mt-space-sm divide-y divide-border">
            <li v-for="svc in services" :key="svc.key" class="flex flex-wrap items-start gap-x-3 gap-y-1 py-space-sm">
              <span class="w-28 shrink-0 text-label-md">{{ svc.title }}</span>
              <span class="shrink-0 rounded-full px-2.5 py-1 text-label-md" :class="STATUS[svc.status].chip">{{ STATUS[svc.status].text }}</span>
              <span class="min-w-0 flex-1 basis-60 text-body-sm text-secondary">
                <template v-if="svc.issues.length">{{ svc.issues.join('. ') }}.</template>
                <template v-else>{{ svc.note || 'Konfigurasi lengkap.' }}</template>
                <template v-if="svc.live && svc.live.status !== 'skipped'"> Cek API: {{ svc.live.message }}.</template>
              </span>
            </li>
          </ul>
          <p class="mt-space-sm text-label-sm text-secondary">{{ servicesCheckedAt ? `Cek API terakhir ${formatDate(servicesCheckedAt)}.` : 'Cek API belum pernah dijalankan. Tekan Cek ke API sekarang.' }}</p>
        </div>
      </details>

      <details v-for="group in groups" :key="group.key" :open="words.length ? true : undefined" class="group rounded-3xl border border-border bg-surface p-space-lg shadow-card" :aria-labelledby="`title-${group.key}`">
        <summary class="flex cursor-pointer list-none [&::-webkit-details-marker]:hidden items-start gap-3">
          <span class="grid size-10 shrink-0 place-items-center rounded-2xl bg-accent-tint-15" aria-hidden="true"><AdminIcon :name="group.icon" :size="18" /></span>
          <div><h2 :id="`title-${group.key}`" class="font-heading text-headline-sm">{{ group.label }}</h2><p class="text-body-sm text-secondary">{{ group.text }}</p></div>
          <AdminIcon name="chevron-down" :size="20" class="ml-auto mt-1 shrink-0 transition-transform duration-200 group-open:rotate-180" aria-hidden="true" />
        </summary>

        <form
          v-for="setting in group.items"
          :key="setting.key"
          class="mt-space-md grid gap-space-sm border-t border-border pt-space-md sm:grid-cols-[1fr_minmax(0,20rem)] sm:gap-space-lg"
          @submit.prevent="FIELDS[setting.key].input !== 'gateway' && save(setting.key)"
        >
          <div class="min-w-0">
            <label :for="setting.key" class="block text-label-md">{{ FIELDS[setting.key].label }}</label>
            <p :id="`${setting.key}-hint`" class="mt-1 text-body-sm text-secondary">{{ FIELDS[setting.key].hint }}</p>
            <p v-if="rows[setting.key].updatedAt" class="mt-1 text-label-sm text-secondary">Terakhir diubah {{ formatDate(rows[setting.key].updatedAt) }}</p>
            <template v-if="auth.can('audit.view')">
              <button type="button" class="mt-1 inline-flex min-h-8 items-center gap-1 rounded-full text-label-md text-secondary underline underline-offset-2 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary pointer-coarse:min-h-11" :aria-expanded="!!histories[setting.key]?.open" :aria-controls="`${setting.key}-history`" @click="toggleHistory(setting.key)">
                <AdminIcon name="chevron-down" :size="14" class="transition-transform duration-200" :class="histories[setting.key]?.open ? 'rotate-180' : ''" />Riwayat<span class="sr-only"> {{ FIELDS[setting.key].label }}</span>
              </button>
              <div v-if="histories[setting.key]?.open" :id="`${setting.key}-history`" class="mt-2 rounded-2xl border border-border bg-background p-3 text-body-sm">
                <p v-if="histories[setting.key].loading" role="status" class="text-secondary">Memuat riwayat...</p>
                <p v-else-if="histories[setting.key].error" role="alert" class="text-error">{{ histories[setting.key].error }}</p>
                <p v-else-if="!histories[setting.key].items.length" class="text-secondary">Belum ada perubahan di audit log. Tanggal "Terakhir diubah" bisa berasal dari pengisian awal.</p>
                <template v-else>
                  <ul class="divide-y divide-border">
                    <li v-for="item in histories[setting.key].items" :key="item.id" class="py-2 first:pt-0">
                      <p class="text-label-sm text-secondary">{{ formatDate(item.created_at) }} · {{ item.actor || 'Sistem' }}</p>
                      <p class="break-all">{{ historyValue(setting.key, item.old) }} <span aria-hidden="true">→</span><span class="sr-only">menjadi</span> <strong>{{ historyValue(setting.key, item.new) }}</strong></p>
                    </li>
                  </ul>
                  <router-link :to="{ name: 'AdminAudit' }" class="mt-2 inline-block text-label-md underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-primary">Lima terakhir. Selengkapnya di Audit Log</router-link>
                </template>
              </div>
            </template>
          </div>
          <div class="min-w-0">
            <div v-if="FIELDS[setting.key].input === 'switch'" class="flex items-center gap-3 sm:justify-end">
              <span class="text-label-md" :class="rows[setting.key].value === '1' ? 'text-success' : 'text-error'" aria-hidden="true">{{ rows[setting.key].value === '1' ? 'Aktif' : 'Mati' }}</span>
              <button
                :id="setting.key"
                type="button"
                role="switch"
                :aria-checked="rows[setting.key].value === '1'"
                :aria-describedby="`${setting.key}-hint`"
                :aria-label="FIELDS[setting.key].label"
                :disabled="rows[setting.key].busy || (FIELDS[setting.key].lockOn && rows[setting.key].value !== '1')"
                class="tf-switch"
                :class="rows[setting.key].value === '1' ? 'is-on' : 'is-off'"
                @click="toggle(setting.key)"
              ><span class="tf-switch-knob" aria-hidden="true"></span></button>
            </div>
            <div v-else-if="FIELDS[setting.key].input === 'gateway'" class="space-y-2">
              <SegmentedControl v-model="rows[setting.key].value" variant="card" label="Gateway aktif" :options="gatewayOptions" :disabled="rows[setting.key].busy" />
              <p class="break-all text-body-sm text-secondary">Notification URL DOKU: <span class="font-mono">{{ (tunnelUrl || origin) + gateways?.doku_webhook_path }}</span></p>
              <button type="button" :disabled="rows[setting.key].busy || !isDirty(setting.key)" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="gatewayDialog[0].showModal()">
                <AdminIcon name="check" :size="16" />{{ rows[setting.key].busy ? 'Menyimpan...' : 'Ganti gateway' }}
              </button>
              <AppModal ref="gatewayDialog" variant="update" size="md" title="Ganti gateway pembayaran">
                <p class="text-body-sm">Pembayaran baru akan memakai <strong>{{ gatewayName(rows[setting.key].value) }}</strong> ({{ gateways?.options?.[rows[setting.key].value]?.production ? 'Production, uang asli' : 'Sandbox, hanya percobaan' }}). Pesanan yang pembayarannya sudah dibuat tidak berubah.</p>
                <template #footer>
                  <button type="button" :class="`inline-flex min-h-11 items-center rounded-full border border-secondary px-4 text-label-md hover:bg-accent-tint-15 ${press}`" @click="gatewayDialog[0].close()">Batal</button>
                  <button type="button" :class="`inline-flex min-h-11 items-center rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover ${press}`" @click="confirmGateway">Ya, ganti</button>
                </template>
              </AppModal>
            </div>

            <div v-else-if="FIELDS[setting.key].input === 'select'" class="flex gap-2">
              <select
                :id="setting.key"
                v-model="rows[setting.key].value"
                :aria-invalid="!!rows[setting.key].error"
                :aria-describedby="`${setting.key}-hint`"
                class="block min-w-0 flex-1 rounded-2xl border bg-surface px-3 py-2 text-body-md transition-colors duration-150 focus:outline-2 focus:outline-primary"
                :class="rows[setting.key].error ? 'border-error' : isDirty(setting.key) ? 'border-primary' : 'border-secondary'"
                @change="rows[setting.key].success = false"
              >
                <option v-for="option in channelOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
              </select>
              <button
                :disabled="rows[setting.key].busy || !isDirty(setting.key)"
                :class="`inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover disabled:bg-secondary-tint-12 disabled:text-secondary ${press}`"
              >
                <AdminIcon name="check" :size="16" />{{ rows[setting.key].busy ? 'Menyimpan...' : 'Simpan' }}
              </button>
            </div>
            <div v-else class="flex gap-2">
              <input
                :id="setting.key"
                v-model="rows[setting.key].value"
                :type="FIELDS[setting.key].input"
                step="any"
                :aria-invalid="!!rows[setting.key].error"
                :aria-describedby="`${setting.key}-hint`"
                class="block min-w-0 flex-1 rounded-2xl border bg-surface px-3 py-2 text-body-md transition-colors duration-150 focus:outline-2 focus:outline-primary"
                :class="rows[setting.key].error ? 'border-error' : isDirty(setting.key) ? 'border-primary' : 'border-secondary'"
                @input="rows[setting.key].success = false"
              >
              <button
                :disabled="rows[setting.key].busy || !isDirty(setting.key)"
                :class="`inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover disabled:bg-secondary-tint-12 disabled:text-secondary ${press}`"
              >
                <AdminIcon name="check" :size="16" />{{ rows[setting.key].busy ? 'Menyimpan...' : 'Simpan' }}
              </button>
            </div>
            <p v-if="rows[setting.key].error" role="alert" class="mt-1.5 flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ rows[setting.key].error }}</p>
            <p v-else-if="isDirty(setting.key)" class="mt-1.5 flex items-center gap-1.5 text-body-sm text-warning"><i class="size-1.5 rounded-full bg-warning" aria-hidden="true"></i>Belum disimpan</p>
            <p v-else-if="rows[setting.key].success" role="status" class="mt-1.5 flex items-center gap-1 text-body-sm text-success"><AdminIcon name="check" :size="14" />Tersimpan.</p>
          </div>
        </form>

        <form v-if="group.key === 'access'" class="mt-space-md grid gap-space-sm border-t border-border pt-space-md sm:grid-cols-[1fr_minmax(0,20rem)] sm:gap-space-lg" @submit.prevent="saveLockPassword">
          <div class="min-w-0">
            <h3 class="text-label-md">Password situs</h3>
            <p id="site-lock-hint" class="mt-1 text-body-sm text-secondary">Minimal 8 karakter. {{ lockForm.set ? 'Password sudah tersimpan dan tidak bisa dilihat lagi. Menggantinya membuat semua pengunjung harus memasukkan password baru.' : 'Belum ada password.' }} Bedakan dari password akun admin.</p>
          </div>
          <div class="min-w-0 space-y-2">
            <label class="block text-label-md">{{ lockForm.set ? 'Password baru' : 'Password' }}
              <input v-model="lockForm.password" type="password" required minlength="8" maxlength="72" autocomplete="new-password" aria-describedby="site-lock-hint" class="mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary">
            </label>
            <label class="block text-label-md">Ulangi password
              <input v-model="lockForm.password_confirmation" type="password" required minlength="8" maxlength="72" autocomplete="new-password" class="mt-1 block w-full rounded-2xl border border-secondary bg-surface px-3 py-2 text-body-md font-normal focus:outline-2 focus:outline-primary">
            </label>
            <button :disabled="lockForm.busy" :class="`inline-flex min-h-11 items-center gap-1.5 rounded-full bg-accent px-4 text-label-md hover:bg-accent-hover disabled:bg-secondary-tint-12 disabled:text-secondary ${press}`">
              <AdminIcon name="check" :size="16" />{{ lockForm.busy ? 'Menyimpan...' : 'Simpan password' }}
            </button>
            <p v-if="lockForm.error" role="alert" class="flex items-center gap-1 text-body-sm text-error"><AdminIcon name="alert" :size="14" />{{ lockForm.error }}</p>
            <p v-else-if="lockForm.success" role="status" class="flex items-center gap-1 text-body-sm text-success"><AdminIcon name="check" :size="14" />Password tersimpan.</p>
          </div>
        </form>
      </details>
    </div>
  </div>
</template>
