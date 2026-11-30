{{-- Pengajuan pembatalan pesanan (D-043, D-044); logika di orderPage (resources/js/store/shop.js). --}}
{{-- Formulirnya ada di modal (order-cancel-modal); di sini hanya status pengajuan. $withForm = false menyembunyikan kartu sampai ada pengajuan. --}}
<template x-if="{{ ($withForm ?? true) ? 'showCancel' : 'order.cancellation' }}">
	<section class="tf-od-card">
		<h2 class="tf-od-h2 is-ruled">{{ $c['cancel']['title'] }}</h2>
		<template x-if="order.cancellation">
			<div style="display: contents">
				<p class="tf-shop-note">{{ $c['cancel']['number'] }}: <strong x-text="order.cancellation.request_number"></strong></p>
				<p class="tf-shop-note" role="status" x-text="cancelStatus"></p>
				<template x-if="order.cancellation.rejection_reason"><p class="tf-shop-note" x-text="order.cancellation.rejection_reason"></p></template>
				{{-- Hubungi CS: pesan templat sudah memuat nomor pesanan dan nomor pengajuan. --}}
				<template x-if="cancelOpen && hasContact">
					<div class="tf-od-cs">
						<p class="tf-od-cs-title">{{ $c['cancel']['contactTitle'] }}</p>
						<div class="tf-od-cs-actions">
							<template x-if="contactWhatsapp"><a :href="contactWhatsapp" target="_blank" rel="noopener noreferrer" class="tf-od-cs-btn is-wa">{{ $site->lineIcon('whatsapp', 20) }}<span>{{ $c['cancel']['contactWhatsapp'] }}</span></a></template>
							<template x-if="contactEmail"><a :href="contactEmail" class="tf-od-cs-btn">{{ $site->lineIcon('mail', 20) }}<span>{{ $c['cancel']['contactEmail'] }}</span></a></template>
						</div>
					</div>
				</template>
			</div>
		</template>
	</section>
</template>
