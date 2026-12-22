@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<script type="application/json" id="tf-orders-data">{{ $site->json(['items' => $c['items'], 'status' => $pg['order']['status'], 'cancel' => $c['cancel'], 'refund' => $c['refund']]) }}</script>
	<main class="tf-wrap tf-shop tf-acct" x-data="accountOrdersPage">
		@include('store.partials.account-head', ['title' => $c['title'], 'back' => $c['back'], 'icon' => 'order'])

		<template x-if="loading"><div class="tf-acct-skel is-list" role="status"><span class="visually-hidden">{{ $c['loading'] }}</span><div></div><div></div><div></div></div></template>
		<template x-if="failed">
			<div class="tf-auth-notice" role="alert">
				{{ $c['failed'] }}
				<button type="button" class="tf-shop-link" @click="retry">{{ $c['retry'] }}</button>
			</div>
		</template>
		<template x-if="isEmpty">
			<div class="tf-shop-card tf-account-section tf-acct-emptybox">
				<span class="tf-acct-ico is-lg">@include('store.partials.account-icon', ['name' => 'order'])</span>
				<h2>{{ $c['emptyTitle'] }}</h2>
				<p class="tf-shop-note">{{ $c['emptyText'] }}</p>
				<a href="{{ $site->route('products') }}" class="tf-btn tf-account-cta">{{ $c['shop'] }}</a>
			</div>
		</template>
		<template x-if="hasItems">
			<div style="display: contents">
				<ul class="tf-account-orders tf-shop-card tf-account-section">
					<template x-for="order in items" :key="order.public_ref">
						<li>
							<a :href="href(order)">
								<span class="tf-acct-ico" aria-hidden="true">@include('store.partials.account-icon', ['name' => 'order'])</span>
								<span><strong x-text="order.order_number"></strong><em x-text="meta2(order)"></em></span>
								<span><strong x-text="rupiah(order.total)"></strong><span class="tf-acct-pills"><em class="tf-acct-pill" :class="statusClass(order)" x-show="showStatus(order)" x-text="label(order)"></em><em class="tf-acct-pill" x-show="order.cancellation" :class="cancelClass(order)" x-text="cancelLabel(order)"></em></span></span>
							</a>
							{{-- Nilai dan Retur / Refund (D-250). Retur yang sudah diajukan atau lewat batas tampil mati, dengan alasannya sebagai teks tombol. --}}
							<template x-if="order.can_review || order.refund_state">
								<div class="tf-acct-actions">
									<template x-if="order.can_review"><a href="{{ $site->route('myReviews') }}" class="tf-acct-rate">{{ $site->icon('star', 16) }} {{ $c['rate'] }}</a></template>
									<template x-if="order.refund_state === 'open'"><a :href="refundHref(order)" class="tf-acct-rate is-refund" @click="rememberRefund(order)">{{ $site->lineIcon('receipt', 16) }} <span x-text="refundLabel(order)"></span></a></template>
									<template x-if="order.refund_state && order.refund_state !== 'open'"><span class="tf-acct-rate is-off" role="link" aria-disabled="true">{{ $site->lineIcon('receipt', 16) }} <span x-text="refundLabel(order)"></span></span></template>
								</div>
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
