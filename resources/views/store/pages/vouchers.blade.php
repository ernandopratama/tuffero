@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<script type="application/json" id="tf-vouchers-data">{{ $site->json([...$c, 'locked' => $ordersLocked, 'soon' => trans('store.ordersSoon.button'), 'customer' => $storeUser && ! $storeRole, 'signIn' => $site->route('account')]) }}</script>
	<main class="tf-wrap tf-shop" x-data="vouchersPage">
		<header class="tf-acct-hero is-compact tf-promo-hero has-action">
			<span class="tf-acct-hero-ico">@include('store.partials.account-icon', ['name' => 'voucher'])</span>
			<div class="tf-acct-hero-text">
				<p class="tf-promo-eyebrow">{{ $c['eyebrow'] }}</p>
				<h1 class="tf-acct-title">{{ $c['title'] }}</h1>
				<p class="tf-acct-lead">{{ $ordersLocked ? trans('store.ordersSoon.voucher') : $c['lead'] }}</p>
			</div>
			<a href="{{ $site->route('myVouchers') }}" class="tf-hero-action">{{ $c['mine'] }}</a>
		</header>
		@include('store.partials.voucher-claim', ['showEmpty' => true])
	</main>
@endsection
