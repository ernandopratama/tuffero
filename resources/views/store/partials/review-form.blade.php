{{-- Form ulasan satu barang (Alpine reviewForm.js). Butuh variabel Alpine `item`; formKey(item) membedakan form dan $r = teks review dari lang store.
     $single = false: tombol kirim per barang disembunyikan; halaman memasang satu tombol sendAllReviews() di bawah daftar. --}}
<div class="tf-rv-form">
	<template x-if="item.auto_rating"><p class="tf-od-muted">{{ $r['auto'] }}</p></template>
	{{-- From Uiverse.io by SelfMadeSystem - https://uiverse.io/SelfMadeSystem/selfish-starfish-40
	     MIT License, Copyright (c) SelfMadeSystem (SelfMadeSystem)
	     Alpine butuh satu akar per x-for, jadi isi bintang lewat kelas is-on (n <= rating), bukan `:checked ~ label`. --}}
	<fieldset class="tf-rv-stars">
		<legend class="visually-hidden">{{ $r['title'] }}</legend>
		<template x-for="n in 5" :key="n">
			<span class="tf-rv-star" :class="{ 'is-on': starOn(formKey(item), n) }">
				<input type="radio" :id="starId(formKey(item), n)" :name="starName(formKey(item))" :value="n" :checked="rateIs(formKey(item), n)" @change="setRate(formKey(item), n)">
				<label :for="starId(formKey(item), n)"><span class="visually-hidden" x-text="starLabel(n)"></span><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path pathLength="360" d="M12,17.27L18.18,21L16.54,13.97L22,9.24L14.81,8.62L12,2L9.19,8.62L2,9.24L7.45,13.97L5.82,21L12,17.27Z"></path></svg></label>
			</span>
		</template>
	</fieldset>
	<textarea rows="3" maxlength="1000" placeholder="{{ $r['placeholder'] }}" aria-label="{{ $r['placeholder'] }}" :value="bodyOf(formKey(item))" @input="setBody(formKey(item), $event)"></textarea>
	<div class="tf-rv-photos" data-tf-zoom-set>
		<template x-for="(photo, i) in photosOf(formKey(item))" :key="photo.url">
			<figure class="tf-rv-thumb">
				<img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" aria-label="{{ __('store.photoZoom.open') }}" :src="photo.url" alt="" width="72" height="72">
				<button type="button" aria-label="{{ $r['photoRemove'] }}" @click="removePhoto(formKey(item), i)">&times;</button>
			</figure>
		</template>
		{{-- Satu tombol Tambah foto. Desktop: langsung membuka pilih berkas. Layar sentuh: membuka menu Ambil foto / Pilih dari galeri.
		     Dua input tetap terpisah karena Capacitor Android hanya membuka kamera bila accept memuat image/* dan capture aktif;
		     input tanpa capture di aplikasi hanya membuka galeri. --}}
		<div class="tf-rv-addbox" x-show="canAddPhoto(formKey(item))" @keydown.escape="closePhotoMenu(formKey(item))" @click.outside="closePhotoMenu(formKey(item))">
			<label class="tf-rv-add is-direct">
				<input type="file" accept="image/jpeg,image/png" multiple class="visually-hidden" @change="addPhotos(formKey(item), $event)">
				<span aria-hidden="true">+</span>
				<span>{{ $r['photoAdd'] }}</span>
			</label>
			<button type="button" class="tf-rv-add is-menu" aria-haspopup="true" :aria-expanded="photoMenuOpen(formKey(item))" @click="togglePhotoMenu(formKey(item))">
				<span aria-hidden="true">+</span>
				<span>{{ $r['photoAdd'] }}</span>
			</button>
			<div class="tf-rv-menu" x-show="photoMenuOpen(formKey(item))" x-transition.opacity.duration.150ms>
				<label>
					<input type="file" accept="image/*" capture="environment" class="visually-hidden" @change="addPhotos(formKey(item), $event)">
					<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1Z"/><circle cx="12" cy="13.5" r="3.5"/></svg><span>{{ $r['photoCamera'] }}</span>
				</label>
				<label>
					<input type="file" accept="image/jpeg,image/png" multiple class="visually-hidden" @change="addPhotos(formKey(item), $event)">
					<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/></svg><span>{{ $r['photoGallery'] }}</span>
				</label>
			</div>
		</div>
	</div>
	<p class="tf-od-muted tf-rv-note"><span x-text="photoCountText(formKey(item))"></span> · {{ $r['photoHint'] }}</p>
	<template x-if="errorFor(formKey(item))"><p class="tf-shop-issue" role="alert" x-text="errorFor(formKey(item))"></p></template>
	@if ($single ?? true)
	<button type="button" class="tf-btn" :disabled="reviewBusy === formKey(item)" :aria-busy="reviewBusy === formKey(item)" @click="sendReview(formKey(item))">
		<span x-show="reviewBusy !== formKey(item)">{{ $r['send'] }}</span>
		<span x-show="reviewBusy === formKey(item)">{{ $r['sending'] }}</span>
	</button>
	@endif
</div>
