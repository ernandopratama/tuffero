{{-- Keadaan kosong bergambar (keranjang, promo, voucher). $art: bag, promo, voucher, star, pin, search, atau receipt. $title, $text; $cta dengan $href (tautan) atau $click (tombol Alpine) opsional. --}}
<div class="tf-cartp-empty">
	@include('store.partials.empty-art', ['art' => $art])
	<h2>{{ $title }}</h2>
	@isset($text)<p>{{ $text }}</p>@endisset
	@isset($href)<a href="{{ $href }}" class="tf-btn">{{ $cta }}</a>@endisset
	@if (! empty($click))<button type="button" class="tf-btn" @click="{{ $click }}">{{ $cta }}</button>@endif
</div>
