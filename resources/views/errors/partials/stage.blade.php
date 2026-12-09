{{-- Isi halaman galat: angka raksasa di belakang, maskot 3D berdiri di depannya, lalu judul, teks, dan tombol. Dipakai errors/layout dan toko (404). --}}
{{-- Gerak di public/css/tuffero-error.css; maskot miring ikut kursor dan memantul saat diketuk lewat public/js/tuffero-error.js. --}}
@php
	$code = (string) $code;
	// mood: gerak diam maskot. breathe (bawaan), pant (lelah/menahan beban), wobble (pusing), sleep (tidur).
	// fx: partikel berulang yang menyambung properti pose (lihat .err-fx di CSS); glyph untuk fx float, oy = tinggi kepala (%) untuk fx drop.
	$pages = [
		'400' => ['mood' => 'breathe', 'fx' => 'float', 'glyph' => '?', 'actions' => ['reload', 'home']],
		'401' => ['mood' => 'breathe', 'fx' => 'twinkle', 'actions' => ['login', 'home']],
		'402' => ['mood' => 'breathe', 'fx' => 'coin', 'actions' => ['lookup', 'home']],
		'403' => ['mood' => 'breathe', 'fx' => 'dust', 'actions' => ['home']],
		'404' => ['mood' => 'breathe', 'fx' => 'float', 'glyph' => '?', 'actions' => ['home', 'products']],
		'405' => ['mood' => 'breathe', 'fx' => 'float', 'glyph' => '×', 'actions' => ['back', 'home']],
		'408' => ['mood' => 'breathe', 'fx' => 'sand', 'actions' => ['reload', 'home']],
		'409' => ['mood' => 'breathe', 'fx' => 'crumb', 'actions' => ['reload', 'home']],
		'410' => ['mood' => 'breathe', 'fx' => 'dust', 'actions' => ['products', 'home']],
		'413' => ['mood' => 'pant', 'fx' => 'drop', 'oy' => 52, 'actions' => ['back', 'home']],
		'419' => ['mood' => 'breathe', 'fx' => 'float', 'glyph' => '!', 'actions' => ['home', 'cart']],
		'422' => ['mood' => 'breathe', 'fx' => 'dust', 'actions' => ['back', 'home']],
		'429' => ['mood' => 'pant', 'fx' => 'drop', 'oy' => 24, 'actions' => ['reload', 'home']],
		'500' => ['mood' => 'wobble', 'fx' => 'twinkle', 'actions' => ['reload', 'home']],
		'502' => ['mood' => 'breathe', 'fx' => 'spark', 'actions' => ['reload', 'home']],
		'503' => ['mood' => 'sleep', 'fx' => 'zzz', 'actions' => ['reload']],
		'504' => ['mood' => 'sleep', 'fx' => 'dust', 'actions' => ['reload', 'home']],
	];
	$page = $pages[$code] ?? $pages['404'];
	$hrefs = ['home' => '/', 'products' => '/produk', 'cart' => '/keranjang', 'login' => '/masuk', 'lookup' => '/cek-pesanan'];
	$pose = 'images/mascot/pose/tuffero-'.(isset($pages[$code]) ? $code : '404').'.webp';
	[$poseW, $poseH] = @getimagesize(public_path($pose)) ?: [400, 640];
	$retry = in_array($code, ['429', '503'], true) ? (int) ($retryAfter ?? 0) : 0;
	// Posisi partikel dalam % kotak maskot: [x, y, jeda detik, skala]. Sebagian sengaja di luar kotak (kiri/kanan maskot).
	$ambient = [[-14, 52, 0, 1], [108, 36, 1.1, 0.9], [-6, 18, 2.2, 0.8], [112, 66, 3, 1], [18, -6, 1.6, 0.8], [86, -4, 2.7, 0.9], [-18, 78, 3.6, 0.85], [104, 8, 0.5, 0.8], [-22, 34, 0.8, 0.9], [118, 50, 1.9, 0.85], [50, -12, 3.2, 0.8], [-10, 94, 2.5, 0.75]];
	$oy = $page['oy'] ?? 24;
	$slots = match ($page['fx']) {
		'float' => array_slice($ambient, 0, 10),
		'sand', 'crumb' => [[-10, 20, 0, 1], [110, 10, 0.6, 0.9], [-4, 44, 1.2, 0.8], [106, 40, 0.3, 1], [14, -4, 0.9, 0.9], [90, -2, 1.5, 0.8], [-18, 8, 0.45, 0.9], [118, 26, 1.05, 0.85], [30, -10, 1.35, 0.8], [72, -8, 0.15, 1]],
		'drop' => [[34, $oy, 0, 1, -1], [66, $oy, 0.4, 0.9, 1], [30, $oy + 6, 0.8, 0.8, -1], [70, $oy + 4, 1.2, 1, 1], [38, $oy - 4, 0.2, 0.85, -1], [62, $oy - 2, 1, 0.9, 1]],
		'zzz' => [[92, 4, 0, 0.8], [92, 4, 0.8, 1], [92, 4, 1.6, 1.15], [92, 4, 2.4, 1.3]],
		'spark' => [[47, 57, 0, 1, 1], [55, 52, 0.5, 0.8, -1], [43, 51, 0.9, 0.7, 1], [53, 61, 1.3, 0.9, -1], [50, 48, 0.25, 0.8, 1], [41, 60, 1.1, 0.9, -1]],
		default => $ambient,
	};
	$glyph = $page['fx'] === 'zzz' ? 'z' : ($page['glyph'] ?? '');
