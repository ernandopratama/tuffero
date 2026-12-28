import { code128Bars } from '../utils/code128';

// Label resi retur (D-239), digambar di browser pelanggan: 100 x 150 mm pada 254 dpi (10 px per mm). Satu gambar dipakai untuk unduh dan cetak.
// Susunan sama dengan resi kirim Tuffero (resources/js/components/OrderLabelSheets.vue): kurir, kode layanan, dan QR di atas; pengirim dan
// penerima; berat dan tanggal; barcode resi; tabel barang; kaki label. Nomor retur ikut di bawah barcode supaya gudang tahu ini paket balik.
const W = 1000;
const H = 1500;
const PAD = 30;
const PT = 254 / 72; // 1 pt dalam px pada 254 dpi
const LOGOS = ['jnt', 'sicepat'];

const loadImage = (src) => new Promise((resolve) => {
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = () => resolve(null);
    img.src = src;
});

const draw = (data, words, logo) => {
    const canvas = Object.assign(document.createElement('canvas'), { width: W, height: H });
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = '#000';
    ctx.strokeStyle = '#000';
    ctx.textBaseline = 'alphabetic';

    const font = (pt, weight = 400) => { ctx.font = `${weight} ${Math.round(pt * PT)}px system-ui, 'Segoe UI', Roboto, Arial, Helvetica, sans-serif`; };
    const width = (text) => ctx.measureText(text).width;
    // Teks satu baris: dikecilkan bila terlalu lebar, tidak dipotong (nomor resi dan nama harus utuh).
    const text = (value, x, y, pt, weight, maxWidth, align = 'left') => {
        const s = String(value ?? '');
        font(pt, weight);
        while (pt > 5 && maxWidth && width(s) > maxWidth) font(pt -= 0.5, weight);
        ctx.textAlign = align;
        ctx.fillText(s, x, y);
        ctx.textAlign = 'left';
        return width(s);
    };
    const wrap = (value, x, y, pt, weight, maxWidth, maxLines) => {
        font(pt, weight);
        const lines = [''];
        for (const word of String(value ?? '').split(/\s+/)) {
            const next = `${lines.at(-1)} ${word}`.trim();
            if (width(next) <= maxWidth || lines.at(-1) === '') lines[lines.length - 1] = next;
            else lines.push(word);
        }
        if (lines.length > maxLines) {
            lines.length = maxLines;
            lines[maxLines - 1] += '...';
        }
        const step = pt * PT * 1.2;
        lines.forEach((row, i) => ctx.fillText(row, x, y + i * step));
        return y + (lines.length - 1) * step;
    };
    const box = (x, y, w, h, r, fill = false, lineWidth = 4) => {
        ctx.beginPath();
        ctx.roundRect(x, y, w, h, r);
        if (fill) ctx.fill();
        else { ctx.lineWidth = lineWidth; ctx.stroke(); }
    };
    const label = (value, x, y) => text(String(value).toUpperCase(), x, y, 6.5, 800);
    const inner = W - PAD * 2;

    // Kepala: logo + nama kurir, kode layanan putih di atas hitam, QR berbingkai.
    const qrBox = 170;
    const qrX = W - PAD - qrBox;
    let x = PAD;
    if (logo) {
        const h = 140;
        const w = Math.min(300, (logo.width / logo.height) * h);
        ctx.drawImage(logo, x, PAD + (qrBox - h) / 2, w, h);
        x += w + 18;
    }
    const service = data.service || '';
    font(15, 800);
    const chipW = width(service) + 90;
    const chipX = qrX - 25 - chipW;
    const name = data.courier_name || data.courier || '';
    text(name, x, PAD + qrBox / 2 + 25, name.length > 7 ? 14 : 20, 900, chipX - x - 20);
    box(chipX, PAD + qrBox / 2 - 45, chipW, 90, 25, true);
    ctx.fillStyle = '#fff';
    text(service, chipX + chipW / 2, PAD + qrBox / 2 + 19, 15, 800, chipW - 40, 'center');
    ctx.fillStyle = '#000';
    box(qrX, PAD, qrBox, qrBox, 20);
    const cell = Math.floor((qrBox - 24) / data.qr.length);
    const qrLeft = qrX + Math.floor((qrBox - cell * data.qr.length) / 2);
    const qrTop = PAD + Math.floor((qrBox - cell * data.qr.length) / 2);
    data.qr.forEach((row, y) => [...row].forEach((dot, i) => { if (dot === '1') ctx.fillRect(qrLeft + i * cell, qrTop + y * cell, cell, cell); }));

    // Pengirim (pelanggan) dan penerima (gudang Tuffero).
    let y = PAD + qrBox + 14;
    const partiesTop = y;
    const px = PAD + 25;
    const pw = inner - 50;
    const row = (who, title, top) => {
        const phoneW = text(who.phone, PAD + inner - 25, top, 8.5, 700, 260, 'right');
        const labelW = label(title, px, top) + 12;
        text(who.name, px + labelW, top, 8.5, 600, pw - labelW - phoneW - 20);
    };
    row(data.sender, words.from, y + 45);
    text(String(data.sender.place || '').toUpperCase(), px, y + 82, 6.8, 400, pw);
    ctx.setLineDash([10, 8]);
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    ctx.moveTo(px, y + 104);
    ctx.lineTo(PAD + inner - 25, y + 104);
    ctx.stroke();
    ctx.setLineDash([]);
    row(data.recipient, words.to, y + 145);
    y = wrap(data.recipient.address, px, y + 192, 11, 800, pw, 4) + 24;
    box(PAD, partiesTop, inner, y - partiesTop, 30);

    // Berat dan tanggal sebagai dua pil.
    y += 14;
    const pillW = (inner - 20) / 2;
    const pill = (title, value, left) => {
        box(left, y, pillW, 64, 32);
        label(title, left + 25, y + 42);
        text(value, left + pillW - 25, y + 43, 9, 800, pillW - 150, 'right');
    };
    pill(words.weight, `${((data.weight_gram || 0) / 1000).toFixed(3)} KG`, PAD);
    pill(words.sent, (data.ship_date || '').split('-').reverse().join('-'), PAD + pillW + 20);
    y += 78;

    // Barcode resi dengan kode sortir di atasnya.
    const barTop = y;
    y += 20;
    if (data.routing_code) {
        y += 50;
        text(data.routing_code, W / 2, y, 14, 800, inner - 50, 'center');
        y += 12;
    }
    const { bars, width: modules } = code128Bars(data.waybill_id);
    const unit = Math.max(1, Math.floor((inner - 50) / modules));
    const left = Math.floor((W - modules * unit) / 2);
    bars.forEach((bar) => ctx.fillRect(left + bar.x * unit, y, bar.width * unit, 120));
    y += 120 + 55;
    text(data.waybill_id, W / 2, y, 13.5, 800, inner - 50, 'center');
    y += 36;
    font(6.5, 800);
    const orderLine = `${data.order_number}  ·  ${words.return} ${data.refund_number}`;
    const tagW = width(`${words.order.toUpperCase()}: `);
    font(7.5, 600);
    const startX = W / 2 - (tagW + width(orderLine)) / 2;
    label(`${words.order}:`, startX, y);
    text(orderLine, startX + tagW, y, 7.5, 600);
    y += 22;
    box(PAD, barTop, inner, y - barTop, 30);

    // Tabel barang sampai sisa tinggi label.
    y += 14;
    const footY = H - PAD - 6;
    const itemsTop = y;
    const itemsBottom = footY - 40;
    const cols = [0.38, 0.22, 0.28, 0.12].map((part) => part * pw);
    const colX = cols.reduce((acc, w, i) => [...acc, acc[i] + w], [px]);
    y += 45;
    [words.product, words.variant, words.sku].forEach((title, i) => label(title, colX[i], y));
    ctx.textAlign = 'right';
    font(6.5, 800);
    ctx.fillText(String(words.qty).toUpperCase(), px + pw, y);
    ctx.textAlign = 'left';
    y += 12;
    ctx.fillRect(px, y, pw, 5);
    y += 8;
    for (const item of data.items) {
        if (y + 60 > itemsBottom - 70) break;
        const top = y + 34;
        const end = Math.max(
            wrap(item.name, colX[0], top, 9, 700, cols[0] - 12, 3),
            wrap(item.variant, colX[1], top, 9, 400, cols[1] - 12, 3),
            wrap(item.sku, colX[2], top, 9, 400, cols[2] - 12, 2),
        );
        text(item.quantity, px + pw, top, 9, 800, cols[3], 'right');
        y = end + 16;
        ctx.setLineDash([2, 5]);
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.moveTo(px, y);
        ctx.lineTo(px + pw, y);
        ctx.stroke();
        ctx.setLineDash([]);
    }
    const total = String(data.qty_total ?? data.items.reduce((sum, item) => sum + item.quantity, 0));
    font(7, 700);
    const totalLabel = `${String(words.qtyTotal).toUpperCase()}: `;
    const totalLabelW = width(totalLabel);
    font(9, 700);
    const totalW = totalLabelW + width(total) + 50;
    const totalY = Math.min(y + 20, itemsBottom - 70);
    box(PAD + inner - 25 - totalW, totalY, totalW, 50, 25, true);
    ctx.fillStyle = '#fff';
    text(totalLabel, PAD + inner - 25 - totalW + 25, totalY + 34, 7, 700);
    text(total, PAD + inner - 50, totalY + 35, 9, 700, 0, 'right');
    ctx.fillStyle = '#000';
    box(PAD, itemsTop, inner, itemsBottom - itemsTop, 30);

    // Kaki label: situs dan waktu cetak.
    const printed = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date());
    text('www.tuffero.com', PAD + 10, footY, 6.5, 400);
    text(`${words.printed} ${printed}`, W - PAD - 10, footY, 6.5, 400, 0, 'right');

    return canvas;
};

