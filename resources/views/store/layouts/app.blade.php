<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
	@include('store.partials.seo')
	@if ($pwaStore ?? false)
		{{-- D-144: aplikasi terpasang hanya ditawarkan ke pelanggan yang sudah masuk. --}}
		<link rel="manifest" href="/manifest.webmanifest">
		<meta name="theme-color" content="#2B1B14">
		<meta name="apple-mobile-web-app-capable" content="yes">
		<meta name="mobile-web-app-capable" content="yes">
		<meta name="apple-mobile-web-app-title" content="Tuffero">
		<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
		<link rel="apple-touch-icon" href="{{ asset('images/pwa/store-apple-180.png') }}?v=2">
	@endif
	<link rel="shortcut icon" type="image/x-icon" href="{{ asset('images/Logo/Tuffero Icon - NoBckgrnd.webp') }}">
	{{-- Halaman bertanda 'legacy' => false (keranjang, checkout, akun, dll.) tidak memakai animasi templat: tanpa jQuery, GSAP, Swiper, dan CSS pendampingnya. Bootstrap dan custom.css tetap, karena tata letak masih bergantung pada keduanya. --}}
	@php $tfLegacy = $legacy ?? true; @endphp
	<link href="{{ asset('css/bootstrap.min.css') }}?v={{ filemtime(public_path('css/bootstrap.min.css')) }}" rel="stylesheet" media="screen">
	@if ($tfLegacy)
		<link rel="stylesheet" href="{{ asset('css/swiper-bundle.min.css') }}?v={{ filemtime(public_path('css/swiper-bundle.min.css')) }}">
		{{-- Tidak menghambat render (media="print"): baru dipakai function.js, jadi legacy.js mengaktifkannya dan menunggunya sebelum function.js. --}}
		<link href="{{ asset('css/animate.css') }}?v={{ filemtime(public_path('css/animate.css')) }}" rel="stylesheet" media="print" data-tf-defer>
		<link rel="stylesheet" href="{{ asset('css/magnific-popup.css') }}?v={{ filemtime(public_path('css/magnific-popup.css')) }}" media="print" data-tf-defer>
		<link rel="stylesheet" href="{{ asset('css/mousecursor.css') }}?v={{ filemtime(public_path('css/mousecursor.css')) }}" media="print" data-tf-defer>
	@endif
	<link href="{{ asset('css/custom.css') }}?v={{ filemtime(public_path('css/custom.css')) }}" rel="stylesheet" media="screen">
	<link href="{{ asset('css/tuffero-landing.css') }}?v={{ filemtime(public_path('css/tuffero-landing.css')) }}" rel="stylesheet" media="screen">
	<link href="{{ asset('css/tuffero-loader.css') }}?v={{ filemtime(public_path('css/tuffero-loader.css')) }}" rel="stylesheet">

	@fonts
	{{-- Versi berkas public/js (waktu ubah) untuk resources/js/legacy.js, yang memuat jQuery dan plugin templat secara dinamis. --}}
	<script nonce="{{ Vite::cspNonce() }}">window.tufferoLegacy = @json($tfLegacy);@if ($tfLegacy) window.tufferoAssetV = @json(collect(glob(public_path('js/*.js')))->mapWithKeys(fn ($file) => [basename($file) => filemtime($file)]));@endif</script>
	<script src="{{ asset('js/tuffero-loader.js') }}?v={{ filemtime(public_path('js/tuffero-loader.js')) }}" defer></script>
	<noscript><style>.tf-page-loader, .tuffero-loader { display: none !important; } .wow { visibility: visible !important; } .tf-cat-card[hidden] { display: flex !important; }</style></noscript>
	<script nonce="{{ Vite::cspNonce() }}">
	// Loader halaman toko. Dua loader, satu per muat halaman:
	// - hari ini belum pernah: preloader logo (js/tuffero-loader.js), sekali saja per hari (localStorage, tanggal lokal);
	// - selebihnya: loader "LOADING" pada setiap muat halaman (klik tautan, refresh, URL langsung) sampai skrip template siap.
	// Kelas dipasang sebelum paint pertama. window.tufferoLoaded dibaca legacy.js dan store/home.js.
	(function () {
		var html = document.documentElement, KEY = 'tf-page-nav', DAY = 'tuffero-loader-day', MIN_MS = 150, MAX_MS = 3000;
		var d = new Date(), pad = function (n) { return (n < 10 ? '0' : '') + n; };
		var today = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
		window.tufferoLoaderDay = { key: DAY, today: today };
		var seen;
		try { seen = localStorage.getItem(DAY) === today; } catch (e) {
			try { seen = sessionStorage.getItem(DAY) === today; } catch (e2) { seen = true; /* penyimpanan diblokir: pakai loader ringan */ }
		}
		var hide = function () { html.classList.remove(KEY); };
		// HP dan tablet (di bawah 1024px): loader "LOADING" tidak ditampilkan; pindah halaman memakai efek geser (View Transitions, css/tuffero-landing.css). Preloader logo harian tetap.
		var compact = matchMedia('(max-width: 1023px)').matches;
		if (!seen) {
			html.classList.add('tf-first');
		} else {
			if (!compact) html.classList.add(KEY);
			var finish;
			window.tufferoLoaded = new Promise(function (resolve) { finish = function () { hide(); resolve(); }; });
			addEventListener('tuffero:app-ready', function () { setTimeout(finish, Math.max(0, MIN_MS - performance.now())); }, { once: true });
			setTimeout(finish, MAX_MS);
		}
		// Fase bubble: tautan yang ditangani popup sudah defaultPrevented dan dilewati.
		document.addEventListener('click', function (e) {
			var a = e.target.closest && e.target.closest('a[href]');
			if (compact || !a || e.defaultPrevented || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.target === '_blank' || a.hasAttribute('download')) return;
			var to = new URL(a.href, location.href);
			if (to.origin !== location.origin || (to.pathname === location.pathname && to.search === location.search) || /^\/(login|admin)|\.[a-z0-9]+$/i.test(to.pathname)) return;
			html.classList.add(KEY);
			setTimeout(hide, 8000);
		});
		// Kembali lewat tombol Back (bfcache): halaman lama dipulihkan apa adanya, jadi loader harus ditutup.
		addEventListener('pageshow', function (e) { if (e.persisted) hide(); });
		// Efek geser: tombol kembali di halaman (a[data-tf-back]) dan tombol Back browser menggeser dari kiri, selain itu dari kanan.
		// Tombol kembali di halaman ditandai lewat sessionStorage (berlaku 10 detik), jadi juga bekerja di Safari tanpa Navigation API.
		var BACK = 'tf-nav-back';
		document.addEventListener('click', function (e) {
			var a = e.target.closest && e.target.closest('a[data-tf-back]');
			if (!a || e.defaultPrevented) return;
			try { sessionStorage.setItem(BACK, String(Date.now())); } catch (err) { /* abaikan */ }
		});
		addEventListener('pagereveal', function (e) {
			var mark = null;
			try { mark = sessionStorage.getItem(BACK); sessionStorage.removeItem(BACK); } catch (err) { /* abaikan */ }
			var act = window.navigation && navigation.activation;
			var back = (mark && Date.now() - Number(mark) < 10000) || (act && act.navigationType === 'traverse' && act.from && act.entry.index < act.from.index);
			if (!e.viewTransition || !back) return;
			html.classList.add(BACK);
			e.viewTransition.finished.finally(function () { html.classList.remove('tf-nav-back'); });
		});
	})();
	</script>
	@vite(['resources/css/app.css', 'resources/js/store.js'])
