{{-- Peta titik rumah (checkout dan Alamat Saya). $prefix: awalan id; $words: teks checkout; $required: tampilkan tanda * (checkout mewajibkan titik bila peta tampil); $gpsOutside: tombol GPS dipasang halaman sendiri (checkout: sejajar judul Alamat Pengiriman). Logika di resources/js/store/addressPicker.js. --}}
<div class="tf-map">
	<p class="tf-map-title" id="{{ $prefix }}-map-title">{{ $words['map']['title'] }}@if (! empty($required))<span class="tf-req" aria-hidden="true">*</span>@endif</p>
	<p class="tf-field-hint">{{ $words['map']['hint'] }}</p>
	{{-- Satu ketukan lebih mudah daripada menggeser pin, terutama bagi pembeli lanjut usia. Tetap tampil walau peta gagal dimuat. --}}
	@if (empty($gpsOutside))
		@include('store.partials.gps-button')
	@endif
	<template x-if="!mapFailed">
		<div class="tf-map-stage">
			<div class="tf-map-canvas" role="application" aria-labelledby="{{ $prefix }}-map-title" aria-roledescription="{{ $words['map']['label'] }}" x-init="mountMap($el)"></div>
			{{-- Selubung saat mencari alamat atau lokasi: peta tertutup abu-abu tipis dan tidak bisa disentuh sampai pencarian selesai. --}}
			<div class="tf-map-busy" x-show="pinFinding" role="status" style="display: none">
				@include('store.partials.dot-wave')
				<span x-text="mapBusyText"></span>
			</div>
		</div>
	</template>
	<template x-if="mapFailed"><p class="tf-shop-issue" role="alert">{{ $words['map']['failed'] }}</p></template>
	<template x-if="hasPinText">
		<div class="tf-map-address" aria-live="polite">
			{{ $site->lineIcon('pin', 20) }}
			<div><small>{{ $words['map']['pinAddress'] }}</small><p x-text="pinText"></p></div>
		</div>
	</template>
	<template x-if="invalid('latitude')"><p class="tf-shop-issue" role="alert" x-text="errorFor('latitude')"></p></template>
	<small class="tf-map-credit">{{ $words['map']['credit'] }}</small>
</div>
