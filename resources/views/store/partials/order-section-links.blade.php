{{-- D-252: retur/refund dan penilaian punya halaman sendiri; di rincian pesanan hanya ringkasan dan tautannya. Token tamu di fragmen URL ikut dibawa. --}}
<template x-if="returnCards.length">
	<section class="tf-od-card tf-od-jump" aria-labelledby="od-jump-returns">
		<div>
			<h2 class="tf-od-h2" id="od-jump-returns">{{ $site->lineIcon('receipt', 20) }} {{ $c['sections']['returnsTitle'] }}</h2>
			<p class="tf-od-muted"><span x-text="returnsCountText"></span>. {{ $c['sections']['returnsHint'] }}</p>
		</div>
		<a :href="subHref('retur')" class="tf-od-ghost">{{ $c['sections']['returnsOpen'] }}</a>
	</section>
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
