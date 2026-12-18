import { reducedMotion } from './site';

// Latar hero: dua video lokal diputar bergantian tanpa suara dan diulang terus.
// Tidak dimuat bila pengguna mematikan animasi, memakai Save-Data, atau koneksi lambat; foto tetap tampil sebagai latar.
// Video hanya terlihat saat benar-benar berputar (kelas is-live). Video berikutnya diputar sebelum yang aktif habis,
// lalu keduanya bersilang pudar.
const PREROLL = 0.6; // detik sebelum akhir video saat video berikutnya mulai diputar
const initHero = async () => {
    const box = document.querySelector('.tf-hero-box');
    if (!box) return;
    const clips = [...box.querySelectorAll('.tf-hero-clip')];
    let index = 0;
    let pending = null;
    let visible = true;

    // Tombol TikTok bergetar terus (filter SVG): jeda saat hero di luar layar.
    if ('IntersectionObserver' in window) {
        new IntersectionObserver(([entry]) => box.classList.toggle('is-away', !entry.isIntersecting)).observe(box);
    }
    const conn = navigator.connection;
    // Video latar tidak dimuat bila hemat data atau koneksi lambat (2G/3G); foto tetap tampil.
    if (reducedMotion() || (conn && (conn.saveData || /(^|-)(2g|3g)$/.test(conn.effectiveType || ''))) || !clips.length) return;
    // Video baru dimuat setelah preloader logo selesai dan aset halaman lain selesai, supaya tidak berebut jaringan.
    await (window.tufferoLoaded || Promise.resolve());
    if (document.readyState !== 'complete') await new Promise((resolve) => addEventListener('load', resolve, { once: true }));

    const play = (clip) => clip.play().catch(() => { /* autoplay ditolak: foto tetap tampil */ });
    const switchTo = (next) => {
        if (pending !== null || next === index) return;
        pending = next;
        clips[next].currentTime = 0;
        play(clips[next]);
    };
    clips.forEach((clip, i) => {
        clip.src = clip.dataset.src;
        clip.preload = i === 0 ? 'auto' : 'metadata';
        clip.addEventListener('playing', () => {
            clip.classList.add('is-live');
            if (pending !== i) return;
            // Video berikutnya sudah berputar: baru sekarang ditukar; yang lama dijeda setelah pudar selesai.
            const prev = index;
            pending = null;
            index = i;
            clips.forEach((c, k) => c.classList.toggle('is-on', k === i));
            setTimeout(() => { if (index !== prev) { clips[prev].pause(); clips[prev].classList.remove('is-live'); } }, 600);
        });
        clip.addEventListener('timeupdate', () => {
            if (i !== index || !visible || !clip.duration) return;
            if (clip.duration - clip.currentTime < PREROLL) switchTo((i + 1) % clips.length);
        });
        // Cadangan: bila pergantian belum terjadi saat video habis, langsung putar berikutnya (satu video: diulang).
        clip.addEventListener('ended', () => {
            if (i !== index) return;
            if (clips.length === 1) { clip.currentTime = 0; play(clip); return; }
            pending = null;
            switchTo((i + 1) % clips.length);
        });
    });
    play(clips[0]);

    // Hemat baterai dan data: jeda saat hero keluar dari layar.
    new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        if (visible) return play(clips[index]);
        pending = null;
        clips.forEach((clip) => clip.pause());
    }).observe(box);
};

const initServices = () => {
    const cards = [...document.querySelectorAll('.tf-service')];
    cards.forEach((card) => card.addEventListener('mouseenter', () => cards.forEach((c) => c.classList.toggle('is-active', c === card))));
};

export const initHome = () => {
    if (!document.querySelector('.tf-hero-box')) return;
    initServices();
    initHero();
};
