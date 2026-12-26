/**
 * Animasi tombol kirim "Dart" (tombol melipat menjadi pesawat kertas lalu terbang), D-283.
 * Disalin dari komponen React "Dart" oleh Code and Chill (21st.dev/@codeandchill/components/dart-send-button) ke JavaScript biasa,
 * supaya jalan di Blade + Alpine CSP dan Vue tanpa React. Gayanya di resources/css/dart-send.css.
 * Hanya hiasan: pengiriman pesan tidak menunggu animasinya, dan tombol tetap bisa ditekan selama animasi.
 */
const NS = 'http://www.w3.org/2000/svg';
const D = Math.PI / 180;
const A = 134 / 334; // rasio tombol asli
const RAD = 20 / 334;
const h = A / 2;
const SPLAY = 13.5 * D;
const CXo = 2 * h * Math.tan(SPLAY);
const A1 = 90 * D;
const TH_MID = 52.95 * D;
const TH_END = 83.1 * D;
const TY_END = 28.1 * D;
const TX_END = -40.0 * D;
const TZ_END = 104.2 * D;
const TURN_DX = -0.1658;
const TURN_DY = 0.0783;
const NOSE0 = 28.46 * D;
const T_FOLD = [0, 100];
const T_CREASE = [183, 533];
const T_TURN = [383, 650];
const T_DRAW = [650, 833];
const T_THROW = [833, 1100];
const T_FADE = [1017, 1100];
const T_WORD = [1283, 1383];
const T_TICK = [1383, 1533];
const HOLD = 600;
const BACK = [1533 + HOLD, 1533 + HOLD + 183];
const DRAW_X = -0.3545;
const DRAW_Y = 0.2739 * A;
const V_X = 7.918;
const V_Y = -2.954;
const ACC_Y = -7.032 * 2;
const REL_X = -0.4341;
const REL_Y = 0.2836 * A;
const WAKE_LAG = 0.095;
const WAKE_SEP = 0.105;

function bezier(x1, y1, x2, y2) {
    return (t) => {
        if (t <= 0) return 0;
        if (t >= 1) return 1;
        let u = t;
        for (let i = 0; i < 8; i++) {
            const x = 3 * (1 - u) ** 2 * u * x1 + 3 * (1 - u) * u * u * x2 + u ** 3 - t;
            const d = 3 * (1 - u) ** 2 * x1 + 6 * (1 - u) * u * (x2 - x1) + 3 * u * u * (1 - x2);
            if (Math.abs(d) < 1e-6) break;
            u = Math.min(1, Math.max(0, u - x / d));
        }
        return Math.min(1, Math.max(0, 3 * (1 - u) ** 2 * u * y1 + 3 * (1 - u) * u * u * y2 + u ** 3));
    };
}
const easeFold = bezier(0, 0.197, 0, 0.582);
const easeCrease = bezier(0, 0.108, 0.369, 1.051);
const easeTurn = bezier(1, 1.059, 0.988, 0.55);
const easeDrawX = bezier(0.725, 0.681, 0.969, 0.997);
const easeDrawY = bezier(0.15, 0.24, 0.603, 0.838);
const easeOut = bezier(0.22, 1, 0.36, 1);
const span = ([a, b], t) => Math.min(1, Math.max(0, (t - a) / (b - a)));

