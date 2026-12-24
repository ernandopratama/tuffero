@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<script type="application/json" id="tf-orders-data">{{ $site->json(['items' => $c['items'], 'status' => $pg['order']['status'], 'cancel' => $c['cancel'], 'refund' => $c['refund']]) }}</script>
	<main class="tf-wrap tf-shop tf-acct" x-data="accountOrdersPage">
		@include('store.partials.account-head', ['title' => $c['title'], 'back' => $c['back'], 'icon' => 'order'])

		<template x-if="loading"><div class="tf-acct-skel is-list is-orders" role="status"><span class="visually-hidden">{{ $c['loading'] }}</span><div></div><div></div><div></div></div></template>
		<template x-if="failed">
			<div class="tf-auth-notice" role="alert">
				{{ $c['failed'] }}
				<button type="button" class="tf-shop-link" @click="retry">{{ $c['retry'] }}</button>
			</div>
		</template>
		<template x-if="isEmpty">
			@include('store.partials.empty-state', ['art' => 'bag', 'title' => $c['emptyTitle'], 'text' => $c['emptyText'], 'href' => $site->route('products'), 'cta' => $c['shop']])
		</template>
		<template x-if="hasItems">
			<div style="display: contents">
				<ul class="tf-orders">
					<template x-for="order in items" :key="order.public_ref">
						<li>
							<a :href="href(order)" class="tf-orders-main">
								<span class="tf-acct-order-top">
									<span class="tf-acct-order-no" x-text="order.order_number"></span>
									<span class="tf-orders-pills"><span class="tf-acct-pill" :class="statusClass(order)" x-show="showStatus(order)" x-text="label(order)"></span><span class="tf-acct-pill" x-show="order.cancellation" :class="cancelClass(order)" x-text="cancelLabel(order)"></span></span>
								</span>
								<span class="tf-acct-order-sum"><strong x-text="rupiah(order.total)"></strong><span class="tf-acct-order-go" aria-hidden="true">@include('store.partials.account-icon', ['name' => 'chevron'])</span></span>
								<span class="tf-acct-order-meta"><span x-text="orderDate(order)"></span><span x-text="countText(order)"></span></span>
							</a>
							{{-- Nilai dan Retur / Refund (D-250). Retur yang sudah diajukan atau lewat batas tampil sebagai keterangan, bukan tombol. --}}
							<template x-if="order.can_review || order.refund_state">
								<div class="tf-orders-actions">
									<template x-if="order.can_review"><a href="{{ $site->route('myReviews') }}" class="tf-orders-btn is-rate">{{ $site->icon('star', 16) }} {{ $c['rate'] }}</a></template>
									<template x-if="order.refund_state === 'open'"><a :href="refundHref(order)" class="tf-orders-btn" @click="rememberRefund(order)">{{ $site->lineIcon('receipt', 16) }} <span x-text="refundLabel(order)"></span></a></template>
									<template x-if="order.refund_state && order.refund_state !== 'open'"><span class="tf-orders-note">{{ $site->lineIcon('receipt', 16) }} <span x-text="refundLabel(order)"></span></span></template>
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
