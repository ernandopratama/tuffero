// Logika chat yang dipakai bersama widget toko (Alpine, store/chat.js) dan widget admin (Vue, composables/useCustomerServiceChat.js),
// supaya pencocokan FAQ dan ringkasan WhatsApp tidak berbeda antara keduanya (D-056).

const ACCENTS = new RegExp('[\\u0300-\\u036f]', 'g');

// Huruf kecil, tanpa aksen dan tanda baca, spasi tunggal: "Jam-buka?" dan "jam buka" dianggap sama. "&" tetap ada untuk "J&T".
export const normalize = (text) => text.toLowerCase().normalize('NFD').replace(ACCENTS, '').replace(/[^a-z0-9&]+/g, ' ').trim();

// Selisih paling banyak satu huruf: salah ganti, kurang, lebih, atau dua huruf bertukar tempat.
const withinOneEdit = (a, b) => {
    if (a === b) return true;
    const diff = a.length - b.length;
    if (Math.abs(diff) > 1) return false;
    let i = 0;
    while (i < a.length && i < b.length && a[i] === b[i]) i += 1;
    if (diff === 0) return a.slice(i + 1) === b.slice(i + 1) || (a[i] === b[i + 1] && a[i + 1] === b[i] && a.slice(i + 2) === b.slice(i + 2));
    return diff > 0 ? a.slice(i + 1) === b.slice(i) : b.slice(i + 1) === a.slice(i);
};

// shortcut: cocok bila kata kunci muncul di mana pun dalam teks (bukan per kata utuh); skor 2 untuk kecocokan penuh dan 1 untuk salah ketik satu huruf pada kata kunci satu kata (min. 5 huruf). Ganti ke pencocokan per kata bila salah jawab sering.
export const matchFaq = (faqs, text) => {
    const clean = normalize(text);
    const words = clean.split(' ').filter((word) => word.length >= 4);
    let best = null;
    let bestScore = 0;
    for (const faq of faqs) {
        const score = faq.keywords.reduce((sum, raw) => {
            const word = normalize(raw);
            if (clean.includes(word)) return sum + 2;
            if (word.length >= 5 && !word.includes(' ') && words.some((w) => withinOneEdit(w, word))) return sum + 1;
            return sum;
        }, 0);
        if (score > bestScore) { best = faq; bestScore = score; }
    }
    return best ? { ...best, score: bestScore } : null;
};

// Email dan nomor HP Indonesia yang diketik pelanggan (sama dengan ChatAssistant::CONTACT_PATTERN di server).
// Nomor pesanan (TF2611-123456) tidak ikut karena diawali huruf.
const CONTACT = /[^\s@]+@[^\s@]+\.[^\s@]+|(?<![\w-])(?:\+?62|0)[\s.-]?8[\d\s.-]{7,14}\d(?![\w-])/gu;
export const hideContacts = (text) => String(text).replace(CONTACT, '•••');

// Pesan pembuka WhatsApp: tiga hal terakhir yang diketik atau dipilih pelanggan, dan nomor pesanan bila ia memeriksanya di chat.
// Tidak pernah memuat email, HP, atau alamat (disamarkan bila pelanggan mengetiknya). Hanya ada di URL tautan;
// tidak disimpan atau dikirim ke server kami (D-080).
export const whatsappLink = (base, words, messages, orderNumber = '') => {
    const asked = messages.filter((m) => m.from === 'user').slice(-3).map((m) => `- ${hideContacts(m.text).slice(0, 120)}`);
    const lines = [words.hello];
    if (asked.length) lines.push(words.asked, ...asked);
    if (orderNumber) lines.push(words.order.replace(':number', orderNumber));
    return `${base}?text=${encodeURIComponent(lines.join('\n'))}`;
};

// Sapaan pembuka mengikuti jam di perangkat pelanggan: pagi 04.00-10.59, siang 11.00-14.59, sore 15.00-17.59, malam lainnya.
export const greetingText = (words, hour = new Date().getHours()) => {
    let time = 'night';
    if (hour >= 4 && hour < 11) time = 'morning';
    else if (hour >= 11 && hour < 15) time = 'midday';
    else if (hour >= 15 && hour < 18) time = 'afternoon';
    return words.greeting.replace(':time', words.timeOfDay[time]);
};

// ---- Alur form di dalam chat: cek pesanan dan cek ongkir (D-067). Hanya logika murni; tiap widget mengurus tampilan dan HTTP-nya sendiri.

export const FLOWS = ['track', 'rates'];
const TRACKING_WORDS = /resi|lacak|track|status|cek|check|waybill|sampai mana|where/i;
const fill = (text, vars) => text.replace(/:(\w+)/g, (match, key) => vars[key] ?? match);

