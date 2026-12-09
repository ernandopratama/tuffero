<script setup>
// Maskot di atas kartu login dan lupa kata sandi.
// Login: frame 3D di public/images/mascot/login/ (kanvas 770 x 515, tepi atas kartu di y = 450), sumber dan skrip
// pembuatnya di docs/mascot/login/. Maskot digambar DI ATAS kartu (z-20, kartu `relative z-10`): tangan yang
// memegang tepi kartu menggantung ke dalam kartu. Saat naik dari balik kartu, bagian di bawah tepi dipotong (clip).
// Gerak:
// - Muncul: naik dari balik kartu (muncul-1), lalu klip muncul-1 -> idle.
// - Idle: berkedip (lapisan mata), napas pelan, partikel.
// - Username: HANYA pupil yang turun melihat form (dipotong bentuk putih mata), ikut panjang teks yang diketik.
// - Password: klip idle -> tutup-4 (menutup mata), tutup-3 saat password ditampilkan (mengintip), mundur saat keluar.
// - Berhasil: klip idle -> muncul-2 (dua tangan terangkat) + lompat + kilau.
// - Galat login: klip idle -> lirik-4 (bingung, tangan di dagu) + goyang kecil; mundur saat pengguna mengetik lagi.
// Gerak antar-pose = frame klip video AI (Gemini Omni, frame awal dan akhir = gambar pose), latar hijau dipotong,
// diambil merata menurut besar perubahan: v-<a>_<b>-1..n.webp (docs/mascot/login/klip/). Klip selalu dibuat dari
// pose ke idle (model hanya tepat di frame akhir), arah sebaliknya diputar mundur.
// Lupa kata sandi (pose forgot) tetap satu gambar: tuffero-forgot-password.webp (583 x 640, tepi kartu y = 420).
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CLIPS from './loginMascotClips.json';

const props = defineProps({
    // idle | username | password | success | error
    state: { type: String, default: 'idle' },
    // login | forgot
    pose: { type: String, default: 'login' },
    // Password sedang ditampilkan: maskot mengintip dari sela jari.
    peek: { type: Boolean, default: false },
    // 0..1, arah lirikan pupil mengikuti panjang username yang diketik.
    gaze: { type: Number, default: 0 },
    // Lebih kecil saat kartu melebar (langkah pasang MFA di desktop).
    compact: { type: Boolean, default: false },
});

const DIR = '/images/mascot/login/';
const range = (n) => Array.from({ length: n }, (_, i) => i + 1);
const KEYS = ['muncul-1', 'muncul-2', 'tutup-3', 'tutup-4', 'lirik-4'];
// Frame satu klip dari a ke b, termasuk kedua pose ujungnya.
const clip = (pair) => { const [a, b] = pair.split('_'); return [a, ...range(CLIPS[pair]).map((k) => `v-${pair}-${k}`), b]; };
const FRAMES = [...KEYS, ...Object.entries(CLIPS).flatMap(([pair, n]) => range(n).map((k) => `v-${pair}-${k}`))];
// Pose menuju idle: tutup-3 -> tutup-4 -> idle, lirik-4 -> idle, muncul-2 (berhasil) -> idle.
const PARENT = { 'tutup-3': 'tutup-4', 'tutup-4': 'idle', 'lirik-4': 'idle', 'muncul-2': 'idle' };
const isKey = (f) => f === 'idle' || KEYS.includes(f);
const STEP_MS = 46; // lama rata-rata per frame klip
const login = computed(() => props.pose === 'login');

const ready = ref(false); // gambar sudah dimuat, boleh mulai naik
const up = ref(false); // sudah naik dari balik kartu
const out = ref(false); // potongan tepi kartu dilepas, tangan boleh menggantung ke kartu
const showIdle = ref(false); // lapisan DOM idle (kedip, pupil) menggantikan kanvas saat diam di idle
const canvas = ref(null);
const reduce = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

// Pemutar: semua frame di-decode sekali (ImageBitmap) lalu digambar ke <canvas> tiap requestAnimationFrame.
// Posisi di dalam urutan frame berupa desimal; dua frame bertetangga dicampur sesuai pecahannya, jadi gerak tetap
// 60 fps dan tidak ada jeda decode saat gambar baru pertama kali tampil.
const bitmaps = new Map();
let list = ['muncul-1'];
let pos = 0;
let moving = false;
let run = 0;
let raf = 0;

