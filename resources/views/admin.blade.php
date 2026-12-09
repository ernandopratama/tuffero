<!DOCTYPE html>
<html lang="id">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
	<meta name="robots" content="noindex, nofollow">
	<title>Admin Tuffero</title>
	@if (\App\Support\PwaApp::forStaff(auth()->user()))
		{{-- D-144: aplikasi admin hanya ditawarkan ke staf yang sudah masuk; halaman masuk tidak memuatnya. --}}
		<link rel="manifest" href="/admin/manifest.webmanifest">
		<meta name="theme-color" content="#2B1B14">
		<meta name="apple-mobile-web-app-capable" content="yes">
		<meta name="mobile-web-app-capable" content="yes">
		<meta name="apple-mobile-web-app-title" content="Tuffero Admin">
		<meta name="apple-mobile-web-app-status-bar-style" content="default">
		<link rel="apple-touch-icon" href="{{ asset('images/pwa/admin-apple-180.png') }}?v=2">
	@endif
	{{-- Penanda untuk SPA: InstallAppCard hanya memeriksa manifest bila saklar menyala, dan stores/auth.js hanya bertanya /auth/user bila ada sesi. Keduanya mencegah 404/401 di konsol. --}}
	@if (\App\Support\PwaApp::enabled(\App\Support\PwaApp::ADMIN))
		<meta name="tf-admin-pwa" content="1">
	@endif
	@auth
		<meta name="tf-session" content="1">
	@endauth
	<link rel="shortcut icon" type="image/x-icon" href="{{ asset('images/Logo/Tuffero Icon - NoBckgrnd.webp') }}">
	{{-- D-171: pasang tema sebelum paint pertama supaya mode gelap tidak berkedip terang. Aturan sama dengan composables/useTheme.js. --}}
	<script nonce="{{ Vite::cspNonce() }}">
	(function () {
		var path = location.pathname, choice = null;
		try { choice = localStorage.getItem('tf_admin_theme'); } catch (e) {}
		var dark = choice === 'dark' || (choice !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches);
		if (!/^\/admin(\/|$)/.test(path) || /^\/admin\/(label|label-massal|daftar-ambil)(\/|$)/.test(path)) dark = false;
		document.documentElement.dataset.theme = dark ? 'dark' : 'light';
	})();
	</script>
	@fonts
	@vite(['resources/css/admin.css', 'resources/js/app.js'])
</head>
<body>
	<div id="app"></div>
</body>
</html>
