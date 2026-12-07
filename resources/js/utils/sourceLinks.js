// Sumber draf konten disimpan sebagai teks bebas ("Judul - https://..." atau tautan saja, satu per baris).
// Hanya tautan http(s) yang dijadikan tautan; baris lain tampil sebagai teks biasa.
export function sourceLinks(text) {
    return (text || '').split('\n').map((line) => line.trim()).filter(Boolean).map((line) => {
        const url = line.match(/https?:\/\/[^\s)]+/)?.[0] ?? null;
        const label = url ? line.replace(url, '').replace(/[\s\-–:()]+$/, '').trim() : line;
        let host = '';
        try { host = url ? new URL(url).hostname.replace(/^www\./, '') : ''; } catch { host = ''; }
        return { url, label: label || host || line, host };
    });
}

// Hasil riset (misalnya dari Hermes) ditata: paragraf dipisah baris kosong, butir bernomor ("1. ...") menjadi kartu, dan tautan
// menjadi lencana domain yang bisa diklik. Hanya tautan http(s) yang dijadikan tautan; semua teks tetap ditampilkan sebagai teks.
const URL_RE = /(https?:\/\/[^\s<>"]+)/g;
export function linkify(text) {
    return text.split(URL_RE).filter(Boolean).flatMap((part) => {
        if (!/^https?:\/\//.test(part)) return [{ text: part.replace(/\*+/g, '') }];
        const url = part.replace(/[)\].,;:*]+$/, '');
        let host = url;
        try {
            host = new URL(url).hostname.replace(/^www\./, '');
        } catch {
            // URL tidak valid: ditampilkan utuh.
        }
        const tail = part.slice(url.length).replace(/\*+/g, '');
        return tail ? [{ url, host }, { text: tail }] : [{ url, host }];
    });
}
export function researchBlocks(body) {
    // Butir bernomor yang ditulis berurutan tanpa baris kosong (gaya Hermes) juga dipisah menjadi butir sendiri.
    return (body || '').split(/\n{2,}|\n(?=\d+[.)]\s)/).map((chunk) => chunk.trim()).filter(Boolean).map((chunk) => {
        const item = chunk.match(/^(\d+)[.)]\s+([\s\S]*)$/);
        return { number: item ? item[1] : null, parts: linkify(item ? item[2] : chunk) };
    });
}

// Riset tren terstruktur untuk modal baca (D-202). Teks Hermes dan manual ditata menjadi blok:
// - finding: butir bernomor. Kalimat pertama menjadi judul; baris "Pelajaran:" dipisah; "Periode:" dan "Bukti:" menjadi lencana;
//   tautan diangkat menjadi lencana sumber sehingga teksnya tidak dipenuhi alamat.
// - list: butir "- ...". text: paragraf; baris pendek tanpa tanda baca akhir menjadi judul bagian.
// Semua isi tetap teks biasa (tidak ada HTML), jadi aman ditampilkan dengan {{ }}.
const URL_ANY = /https?:\/\/[^\s<>"]+/g;
const TAKEAWAY = /^(pelajaran|insight|implikasi|ide konten|catatan)\s*:\s*(.+)$/i;
const host = (url) => {
    try {
        return new URL(url).hostname.replace(/^www\./, '');
    } catch {
        return url;
    }
};
const trimUrl = (url) => url.replace(/[)\].,;:*]+$/, '');
const isHeading = (line) => line.length <= 70 && !/[.!?:;,]$/.test(line);