// Campuran dua gambar yang benar: A x (1 - f) + B x f (premultiplied, mode "lighter").
// Cara lama (A penuh lalu B di atasnya) membuat bagian A yang tidak tertutup B hilang mendadak di tiap batas frame.
function mix(ctx, a, b, f, rect) {
    ctx.globalCompositeOperation = 'source-over';
    if (f < 0.002 || !b) { ctx.globalAlpha = 1; ctx.drawImage(a, ...rect); return; }
    if (f > 0.998) { ctx.globalAlpha = 1; ctx.drawImage(b, ...rect); return; }
    ctx.globalAlpha = 1 - f; ctx.drawImage(a, ...rect);
    ctx.globalCompositeOperation = 'lighter';
    ctx.globalAlpha = f; ctx.drawImage(b, ...rect);
    ctx.globalCompositeOperation = 'source-over';
    ctx.globalAlpha = 1;
}

function draw() {
    const c = canvas.value;
    if (!c || !bitmaps.size) return;
    const ctx = c.getContext('2d');
    const i = Math.min(Math.floor(pos), list.length - 1);
    ctx.clearRect(0, 0, c.width, c.height);
    mix(ctx, bitmaps.get(list[i]), list[i + 1] && bitmaps.get(list[i + 1]), pos - i, [0, 0, c.width, c.height]);
    showIdle.value = !moving && list[Math.round(pos)] === 'idle';
}

// Ukuran piksel kanvas mengikuti lebar tampil x devicePixelRatio (maksimal ukuran gambar asli).
function fit() {
    const c = canvas.value;
    if (!c) return;
    const w = Math.min(Math.round(c.clientWidth * (window.devicePixelRatio || 1)), 770);
    if (w && c.width !== w) { c.width = w; c.height = Math.round(w * 515 / 770); draw(); }
}

const easeInOut = (t) => -(Math.cos(Math.PI * t) - 1) / 2;
// Rute panjang (mis. password ke galat, dua klip) dibatasi 1,5 detik supaya tidak terasa lambat.
function tween(frames, ease = easeInOut, ms = Math.min((frames.length - 1) * STEP_MS, 1500)) {
    const id = run;
    list = frames; pos = 0; moving = true;
    return new Promise((resolve) => {
        const t0 = performance.now();
        const tick = () => {
            if (id !== run) return resolve(false);
            // Jam yang sama dengan t0 (timestamp rAF bisa lebih awal dari performance.now(), membuat t negatif atau melompat).
            const t = Math.min(Math.max((performance.now() - t0) / ms, 0), 1);
            pos = ease(t) * (frames.length - 1);
            if (t >= 1) moving = false;
            draw();
            if (t < 1) raf = requestAnimationFrame(tick); else resolve(true);
        };
        raf = requestAnimationFrame(tick);
    });
}

function jump(f) { run++; cancelAnimationFrame(raf); list = [f]; pos = 0; moving = false; draw(); }

// Rute pose ke pose lewat pohon PARENT (misal tutup-4 -> lirik-4 = buka mata ke idle, lalu tangan ke dagu).
const chain = (f) => { const c = [f]; while (PARENT[c.at(-1)]) c.push(PARENT[c.at(-1)]); return c; };
function framesTo(from, to) {
    if (from === to) return [from];
    if (!(from === 'idle' || from in PARENT)) return null; // muncul-1 (masuk terputus): langsung
    const upChain = chain(from); const downChain = chain(to);
    const meet = upChain.findIndex((f) => downChain.includes(f));
    const path = [...upChain.slice(1, meet + 1), ...downChain.slice(0, downChain.indexOf(upChain[meet])).reverse()];
    let out = [from]; let prev = from;
    for (const f of path) {
        const seg = CLIPS[`${prev}_${f}`] ? clip(`${prev}_${f}`) : clip(`${f}_${prev}`).reverse();
        out = [...out, ...seg.slice(1)];
        prev = f;
    }
    return out;
}

