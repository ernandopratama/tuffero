// Salin teks: Clipboard API, lalu execCommand (WebView lama atau izin ditolak), lalu teks di `source` dipilih supaya bisa disalin manual.
// Mengembalikan true hanya bila teks benar-benar tersalin.
export const copyText = async (text, source = null) => {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch { /* lanjut ke cadangan */ }

    const back = document.activeElement;
    const area = Object.assign(document.createElement('textarea'), { value: text, readOnly: true, className: 'tf-sr' });
    // Di luar <dialog> modal yang terbuka elemen tidak bisa difokus, jadi kotaknya ditaruh di dalam dialog itu.
    (document.querySelector('dialog[open]') || document.body).append(area);
    area.select();
    let done = false;
    try { done = document.execCommand('copy'); } catch { /* tidak didukung */ }
    area.remove();
    back?.focus?.({ preventScroll: true });
    if (done) return true;

    if (source instanceof HTMLInputElement) source.select();
    else if (source) window.getSelection().selectAllChildren(source);
    return false;
};
