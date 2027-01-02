@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<script type="application/json" id="tf-account-vouchers-data">{{ $site->json([...$c, 'locked' => $ordersLocked, 'soon' => trans('store.ordersSoon.button'), 'errors' => trans('store.pages.checkout.errors'), 'cart' => $site->route('cart'), 'signIn' => $site->route('account')]) }}</script>
	<main class="tf-wrap tf-shop tf-acct" x-data="accountVouchersPage">
		@include('store.partials.account-head', ['title' => $c['title'], 'back' => $c['back'], 'icon' => 'voucher'])

		<div class="tf-voucher-tabs" role="group" aria-label="{{ $c['title'] }}">
			<template x-for="entry in tabs" :key="entry.key">
				<button type="button" :class="tabClass(entry)" :aria-pressed="tabCurrent(entry)" @click="setTab(entry.key)" x-text="entry.label"></button>
			</template>
		</div>

		<template x-if="loading"><div class="tf-acct-skel is-list" role="status"><span class="visually-hidden">{{ $c['loading'] }}</span><div></div><div></div><div></div></div></template>
		<template x-if="failed">
			<div class="tf-auth-notice" role="alert">
				{{ $c['failed'] }}
				<button type="button" class="tf-shop-link" @click="load">{{ $c['retry'] }}</button>
			</div>
		</template>
		<template x-if="isEmpty">
			@include('store.partials.empty-state', ['art' => 'voucher', 'title' => $c['emptyTitle'], 'text' => $c['emptyText'], 'href' => $site->route('vouchers'), 'cta' => $c['find']])
		</template>
		<template x-if="hasUsable"><p class="tf-shop-note">{{ $ordersLocked ? trans('store.ordersSoon.useVoucher') : $c['tearHint'] }}</p></template>
		<template x-if="error"><p class="tf-shop-issue" role="alert"><span x-text="error"></span> <a href="{{ $site->route('products') }}" class="tf-shop-link">{{ $c['shop'] }}</a></p></template>
		<template x-if="hasItems">
			<ul class="tf-tix-list">
				<template x-for="v in shown" :key="v.code">
					@include('store.partials.voucher-ticket', ['action' => $c['use']])
				</template>
			</ul>
		</template>
		{{-- Kartu kosong sudah punya tombol yang sama. --}}
		<template x-if="hasItems"><p class="tf-voucher-mine"><a href="{{ $site->route('vouchers') }}" class="tf-shop-link">{{ $c['find'] }}</a></p></template>
	</main>
@endsection