const render = async (data, words) => {
    const code = String(data.courier_code || '').toLowerCase();
    const logo = LOGOS.includes(code) ? await loadImage(`/images/Logo/kurir/${code}.webp`) : null;
    return draw(data, words, logo);
};

// PDF satu halaman 100 x 150 mm berisi gambar label (JPEG disisipkan apa adanya). Tanpa paket tambahan.
const toPdf = (jpeg) => {
    const [pw, ph] = [283.46, 425.2];
    const content = `q ${pw} 0 0 ${ph} 0 0 cm /Im0 Do Q`;
    const objects = [
        ['<< /Type /Catalog /Pages 2 0 R >>'],
        ['<< /Type /Pages /Kids [3 0 R] /Count 1 >>'],
        [`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${pw} ${ph}] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>`],
        [`<< /Type /XObject /Subtype /Image /Width ${W} /Height ${H} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${jpeg.length} >>\nstream\n`, jpeg, '\nendstream'],
        [`<< /Length ${content.length} >>\nstream\n${content}\nendstream`],
    ];
    const encoder = new TextEncoder();
    const parts = [];
    let size = 0;
    const push = (part) => {
        const bytes = typeof part === 'string' ? encoder.encode(part) : part;
        parts.push(bytes);
        size += bytes.length;
    };
    push('%PDF-1.4\n');
    const offsets = objects.map((object, n) => {
        const at = size;
        push(`${n + 1} 0 obj\n`);
        object.forEach(push);
        push('\nendobj\n');
        return at;
    });
    const xref = size;
    push(`xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`);
    offsets.forEach((at) => push(`${String(at).padStart(10, '0')} 00000 n \n`));
    push(`trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`);
    return new Blob(parts, { type: 'application/pdf' });
};