// Form mana yang diminta teks bebas, atau null. Kata "pesanan" saja bukan permintaan cek pesanan ("pesanan saya rusak"):
// FAQ yang cocok penuh menang, kecuali ada kata pelacakan yang jelas.
export const pickFlow = (words, text, faq) => {
    // Kata kunci harus di awal kata: "resi" cocok dengan "resinya", bukan dengan "presiden".
    const flow = FLOWS.find((key) => new RegExp(`(?:^|[^a-z])(?:${words.keywords[key]})`, 'i').test(text));
    return flow && !(flow === 'track' && faq && faq.score >= 2 && !TRACKING_WORDS.test(text)) ? flow : null;
};

// Pertanyaan yang sudah membawa kode pos atau nomor pesanan diteruskan ke asisten AI (bila aktif) alih-alih membuka form:
// AI bisa langsung menghitung ongkir atau memeriksa pesanan dengan tool server (D-164).
export const wantsAi = (text) => /(?:^|\D)\d{5}(?:\D|$)/.test(text) || /tf\d{4}-\d{6}/i.test(text);

export const failMessage = (f, e, extra = {}) => {
    const status = e.response?.status;
    if (status === 429) return f.tooMany;
    return extra[status] || f.failed;
};

const courierName = (f, code) => f.couriers[code] || String(code).toUpperCase();

