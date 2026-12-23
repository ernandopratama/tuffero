@extends('store.layouts.app', ['legacy' => false])

{{-- D-264: penilaian lewat tautan bertanda tangan dari pesan pesanan sampai. Sengaja tanpa nama, nomor HP, email, atau alamat:
     nomor tamu tidak diverifikasi (D-232), jadi pesan bisa sampai ke orang lain. --}}
@section('content')
	<script type="application/json" id="tf-review-data">{{ $site->json(['ref' => $ref, 'items' => $items, 'words' => ['review' => $c['review']]]) }}</script>
	<main class="tf-co tf-od" x-data="reviewPage">
		<div class="tf-wrap tf-co-wrap">
			<div class="tf-od-done tf-od-sub">
				<section class="tf-od-card tf-od-rate" aria-labelledby="od-rate-title">
					<h1 class="tf-od-title" id="od-rate-title">{{ $c['sections']['reviewsTitle'] }}</h1>
					<p class="tf-od-muted">{{ $c['sections']['order'] }} <strong>{{ $orderNumber }}</strong></p>
					<p class="tf-od-muted">{{ $c['review']['hint'] }}</p>
					<ul class="tf-od-rate-list">
						<template x-for="item in items" :key="item.sku">
							<li>
								<strong x-text="item.name"></strong>
								<template x-if="item.review">
									<p class="tf-od-muted"><span class="tf-od-rate-stars"><template x-for="n in 5" :key="n"><i :class="{ 'is-on': n <= item.review.rating }">{{ $site->icon('star', 18) }}</i></template></span> <span>{{ $c['review']['done'] }}</span></p>
								</template>
								<template x-if="!item.review">
									@include('store.partials.review-form', ['r' => $c['review'], 'single' => false])
								</template>
							</li>
						</template>
					</ul>
					<template x-if="pendingReviewCount">
						<div class="tf-od-rate-send">
							<button type="button" class="tf-btn" :disabled="reviewBusy === 'all'" :aria-busy="reviewBusy === 'all'" @click="sendAllReviews()">
								<span x-show="reviewBusy !== 'all'">{{ $c['review']['send'] }}</span>
								<span x-show="reviewBusy === 'all'">{{ $c['review']['sending'] }}</span>
							</button>
							<p class="tf-od-muted" x-show="manyPendingReviews">{{ $c['review']['sendAllHint'] }}</p>
						</div>
					</template>
				</section>
			</div>
		</div>
	</main>
@endsection
