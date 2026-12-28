@extends('store.layouts.app', ['legacy' => false])

{{-- Penilaian Saya (member): barang dari pesanan Selesai yang belum dinilai (form) dan ulasan yang sudah tayang. --}}
@section('content')
	<script type="application/json" id="tf-reviews-data">{{ $site->json(['tabs' => $c['tabs'], 'order' => $c['order'], 'saved' => $c['saved'], 'rateWords' => $c['rateWords'], 'progress' => $c['progress'], 'review' => $r]) }}</script>
	<main class="tf-wrap tf-shop tf-acct tf-rva" x-data="accountReviewsPage">
		@include('store.partials.account-head', ['title' => $c['title'], 'back' => $c['back'], 'icon' => 'star'])

		<div class="tf-voucher-tabs" role="group" aria-label="{{ $c['title'] }}">
			<template x-for="entry in tabs" :key="entry.key">
				<button type="button" :class="tabClass(entry)" :aria-pressed="tabCurrent(entry)" @click="setTab(entry.key)" x-text="entry.label"></button>
			</template>
		</div>

		<template x-if="savedNote"><p class="tf-auth-notice" role="status" x-text="savedNote"></p></template>
		<template x-if="loading"><div class="tf-acct-skel is-list" role="status"><span class="visually-hidden">{{ $c['loading'] }}</span><div></div><div></div><div></div></div></template>
		<template x-if="failed">
			<div class="tf-auth-notice" role="alert">
				{{ $c['failed'] }}
				<button type="button" class="tf-shop-link" @click="retry">{{ $c['retry'] }}</button>
			</div>
		</template>
		@foreach (['pending' => 'isEmptyPending', 'done' => 'isEmptyDone'] as $key => $getter)
			<template x-if="{{ $getter }}">
				@include('store.partials.empty-state', ['art' => 'star', 'title' => $c['empty'.ucfirst($key).'Title'], 'text' => $c['empty'.ucfirst($key)], 'href' => $site->route('products'), 'cta' => $c['shop']])
			</template>
		@endforeach
		<template x-if="hasItems">
			<div style="display: contents">
				<template x-for="group in groups" :key="group.ref">
				<section class="tf-rva-order">
					<header class="tf-rva-head">
						<h2 x-text="orderText(group.items[0])"></h2>
						<template x-if="tab === 'pending'">
							<div>
								<p aria-live="polite" x-text="progressText(group)"></p>
								<span class="tf-rva-bar" aria-hidden="true"><i :style="progressStyle(group)"></i></span>
							</div>
						</template>
					</header>
					<ul class="tf-rva-list">
					<template x-for="item in group.items" :key="item.sku">
						{{-- Komentar dan foto baru tampil setelah bintang dipilih: barang tanpa bintang memang tidak ikut terkirim. --}}
						<li :class="{ 'is-rated': rateOf(formKey(item)) }">
							<div class="tf-rva-item">
								<template x-if="item.photo"><img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" aria-label="{{ __('store.photoZoom.open') }}" :src="item.photo" alt="" width="64" height="64" loading="lazy" decoding="async"></template>
								<span><a :href="item.path" x-text="itemName(item)"></a><template x-if="!item.review"><em x-text="rateWord(item)"></em></template></span>
							</div>
							<template x-if="item.review">
								<div class="tf-rva-done">
									<span class="tf-od-rate-stars" role="img" :aria-label="starLabel(item.review.rating)"><template x-for="n in 5" :key="n"><i :class="{ 'is-on': n <= item.review.rating }">{{ $site->icon('star', 18) }}</i></template></span>
									<template x-if="item.review.body"><p x-text="item.review.body"></p></template>
									<template x-if="item.review.photos.length">
										<div class="tf-rv-gallery" data-tf-zoom-set>
											<template x-for="photo in item.review.photos" :key="photo.thumb">
												<a :href="photo.src" data-tf-zoom target="_blank" rel="noopener" aria-label="{{ $r['photoOpen'] }}"><img :src="photo.thumb" alt="" width="64" height="64" loading="lazy" decoding="async"></a>
											</template>
										</div>
									</template>
								</div>
							</template>
							<template x-if="!item.review">
								@include('store.partials.review-form', ['r' => $r, 'single' => false])
							</template>
						</li>
					</template>
					</ul>
					<template x-if="tab === 'pending'">
						<div class="tf-rva-send">
							<button type="button" class="tf-btn" :disabled="reviewBusy === group.ref" :aria-busy="reviewBusy === group.ref" @click="sendAllReviews(group.items, group.ref)">
								<span x-show="reviewBusy !== group.ref">{{ $r['send'] }}</span>
								<span x-show="reviewBusy === group.ref">{{ $r['sending'] }}</span>
							</button>
							<p x-show="group.items.length > 1">{{ $r['sendAllHint'] }}</p>
						</div>
					</template>
				</section>
				</template>
				<template x-if="showPages">
					<nav class="tf-account-pages" aria-label="{{ $c['pages'] }}">
						<button type="button" class="tf-shop-link" :disabled="meta.current_page <= 1" @click="prev">{{ $c['prev'] }}</button>
						<span x-text="pageText"></span>
						<button type="button" class="tf-shop-link" :disabled="meta.current_page >= meta.last_page" @click="next">{{ $c['next'] }}</button>
					</nav>
				</template>
			</div>
		</template>
	</main>
@endsection
