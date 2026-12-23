// Nada notifikasi lonceng admin lewat Web Audio, satu berkas per kelompok notifikasi (D-265, D-268; berkas dari pemilik):
// - default: refund, retur, konten Tuffero (draf dan video draf), dan jenis yang belum punya nada sendiri;
// - order: pesanan masuk yang sudah dibayar; order_update: kejadian pesanan lainnya;
// - cancellation: pembatalan; stock: stok; akc: Alur Kisah Cerita;
// - team: persetujuan, role, audit, permintaan data, blokir pelanggan, voucher, dan sebutan (@);
// - studio: public/sounds/notif-studio.mp3 khusus hasil dan pemberitahuan Studio Video;
// - alert: public/sounds/notif-alert.mp3 (20 detik pertama dari berkas pemilik, akhir dipudarkan 1 detik; 7 Des 2026) untuk perangkat baru (sekali) dan
//   sistem bermasalah (diulang sampai dibaca, D-258), tidak bisa diganti staf. Dua nada turun buatan hanya cadangan bila berkas gagal dimuat.
// Volume 0-100 diatur staf dari lonceng. Browser menolak suara sebelum pengguna berinteraksi, jadi konteks audio
// disiapkan pada interaksi pengguna; lonceng menahan nada terakhir sampai audio diizinkan.
const FILES = {
    default: '/sounds/notif-default.mp3',
    order: '/sounds/notif-order.mp3',
    order_update: '/sounds/notif-order-update.mp3',
    cancellation: '/sounds/notif-cancellation.mp3',
    stock: '/sounds/notif-stock.mp3',
    akc: '/sounds/notif-akc.mp3',
    team: '/sounds/notif-team.mp3',
    studio: '/sounds/notif-studio.mp3',
    alert: '/sounds/notif-alert.mp3',
};

let context;
const buffers = {};
let loading;

function loadBuffers() {
    loading ??= Promise.all(Object.entries(FILES).filter(([kind]) => !buffers[kind]).map(async ([kind, url]) => {
        try {
            const response = await fetch(url);
            if (!response.ok) return;
            buffers[kind] = await context.decodeAudioData(await response.arrayBuffer());
        } catch {
            // Gagal memuat: jenis ini memakai nada cadangan, dan berkasnya dicoba lagi pada pemanggilan berikutnya.
        }
    })).then(() => { if (Object.keys(FILES).some((kind) => !buffers[kind])) loading = null; });
    return loading;
}

/** Siapkan audio; janji selesai setelah konteks berjalan dan berkas nada termuat (untuk tombol contoh). */
export async function primeAudio() {
    try {
        context ??= new (window.AudioContext || window.webkitAudioContext)();
        // Setelah komputer tidur atau perangkat suara berganti, konteks bisa mengaku "running" padahal jamnya berhenti: buat ulang.
        if (context.state === 'running') {
            const before = context.currentTime;
            await new Promise((resolve) => { setTimeout(resolve, 200); });
            if (context.state === 'running' && context.currentTime === before) {
                context.close().catch(() => {});
                context = new (window.AudioContext || window.webkitAudioContext)();
            }
        }
        const resumed = context.state !== 'running' ? context.resume() : null;
        await Promise.all([resumed, loadBuffers()]);
    } catch {
        context = null;
    }
}

// Kurva pangkat supaya geseran terasa rata di telinga. Volume 60 kira-kira setara nada lama.
const level = (volume) => (Math.min(volume, 100) / 100) ** 1.5;

function tones(notes, volume, output = context.destination, start = 0) {
    const peak = 0.22 * level(volume);
    const now = context.currentTime + start;
    notes.forEach(([frequency, delay, length, type]) => {
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.type = type;
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(0.0001, now + delay);
        gain.gain.linearRampToValueAtTime(peak, now + delay + 0.012);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + delay + length);
        oscillator.connect(gain).connect(output);
        oscillator.start(now + delay);
        oscillator.stop(now + delay + length + 0.05);
    });
}

const ALERT = [[987.77, 0, 0.22, 'triangle'], [659.25, 0.16, 0.35, 'triangle']];

function playBuffer(buffer, volume, output = context.destination, start = 0) {
    const source = context.createBufferSource();
    const gain = context.createGain();
    source.buffer = buffer;
    gain.gain.value = 0.5 * level(volume);
    source.connect(gain).connect(output);
    source.start(context.currentTime + start);
}

/** Nada peringatan diputar penuh satu kali. Mengembalikan fungsi penghenti, atau null bila tidak berbunyi. */
export function playAlarm(volume = 60, start = 0) {
    if (!context || context.state !== 'running' || volume <= 0) return null;
    const master = context.createGain();
    master.connect(context.destination);
    if (buffers.alert) playBuffer(buffers.alert, volume, master, start);
    else tones(ALERT, volume, master, start);
    return () => master.disconnect();
}

/** @param {keyof typeof FILES} kind @returns {number} lama nada dalam detik; 0 bila tidak berbunyi */
export function playChime(volume = 60, kind = 'default', start = 0) {
    if (!audioReady() || volume <= 0) return 0;

    const buffer = buffers[kind] || buffers.default;
    if (!buffer) {
        // Berkas belum termuat (atau gagal): dua nada naik seperti nada lama.
        tones([[880, 0, 0.35, 'sine'], [1318.5, 0.11, 0.35, 'sine']], volume, context.destination, start);
        return 0.5;
    }
    playBuffer(buffer, volume, context.destination, start);
    return buffer.duration;
}

/** Browser sudah mengizinkan suara di tab ini. */
export const audioReady = () => context?.state === 'running';

const KIND_TONES = {
    order: 'order_update', cancellation: 'cancellation', stock: 'stock', studio: 'studio',
    akc: 'akc', akc_research: 'akc',
    approval: 'team', access: 'team', audit: 'team', privacy: 'team', customer_block: 'team', voucher: 'team',
};

/** Jenis nada untuk satu notifikasi lonceng, dari `kind` dan `event` yang dikirim server. */
export function chimeKindOf(item) {
    if (!item) return 'default';
    if (item.kind === 'security' || item.kind === 'system') return 'alert';
    if (item.event === 'order_paid') return 'order';
    if (item.event === 'mention') return 'team';
    return KIND_TONES[item.kind] || 'default';
}

// Selisih yang ditoleransi: notifikasi dari transaksi yang lama bisa muncul setelah notifikasi yang waktunya lebih baru.
const LATE_MS = 2 * 60 * 1000;

/** Notifikasi belum dibaca yang belum pernah dibunyikan di perangkat ini. `heard` = { at, ids } dari yang terakhir dibunyikan. */
export function unheard(items, heard) {
    const since = heard.at ? Date.parse(heard.at) - LATE_MS : 0;
    return items.filter((item) => !heard.ids.includes(item.id) && Date.parse(item.created_at) >= since);
}
