@php
	// Navbar bawah, hanya tampil di smartphone (di bawah 768px, lewat CSS). Tablet dan desktop tetap memakai header.
	$bnPath = '/'.ltrim(request()->path(), '/');
	$bnAccount = $storeRole ? '/admin' : ($storeUser ? $site->route('profile') : $site->route('account'));
	$bnTabs = [
		['/', 'home', $t['nav'][0], $bnPath === '/'],
		[$site->route('products'), 'basket', $t['nav'][3], str_starts_with($bnPath, $site->route('products'))],
		[$site->route('cart'), 'bag', $t['aria']['cart'], $bnPath === $site->route('cart')],
		[$bnAccount, 'user', $t['aria']['account'], $bnPath === $site->route('account') || str_starts_with($bnPath, $site->route('profile'))],
	];
	// Menu cepat dalam dua kelompok. Tautan tanpa alamat (null) = tombol pembuka Chat CS.
	$bnGroups = [
		[$t['bnav']['groupShop'], [
			[$site->route('promos'), 'gift', $t['nav'][4]],
			[$site->route('vouchers'), 'ticket', $t['bnav']['vouchers']],
			[$site->route('track'), 'truck', $t['top']['track']],
			[null, 'chat', $t['bnav']['chat']],
		]],
		[$t['bnav']['groupAbout'], [
			[$site->route('about'), 'info', $t['nav'][1]],
			[$site->route('services'), 'chef', $t['nav'][2]],
			[$site->route('gallery'), 'image', $t['nav'][6]],
			[$site->route('contact'), 'phone', $t['nav'][7]],
		]],
	];