@endphp
<main class="err" data-mood="{{ $page['mood'] }}">
	<div class="err-scene" data-err-scene>
		<p class="err-code" role="img" aria-label="{{ trans('errors.code', ['code' => $code], $loc) }}">
			@foreach (str_split($code) as $digit)
				<span aria-hidden="true" style="--i: {{ $loop->index }}">{{ $digit }}</span>
			@endforeach
		</p>
		<span class="err-floor" aria-hidden="true"></span>
		<div class="err-mascot" data-err-mascot aria-hidden="true">
			<div class="err-mascot-drop">
				<img class="err-mascot-img" src="{{ asset($pose) }}" alt="" width="{{ $poseW }}" height="{{ $poseH }}" decoding="async" fetchpriority="high" draggable="false">
			</div>
			<span class="err-fx" data-fx="{{ $page['fx'] }}">
				@foreach ($slots as $p)
					<i style="--x: {{ $p[0] }}%; --y: {{ $p[1] }}%; --d: {{ $p[2] }}s; --s: {{ $p[3] }}; --dx: {{ $p[4] ?? ($loop->odd ? 1 : -1) }}">{{ $glyph }}</i>
				@endforeach
			</span>
		</div>
	</div>
	<section class="err-copy" aria-labelledby="err-title">
		<h1 id="err-title" class="err-title">{{ trans("errors.$code.title", [], $loc) }}</h1>
		<p class="err-text">{{ trans("errors.$code.text", [], $loc) }}@if ($retry > 0) {{ trans('errors.retry_in', ['seconds' => $retry], $loc) }}@endif</p>
		<div class="err-actions">
			@foreach ($page['actions'] as $key)
				@if (in_array($key, ['reload', 'back'], true))
					<button type="button" class="err-btn {{ $loop->first ? 'is-primary' : '' }}" data-err-action="{{ $key }}">{{ trans("errors.$key", [], $loc) }}</button>
				@else
					<a href="{{ $hrefs[$key] }}" class="err-btn {{ $loop->first ? 'is-primary' : '' }}">{{ trans("errors.$key", [], $loc) }}</a>
				@endif
			@endforeach
		</div>
	</section>
</main>
<script src="{{ asset('js/tuffero-error.js') }}?v={{ @filemtime(public_path('js/tuffero-error.js')) }}" defer></script>
