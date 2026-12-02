// Teks bebas dari AI (pertanyaan laptop editor, riset, draf) ditata jadi paragraf dan daftar supaya mudah dibaca.
// Hanya membaca pola polos (baris "1. …", "1) …", "- …", "Label: …", dan "1) … 2) …" dalam satu baris); tanpa markdown/HTML.

const NUM = /^(\d{1,2})[.)]\s+(.*)$/;
const BULLET = /^[-•*]\s+(.*)$/;
const LABEL = /^([^:?\n]{2,40}):\s+(.+)$/s;
// Penutup pertanyaan pekerja ("Jawab nomor per nomor …", "Jawab: A / B") selalu jadi paragraf tersendiri.
const ANSWER = /^Jawab\b/;

// Satu baris berisi "… 1) a 2) b Jawab …" dipecah jadi baris bernomor; minimal 2 butir berurutan dari 1.
function expandInline(line) {
    const marks = [];
    for (const m of line.matchAll(/(?:^|\s)(\d{1,2})[).]\s/g)) {
        if (Number(m[1]) === marks.length + 1) marks.push({ start: m.index, end: m.index + m[0].length });
    }
    if (marks.length < 2) return [line];
    const items = marks.map((m, i) => `${i + 1}) ${line.slice(m.end, marks[i + 1]?.start ?? line.length).trim()}`);
    const last = items[items.length - 1].match(/^(.*?[.?!])\s+(Jawab\b.*)$/s);
    if (last) items[items.length - 1] = last[1];
    return [line.slice(0, marks[0].start).trim(), ...items, ...(last ? ['', last[2]] : [])];
}

function labelled(text) {
    const m = text.match(LABEL);
    return m ? { label: m[1].trim(), text: m[2].trim() } : { label: null, text };
}

/** Blok: { type: 'p', label, text, answer } | { type: 'ol'|'ul', items: [{ n, label, text, sub: [{ label, text }] }] }. */
export function tidyText(text) {
    const blocks = [];
    let list = null;
    const lines = String(text ?? '').split('\n').flatMap((line) => expandInline(line.trim()));
    for (const t of lines) {
        if (!t) { list = null; continue; }
        const n = t.match(NUM);
        const b = !n && t.match(BULLET);
        if (n || b) {
            const type = n ? 'ol' : 'ul';
            if (!list || list.type !== type) { list = { type, items: [] }; blocks.push(list); }
            list.items.push({ n: n ? Number(n[1]) : null, ...labelled(n ? n[2] : b[1]), sub: [] });
        } else if (list?.type === 'ol' && !ANSWER.test(t)) {
            // Baris lanjutan ("Hook: …", "Format: …") milik butir bernomor di atasnya sampai baris kosong.
            list.items[list.items.length - 1].sub.push(labelled(t));
        } else {
            list = null;
            blocks.push({ type: 'p', answer: ANSWER.test(t), ...labelled(t) });
        }
    }
    return blocks;
}

/** Potongan teks dengan tautan http(s) dipisah; tanda baca penutup tidak ikut ke URL. */
export function linkParts(text) {
    return String(text ?? '').split(/(https?:\/\/[^\s<>"]+)/).filter(Boolean).flatMap((part) => {
        if (!/^https?:\/\//.test(part)) return [{ text: part }];
        const url = part.replace(/[.,;:!?)\]]+$/, '');
        return [{ url, text: url }, ...(url.length < part.length ? [{ text: part.slice(url.length) }] : [])];
    });
}
