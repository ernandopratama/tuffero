<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="robots" content="noindex, nofollow">
	<meta name="theme-color" content="#2B1B14">
	<title>{{ __('lock.meta') }}</title>
	<link rel="shortcut icon" type="image/webp" href="{{ asset('images/Logo/Tuffero Icon - NoBckgrnd.webp') }}">
	@fonts
	{{-- CSS menyatu: halaman ini tidak bergantung pada build Vite maupun CSS templat toko. --}}
	<style>
		:root { --brown: #2B1B14; --muted: #6D4C3D; --gold: #C6A15B; --gold-hover: #D8B978; --cream: #F6F0E5; --error: #93000A; --error-bg: #FFDAD6; --ease-out: cubic-bezier(.23, 1, .32, 1); }
		* { box-sizing: border-box; margin: 0; }
		body { min-height: 100vh; min-height: 100dvh; display: grid; grid-template-columns: minmax(0, 420px); place-content: center; padding: 72px 20px 32px; font-family: 'Be Vietnam Pro', system-ui, sans-serif; color: var(--brown); background: var(--brown) radial-gradient(ellipse 80% 60% at 50% 40%, #4A3125 0%, transparent 70%); }
		/* Kartu sebagai label kotak kue: bingkai emas di dalam, disegel logo di tepi atas. */
		main { position: relative; padding: 76px 32px 36px; text-align: center; background: var(--cream); border-radius: 20px; box-shadow: 0 24px 60px rgb(0 0 0 / .45); }
		main::before { content: ""; position: absolute; inset: 8px; border: 1px solid var(--gold); border-radius: 14px; pointer-events: none; }
		.seal { position: absolute; z-index: 1; top: 0; left: 50%; width: 104px; height: 104px; transform: translate(-50%, -50%); display: grid; place-items: center; border-radius: 50%; background: var(--cream); border: 1px solid var(--gold); box-shadow: 0 0 0 6px var(--cream), 0 0 0 7px var(--gold), 0 10px 22px rgb(0 0 0 / .3); }
		.seal img { width: 84px; height: auto; }
		h1 { font-family: 'EB Garamond', Georgia, serif; font-weight: 500; font-size: 1.875rem; line-height: 1.2; text-wrap: balance; }
		.lead { margin-top: 10px; color: var(--muted); line-height: 1.6; text-wrap: pretty; }
		form { position: relative; margin-top: 26px; text-align: left; }
		label { display: block; margin-bottom: 8px; font-size: .875rem; font-weight: 600; }
		.field { display: flex; align-items: center; background: #fff; border: 1px solid var(--muted); border-radius: 12px; }
		.field:focus-within { outline: 2px solid var(--brown); outline-offset: 2px; }
		.field.bad { border-color: var(--error); }
		input { flex: 1; min-width: 0; height: 50px; padding: 0 14px; font: inherit; font-size: 1rem; color: inherit; background: transparent; border: 0; outline: 0; }
		.eye { flex: none; width: 48px; height: 48px; display: grid; place-items: center; color: var(--muted); background: none; border: 0; border-radius: 10px; cursor: pointer; }
		.eye[aria-pressed="true"] .slash { display: none; }
		.error { margin-top: 10px; padding: 10px 12px; font-size: .875rem; line-height: 1.5; color: var(--error); background: var(--error-bg); border-radius: 10px; }
		.go { width: 100%; height: 52px; margin-top: 18px; font: inherit; font-weight: 600; color: var(--brown); background: var(--gold); border: 0; border-radius: 12px; cursor: pointer; transition: transform 160ms var(--ease-out), background-color 160ms ease; }
		.go:active { transform: scale(.97); }
		.go:disabled { opacity: .7; cursor: progress; }
		.go:focus-visible, .eye:focus-visible { outline: 2px solid var(--brown); outline-offset: 2px; }
		@media (hover: hover) { .go:hover:not(:disabled) { background: var(--gold-hover); } }
		@media (prefers-reduced-motion: no-preference) {
			main { animation: rise 320ms var(--ease-out) both; }
			.field.bad { animation: shake 280ms ease-in-out 200ms; }
		}
		@keyframes rise { from { opacity: 0; transform: translateY(10px) scale(.98); } }
		@keyframes shake { 25% { transform: translateX(-6px); } 75% { transform: translateX(6px); } }
		@media (max-width: 380px) { main { padding: 72px 22px 28px; } h1 { font-size: 1.625rem; } }
	</style>
</head>
<body>
	<main>
		<div class="seal"><img src="{{ asset('images/Logo/Tuffero Script Logo Black - NoBckgrnd.webp') }}" alt="Tuffero" width="84" height="28"></div>
		<h1>{{ __('lock.title') }}</h1>
		<p class="lead">{{ __('lock.lead') }}</p>
		<form method="post" action="/akses">
			@csrf
			<input type="hidden" name="next" value="{{ $next }}">
			<label for="password">{{ __('lock.label') }}</label>
			<div @class(['field', 'bad' => $error])>
				<input id="password" name="password" type="password" required maxlength="200" autocomplete="current-password" autocapitalize="off" spellcheck="false" autofocus @if ($error) aria-invalid="true" aria-describedby="password-error" @endif>
				<button type="button" class="eye" aria-pressed="false" aria-label="{{ __('lock.show') }}" data-show="{{ __('lock.show') }}" data-hide="{{ __('lock.hide') }}">
					<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M2 12s3.5-6.5 10-6.5S22 12 22 12s-3.5 6.5-10 6.5S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="slash" d="m4 20 16-16"/></svg>
				</button>
			</div>
			@if ($error)
				<p class="error" id="password-error" role="alert">{{ $error }}</p>
			@endif
			<button class="go" type="submit" data-busy="{{ __('lock.busy') }}">{{ __('lock.submit') }}</button>
		</form>
	</main>
	<script nonce="{{ Vite::cspNonce() }}">
		(function () {
			var input = document.getElementById('password'), eye = document.querySelector('.eye'), go = document.querySelector('.go'), label = go.textContent;
			eye.addEventListener('click', function () {
				var show = input.type === 'password';
				input.type = show ? 'text' : 'password';
				eye.setAttribute('aria-pressed', show);
				eye.setAttribute('aria-label', show ? eye.dataset.hide : eye.dataset.show);
			});
			document.querySelector('form').addEventListener('submit', function () { go.disabled = true; go.textContent = go.dataset.busy; });
			addEventListener('pageshow', function () { go.disabled = false; go.textContent = label; });
		})();
	</script>
</body>
</html>
