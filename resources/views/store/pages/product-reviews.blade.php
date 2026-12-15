@extends('store.layouts.app', ['legacy' => false])

{{-- Semua ulasan pembeli satu produk (StorefrontController::productReviews). Hanya ulasan yang tampil; tanpa nama penuh, kontak, atau nomor pesanan. --}}
@section('content')
	@php($name = $x['name'][$locale])
	<main class="tf-wrap tf-shop tf-rvp">
		<div class="tf-rvp-head">
			@if ($x['photos'])
				<img src="{{ $x['photos'][0]['src'] }}" alt="" width="72" height="72" decoding="async">
			@endif
			<div>
				<h1>{{ $p['allReviewsTitle'] }}</h1>
				<a href="{{ $x['path'] }}">{{ $name }} · {{ $p['backToProduct'] }}</a>
			</div>
		</div>

		<section class="tf-pd-card" aria-label="{{ $p['allReviewsTitle'] }}">
			@if ($rating)
				@php($ratingText = str_replace('.', $locale === 'id' ? ',' : '.', number_format($rating['avg'], 1)))
				<div class="tf-pd-score">
					<div class="tf-pd-score-num"><strong>{{ $ratingText }}</strong><span>{{ $p['reviewsOutOf'] }}</span></div>
					<div>
						<span class="tf-stars-bar is-lg" style="--pct: {{ ($rating['avg'] / 5) * 100 }}%" role="img" aria-label="{{ $ratingText }} {{ $p['reviewsOutOf'] }}"><i>@for ($n = 0; $n < 5; $n++){{ $site->icon('star', 22) }}@endfor</i><b>@for ($n = 0; $n < 5; $n++){{ $site->icon('star', 22) }}@endfor</b></span>
						<p>{{ $site->fill($p['buyerCount'], ['n' => $rating['count']]) }}</p>
					</div>
				</div>
			@endif

			@if ($reviews->isEmpty())
				<p class="tf-pd-source">{{ $p['buyerEmpty'] }}</p>
			@else
				<ul class="tf-pd-reviews">
					@foreach ($reviews as $r)
						@include('store.partials.buyer-review', ['r' => $r])
					@endforeach
				</ul>
			@endif

			@if ($reviews->lastPage() > 1)
				<nav class="tf-rvp-pages" aria-label="{{ $p['pagesLabel'] }}">
					@if ($reviews->onFirstPage())
						<span aria-disabled="true">{{ $p['prevPage'] }}</span>
					@else
						<a href="{{ $reviews->previousPageUrl() }}" rel="prev">{{ $p['prevPage'] }}</a>
					@endif
					<span>{{ $site->fill($p['pageOf'], ['page' => $reviews->currentPage(), 'last' => $reviews->lastPage()]) }}</span>
					@if ($reviews->hasMorePages())
						<a href="{{ $reviews->nextPageUrl() }}" rel="next">{{ $p['nextPage'] }}</a>
					@else
						<span aria-disabled="true">{{ $p['nextPage'] }}</span>
					@endif
				</nav>
			@endif
		</section>
	</main>
@endsection
