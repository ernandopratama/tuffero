// Foto yang ditekan terbuka di modal. Elemen: <img data-tf-zoom role="button" tabindex="0"> atau <a href="foto" data-tf-zoom> (tanpa JS tetap membuka tab baru).
// [data-tf-zoom-set] di induk mengelompokkan foto untuk tombol sebelumnya/berikutnya; [data-tf-zoom-list] berisi JSON [{ src, alt }] bila tidak semua foto besar ada di halaman.
const itemOf = (el) => {
    const img = el.matches('img') ? el : el.querySelector('img');
    return { src: el.href || img.src, alt: img?.alt || (el.href ? el.getAttribute('aria-label') : '') || '' };
};
const same = (a, b) => new URL(a, location.href).href === new URL(b, location.href).href;

function itemsFor(el) {
    const list = el.closest('[data-tf-zoom-list]');
    const set = el.closest('[data-tf-zoom-set]');
    const all = list ? JSON.parse(list.dataset.tfZoomList) : [...(set?.querySelectorAll('[data-tf-zoom]') ?? [el])].map(itemOf);
    return all.filter((item, i) => all.findIndex((other) => same(other.src, item.src)) === i);
}

export function initZoom(words) {
    let ui;
    let items = [];
    let index = 0;
    let opener;

    const show = (i) => {
        index = (i + items.length) % items.length;
        const { src, alt } = items[index];
        ui.error.hidden = true;
        ui.img.hidden = false;
        ui.img.src = src;
        ui.img.alt = alt || words.title;
        ui.count.textContent = words.count.replace('{n}', index + 1).replace('{total}', items.length);
    };
    const button = (className, text, label, onClick) => {
        const el = document.createElement('button');
        el.type = 'button';
        el.className = className;
        el.textContent = text;
        if (label) el.setAttribute('aria-label', label);
        el.addEventListener('click', onClick);
        return el;
    };
    const build = () => {
        const dialog = document.createElement('dialog');
        dialog.className = 'tf-zoom';
        dialog.setAttribute('aria-label', words.title);
        const img = document.createElement('img');
        const error = document.createElement('p');
        error.setAttribute('role', 'alert');
        error.textContent = words.failed;
        img.addEventListener('error', () => { img.hidden = true; error.hidden = false; });
        const nav = document.createElement('div');
        nav.className = 'tf-zoom-nav';
        const count = document.createElement('span');
        count.setAttribute('aria-live', 'polite');
        nav.append(button('', '‹', words.prev, () => show(index - 1)), count, button('', '›', words.next, () => show(index + 1)));
        const bar = document.createElement('div');
        bar.className = 'tf-zoom-bar';
        const close = button('tf-zoom-close', words.close, '', () => dialog.close());
        bar.append(nav, close);
        dialog.append(img, error, bar);
        // Klik dan tombol di dalam modal tidak boleh dihitung sebagai klik di luar atau Esc oleh menu dan jendela chat di bawahnya.
        dialog.addEventListener('click', (event) => { event.stopPropagation(); if (event.target === dialog) dialog.close(); });
        dialog.addEventListener('keydown', (event) => {
            event.stopPropagation();
            if (items.length > 1 && event.key === 'ArrowLeft') show(index - 1);
            if (items.length > 1 && event.key === 'ArrowRight') show(index + 1);
        });
        // Safari tidak memfokuskan elemen yang diklik, jadi fokus dikembalikan sendiri.
        dialog.addEventListener('close', () => { if (!dialog.open) opener?.focus({ preventScroll: true }); });
        document.body.append(dialog);
        ui = { dialog, img, error, nav, count, close };
    };
    const open = (el) => {
        if (!ui) build();
        opener = el;
        items = itemsFor(el);
        ui.nav.hidden = items.length < 2;
        const current = itemOf(el).src;
        show(Math.max(0, items.findIndex((item) => same(item.src, current))));
        ui.dialog.showModal();
        ui.close.focus();
    };

    document.addEventListener('click', (event) => {
        const el = event.target.closest?.('[data-tf-zoom]');
        if (!el || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        open(el);
    });
    document.addEventListener('keydown', (event) => {
        if (!['Enter', ' '].includes(event.key) || !event.target.matches?.('img[data-tf-zoom]')) return;
        event.preventDefault();
        open(event.target);
    });
}