const vec = (x, y, z = 0) => ({ x, y, z });
const sub = (a, b) => vec(a.x - b.x, a.y - b.y, a.z - b.z);
const add = (a, b) => vec(a.x + b.x, a.y + b.y, a.z + b.z);
const mul = (a, s) => vec(a.x * s, a.y * s, a.z * s);
const dot = (a, b) => a.x * b.x + a.y * b.y + a.z * b.z;
const cross = (a, b) => vec(a.y * b.z - a.z * b.y, a.z * b.x - a.x * b.z, a.x * b.y - a.y * b.x);
const unit = (a) => mul(a, 1 / (Math.hypot(a.x, a.y, a.z) || 1));
const rotAxis = (p, o, u, ang) => {
    const d = sub(p, o), c = Math.cos(ang), s = Math.sin(ang);
    return add(o, add(add(mul(d, c), mul(cross(u, d), s)), mul(u, dot(u, d) * (1 - c))));
};
const rotZ = (p, a) => vec(p.x * Math.cos(a) - p.y * Math.sin(a), p.x * Math.sin(a) + p.y * Math.cos(a), p.z);
const rotX = (p, a) => vec(p.x, p.y * Math.cos(a) - p.z * Math.sin(a), p.y * Math.sin(a) + p.z * Math.cos(a));
const rotY = (p, a) => vec(p.x * Math.cos(a) + p.z * Math.sin(a), p.y, -p.x * Math.sin(a) + p.z * Math.cos(a));
const LIGHT = unit(vec(-0.4, -0.62, -0.68));

function facets({ a1, th, ty, tx, tz, ins }) {
    const N = vec(0, -h + ins);
    const TL = vec(-0.5 + ins, -h + ins), TR = vec(0.5 - ins, -h + ins);
    const BL = vec(-0.5 + ins, h - ins), BR = vec(0.5 - ins, h - ins);
    const CL = vec(CXo, h - ins), CR = vec(-CXo, h - ins);
    const uL = unit(sub(BL, N)), uR = unit(sub(BR, N));
    const wL = unit(sub(CL, N)), wR = unit(sub(CR, N));
    const TLf = rotAxis(TL, N, uL, -a1);
    const TRf = rotAxis(TR, N, uR, a1);
    const L = (p) => rotAxis(p, N, wL, -th);
    const R = (p) => rotAxis(p, N, wR, th);
    const att = (p) => rotZ(rotX(rotY(p, ty), tx), tz);
    const mk = (fn, pts) => pts.map((p) => att(fn(p)));
    return [
        { flap: true, pts: mk(L, [N, TLf, BL]) },
        { flap: true, pts: mk(R, [N, BR, TRf]) },
        { flap: false, pts: mk(L, [N, BL, CL]) },
        { flap: false, pts: mk(R, [N, CR, BR]) },
    ];
}

function sample(t) {
    const a1 = easeFold(span(T_FOLD, t)) * A1;
    const ins = RAD * (1 - Math.min(1, a1 / (32 * D)));
    const kCrease = easeCrease(span(T_CREASE, t));
    const kTurn = easeTurn(span(T_TURN, t));
    const th = TH_MID * kCrease + (TH_END - TH_MID) * kTurn;
    let x = TURN_DX * kTurn, y = TURN_DY * kTurn, nose = NOSE0;
    if (t >= T_DRAW[0]) {
        const k = span(T_DRAW, t);
        x = TURN_DX + DRAW_X * easeDrawX(k);
        y = TURN_DY + DRAW_Y * easeDrawY(k);
        nose = NOSE0 + (20.7 * D - NOSE0) * k;
    }
    if (t >= T_THROW[0]) {
        const s = (t - T_THROW[0]) / 1000;
        x = REL_X + V_X * s;
        y = REL_Y + V_Y * s + 0.5 * ACC_Y * s * s;
        nose = Math.atan2(-(V_Y + ACC_Y * s), V_X);
    }
    return { a1, th, ins, x, y, nose, ty: TY_END * kTurn, tx: TX_END * kTurn, tz: TZ_END * kTurn, flap: 1 - Math.min(1, th / (20 * D)), fade: 1 - span(T_FADE, t) };
}

function wakePath(t, side) {
    if (t < T_THROW[0]) return '';
    const pts = [];
    for (let i = 0; i <= 10; i++) {
        const s = (t - T_THROW[0]) / 1000 - WAKE_LAG * (i / 10);
        if (s < 0) break;
        const x = REL_X + V_X * s, y = REL_Y + V_Y * s + 0.5 * ACC_Y * s * s;
        const a = Math.atan2(-(V_Y + ACC_Y * s), V_X);
        pts.push(`${(x - Math.sin(a) * WAKE_SEP * side - Math.cos(a) * 0.16).toFixed(4)} ${(y - Math.cos(a) * WAKE_SEP * side + Math.sin(a) * 0.16).toFixed(4)}`);
    }
    return pts.length < 3 ? '' : `M${pts.join('L')}`;
}

