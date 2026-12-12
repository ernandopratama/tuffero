// Template Backeri bergantung pada jQuery global dan plugin berurutan; dimuat setelah Vue me-render DOM.
const SCRIPTS = [
    'jquery-3.7.1.min.js', 'bootstrap.min.js', 'validator.min.js',
    'swiper-bundle.min.js', 'jquery.waypoints.min.js', 'jquery.counterup.min.js',
    'jquery.magnific-popup.min.js', 'parallaxie.js', 'gsap.min.js',
    'magiccursor.js', 'SplitText.js', 'ScrollTrigger.min.js',
    'wow.min.js', 'function.js',
];

let loaded = false;

const load = (src) => new Promise((resolve, reject) => {
    const el = document.createElement('script');
    // ?v= dari waktu ubah berkas (window.tufferoAssetV, diisi layout toko) supaya browser mengambil ulang saat berkas berubah.
    const version = window.tufferoAssetV?.[src];
    el.src = `/js/${src}${version ? `?v=${version}` : ''}`;
    el.async = false;
    el.onload = resolve;
    el.onerror = () => reject(new Error(`Gagal memuat ${src}`));
    document.body.appendChild(el);
});

export async function loadLegacyScripts() {
    if (loaded) return;
    loaded = true;
    // function.js (animasi halaman) dijalankan terakhir, setelah preloader logo selesai, supaya animasi hero terlihat.
    const last = SCRIPTS[SCRIPTS.length - 1];
    // CSS templat yang ditunda di layout (media="print") diaktifkan; function.js menunggu sampai selesai dimuat.
    const deferredCss = [...document.querySelectorAll('link[data-tf-defer]')].map((link) => new Promise((resolve) => {
        if (link.sheet) resolve(); else { link.addEventListener('load', resolve, { once: true }); link.addEventListener('error', resolve, { once: true }); }
        link.media = 'all';
    }));
    // Diunduh bersamaan; async=false menjaga urutan eksekusi sesuai urutan penyisipan.
    await Promise.all(SCRIPTS.slice(0, -1).map(load));
    window.dispatchEvent(new Event('tuffero:app-ready'));
    await (window.tufferoLoaded || Promise.resolve());
    // Jeda singkat: pudar keluar loader mulai dulu, baru function.js (SplitText, ScrollTrigger, Swiper) berjalan.
    // setTimeout, bukan requestAnimationFrame, supaya tab latar belakang tidak menahan halaman.
    await new Promise((resolve) => setTimeout(resolve, 120));
    await Promise.all(deferredCss);
    await load(last);
}
