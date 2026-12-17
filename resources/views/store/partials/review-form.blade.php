{{-- Form ulasan satu barang (Alpine reviewForm.js). Butuh variabel Alpine `item`; formKey(item) membedakan form dan $r = teks review dari lang store. --}}
<div class="tf-rv-form">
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
	<div class="tf-rv-photos">
		<template x-for="(photo, i) in photosOf(formKey(item))" :key="photo.url">
			<figure class="tf-rv-thumb">
				<img :src="photo.url" alt="" width="72" height="72">
				<button type="button" aria-label="{{ $r['photoRemove'] }}" @click="removePhoto(formKey(item), i)">&times;</button>
			</figure>
		</template>
		<label class="tf-rv-add" x-show="canAddPhoto(formKey(item))">
			<input type="file" accept="image/jpeg,image/png" multiple class="visually-hidden" @change="addPhotos(formKey(item), $event)">
			<span aria-hidden="true">+</span>
			<span>{{ $r['photoAdd'] }}</span>
		</label>
	</div>
	<p class="tf-od-muted tf-rv-note"><span x-text="photoCountText(formKey(item))"></span> · {{ $r['photoHint'] }}</p>
	<template x-if="errorFor(formKey(item))"><p class="tf-shop-issue" role="alert" x-text="errorFor(formKey(item))"></p></template>
	<button type="button" class="tf-btn" :disabled="reviewBusy === formKey(item)" :aria-busy="reviewBusy === formKey(item)" @click="sendReview(formKey(item))">
		<span x-show="reviewBusy !== formKey(item)">{{ $r['send'] }}</span>
		<span x-show="reviewBusy === formKey(item)">{{ $r['sending'] }}</span>
	</button>
</div>