@endphp
<div x-data="bottomNav" style="display: contents">
	<div class="tf-bnav-scrim" :class="open ? 'is-on' : ''" aria-hidden="true" @click="close"></div>
	{{-- Bilah tab penuh di bawah layar (pola toko HP umum): 4 tautan + tab "Menu cepat" yang membuka panel sebagai bottom sheet. --}}
	<div class="tf-bnav" :class="open ? 'is-open' : ''">
		<div x-ref="panel" id="tf-bnav-panel" class="tf-bnav-panel" role="dialog" aria-modal="true" aria-label="{{ $t['bnav']['panel'] }}" tabindex="-1" inert :inert="!open">
			{{-- Pegangan: geser ke bawah untuk menutup. Tetap bisa ditutup lewat latar, tab Menu cepat, atau Escape. --}}
			<div class="tf-bnav-grip" aria-hidden="true" @pointerdown="dragStart" @pointermove="dragMove" @pointerup="dragEnd" @pointercancel="dragEnd"></div>
			<form class="tf-bnav-search" role="search" action="{{ $site->route('products') }}">
				{{ $site->lineIcon('search', 18) }}
				<input type="search" name="q" autocomplete="off" enterkeyhint="search" placeholder="{{ $t['search']['placeholder'] }}" aria-label="{{ $t['aria']['search'] }}">
				<button type="submit" aria-label="{{ $t['search']['submit'] }}">{{ $site->lineIcon('arrowRight', 18) }}</button>
			</form>
			@foreach ($bnGroups as $gi => [$groupTitle, $groupLinks])
				<section class="tf-bnav-group" aria-labelledby="tf-bnav-group-{{ $gi }}">
					<h2 id="tf-bnav-group-{{ $gi }}" class="{{ $gi === 0 ? 'visually-hidden' : 'tf-bnav-group-title' }}">{{ $groupTitle }}</h2>
					{{-- Belanja: kartu Promo dan Voucher (tiket) besar, lalu dua kartu mendatar. Tentang: daftar ringkas dua kolom. --}}
					<ul class="{{ $gi === 0 ? 'tf-bnav-cards' : 'tf-bnav-list' }}">
						@foreach ($groupLinks as [$href, $icon, $label])
							<li>
								@if ($href)
									<a href="{{ $href }}" class="tf-bnav-tile" @click="go"@if ($bnPath === $href) aria-current="page"@endif><span>{{ $site->lineIcon($icon, 20) }}</span>{{ $label }}</a>
								@else
									<button type="button" class="tf-bnav-tile" @click="openChat"><span>{{ $site->lineIcon($icon, 20) }}</span>{{ $label }}</button>
								@endif
							</li>
						@endforeach
					</ul>
				</section>
			@endforeach
			<div class="tf-bnav-foot">
				<div class="tf-bnav-lang" role="group" aria-label="{{ $t['aria']['lang'] }}">
					@foreach ($locales as $code)
						<button type="button" data-set-locale="{{ $code }}" lang="{{ $code }}" aria-pressed="{{ $locale === $code ? 'true' : 'false' }}">{{ strtoupper($code) }}</button>
					@endforeach
				</div>
				@if ($storeUser)
					{{-- From Uiverse.io by vinodjangid07 - https://uiverse.io/vinodjangid07/thin-duck-22
					     MIT License, Copyright (c) vinodjangid07 (Vinod Jangid)
					     Disesuaikan: layar sentuh ketuk pertama membuka label, ketuk kedua keluar (signOutTap). --}}
					<button type="button" class="tf-bnav-out" :class="outArmed ? 'is-armed' : ''" @click="signOutTap">
						<span class="tf-bnav-out-sign" aria-hidden="true"><svg viewBox="0 0 512 512"><path d="M377.9 105.9L500.7 228.7c7.2 7.2 11.3 17.1 11.3 27.3s-4.1 20.1-11.3 27.3L377.9 406.1c-6.4 6.4-15 9.9-24 9.9c-18.7 0-33.9-15.2-33.9-33.9l0-62.1-128 0c-17.7 0-32-14.3-32-32l0-64c0-17.7 14.3-32 32-32l128 0 0-62.1c0-18.7 15.2-33.9 33.9-33.9c9 0 17.6 3.6 24 9.9zM160 96L96 96c-17.7 0-32 14.3-32 32l0 256c0 17.7 14.3 32 32 32l64 0c17.7 0 32 14.3 32 32s-14.3 32-32 32l-64 0c-53 0-96-43-96-96L0 128C0 75 43 32 96 32l64 0c17.7 0 32 14.3 32 32s-14.3 32-32 32z"></path></svg></span>
						<span class="tf-bnav-out-text">{{ $t['account']['signOut'] }}</span>
					</button>
				@endif
			</div>
			<p x-show="signOutFailed" class="tf-account-error" role="alert" style="display: none">{{ $t['account']['signOutFailed'] }}</p>
		</div>
		<nav class="tf-bnav-tabs" aria-label="{{ $t['bnav']['label'] }}">
			@foreach ($bnTabs as [$href, $icon, $label, $active])
				<a href="{{ $href }}" class="tf-bnav-tab" @click="go"@if ($active) aria-current="page"@endif>
					<span class="tf-bnav-ico">
						{{-- Tab Keranjang memakai ikon keranjang yang sama dengan header. --}}
						{{ $icon === 'bag' ? $site->icon('shopping_bag', 24) : $site->lineIcon($icon, 24) }}
						@if ($icon === 'bag')
							<span class="tf-bnav-count" x-show="$store.cart.count" x-text="$store.cart.count" @if (! $cartCount) style="display: none" @endif>{{ $cartCount ?: '' }}</span>
						@endif
					</span>
					<span class="tf-bnav-label">{{ $label }}</span>
				</a>
			@endforeach
			<button x-ref="fab" type="button" class="tf-bnav-tab" :class="open ? 'is-on' : ''" aria-controls="tf-bnav-panel" aria-expanded="false" :aria-expanded="open" @click="toggle">
				<span class="tf-bnav-ico">{{ $site->lineIcon('grid', 24) }}</span>
				<span class="tf-bnav-label">{{ $t['bnav']['panel'] }}</span>
			</button>
		</nav>
	</div>
</div>
