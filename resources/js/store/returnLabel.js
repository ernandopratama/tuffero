import { code128Bars } from '../utils/code128';

// Label resi retur (D-239), digambar di browser pelanggan: 100 x 150 mm pada 254 dpi. Satu gambar dipakai untuk unduh dan cetak.
const W = 1000;
const H = 1500;
const PAD = 50;

const draw = (data, words) => {
    const canvas = Object.assign(document.createElement('canvas'), { width: W, height: H });
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = '#000';
    ctx.textBaseline = 'top';

    const font = (size, weight = 400) => { ctx.font = `${weight} ${size}px Arial, Helvetica, sans-serif`; };
    const rule = (y) => ctx.fillRect(PAD, y, W - PAD * 2, 3);
    // Satu baris yang terlalu lebar dikecilkan, bukan dipotong (nomor resi dan nama layanan harus utuh).
    const line = (text, x, y, size, weight, maxWidth) => {
        font(size, weight);
        while (size > 18 && ctx.measureText(text).width > maxWidth) font(size -= 2, weight);
        ctx.fillText(text, x, y, maxWidth);
    };
    const wrap = (text, x, y, size, maxWidth, maxLines) => {
        font(size);
        const lines = [''];
        for (const word of String(text).split(/\s+/)) {
            const next = `${lines.at(-1)} ${word}`.trim();
            if (ctx.measureText(next).width <= maxWidth || lines.at(-1) === '') lines[lines.length - 1] = next;
            else lines.push(word);
        }
        if (lines.length > maxLines) {
            lines.length = maxLines;
            lines[maxLines - 1] += '...';
        }
        lines.forEach((row, i) => ctx.fillText(row, x, y + i * size * 1.3, maxWidth));
        return y + lines.length * size * 1.3;
    };

    line(words.title, PAD, 45, 46, 700, 520);
    line(data.refund_number, PAD, 102, 30, 400, 520);
    ctx.textAlign = 'right';
    line(data.courier, W - PAD, 45, 40, 700, 360);
    line(data.routing_code || data.service, W - PAD, 102, 30, 400, 360);
    ctx.textAlign = 'left';
    rule(155);

    // Barcode: lebar modul bulat supaya garisnya tajam saat dicetak.
    const { bars, width } = code128Bars(data.waybill_id);
    const unit = Math.max(1, Math.floor((W - PAD * 2) / width));
    const left = Math.floor((W - width * unit) / 2);
    bars.forEach((bar) => ctx.fillRect(left + bar.x * unit, 185, bar.width * unit, 220));
    ctx.textAlign = 'center';
    line(data.waybill_id, W / 2, 420, 52, 700, W - PAD * 2);
    ctx.textAlign = 'left';
    rule(495);

    const cell = Math.floor(260 / data.qr.length);
    data.qr.forEach((row, y) => [...row].forEach((dot, x) => { if (dot === '1') ctx.fillRect(W - PAD - cell * data.qr.length + x * cell, 525 + y * cell, cell, cell); }));

    const person = (label, who, y, maxWidth) => {
        line(label, PAD, y, 26, 700, maxWidth);
        line(who.name, PAD, y + 38, 38, 700, maxWidth);
        line(who.phone, PAD, y + 86, 32, 400, maxWidth);
        return wrap(who.address, PAD, y + 130, 30, maxWidth, 5);
    };
    person(words.to, data.recipient, 525, 600);
    rule(870);
    person(words.from, data.sender, 895, W - PAD * 2);
    rule(1240);

    line(`${words.order} ${data.order_number}   ${(data.weight_gram / 1000).toLocaleString('id-ID')} kg`, PAD, 1260, 28, 700, W - PAD * 2);
    wrap(data.items.map((item) => `${item.quantity}x ${item.name}`).join(', '), PAD, 1300, 26, W - PAD * 2, 3);
    line(words.note, PAD, 1430, 26, 400, W - PAD * 2);

    return canvas;
};

export const downloadLabel = async (data, words) => {
    const blob = await new Promise((resolve) => draw(data, words).toBlob(resolve, 'image/png'));
    const url = URL.createObjectURL(blob);
    const link = Object.assign(document.createElement('a'), { href: url, download: `resi-retur-${data.refund_number}.png` });
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
};

// Gambar ditempel langsung di body; CSS cetak di halaman pesanan menyembunyikan isi lain. Dihapus sesudah cetak karena memuat alamat.
export const printLabel = async (data, words) => {
    document.querySelector('.tf-print-label')?.remove();
    const img = Object.assign(new Image(), { className: 'tf-print-label', alt: '', src: draw(data, words).toDataURL('image/png') });
    await img.decode();
    document.body.append(img);
    window.addEventListener('afterprint', () => img.remove(), { once: true });
    window.print();
};
