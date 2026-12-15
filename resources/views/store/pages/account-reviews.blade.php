@extends('store.layouts.app', ['legacy' => false])

{{-- Penilaian Saya (member): barang dari pesanan Selesai yang belum dinilai (form) dan ulasan yang sudah tayang. --}}
@section('content')
	<script type="application/json" id="tf-reviews-data">{{ $site->json(['tabs' => $c['tabs'], 'order' => $c['order'], 'saved' => $c['saved'], 'review' => $r]) }}</script>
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
		<template x-if="isEmpty">
			<div class="tf-shop-card tf-account-section tf-acct-emptybox">
				<span class="tf-acct-ico is-lg">@include('store.partials.account-icon', ['name' => 'star'])</span>
				<p class="tf-shop-note" x-text="emptyText"></p>
			</div>
		</template>
		<template x-if="hasItems">
			<div style="display: contents">
				<ul class="tf-shop-card tf-account-section tf-rva-list tf-od-rate">
					<template x-for="item in items" :key="item.ref + item.sku">
						<li>
							<div class="tf-rva-item">
								<template x-if="item.photo"><img :src="item.photo" alt="" width="64" height="64" loading="lazy" decoding="async"></template>
								<span><a :href="item.path" x-text="itemName(item)"></a><em x-text="orderText(item)"></em></span>
							</div>
							<template x-if="item.review">
								<div class="tf-rva-done">
									<span class="tf-od-rate-stars" role="img" :aria-label="starLabel(item.review.rating)"><template x-for="n in 5" :key="n"><i :class="{ 'is-on': n <= item.review.rating }">{{ $site->icon('star', 18) }}</i></template></span>
									<template x-if="item.review.body"><p x-text="item.review.body"></p></template>
									<template x-if="item.review.photos.length">
										<div class="tf-rv-gallery">
											<template x-for="photo in item.review.photos" :key="photo.thumb">
												<a :href="photo.src" target="_blank" rel="noopener" aria-label="{{ $r['photoOpen'] }}"><img :src="photo.thumb" alt="" width="64" height="64" loading="lazy" decoding="async"></a>
											</template>
										</div>
									</template>
								</div>
							</template>
							<template x-if="!item.review">
								@include('store.partials.review-form', ['r' => $r])
							</template>
						</li>
					</template>
				</ul>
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
