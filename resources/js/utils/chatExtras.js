// Pelengkap kolom pesan chat (D-283), dipakai toko dan dashboard.
export const EMOJIS = ['😊', '😄', '😂', '😉', '😍', '🥰', '😅', '🤔', '😢', '😭', '😮', '😋', '👍', '👌', '🙏', '👏', '🙌', '👋', '❤️', '🎉', '🎁', '🍰', '🍪', '✅'];

/** Sisipkan emoji di posisi kursor; kembalikan teks baru (tidak melewati batas 1000 karakter). */
export function insertEmoji(field, text, emoji) {
    const at = field?.selectionStart ?? text.length;
    const next = text.slice(0, at) + emoji + text.slice(field?.selectionEnd ?? at);
    if (next.length > 1000) return text;
    requestAnimationFrame(() => field?.setSelectionRange(at + emoji.length, at + emoji.length));
    return next;
}

/** Perkecil foto di browser (maksimal 1600 px, JPEG) supaya unggahan dari HP kecil. Server tetap memeriksa dan menyimpannya sebagai WebP. */
export async function shrinkPhoto(file) {
    const image = await createImageBitmap(file);
    const scale = Math.min(1, 1600 / Math.max(image.width, image.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(image.width * scale));
    canvas.height = Math.max(1, Math.round(image.height * scale));
    const context = canvas.getContext('2d');
    context.fillStyle = '#FFFFFF'; // PNG transparan tidak menjadi hitam
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    image.close();
    const blob = await new Promise((resolve, reject) => canvas.toBlob((out) => (out ? resolve(out) : reject(new Error('foto'))), 'image/jpeg', 0.85));
    return new File([blob], 'foto.jpg', { type: 'image/jpeg' });
}
