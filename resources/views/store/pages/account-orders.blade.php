@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<script type="application/json" id="tf-orders-data">{{ $site->json([...$c, 'status' => $pg['order']['status'], 'cart' => $site->route('cart')]) }}</script>
	<main class="tf-wrap tf-shop tf-acct" x-data="accountOrdersPage">
		@include('store.partials.account-head', ['title' => $c['title'], 'back' => $c['back'], 'icon' => 'order'])

		<div class="tf-orders-tabs" role="group" aria-label="{{ $c['filtersLabel'] }}" x-show="showTabs">
			@foreach ($c['filters'] as $key => $text)
				<button type="button" :aria-pressed="pressed('{{ $key }}')" @click="setFilter('{{ $key }}')">{{ $text }}</button>
			@endforeach
		</div>

		<template x-if="loading"><div class="tf-acct-skel is-list is-orders" role="status"><span class="visually-hidden">{{ $c['loading'] }}</span><div></div><div></div><div></div></div></template>
		<template x-if="failed">
			<div class="tf-auth-notice" role="alert">
				{{ $c['failed'] }}
				<button type="button" class="tf-shop-link" @click="retry">{{ $c['retry'] }}</button>
			</div>
		</template>
		<template x-if="noOrders">
			@include('store.partials.empty-state', ['art' => 'bag', 'title' => $c['emptyTitle'], 'text' => $c['emptyText'], 'href' => $site->route('products'), 'cta' => $c['shop']])
		</template>
		<template x-if="noMatch">
			@include('store.partials.empty-state', ['art' => 'receipt', 'title' => $c['emptyFilterTitle'], 'text' => $c['emptyFilterText'], 'href' => null, 'click' => 'showAll', 'cta' => $c['showAll']])
		</template>
		<template x-if="hasItems">
			<div style="display: contents">
				<ul class="tf-orders">
					<template x-for="order in items" :key="order.public_ref">
						<li :class="{ 'is-muted': isDead(order) }">
							<a :href="href(order)" class="tf-orders-main">
								<span class="tf-acct-order-top">
									<span class="tf-acct-order-no"><span x-text="orderDate(order)"></span><em x-text="order.order_number"></em></span>
									<span class="tf-orders-pills"><span class="tf-acct-pill" :class="statusClass(order)" x-show="showStatus(order)" x-text="label(order)"></span><span class="tf-acct-pill" x-show="order.cancellation" :class="cancelClass(order)" x-text="cancelLabel(order)"></span></span>
								</span>
								<span class="tf-orders-items">
									<template x-for="(item, i) in previewOf(order)" :key="i">
										<span class="tf-orders-item">
											<span class="tf-orders-photo"><template x-if="item.photo"><img :src="item.photo" alt="" width="56" height="56" loading="lazy" decoding="async"></template><template x-if="!item.photo">@include('store.partials.account-icon', ['name' => 'order'])</template></span>
											<span class="tf-orders-name"><b x-text="item.name"></b><small x-text="item.variant"></small></span>
											<span class="tf-orders-qty" x-text="qtyText(item)"></span>
										</span>
									</template>
									<span class="tf-orders-more" x-show="moreCount(order)" x-text="moreText(order)"></span>
								</span>
								<span class="tf-orders-total"><span x-text="totalText(order)"></span><strong x-text="rupiah(order.total)"></strong><span class="tf-acct-order-go" aria-hidden="true">@include('store.partials.account-icon', ['name' => 'chevron'])</span></span>
							</a>
							<template x-if="order.refund_badge">
								<a :href="badgeHref(order)" class="tf-orders-return" :class="badgeClass(order)">{{ $site->lineIcon('receipt', 18) }} <span x-text="badgeText(order)"></span>@include('store.partials.account-icon', ['name' => 'chevron'])</a>
							</template>
							{{-- Aksi mengikuti status; Retur / Refund memakai keadaan dari server (D-250, D-293). --}}
							<template x-if="hasActions(order)">
								<div class="tf-orders-actions">
									<template x-if="primaryText(order)"><a :href="href(order)" class="tf-orders-btn" :class="primaryClass(order)" x-text="primaryText(order)"></a></template>
									<template x-if="order.can_review"><a href="{{ $site->route('myReviews') }}" class="tf-orders-btn is-rate">{{ $site->icon('star', 16) }} {{ $c['rate'] }}</a></template>
									<template x-if="order.can_reorder"><button type="button" class="tf-orders-btn is-icon" aria-label="{{ $c['addToCart'] }}" title="{{ $c['addToCart'] }}" :disabled="isBusy(order)" :aria-busy="isBusy(order)" @click="addAgain(order)">{{ $site->lineIcon('basket', 20) }}</button></template>
									<template x-if="order.can_reorder"><button type="button" class="tf-orders-btn is-rate" :disabled="isBusy(order)" :aria-busy="isBusy(order)" @click="buyAgain(order)" x-text="buyLabel(order)"></button></template>
									<template x-if="canAsk(order)"><button type="button" class="tf-orders-btn" @click="askRefund(order)">{{ $site->lineIcon('receipt', 16) }} <span x-text="refundLabel(order)"></span></button></template>
									<template x-if="formOpen(order)"><a :href="refundHref(order)" class="tf-orders-btn" @click="rememberRefund(order)">{{ $site->lineIcon('receipt', 16) }} <span x-text="refundLabel(order)"></span></a></template>
									<template x-if="showClosed(order)"><span class="tf-orders-note" x-text="refundLabel(order)"></span></template>
								</div>
							</template>
							<template x-if="hasNotice(order)"><p class="tf-orders-notice" :class="{ 'is-error': notice.failed }" role="status"><span x-text="notice.text"></span> <template x-if="notice.cart"><a href="{{ $site->route('cart') }}">{{ $c['toCart'] }}</a></template></p></template>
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
