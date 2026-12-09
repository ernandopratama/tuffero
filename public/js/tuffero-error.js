// Halaman galat: maskot condong ikut kursor (pegas), memantul saat diketuk, dan tombol "Coba lagi" / "Kembali".
// Statis (tanpa Vite) supaya tetap jalan saat 500/503. Dipasang otomatis pada [data-err-scene]; SPA admin memanggil
// window.tfErrorMascot(scene) dan menjalankan fungsi yang dikembalikan saat halaman ditinggalkan.
(function () {
	'use strict';

	var reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
	var finePointer = window.matchMedia('(hover: hover) and (pointer: fine)');
	var clamp = function (v) { return Math.max(-1, Math.min(1, v)); };

	function mount(scene) {
		if (!scene || scene.dataset.errMounted) return function () {};
		scene.dataset.errMounted = '1';
		var mascot = scene.querySelector('[data-err-mascot]');
		var img = mascot && mascot.querySelector('img');
		var code = scene.querySelector('.err-code');
		var floor = scene.querySelector('.err-floor');
		if (!mascot || !img) return function () {};

		// Pegas sederhana: posisi mengejar target dengan kecepatan yang diredam, jadi gerak tetap halus bila kursor
		// berpindah tiba-tiba dan bisa dibelokkan di tengah jalan. Berhenti sendiri saat diam (tanpa rAF terus-menerus).
		var pos = { x: 0, y: 0 }, vel = { x: 0, y: 0 }, target = { x: 0, y: 0 }, raf = 0;
		function frame() {
			['x', 'y'].forEach(function (k) {
				vel[k] = (vel[k] + (target[k] - pos[k]) * 0.07) * 0.8;
				pos[k] += vel[k];
			});
			mascot.style.transform = 'translate3d(' + (pos.x * 16).toFixed(2) + 'px,' + (pos.y * 6).toFixed(2) + 'px,0) rotate(' + (pos.x * 4.5).toFixed(2) + 'deg)';
			if (code) code.style.transform = 'translate3d(' + (pos.x * -22).toFixed(2) + 'px,' + (pos.y * -10).toFixed(2) + 'px,0)';
			if (floor) floor.style.transform = 'translateX(' + (pos.x * 14).toFixed(2) + 'px) scaleX(' + (1 - Math.abs(pos.x) * 0.1).toFixed(3) + ')';
			var busy = Math.abs(vel.x) + Math.abs(vel.y) + Math.abs(target.x - pos.x) + Math.abs(target.y - pos.y) > 0.002;
			raf = busy ? requestAnimationFrame(frame) : 0;
		}
		function aim(x, y) {
			target.x = x; target.y = y;
			if (!raf) raf = requestAnimationFrame(frame);
		}

		// Condong hanya untuk tetikus/pena; di layar sentuh maskot cukup memantul saat diketuk.
		function onMove(e) {
			if (reduce.matches || !finePointer.matches || e.pointerType === 'touch') return;
			var r = scene.getBoundingClientRect();
			aim(clamp((e.clientX - (r.left + r.width / 2)) / (window.innerWidth / 2)), clamp((e.clientY - (r.top + r.height / 2)) / (window.innerHeight / 2)));
		}
		function onLeave() { aim(0, 0); }

		var hop = null, shadow = null;
		function onTap() {
			if (reduce.matches) return;
			if (hop) hop.cancel();
			if (shadow) shadow.cancel();
			// Gepeng, melompat (ease-out naik, ease-in turun), mendarat gepeng lagi, lalu kembali. WAAPI: bisa diulang cepat.
			hop = img.animate([
				{ transform: 'none', easing: 'cubic-bezier(0.23, 1, 0.32, 1)' },
				{ transform: 'scale(1.06, 0.9)', offset: 0.16, easing: 'cubic-bezier(0.23, 1, 0.32, 1)' },
				{ transform: 'translateY(-14%) scale(0.96, 1.05)', offset: 0.48, easing: 'cubic-bezier(0.55, 0, 1, 0.45)' },
				{ transform: 'scale(1.05, 0.93)', offset: 0.74, easing: 'cubic-bezier(0.23, 1, 0.32, 1)' },
				{ transform: 'none' }
			], { duration: 620 });
			if (floor) {
				shadow = floor.animate([
					{ opacity: 1 }, { opacity: 1, offset: 0.16 }, { opacity: 0.45, offset: 0.48 }, { opacity: 1, offset: 0.74 }, { opacity: 1 }
				], { duration: 620 });
			}
		}

		window.addEventListener('pointermove', onMove, { passive: true });
		document.documentElement.addEventListener('mouseleave', onLeave);
		window.addEventListener('blur', onLeave);
		mascot.addEventListener('click', onTap);

		return function destroy() {
			window.removeEventListener('pointermove', onMove);
			document.documentElement.removeEventListener('mouseleave', onLeave);
			window.removeEventListener('blur', onLeave);
			mascot.removeEventListener('click', onTap);
			if (raf) cancelAnimationFrame(raf);
			delete scene.dataset.errMounted;
		};
	}

	// Tombol tanpa skrip inline (siap untuk CSP ketat). "Kembali" ke beranda bila tidak ada riwayat.
	document.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('[data-err-action]');
		if (!btn) return;
		if (btn.dataset.errAction === 'reload') window.location.reload();
		if (btn.dataset.errAction === 'back') {
			if (window.history.length > 1) window.history.back();
			else window.location.href = '/';
		}
	});

	window.tfErrorMascot = mount;
	function init() { document.querySelectorAll('[data-err-scene]').forEach(mount); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
