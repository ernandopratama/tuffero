import { shallowRef } from 'vue';

// Satu penampil foto dan video untuk seluruh area admin (components/MediaViewer.vue, dipasang di AdminLayout).
export const mediaRequest = shallowRef(null);

// files: [{ url, label, video?, link?, hint? }]. link: tawarkan buka di tab baru bila gagal tampil; hint: saran lain bila gagal tampil.
export const openMedia = (files, index = 0, opener = null) => { mediaRequest.value = { files, index, opener }; };

// Berkas Studio: foto dan video dibuka di penampil; PDF, teks, dan suara tetap di tab baru.
export const openAsset = (asset, event) => {
    if (!['image', 'video'].includes(asset.kind)) return;
    event.preventDefault();
    openMedia([{ url: asset.url, label: asset.name, video: asset.kind === 'video', link: true }], 0, event.currentTarget);
};

const setLabel = (el) => el.setAttribute('aria-label', el.alt ? `Perbesar ${el.alt}` : 'Perbesar gambar');

// v-zoom pada <img>: gambar menjadi tombol yang membuka penampil, tanpa mengubah tata letak.
// Nilai opsional { files, index } memberi tombol sebelumnya/berikutnya.
export const vZoom = {
    mounted(el, binding) {
        el.zoomValue = binding.value;
        el.setAttribute('role', 'button');
        el.setAttribute('aria-haspopup', 'dialog');
        el.tabIndex = 0;
        el.classList.add('media-zoom');
        setLabel(el);
        const open = (event) => {
            event.preventDefault();
            event.stopPropagation();
            const { files, index } = el.zoomValue ?? {};
            openMedia(files ?? [{ url: el.src, label: el.alt || 'Gambar' }], index ?? 0, el);
        };
        el.addEventListener('click', open);
        el.addEventListener('keydown', (event) => { if (['Enter', ' '].includes(event.key)) open(event); });
    },
    updated(el, binding) {
        el.zoomValue = binding.value;
        // Vue menulis ulang class saat nilainya berubah.
        el.classList.add('media-zoom');
        setLabel(el);
    },
};
