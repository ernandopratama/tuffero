{{-- Rata-rata bintang ulasan pembeli yang tampil (StoreCatalogService::ratings). Produk tanpa ulasan: tidak dirender. --}}
@if (! empty($rating))
	@php($ratingText = str_replace('.', app()->getLocale() === 'id' ? ',' : '.', number_format($rating['avg'], 1)))
	<p class="tf-card-rating" aria-label="{{ $site->fill(__('store.rating.aria'), ['avg' => $ratingText, 'n' => $rating['count']]) }}">
		{{ $site->icon('star', 14) }}<strong>{{ $ratingText }}</strong><span>({{ $rating['count'] }})</span>
	</p>
@endif
