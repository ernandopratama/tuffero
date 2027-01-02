{{-- Tombol keranjang kartu produk. Bila SKU sudah di keranjang menjadi stepper jumlah + hapus (resources/js/store/cart.js, cartButton). $sku, $name.
     $buy = true menambah tombol Beli Sekarang (beranda: hanya smartphone; katalog /produk: semua lebar sejak D-222; diatur CSS). --}}
@php($k = trans('store.pages.cart'))
<div @class(['tf-card-cart', 'has-buy' => $buy ?? false]) x-data="cartButton" data-sku="{{ $sku }}">
	<button type="button" class="tf-btn tf-btn-small tf-btn-block" data-add-cart="{{ $sku }}" :hidden="inCart">{{ $site->icon('shopping_bag', 16) }} <span class="tf-card-cart-label">{{ trans('store.pages.catalog.cart') }}</span></button>
	<div class="tf-card-qty" hidden :hidden="!inCart">
		<div class="tf-pd-stepper" role="group" aria-label="{{ $k['qty'] }} {{ $name }}">
			<button type="button" aria-label="{{ $k['qtyDec'] }}" :disabled="cannotDec" @click="dec">{{ $site->lineIcon('minus', 16) }}</button>
			<span aria-live="polite" x-text="qty"></span>
			<button type="button" aria-label="{{ $k['qtyInc'] }}" :disabled="cannotInc" @click="inc">{{ $site->lineIcon('plus', 16) }}</button>
		</div>
		<button type="button" class="tf-card-remove" aria-label="{{ $site->fill($k['removeLabel'], ['name' => $name]) }}" :disabled="busy" @click="remove">{{ $site->lineIcon('trash', 18) }}</button>
	</div>
	@if (($buy ?? false) && $ordersLocked)
		<button type="button" class="tf-btn tf-btn-small tf-card-buy is-soon" disabled>{{ trans('store.ordersSoon.button') }}</button>
	@elseif ($buy ?? false)
		<button type="button" class="tf-btn tf-btn-small tf-card-buy" :disabled="busy" @click="buyNow">{{ trans('store.pages.product.buyShort') }}</button>
	@endif
</div>