// Tautan dicabut dari teks (beserta label "Sumber:" dan kurung kosong yang tertinggal), lalu spasi dan titik dirapikan.
function strip(text) {
    const links = [];
    const out = text.replace(/(?:Sumber\s*:\s*)?\(?\s*(https?:\/\/[^\s<>"]+)/gi, (match, url) => {
        const clean = trimUrl(url);
        links.push({ url: clean, host: host(clean) });
        // Tanda baca yang menempel di belakang tautan ("...). Itu") dikembalikan, kurung penutupnya dibuang.
        return ` ${url.slice(clean.length).replace(/[)\]*]/g, '')}`;
    });
    const tidy = out.replace(/\(\s*\)/g, '').replace(/\s+([.,;:)])/g, '$1').replace(/([.,;])\1+/g, '$1').replace(/^\s*[.,;)]\s*/, '').replace(/\s{2,}/g, ' ').trim();
    // "Label: isi" di awal teks menjadi label tebal (mis. "Pola umum:", "Natal:").
    const labelled = tidy.match(/^([^:.|\n]{2,28}):\s+([\s\S]+)$/);
    return labelled ? { links, label: labelled[1], text: labelled[2] } : { links, label: null, text: tidy };
}

function finding(number, lines) {
    const sources = [];
    const takeaways = [];
    const rest = [];
    lines.forEach((line, index) => {
        const takeaway = index > 0 && line.match(TAKEAWAY);
        if (takeaway) {
            const { label, text: body, links } = strip(takeaway[2]);
            const text = label ? `${label}: ${body}` : body;
            sources.push(...links);
            takeaways.push({ label: takeaway[1][0].toUpperCase() + takeaway[1].slice(1).toLowerCase(), text });
            return;
        }
        const { label, text: body, links } = strip(line);
        const text = label ? `${label}: ${body}` : body;
        // Baris sumber ("Instagram (https://...)"): sisa teksnya hanya label pendek.
        if (index > 0 && links.length === 1 && text.length <= 40 && !/[.!?]$/.test(text)) {
            sources.push({ ...links[0], label: text || links[0].host });
            return;
        }
        sources.push(...links);
        rest.push(text);
    });
    let text = rest.join(' ');
    const meta = [];
    text = text.replace(/\b(Periode|Bukti)\s*:\s*([^.]+?(?:\([^)]*\))?)(?:\.\s*|$)/gi, (_, key, value) => {
        meta.push({ key: key[0].toUpperCase() + key.slice(1).toLowerCase(), value: value.trim() });
        return '';
    }).trim();
    const head = text.match(/^(.{3,140}?[.!?])\s+(?=[A-Z0-9"“'(])/);
    return {
        kind: 'finding',
        number,
        title: head ? head[1] : text,
        text: head ? text.slice(head[0].length).trim() : '',
        meta,
        takeaways,
        sources: sources.filter((source, i) => sources.findIndex((s) => s.url === source.url) === i),
    };
}

export function trendReport(body) {
    const blocks = [];
    let current = null;
    const flush = () => {
        if (current) blocks.push(current);
        current = null;
    };
    for (const raw of (body || '').replace(/\r/g, '').split('\n')) {
        const line = raw.replace(/\*+/g, '').trim();
        if (!line) {
            flush();
            continue;
        }
        const numbered = line.match(/^(\d+)[.)]\s+(.*)$/);
        const bullet = line.match(/^[-•]\s+(.*)$/);
        if (numbered) {
            flush();
            current = { kind: 'finding', number: numbered[1], lines: [numbered[2]] };
        } else if (current?.kind === 'finding' && /^\s/.test(raw)) {
            current.lines.push(line); // baris menjorok = lanjutan butir
        } else if (bullet) {
            if (current?.kind !== 'list') {
                flush();
                current = { kind: 'list', items: [] };
            }
            current.items.push(bullet[1]);
        } else if (current?.kind === 'text') {
            current.lines.push(line);
        } else {
            flush();
            current = { kind: 'text', lines: [line] };
        }
    }
    flush();

    return blocks.map((block) => {
        if (block.kind === 'finding') return finding(block.number, block.lines);
        if (block.kind === 'list') return { kind: 'list', items: block.items.map(strip) };
        const [first, ...others] = block.lines;
        const heading = isHeading(first) ? first : null;
        return { kind: 'text', heading, ...strip((heading ? others : block.lines).join('\n')) };
    });
}