function target() {
    if (props.state === 'success') return 'muncul-2';
    if (props.state === 'password') return props.peek ? 'tutup-3' : 'tutup-4';
    if (props.state === 'error') return 'lirik-4';
    return 'idle';
}
function go() {
    if (!login.value) return;
    up.value = true; out.value = true;
    const to = target();
    if (reduce) { jump(to); return; }
    // Pupil masih melihat ke bawah (username): kembalikan dulu ke tengah di lapisan DOM, baru kanvas mengambil alih.
    if (look.value) { look.value = false; const id = run; setTimeout(() => { if (id === run) go(); }, 200); return; }
    // Gerak yang terputus: lanjut ke pose utama terdekat di urutan yang sedang diputar (tanpa loncat), lalu ke tujuan.
    let j = 0; let best = Infinity;
    list.forEach((f, k) => { if (isKey(f) && Math.abs(k - pos) < best) { best = Math.abs(k - pos); j = k; } });
    if (list[j] === 'muncul-1') j = list.length - 1; // masuk terputus: selesaikan ke idle dulu
    const lead = j >= pos ? list.slice(Math.round(pos), j + 1) : list.slice(j, Math.round(pos) + 1).reverse();
    const route = framesTo(list[j], to);
    if (!route) { jump(to); return; }
    const frames = [...lead, ...route.slice(1)];
    run++; cancelAnimationFrame(raf);
    if (frames.length > 1) tween(frames); else if (list[Math.round(pos)] !== to) jump(to);
}

const lift = ref(null);
function enter() {
    if (reduce) { go(); return; }
    // Naik dengan frame muncul-1; klip baru diputar setelah gerak naik selesai (transitionend),
    // karena di tab latar belakang transisi CSS berhenti sedangkan timer tetap jalan.
    const id = run;
    lift.value?.addEventListener('transitionend', () => {
        if (id !== run) return;
        out.value = true;
        tween(clip('muncul-1_idle'), easeInOut, 1400).then((done) => { if (done && props.state !== 'idle') go(); });
    }, { once: true });
    // Komponen sudah tergambar (posisi turun) sejak sebelum gambar dimuat, jadi langsung naik.
    up.value = true;
}

watch(() => [props.state, props.peek], () => { if (ready.value) go(); });

let resize;
onMounted(() => {
    if (!login.value) { ready.value = true; requestAnimationFrame(() => requestAnimationFrame(() => { up.value = true; })); return; }
    resize = new ResizeObserver(fit);
    resize.observe(canvas.value);
    const load = (f) => {
        const img = new Image();
        img.src = `${DIR}${f}.webp`;
        return img.decode().then(() => (window.createImageBitmap ? createImageBitmap(img) : img));
    };
    Promise.all([...FRAMES, 'idle-dasar', 'idle-sklera', 'idle-pupil'].map((f) => load(f).then((b) => bitmaps.set(f, b))))
        .then(() => {
            // Idle di kanvas = gabungan tiga lapisan idle dengan pupil di tengah, sama dengan lapisan DOM saat diam.
            const c = document.createElement('canvas'); c.width = 770; c.height = 515;
            const ctx = c.getContext('2d');
            for (const f of ['idle-dasar', 'idle-sklera', 'idle-pupil']) ctx.drawImage(bitmaps.get(f), 0, 0);
            bitmaps.set('idle', c);
            ready.value = true;
            fit(); draw();
            enter();
        })
        .catch(() => { ready.value = true; up.value = true; });
});
onBeforeUnmount(() => { run++; cancelAnimationFrame(raf); resize?.disconnect(); });

// Pupil: turun saat username aktif, geser kiri-kanan mengikuti panjang teks (persen ukuran kanvas).
// Baru turun dua frame setelah lapisan DOM tampil, supaya transisi CSS berjalan (tidak loncat dari tengah).
const look = ref(false);
watch(() => showIdle.value && props.state === 'username', (v) => {
    if (v) requestAnimationFrame(() => requestAnimationFrame(() => { look.value = showIdle.value && props.state === 'username'; }));
});
const pupil = computed(() => (look.value
    ? { transform: `translate(${(-1.1 + Math.min(Math.max(props.gaze, 0), 1) * 2.2).toFixed(2)}%, 2.6%)` }
    : {}));