export const describeOrder = (f, order, lang) => {
    const parts = [fill(f.orderLine, { number: order.order_number, status: f.status[order.status] || order.status })];
    if (order.courier) parts.push(fill(f.courierLine, { courier: `${courierName(f, order.courier)}${order.service ? ` ${String(order.service).toUpperCase()}` : ''}` }));
    if (order.waybill) parts.push(fill(f.waybillLine, { waybill: order.waybill }));
    if (order.expires_at) {
        const time = new Date(order.expires_at).toLocaleString(lang === 'en' ? 'en-GB' : 'id-ID', { timeZone: 'Asia/Jakarta', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        parts.push(fill(f.payBefore, { time }));
    }
    return parts.join(' ');
};

export const productOptions = (products) => products.flatMap((product) => product.variants.map((variant) => ({
    sku: variant.sku,
    label: product.variants.length > 1 ? `${product.name} ${variant.name}` : product.name,
})));

// Jawaban cek ongkir: { text, linkKey? }. Tanpa tarif, pelanggan diarahkan ke WhatsApp.
export const ratesText = (f, rates, context, format) => (rates.length
    ? { text: [fill(f.ratesIntro, context), ...rates.map((rate) => `${rate.label}: ${format(rate.fee)}`)].join('\n') }
    : { text: f.ratesUnavailable, linkKey: 'help' });

// Galat cek ongkir: { text, linkKey } bila alurnya selesai dengan jawaban, atau { error } bila form tetap terbuka.
export const ratesFailure = (f, e) => {
    const errors = e.response?.data?.errors || {};
    if (e.response?.status === 422 && errors.shipping) return { text: f.ratesUnavailable, linkKey: 'help' };
    if (e.response?.status === 422 && errors.sku) return { error: f.productUnavailable };
    if (e.response?.status === 422 && errors.postal_code) return { error: f.postalInvalid };
    return { error: failMessage(f, e) };
};

// ---- Asisten AI (D-081, D-164): riwayat yang dikirim ke server untuk pertanyaan bebas yang tidak cocok dengan menu atau FAQ.
// Hanya teks percakapan di layar; tanpa isian form. Server membatasi jumlah dan panjangnya, dan menyamarkan kontak di pesan lama.
export const AI_HISTORY = 10;
export const chatHistory = (messages, textOf) => messages
    .map((m) => ({ role: m.from === 'user' ? 'user' : 'assistant', text: String(textOf(m) ?? '').slice(0, 1200) }))
    .filter((m) => m.text.trim() !== '')
    .slice(-AI_HISTORY);

// Jawaban AI menjadi pesan chat. Kartu produk sudah dibangun server dari katalog; nomor pesanan hanya ada bila server memverifikasinya.
export const aiMessage = (data) => ({
    from: 'cs',
    result: true,
    text: data.reply,
    linkKey: data.order_number ? 'found' : 'help',
    cards: Array.isArray(data.cards) ? data.cards : [],
    suggestions: Array.isArray(data.suggestions) ? data.suggestions : [],
});

// ---- Penyimpanan percakapan di sessionStorage.
// Jawaban berbentuk teks (FAQ, AI, hasil cek pesanan dan ongkir) tidak disimpan. Supaya setelah muat ulang tidak ada
// pertanyaan pelanggan yang tertinggal tanpa jawaban, pertanyaan itu ikut tidak disimpan: pesan pelanggan hanya disimpan
// bila balasan tepat sesudahnya juga disimpan.
// Email dan HP yang diketik pelanggan disamarkan sebelum disimpan.
export const persistable = (messages) => messages.filter((m, i) => {
    if (m.result) return false;
    if (m.from !== 'user') return true;
    const next = messages[i + 1];
    return Boolean(next && next.from !== 'user' && !next.result);
}).map((m) => (m.from === 'user' ? { ...m, text: hideContacts(m.text) } : m));

// Roda mouse vertikal menggeser baris tombol ke samping (trackpad dan layar sentuh sudah bisa menggeser sendiri).
export const scrollRowWithWheel = (event) => {
    const row = event.currentTarget;
    if (Math.abs(event.deltaY) <= Math.abs(event.deltaX) || row.scrollWidth <= row.clientWidth) return;
    row.scrollLeft += event.deltaY;
    event.preventDefault();
};

// ---- Pose maskot di avatar pesan, diturunkan dari isi pesan (tidak disimpan).
// m: pesan CS; f: teks alur (words.flow). Hasilnya path gambar di public/images/mascot/cs.
export const POSE_TYPING = '/images/mascot/cs/cs-think.webp';
export const POSE_HEAD = '/images/mascot/cs/cs-listen.webp';
export const poseFor = (m, f) => {
    let pose = 'idle';
    if (m.key === 'greeting') pose = 'wave';
    else if (m.key === 'unsent') pose = 'sorry';
    else if (m.key === 'human') pose = 'point';
    else if (FLOWS.includes(m.key)) pose = 'listen';
    else if (m.result && m.text === f.ratesUnavailable) pose = 'shrug';
    else if (m.result && (m.linkKey === 'found' || !m.linkKey)) pose = 'ok';
    return `/images/mascot/cs/cs-${pose}.webp`;
};

// Pose maskot di kepala panel: berpikir selama jawaban ditunggu, lalu pose jawaban CS terakhir; mendengarkan saat pelanggan mengetik.
export const headPose = (messages, typing, f) => {
    if (typing) return POSE_TYPING;
    const last = messages[messages.length - 1];
    return last && last.from !== 'user' ? poseFor(last, f) : POSE_HEAD;
};

// Dua lapis gambar bergantian supaya pose bisa crossfade. head = { a, b, front, want } (reaktif).
// Lapisan belakang diisi pose baru, ditukar ke depan setelah gambarnya siap; permintaan yang sudah tergantikan diabaikan.
export const swapPose = (head, src) => {
    head.want = src;
    if (head[head.front] === src) return;
    const back = head.front === 'a' ? 'b' : 'a';
    head[back] = src;
    const img = new Image();
    img.src = src;
    (img.decode ? img.decode() : Promise.resolve()).catch(() => {}).then(() => {
        if (head.want === src && head[back] === src) head.front = back;
    });
};

// ---- Kedip mata maskot. Kelopak digambar di atas gambar 3D: elips warna kulit dan garis bulu mata, dalam koordinat kanvas pose
// (263 x 210). Diukur dari gambar di public/images/mascot/cs. Pose ok (mata terpejam) dan wink (satu mata tertutup) tidak berkedip.
const EYES = {
    idle: [[129, 76, 13.5, 14.5, '#E06E1D'], [168.5, 74, 13, 14.5, '#E37323']],
    wave: [[132.5, 72, 13, 13.5, '#D86C25'], [169, 73, 12.5, 13.5, '#D8722E']],
    listen: [[129.5, 73, 14, 12.5, '#DA712B'], [167.5, 73.5, 13, 13, '#DB712E']],
    think: [[133.5, 74, 14, 12.5, '#CD6D2C'], [171.5, 74.5, 13, 13, '#CA6B2D']],
    sorry: [[131.5, 77, 14, 13.5, '#E46F25'], [171.5, 75, 13, 13.5, '#E37227']],
    point: [[131, 76, 13.5, 13.5, '#DF6F22'], [170, 75, 12.5, 13.5, '#DF7026']],
    shrug: [[125, 74.5, 13.5, 14, '#DC6F24'], [164.5, 77.5, 13, 11, '#DC6E23']],
};
const NO_LID = { cx: 0, cy: 0, rx: 0, ry: 0, fill: 'none', d: '', show: false };
// pose: nama pose atau path gambar (/images/mascot/cs/cs-think.webp). i: 0 kiri, 1 kanan.
export const lidOf = (pose, i) => {
    const name = String(pose).match(/cs-(\w+)\.webp$/)?.[1] ?? pose;
    const eye = EYES[name]?.[i];
    if (!eye) return NO_LID;
    const [cx, cy, rx, ry, fill] = eye;
    const y = cy + ry * 0.15;
    return { cx, cy, rx, ry, fill, d: `M${cx - rx * 0.8} ${y} Q${cx} ${cy + ry * 0.75} ${cx + rx * 0.8} ${y}`, show: true };
};
