{{-- Daftar foto dan video bukti di form refund (refund.js): dipakai saat mengisi dan saat mengulang unggahan yang gagal. --}}
<ul class="tf-refund-files" x-show="files.length">
	<template x-for="item in files" :key="item.id">
		<li>
			<span class="tf-refund-photo">
				<template x-if="item.url"><img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" aria-label="{{ __('store.photoZoom.open') }}" :src="item.url" alt="" width="64" height="64"></template>
				<template x-if="!item.url"><span aria-hidden="true">{{ $site->lineIcon('play', 24) }}</span></template>
			</span>
			<span class="tf-refund-file">
				<strong x-text="item.name"></strong>
				<small x-text="item.size"></small>
				<small class="is-sent" x-show="item.sent">{{ $c['evidence']['sent'] }}</small>
				<small class="is-error" role="alert" x-show="item.error" x-text="item.error"></small>
			</span>
			<button type="button" x-show="!item.sent" :disabled="busy" :aria-label="removeLabel(item)" @click="removeFile(item)">&times;</button>
		</li>
	</template>
</ul>