// Partikel di sekitar maskot: [x %, y %, jeda s, ukuran, jenis].
const fx = [
    [-14, 30, 0, 1, 'star'], [4, 8, 1.4, 0.7, 'dot'], [24, -6, 2.6, 0.9, 'star'], [78, -4, 0.7, 0.8, 'dot'],
    [98, 14, 2, 1.1, 'star'], [114, 42, 3.1, 0.7, 'dot'], [-6, 66, 1.8, 0.8, 'dot'], [106, 70, 0.4, 0.9, 'star'],
    [50, -14, 3.6, 0.6, 'dot'], [-20, 4, 2.3, 0.7, 'star'],
];
</script>

<template>
  <div
    class="mascot"
    :class="[`is-${state}`, `pose-${pose}`, { 'is-up': up, 'is-out': out, 'is-compact': compact }]"
    aria-hidden="true"
  >
    <span class="fx">
      <i v-for="(p, n) in fx" :key="n" :class="p[4]" :style="{ '--x': `${p[0]}%`, '--y': `${p[1]}%`, '--d': `${p[2]}s`, '--s': p[3] }" />
    </span>
    <div class="clip">
      <div ref="lift" class="lift">
        <div class="pose">
          <div class="morph">
          <div class="breathe">
            <template v-if="login">
              <canvas v-show="!showIdle" ref="canvas" class="layer" width="770" height="515" />
              <div v-show="showIdle" class="layer">
                <img class="layer" :src="`${DIR}idle-dasar.webp`" alt="" width="770" height="515" draggable="false">
                <div class="layer eyes">
                  <img class="layer" :src="`${DIR}idle-sklera.webp`" alt="" width="770" height="515" draggable="false">
                  <!-- Pupil dipotong bentuk putih mata, jadi hanya bola mata yang bergeser. -->
                  <div class="layer iris" :style="{ '--mask': `url(${DIR}idle-sklera.webp)` }">
                    <img class="layer pupil" :style="pupil" :src="`${DIR}idle-pupil.webp`" alt="" width="770" height="515" draggable="false">
                  </div>
                </div>
              </div>
            </template>
            <img v-else class="layer" src="/images/mascot/pose/tuffero-forgot-password.webp" alt="" width="583" height="640" draggable="false">
          </div>
          </div>
          <span class="burst"><i v-for="n in 8" :key="n" :style="{ '--n': n }" /></span>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.mascot {
    /* Kanvas gambar: lebar, tinggi, dan tepi atas kartu (px gambar asli). */
    --cw: 770; --ch: 515; --cl: 450;
    --w: 268px;
    --ease: cubic-bezier(0.23, 1, 0.32, 1);
    --spring: cubic-bezier(0.34, 1.36, 0.64, 1);
    position: relative;
    z-index: 20;
    width: var(--w);
    /* Hanya bagian di atas tepi kartu yang memakan tempat; tangan menggantung ke dalam kartu. */
    height: calc(var(--w) * var(--cl) / var(--cw));
    margin-inline: auto;
    user-select: none;
    pointer-events: none;
    transition: width 300ms var(--ease), height 300ms var(--ease);
}
@media (min-width: 640px) { .mascot { --w: 300px; } }
@media (min-width: 1024px) { .mascot.is-compact { --w: 210px; } }
.pose-forgot { --cw: 583; --ch: 640; --cl: 420; --w: 200px; }
@media (min-width: 640px) { .pose-forgot { --w: 236px; } }

.clip, .lift, .pose, .morph, .breathe, .layer {
    position: absolute;
    inset: 0 0 auto;
    height: calc(var(--w) * var(--ch) / var(--cw));
}
.layer { display: block; width: 100%; -webkit-user-drag: none; }

/* Saat naik dari balik kartu, potong semua yang ada di bawah tepi kartu. Pose forgot selalu terpotong (badannya di belakang kartu). */
.clip { clip-path: inset(-40% -40% calc(var(--w) * (var(--ch) - var(--cl)) / var(--cw)) -40%); }
.is-out .clip { clip-path: none; }

.lift { transform: translateY(calc(var(--w) * var(--cl) / var(--cw))); }
.is-up .lift { transform: none; transition: transform 620ms var(--spring); }
.pose-forgot.is-up .lift { transition-delay: 200ms; }

.morph { transform-origin: 57% 87%; }

