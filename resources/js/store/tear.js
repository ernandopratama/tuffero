/*
Gerak sobek kartu voucher (x-tear), diadaptasi dari KokonutUI "Tear Button" ke Alpine.

MIT License

Copyright (c) 2025 kokonutUI

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
*/

const TEAR_ANGLE = 34; // derajat ayunan potongan sebelum lepas
const HOLES = 7; // perforasi lepas lubang demi lubang
const HOLD = 0.55;
const HOLD_SHARE = 0.3;
const GRAVITY = 2600; // px per detik kuadrat
const FALL = 220;
const STEP = 1 / 120;
const LEVER = 140; // px; tiket yang lebih tinggi dari ini tidak perlu ditarik lebih jauh
const TAP = 6; // px; geseran lebih kecil dari ini dianggap ketukan
const FIBRES = [1.6, 0.4, 2.2, 0.9, 1.8, 0.2, 2.4, 1.1, 0.5, 2, 1.4, 0.3, 2.3, 0.8, 1.7, 0.1, 2.1, 1.2, 0.6, 1.9];

const clamp = (value, min, max) => Math.min(Math.max(value, min), max);

const stickSlip = (pull) => {
    const scaled = clamp(pull, 0, 1) * HOLES;
    const hole = Math.min(Math.floor(scaled), HOLES - 1);
    const f = scaled - hole;
    return (hole + (f < HOLD ? (f / HOLD) * HOLD_SHARE : HOLD_SHARE + ((f - HOLD) / (1 - HOLD)) * (1 - HOLD_SHARE))) / HOLES;
};

// Tepi sobekan sebagai clip-path: bergerigi sampai `tip` px dari atas, lurus di bawahnya. side 1 = tepi kanan badan, -1 = tepi kiri potongan.
const tornEdge = (tip, width, height, side) => {
    const edge = side === 1 ? width : 0;
    const far = side === 1 ? 0 : width;
    const points = [`${far}px 0px`];
    const rows = Math.ceil((tip / height) * FIBRES.length);
    for (let k = 0; k <= rows; k++) points.push(`${(edge - side * FIBRES[k % FIBRES.length]).toFixed(1)}px ${Math.min((k / FIBRES.length) * height, tip).toFixed(1)}px`);
    points.push(`${edge}px ${tip.toFixed(1)}px`, `${edge}px ${height}px`, `${far}px ${height}px`);
    return `polygon(${points.join(',')})`;
};

/**
 * x-tear pada tombol potongan tiket; badan tiket adalah anak pertama dari induk yang sama (bukan elemen sebelumnya: itu bisa <template x-if>). Digeser, diketuk, atau Enter/Spasi: potongan sobek, lalu
 * event `torn` dikirim dengan detail { landed, reset }. `landed` selesai setelah potongan jatuh; `reset()` memasang potongan lagi bila aksinya gagal.
 */