// Berkas resi siap pakai: PDF (unduh, buka, bagikan) dan gambar (pratinjau dan cetak).
export const buildLabel = async (data, words) => {
    const canvas = await render(data, words);
    const jpeg = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.95));
    const file = new File([toPdf(new Uint8Array(await jpeg.arrayBuffer()))], `resi-retur-${data.refund_number}.pdf`, { type: 'application/pdf' });
    return { number: data.refund_number, file, name: file.name, url: URL.createObjectURL(file), image: canvas.toDataURL('image/png') };
};

export const saveLabel = ({ url, name }) => {
    const link = Object.assign(document.createElement('a'), { href: url, download: name });
    document.body.append(link);
    link.click();
    link.remove();
};

// Gambar ditempel langsung di body; CSS di halaman pesanan menyembunyikannya di layar dan hanya mencetak gambar ini. Tidak dihapus lewat
// `afterprint`: Chrome Android menembaknya sebelum pratinjau cetak digambar, sehingga labelnya hilang. Diganti saat cetak berikutnya.
export const printLabel = async ({ image }) => {
    document.querySelector('.tf-print-label')?.remove();
    const img = Object.assign(new Image(), { className: 'tf-print-label', alt: '', src: image });
    await img.decode();
    document.body.append(img);
    window.print();
};
