{{-- Daftar voucher yang perlu diklaim (komponen vouchersPage). Dipakai halaman Voucher dan halaman kampanye. $c = teks voucher, $showEmpty = tampilkan keadaan kosong. --}}
<template x-if="loading"><div class="tf-acct-skel is-tix" role="status"><span class="visually-hidden">{{ $c['loading'] }}</span><div></div><div></div></div></template>
<template x-if="failed">
	<div class="tf-auth-notice" role="alert">
		{{ $c['failed'] }}
		<button type="button" class="tf-shop-link" @click="load">{{ $c['retry'] }}</button>
	</div>
</template>
@if ($showEmpty ?? true)
	<template x-if="isEmpty">
		@include('store.partials.empty-state', ['art' => 'voucher', 'title' => $c['emptyTitle'], 'text' => $c['emptyText'], 'href' => $site->route('products'), 'cta' => $c['shop']])
	</template>
@endif
<template x-if="showSignIn"><p class="tf-tix-signin">{{ $site->lineIcon('user', 20) }}<span>{{ $c['signInHint'] }}</span><a href="{{ $site->route('account') }}">{{ $c['signInCta'] }}</a></p></template>
<template x-if="notice"><p class="tf-shop-note" role="status"><span x-text="notice"></span> <a href="{{ $site->route('myVouchers') }}" class="tf-shop-link">{{ $c['mine'] }}</a></p></template>
<template x-if="error"><p class="tf-shop-issue" role="alert" x-text="error"></p></template>
{{-- Halaman Voucher sudah memakai kalimat ini di kepala halaman. --}}
@if ($ordersLocked && ! ($showEmpty ?? true))
	<template x-if="hasItems"><p class="tf-shop-note">{{ trans('store.ordersSoon.voucher') }}</p></template>
@endif
<template x-if="showHint"><p class="tf-shop-note">{{ $c['tearHint'] }}</p></template>
<template x-if="hasItems">
	<ul class="tf-tix-list">
		<template x-for="v in items" :key="v.code">
			@include('store.partials.voucher-ticket', ['action' => $c['claim']])
		</template>
	</ul>
</template>