const make = (name, attrs, parent) => {
    const node = document.createElementNS(NS, name);
    for (const [key, value] of Object.entries(attrs)) node.setAttribute(key, value);
    parent.appendChild(node);
    return node;
};

// Lapisan kertas dan tulisan "Terkirim" dibuat sekali di dalam .dt-seat.
function build(seat, word) {
    const air = make('svg', { class: 'dt-air', viewBox: '-1.5 -1.9 4.2 2.9', 'aria-hidden': 'true', focusable: 'false' }, seat);
    const wake = make('g', { class: 'dt-wake' }, air);
    const wakes = [make('path', {}, wake), make('path', {}, wake)];
    const sheet = make('g', {}, air);
    const slots = [0, 1, 2, 3].map(() => make('path', { class: 'dt-facet' }, sheet));
    const verdict = document.createElement('span');
    verdict.className = 'dt-verdict';
    verdict.setAttribute('aria-hidden', 'true');
    const tick = make('svg', { class: 'dt-tick', viewBox: '0 0 24 24' }, verdict);
    make('path', { d: 'M3.4 12.6 9.4 18.4 20.6 5.8', pathLength: '100' }, tick);
    const label = document.createElement('span');
    label.className = 'dt-word';
    label.textContent = word;
    verdict.appendChild(label);
    seat.appendChild(verdict);
    return { slots, wakes };
}

export function throwDart(seat, word) {
    if (!seat || seat.dataset.state || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const { slots, wakes } = (seat.dart ??= build(seat, word));
    const set = (key, value) => seat.style.setProperty(key, value);
    const paint = (t) => {
        const s = sample(t);
        const F = facets(s);
        const order = F.map((f, i) => [i, (f.pts[0].z + f.pts[1].z + f.pts[2].z) / 3]).sort((a, b) => b[1] - a[1]).map((r) => r[0]);
        const c = Math.cos(s.nose - NOSE0), sn = Math.sin(s.nose - NOSE0);
        order.forEach((fi, slot) => {
            const e = slots[slot];
            const f = F[fi];
            const n = cross(sub(f.pts[1], f.pts[0]), sub(f.pts[2], f.pts[0]));
            const points = f.pts.map((p) => `${(p.x * c + p.y * sn + s.x).toFixed(4)} ${(-p.x * sn + p.y * c + s.y).toFixed(4)}`);
            e.setAttribute('d', `M${points[0]}L${points[1]}L${points[2]}Z`);
            e.style.setProperty('--l', (0.45 + 0.55 * Math.min(1, Math.abs(dot(unit(n), LIGHT)))).toFixed(3));
            e.style.setProperty('stroke-width', (2 * s.ins).toFixed(4));
            e.style.setProperty('opacity', f.flap ? s.flap.toFixed(3) : '1');
        });
        wakes[0].setAttribute('d', wakePath(t, 1));
        wakes[1].setAttribute('d', wakePath(t, -1));
        set('--air', s.fade.toFixed(3));
        set('--word', easeOut(span(T_WORD, t)).toFixed(3));
        set('--tick', easeOut(span(T_TICK, t)).toFixed(3));
        set('--verdict', (1 - span(BACK, t)).toFixed(3));
        set('--back', easeOut(span(BACK, t)).toFixed(3));
    };
    let start;
    const step = (now) => {
        start ??= now;
        const t = now - start;
        paint(t);
        if (t >= BACK[1] || !seat.isConnected) {
            delete seat.dataset.state;
            return;
        }
        seat.dataset.state = t >= BACK[0] ? 'back' : 'fly';
        requestAnimationFrame(step);
    };
    seat.dataset.state = 'fly';
    paint(0);
    requestAnimationFrame(step);
}
