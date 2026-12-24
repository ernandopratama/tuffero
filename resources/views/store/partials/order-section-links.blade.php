{{-- D-252: retur/refund dan penilaian punya halaman sendiri; di rincian pesanan hanya ringkasan dan tautannya. Token tamu di fragmen URL ikut dibawa. --}}
<template x-if="returnCards.length">
	{{-- Seluruh kartu adalah tautan; cokelat tua supaya beda dari kartu putih di sekitarnya. --}}
	<a :href="subHref('retur')" class="tf-od-card tf-od-claim">
		<span class="tf-od-claim-ico" aria-hidden="true">{{ $site->lineIcon('receipt', 24) }}</span>
		<div class="tf-od-claim-text">
			<div class="tf-od-claim-head">
				<h2>{{ $c['sections']['returnsTitle'] }}</h2>
				<span class="tf-od-claim-count" x-text="returnsCountText"></span>
			</div>
			<p>{{ $c['sections']['returnsHint'] }}</p>
		</div>
		<span class="tf-od-claim-go" aria-hidden="true">{{ $site->lineIcon('arrowRight', 20) }}</span>
	</a>
</template>
@if ($reviews)
	<template x-if="reviewItems.length">
		<section class="tf-od-card tf-od-jump" aria-labelledby="od-jump-reviews">
			<div>
				<h2 class="tf-od-h2" id="od-jump-reviews">{{ $site->icon('star', 20) }} {{ $c['sections']['reviewsTitle'] }}</h2>
				<p class="tf-od-muted" x-text="reviewsStatusText"></p>
			</div>
			<a :href="subHref('penilaian')" :class="pendingReviewCount ? 'tf-btn' : 'tf-od-ghost'" x-text="pendingReviewCount ? words.sections.reviewsOpen : words.sections.reviewsSeen"></a>
		</section>
	</template>
@endif