</head>
<body @if ($inApp ?? false) class="tf-in-app" @endif>
	@include('store.partials.loaders')
	<script type="application/json" id="tf-store-data">{{ $site->json(['cartCount' => $cartCount, 'toast' => trans('store.toast'), 'zoom' => trans('store.photoZoom'), 'cart' => \Illuminate\Support\Arr::only($pg['cart'], ['added', 'removed', 'addUnavailable', 'addFailed', 'updateFailed'])] + (($inApp ?? false) ? ['app' => [
		// D-224: hanya di aplikasi toko. Client ID Google bukan rahasia; dipakai SDK login native di HP.
		'customer' => $storeUser !== null && $storeRole === null,
		'locale' => $locale,
		'googleWeb' => config('services.google.client_id'),
		'googleIos' => config('services.mobile_app.google_ios_client_id'),
		'apple' => \App\Services\Auth\AppleSignIn::enabled(),
		'words' => trans('store.nativeApp'),
	]] : [])) }}</script>
	<div class="tf" @yield('root')>
		@include('store.partials.header', ['mainbar' => $mainbar ?? true])
		@yield('content')
		@if ($footer ?? true)
			@include('store.partials.footer')
		@endif
		<button type="button" class="tf-top" aria-label="{{ $t['aria']['top'] }}" inert>
			<svg class="tf-top-icon" viewBox="0 0 384 512" aria-hidden="true"><path d="M214.6 41.4c-12.5-12.5-32.8-12.5-45.3 0l-160 160c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L160 141.2V448c0 17.7 14.3 32 32 32s32-14.3 32-32V141.2L329.4 246.6c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3l-160-160z"></path></svg>
			<span class="tf-top-label" aria-hidden="true">{{ $t['aria']['top'] }}</span>
		</button>
		@if (($mainbar ?? true) && ($bottomNav ?? true))
			@include('store.partials.bottom-nav')
		@endif
		@include('store.partials.chat')
		@include('store.partials.toast')
	</div>
</body>
</html>
