@extends('studio-preview.layout')

@section('title', $title.' - preview')

@section('body')
	{{-- Data awal untuk modul Alpine: dibaca sebagai JSON, bukan dieksekusi (aman dari XSS). --}}
	<script type="application/json" id="sp-data">@json($data)</script>

	<div class="sp" x-data="studioPreview">
		{{-- Panggung: video vertikal di ruang gelap, seperti ruang tonton. --}}
		<section class="sp-stage" aria-label="Video">
			@if ($video)
				<video class="sp-video" x-ref="video" src="{{ $video['url'] }}" controls playsinline preload="metadata" @timeupdate="tick" @seeked="tick" @loadedmetadata="tick"></video>
			@else
				<div class="sp-novideo">
					<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="13" height="14" rx="2.5" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="m16 10 5-3v10l-5-3" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
					<p>Video belum siap ditonton. Buka lagi link ini nanti.</p>
				</div>
			@endif
		</section>

		<section class="sp-panel">
			<header class="sp-head">
				@if ($workspace)<p class="sp-brand">{{ $workspace }}</p>@endif
				<h1 class="sp-title">{{ $title }}</h1>
				<p class="sp-meta">
					@if ($video)<span class="sp-version">{{ $video['label'] }}</span>@endif
					Link berlaku sampai {{ $expiresAt->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y, H:i') }} WIB.
				</p>
			</header>

			<form class="sp-form" x-show="canComment" @submit.prevent="submit" novalidate>
				<div class="sp-form__top">
					<label for="sp-body" class="sp-label">Komentar Anda</label>
					{{-- Kuota sebagai titik: tiap titik satu komentar yang masih bisa dikirim lewat link ini. --}}
					<p class="sp-quota" :aria-label="quotaText">
						<span class="sp-pips" aria-hidden="true">
							<template x-for="pip in pips" :key="pip.n"><span class="sp-pip" :class="pip.used ? 'is-used' : ''"></span></template>
						</span>
						<span x-text="quotaShort" aria-hidden="true"></span>
					</p>
				</div>
				<textarea id="sp-body" class="sp-textarea" x-model="body" maxlength="1000" rows="3" :disabled="sending" :aria-invalid="errors.body ? 'true' : 'false'" aria-describedby="sp-help sp-err-body" placeholder="Contoh: teks di detik ini terlalu cepat, beri jeda sedikit." @paste="paste"></textarea>
				<p id="sp-err-body" class="sp-error" x-show="errors.body" x-text="errors.body" role="alert"></p>
				<p id="sp-help" class="sp-help">Tanpa nama dan tanpa login. Tim membaca semua komentar sebelum memutuskan revisi.</p>

				<div class="sp-tools">
					@if ($video)
						<button type="button" class="sp-chip" :class="pinned ? 'is-on' : ''" :aria-pressed="pinned ? 'true' : 'false'" @click="togglePin">
							<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="13" r="8" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M12 9v4l2.5 2M9.5 2.5h5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
							<span x-text="pinLabel"></span>
						</button>
					@endif
					<label class="sp-chip sp-chip--file" x-show="!photoUrl">
						<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3" fill="none" stroke="currentColor" stroke-width="1.7"/><circle cx="9" cy="10" r="1.8" fill="currentColor"/><path d="m4 18 5-5 4 4 3-3 4 4" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>
						Lampirkan gambar
						<input type="file" class="sp-sr" accept="image/jpeg,image/png" :disabled="sending" @change="pick">
					</label>
				</div>

				<div class="sp-attach" x-show="photoUrl">
					<img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" :src="photoUrl" alt="Gambar yang akan dilampirkan" class="sp-attach__img">
					<div class="sp-attach__info">
						<span class="sp-attach__name" x-text="photoName"></span>
						<span class="sp-help">Disimpan sebagai WebP saat dikirim.</span>
					</div>
					<button type="button" class="sp-icon-btn" aria-label="Hapus gambar" :disabled="sending" @click="clearPhoto">
						<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
					</button>
				</div>
				<p class="sp-error" x-show="errors.photo" x-text="errors.photo" role="alert"></p>
				<p class="sp-error" x-show="errors.form" x-text="errors.form" role="alert"></p>

				<div class="sp-submit-row">
					<span class="sp-count" x-text="countText"></span>
					<button type="submit" class="sp-btn" :disabled="sending" :aria-busy="sending ? 'true' : 'false'">
						<span class="sp-btn__label" :class="sending ? 'is-busy' : ''" x-text="sending ? 'Mengirim...' : 'Kirim komentar'"></span>
					</button>
				</div>
			</form>

			<p class="sp-done" x-show="!canComment" x-cloak>Kuota komentar link ini sudah habis. Video tetap bisa ditonton.</p>
			<p class="sp-sent" x-show="sentNote" x-text="sentNote" role="status" x-cloak></p>

			<section class="sp-list" aria-labelledby="sp-list-title">
				<h2 id="sp-list-title" class="sp-list__title">Komentar lewat link ini</h2>
				<p class="sp-empty" x-show="!comments.length">Belum ada komentar. Tulis bagian mana yang perlu diubah, sebisa mungkin dengan detiknya.</p>
				<ol class="sp-comments">
					<template x-for="c in comments" :key="c.id">
						<li class="sp-comment">
							<div class="sp-comment__meta">
								<button type="button" class="sp-time" x-show="c.at !== null" @click="seek(c.at)" :aria-label="seekLabel(c)" x-text="clock(c.at)"></button>
								<span x-text="metaText(c)"></span>
							</div>
							<p class="sp-comment__body" x-text="c.body"></p>
							<a class="sp-comment__img" x-show="c.image" :href="c.image" data-tf-zoom target="_blank" rel="noopener noreferrer">
								<img :src="c.image" alt="Gambar lampiran komentar" loading="lazy">
							</a>
						</li>
					</template>
				</ol>
			</section>
		</section>
	</div>
@endsection
