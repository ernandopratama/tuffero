// Nada notifikasi lonceng admin lewat Web Audio. Empat jenis (disetujui 7 Des 2026; order 23 Des 2026):
// - default: berkas public/sounds/notif-default.mp3 untuk semua notifikasi lain;
// - order: public/sounds/notif-order.mp3 (berkas pemilik) khusus pesanan masuk yang sudah dibayar;
// - studio: public/sounds/notif-studio.mp3 khusus hasil dan pemberitahuan Studio Video;
// - alert: public/sounds/notif-alert.mp3 (20 detik pertama dari berkas pemilik, akhir dipudarkan 1 detik; 7 Des 2026) untuk perangkat baru (sekali) dan
//   sistem bermasalah (diulang sampai dibaca, D-258), tidak bisa diganti staf. Dua nada turun buatan hanya cadangan bila berkas gagal dimuat.
// Volume 0-100 diatur staf dari lonceng. Browser menolak suara sebelum pengguna berinteraksi, jadi konteks audio
// disiapkan pada interaksi pengguna; lonceng menahan nada terakhir sampai audio diizinkan.
const FILES = { default: '/sounds/notif-default.mp3', order: '/sounds/notif-order.mp3', studio: '/sounds/notif-studio.mp3', alert: '/sounds/notif-alert.mp3' };

let context;
const buffers = {};
let loading;

function loadBuffers() {
    loading ??= Promise.all(Object.entries(FILES).map(async ([kind, url]) => {
        try {
            const response = await fetch(url);
            if (!response.ok) return;
            buffers[kind] = await context.decodeAudioData(await response.arrayBuffer());
        } catch {
            // Gagal memuat: jenis ini memakai nada cadangan buatan.
        }
    }));
    return loading;
}

/** Siapkan audio; janji selesai setelah konteks berjalan dan berkas nada termuat (untuk tombol contoh). */
export async function primeAudio() {
    try {
        context ??= new (window.AudioContext || window.webkitAudioContext)();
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

function playBuffer(buffer, volume, output = context.destination) {
    const source = context.createBufferSource();
    const gain = context.createGain();
    source.buffer = buffer;
    gain.gain.value = 0.5 * level(volume);
    source.connect(gain).connect(output);
    source.start();
}

/** Nada peringatan diputar penuh satu kali. Mengembalikan fungsi penghenti, atau null bila tidak berbunyi. */
export function playAlarm(volume = 60) {
    if (!context || context.state !== 'running' || volume <= 0) return null;
    const master = context.createGain();
    master.connect(context.destination);
    if (buffers.alert) playBuffer(buffers.alert, volume, master);
    else tones(ALERT, volume, master);
    return () => master.disconnect();
}

/** @param {'default'|'order'|'studio'|'alert'} kind @returns {boolean} berbunyi atau tidak */
export function playChime(volume = 60, kind = 'default') {
    if (!context || context.state !== 'running' || volume <= 0) return false;

    if (kind === 'alert' && !buffers.alert) {
        tones(ALERT, volume);
        return true;
    }

    const buffer = buffers[kind] || buffers.default;
    if (!buffer) {
        // Berkas belum termuat (atau gagal): dua nada naik seperti nada lama.
        tones([[880, 0, 0.35, 'sine'], [1318.5, 0.11, 0.35, 'sine']], volume);
        return true;
    }
    playBuffer(buffer, volume);
    return true;
}

/** Jenis nada untuk satu notifikasi lonceng, dari `kind` dan `event` yang dikirim server. */
export function chimeKindOf(item) {
    if (!item) return 'default';
    if (item.kind === 'security' || item.kind === 'system') return 'alert';
    if (item.event === 'order_paid') return 'order';
    if (item.kind === 'studio' || String(item.event || '').startsWith('studio_video')) return 'studio';
    return 'default';
}