.pose { transform-origin: 57% 87%; transition: transform 420ms var(--spring); }
.is-success .pose { animation: hop 620ms var(--ease); }
/* Galat: goyang kecil sekali, seperti menggeleng bingung (mulai setelah tangan sampai di dagu). */
.is-error .pose { animation: puzzle 560ms var(--ease) 300ms; }
.pose-forgot .pose { transform-origin: 77% 59%; }
.pose-forgot.is-username .pose { transform: rotate(-5deg); }

.breathe { transform-origin: 57% 87%; animation: breathe 3.4s ease-in-out 1.6s infinite alternate; }

/* Kedip: kelopak menutup ke tengah mata (pusat mata di kanvas 445, 260). */
.eyes { transform-origin: 57.8% 50.5%; animation: blink 4.6s 2.4s infinite; }
.is-username .eyes { animation-duration: 3.2s; }
.iris {
    -webkit-mask: var(--mask) center / 100% 100% no-repeat;
    mask: var(--mask) center / 100% 100% no-repeat;
}
.pupil { transition: transform 380ms var(--spring); }

/* Kilau saat berhasil masuk. */
.burst { position: absolute; top: 20%; left: 57%; }
.burst i {
    position: absolute;
    width: calc(var(--w) * 0.05);
    height: calc(var(--w) * 0.05);
    background: #E8B04A;
    clip-path: polygon(50% 0, 61% 39%, 100% 50%, 61% 61%, 50% 100%, 39% 61%, 0 50%, 39% 39%);
    opacity: 0;
    rotate: calc(var(--n) * 45deg);
}
.is-success .burst i { animation: burst 700ms var(--ease) 60ms both; }

/* Partikel di sekitar maskot: bintang dan titik emas berkelip sambil melayang pelan. */
.fx { position: absolute; inset: 0; }
.fx i {
    position: absolute;
    left: var(--x);
    top: var(--y);
    width: calc(var(--w) * 0.045 * var(--s));
    height: calc(var(--w) * 0.045 * var(--s));
    background: #E8B04A;
    opacity: 0;
    animation: twinkle 4.2s ease-in-out var(--d) infinite;
}
.fx .star { clip-path: polygon(50% 0, 61% 39%, 100% 50%, 61% 61%, 50% 100%, 39% 61%, 0 50%, 39% 39%); }
.fx .dot { border-radius: 50%; background: #F2994A; scale: 0.55; }
.is-password .fx i { animation-duration: 6s; }
.is-success .fx i { animation-duration: 1.6s; }
.is-error .fx i { animation-duration: 6.5s; }

@keyframes breathe { from { transform: none; } to { transform: scale(0.992, 1.014); } }
@keyframes blink {
    0%, 93%, 100% { transform: none; }
    95.5% { transform: scaleY(0.08); }
    98% { transform: scaleY(1.04); }
}
@keyframes hop {
    0% { transform: none; }
    28% { transform: translateY(-8%) scale(0.97, 1.04); }
    58% { transform: translateY(0) scale(1.04, 0.96); }
    78% { transform: scale(0.99, 1.01); }
    100% { transform: none; }
}
@keyframes puzzle {
    0%, 100% { transform: none; }
    25% { transform: rotate(-2.5deg); }
    55% { transform: rotate(2deg); }
    80% { transform: rotate(-1deg); }
}
@keyframes burst {
    0% { opacity: 0; transform: translateY(0) scale(0.4); }
    30% { opacity: 1; }
    100% { opacity: 0; transform: translateY(calc(var(--w) * -0.24)) scale(1); }
}
@keyframes twinkle {
    0%, 100% { opacity: 0; transform: translateY(0) scale(0.5) rotate(0deg); }
    40% { opacity: 0.9; transform: translateY(calc(var(--w) * -0.03)) scale(1) rotate(45deg); }
    70% { opacity: 0.5; transform: translateY(calc(var(--w) * -0.06)) scale(0.85) rotate(70deg); }
}

/* Gerak dikurangi: tanpa naik, napas, kedip, partikel, dan lompatan; frame berganti tanpa transisi. */
@media (prefers-reduced-motion: reduce) {
    .breathe, .eyes, .is-success .pose, .is-error .pose, .is-success .burst i { animation: none; }
    .fx { display: none; }
    .lift, .is-up .lift, .pupil, .pose, .mascot { transition-duration: 1ms; }
}
</style>