export const tearDirective = (stub, _, { cleanup }) => {
    const body = stub.parentElement.firstElementChild;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    let s;
    let raf = 0;
    let size;

    const clear = () => {
        cancelAnimationFrame(raf);
        raf = 0;
        s = { angle: 0, speed: 0, target: 0, held: false, auto: false, state: 'idle', moved: false, last: 0, carry: 0, x: 0, y: 0, vx: 0, vy: 0, spin: 0, pvx: 0, pvy: 0 };
        for (const el of [stub, body]) el.style.clipPath = '';
        for (const key of ['transform', 'opacity', 'visibility', 'transition']) stub.style[key] = '';
    };
    const measure = () => {
        const rect = body.getBoundingClientRect();
        size = { body: rect.width, stub: stub.offsetWidth, height: rect.height, x: rect.right, y: rect.bottom };
    };
    const draw = () => {
        const tip = clamp(s.angle / TEAR_ANGLE, 0, 1) * size.height;
        body.style.clipPath = tip > 0.5 ? tornEdge(tip, size.body, size.height, 1) : '';
        stub.style.clipPath = tip > 0.5 ? tornEdge(tip, size.stub, size.height, -1) : '';
        stub.style.transform = `rotate(${s.angle.toFixed(2)}deg)`;
    };
    const land = () => {
        stub.style.visibility = 'hidden';
        s.state = 'torn';
        s.landed();
    };
    const detach = () => {
        const landed = new Promise((resolve) => { s.landed = resolve; });
        s.state = 'flying';
        s.held = false;
        navigator.vibrate?.(14);
        const swing = ((s.speed * Math.PI) / 180) * size.height;
        const rad = (s.angle * Math.PI) / 180;
        s.vx = Math.cos(rad) * swing + clamp(s.pvx, -900, 900) * 0.6 + 90;
        s.vy = Math.sin(rad) * swing + clamp(s.pvy, -900, 900) * 0.6 - 120;
        s.spin = s.speed * 0.6 + 140;
        stub.dispatchEvent(new CustomEvent('torn', { bubbles: true, detail: { landed, reset: clear } }));
    };
    const swing = () => {
        const firm = s.held || s.auto;
        if (s.auto) s.target = Math.min(s.target + STEP * 60, TEAR_ANGLE * 1.05);
        s.speed += ((s.target - s.angle) * (firm ? 900 : 520) - s.speed * (firm ? 42 : 22)) * STEP;
        s.angle += s.speed * STEP;
        return firm && s.angle >= TEAR_ANGLE * 0.995;
    };
    const fall = () => {
        s.vy += GRAVITY * STEP;
        s.x += s.vx * STEP;
        s.y += s.vy * STEP;
        s.angle += s.spin * STEP;
        return s.y > FALL;
    };
    const tick = (now) => {
        raf = 0;
        s.carry += s.last ? Math.min((now - s.last) / 1000, 0.05) : STEP;
        s.last = now;
        const flying = s.state === 'flying';
        let finished = false;
        while (s.carry >= STEP && !finished) {
            s.carry -= STEP;
            finished = flying ? fall() : swing();
        }
        if (flying) {
            stub.style.transform = `translate(${s.x.toFixed(1)}px, ${s.y.toFixed(1)}px) rotate(${s.angle.toFixed(1)}deg)`;
            stub.style.opacity = clamp(2 - (2 * s.y) / FALL, 0, 1).toFixed(3);
            if (finished) { land(); return; }
        } else {
            draw();
            if (finished) detach();
            else if (!s.held && !s.auto && Math.abs(s.angle) < 0.02 && Math.abs(s.speed) < 0.05) { clear(); return; }
        }
        wake();
    };
    const wake = () => { raf ||= requestAnimationFrame(tick); };
    const angleAt = (e) => (Math.atan2(e.clientY - size.y, e.clientX - size.x) * 180) / Math.PI;

    const down = (e) => {
        if (s.state !== 'idle' || s.auto || stub.disabled || e.button !== 0) return;
        stub.setPointerCapture(e.pointerId);
        measure();
        Object.assign(s, { held: true, moved: false, grab: angleAt(e), base: s.angle, sx: e.clientX, sy: e.clientY, px: e.clientX, py: e.clientY, pt: e.timeStamp });
    };
    const move = (e) => {
        if (!s.held) return;
        if (!s.moved && Math.hypot(e.clientX - s.sx, e.clientY - s.sy) < TAP) return;
        s.moved = true;
        if (reduced.matches) return;
        const dt = e.timeStamp - s.pt;
        if (dt > 0) {
            s.pvx = s.pvx * 0.5 + ((e.clientX - s.px) / dt) * 500;
            s.pvy = s.pvy * 0.5 + ((e.clientY - s.py) / dt) * 500;
        }
        Object.assign(s, { px: e.clientX, py: e.clientY, pt: e.timeStamp });
        const pull = s.base + (angleAt(e) - s.grab) * Math.max(1, size.height / LEVER);
        // Mendorong potongan ke arah badan hanya memberi sedikit.
        s.target = pull >= TEAR_ANGLE ? TEAR_ANGLE * 1.05 : pull < 0 ? pull * 0.15 : stickSlip(pull / TEAR_ANGLE) * TEAR_ANGLE;
        wake();
    };
    const up = () => {
        if (!s.held) return;
        s.held = false;
        s.target = 0;
        if (s.moved) wake();
    };
    // Ketukan, Enter, Spasi, dan pembaca layar datang sebagai click: potongan sobek sendiri. Setelah geseran yang dilepas di tengah jalan, click diabaikan.
    const click = (e) => {
        if (s.state !== 'idle' || s.auto || (s.moved && e.detail !== 0)) { s.moved = false; return; }
        measure();
        if (reduced.matches) {
            detach();
            stub.style.transition = 'opacity 180ms ease';
            stub.style.opacity = '0';
            setTimeout(() => { if (s.state === 'flying') land(); }, 180);
            return;
        }
        s.auto = true;
        s.target = 0;
        wake();
    };

    clear();
    const events = { pointerdown: down, pointermove: move, pointerup: up, pointercancel: up, lostpointercapture: up, click };
    Object.entries(events).forEach(([name, handler]) => stub.addEventListener(name, handler));
    cleanup(() => cancelAnimationFrame(raf));
};
