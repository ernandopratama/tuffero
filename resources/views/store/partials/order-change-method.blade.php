{{-- Ganti metode bayar (Midtrans): kode bayar lama ditutup, lalu jendela bayar dibuka lagi untuk pesanan yang sama. Logika di orderPage (resources/js/store/shop.js). --}}
@php($m = $c['changeMethod'])
<template x-if="order.can_change_method">
	<div style="display: contents">
		<button type="button" class="tf-od-outline" aria-haspopup="dialog" @click="openChangeMethod">{{ $m['button'] }}</button>
		<dialog x-ref="changeMethodDialog" class="tf-cmodal" aria-labelledby="cm-title" @click="changeMethodBackdrop">
			<div class="tf-cmodal-sheet">
				<header>
					<span class="tf-cmodal-icon" aria-hidden="true">{{ $site->lineIcon('alert', 22) }}</span>
					<div>
						<h2 id="cm-title">{{ $m['title'] }}</h2>
						<p>{{ $m['lead'] }}</p>
					</div>
					<button type="button" class="tf-voucher-close" aria-label="{{ $m['close'] }}" @click="closeChangeMethod">&times;</button>
				</header>
				<div class="tf-cmodal-body">
					<template x-if="changeMethodError"><p class="tf-shop-issue" role="alert" x-text="changeMethodError"></p></template>
				</div>
				<footer>
					<button type="button" class="tf-od-outline" @click="closeChangeMethod">{{ $m['back'] }}</button>
					<button type="button" class="tf-btn" :disabled="changeMethodBusy" :aria-busy="changeMethodBusy" @click="changeMethod">{{ $m['confirm'] }}</button>
				</footer>
			</div>
		</dialog>
	</div>
</template>
