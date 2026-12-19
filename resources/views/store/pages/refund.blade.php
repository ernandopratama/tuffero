@extends('store.layouts.app', ['legacy' => false])

{{-- Ajukan refund atau retur (D-031, D-097). Tiga langkah dalam satu halaman: cari pesanan, pilih barang dan masalah, konfirmasi.
     Harga, jumlah, dan batas waktu dihitung server; angka di layar hanya perkiraan. Foto dan video bukti diunggah di langkah 2 (D-244). --}}
@section('content')
	<script type="application/json" id="tf-refund-data">{{ $site->json([...\Illuminate\Support\Arr::only($c, ['orderLine', 'windowOpen', 'windowClosed', 'reasons', 'available', 'unavailable', 'errors', 'tooMany', 'failed', 'copied', 'return', 'submit', 'doneText']), 'evidence' => [...$c['evidence'], 'max' => \App\Services\RefundService::EVIDENCE_MAX_FILES, 'maxBytes' => \App\Services\RefundService::evidenceMaxBytes()]]) }}</script>
	{{-- Tata letak (revisi 18 Des 2026): desktop dua kolom (kiri judul + aturan menempel, kanan langkah); tablet dan HP satu kolom.
	     Aturan singkat memakai <details>: terbuka di tablet/desktop, tertutup bawaan di HP (diatur refund.js saat init). --}}
	<main class="tf-wrap tf-shop tf-refund" x-data="refundPage">
		<div class="tf-refund-layout">
		<aside class="tf-refund-side">
			<div class="tf-shop-card tf-refund-hero">
				<span class="tf-refund-hero-ico" aria-hidden="true">{{ $site->lineIcon('receipt', 24) }}</span>
				<p class="tf-refund-tag">{{ $c['eyebrow'] }}</p>
				<h1 class="tf-shop-title">{{ $c['title'] }}</h1>
				<p class="tf-shop-lead">{{ $c['lead'] }}</p>
			</div>
			<details class="tf-shop-card tf-refund-rulebox" x-ref="rules" open>
				<summary>
					<span>{{ $c['rulesTitle'] }}</span>
					<svg class="tf-refund-chev" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
				</summary>
				<ul class="tf-refund-rules">
					@foreach ($c['rules'] as $i => $rule)
						<li><span class="tf-refund-rule-ico" aria-hidden="true">{{ $site->lineIcon(['box', 'alert', 'play', 'card'][$i] ?? 'info', 18) }}</span><span>{{ $rule }}</span></li>
					@endforeach
				</ul>
			</details>
		</aside>

		<div class="tf-refund-main">
		{{-- Penanda langkah: hanya tampilan, mengikuti `step` di refund.js. --}}
		<ol class="tf-refund-steps" aria-label="{{ $c['stepsLabel'] }}">
			@foreach (['verify', 'form', 'done'] as $i => $key)
				<li :class="stepClass('{{ $key }}')" :aria-current="step === '{{ $key }}' ? 'step' : null"><span class="tf-refund-step-num">{{ $i + 1 }}</span><span>{{ $c['steps'][$i] }}</span></li>
			@endforeach
		</ol>

		{{-- Langkah 1: cari pesanan --}}
		<template x-if="step === 'verify'">
			<div class="tf-shop-card tf-refund-reveal">
				<template x-if="notFound">
					<div class="tf-auth-notice" role="alert"><strong>{{ $c['notFoundTitle'] }}</strong><br>{{ $c['notFoundText'] }}</div>
				</template>
				<template x-if="error"><p class="tf-auth-notice" role="alert" x-text="error"></p></template>

				<form @submit.prevent="find">
					<div class="tf-auth-field">
						<label for="rf-number">{{ $c['number'] }}</label>
						<div class="tf-auth-input"><input id="rf-number" x-model="form.order_number" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="{{ $c['numberPlaceholder'] }}"></div>
					</div>
					<div class="tf-auth-field">
						<label for="rf-contact">{{ $c['contact'] }}</label>
						<div class="tf-auth-input"><input id="rf-contact" x-model="form.contact" required maxlength="190" autocomplete="off" spellcheck="false" placeholder="{{ $c['contactPlaceholder'] }}"></div>
					</div>
					<button type="submit" class="tf-btn tf-btn-block" :disabled="busy">{{ $c['verify'] }}</button>
				</form>
				<a href="{{ $site->route('contact') }}" class="tf-auth-link">{{ $c['help'] }}</a>
			</div>
		</template>

		{{-- Langkah 2: barang, masalah, dan persetujuan --}}
		<template x-if="step === 'form'">
			<div class="tf-refund-reveal tf-refund-stack">
				<div class="tf-shop-card tf-refund-bar">
					<strong x-text="orderLine"></strong>
					<button type="button" class="tf-shop-link" @click="change">{{ $c['change'] }}</button>
				</div>

				<template x-if="!received">
					<div class="tf-shop-card">
						<div class="tf-auth-notice" role="alert"><strong>{{ $c['notReceivedTitle'] }}</strong><br>{{ $c['notReceivedText'] }}</div>
						<a href="{{ $site->route('contact') }}" class="tf-auth-link">{{ $c['help'] }}</a>
					</div>
				</template>

				<template x-if="received">
					<form class="tf-refund-form" @submit.prevent="submit">
						<div class="tf-shop-card">
							<h2>{{ $c['itemsTitle'] }}</h2>
							<p class="tf-shop-note">{{ $c['itemsHint'] }}</p>
			<p class="tf-shop-note" x-show="hasDiscount">{{ $c['discountNote'] }}</p>
							<ul class="tf-refund-items">
								<template x-for="line in lines" :key="line.id">
									<li class="tf-refund-item" :class="line.qty > 0 ? 'is-on' : ''">
										<label class="tf-refund-pick" :aria-disabled="line.available < 1">
											<input type="checkbox" :checked="line.qty > 0" :disabled="busy || line.available < 1" @change="toggle(line)">
											<span class="tf-refund-photo"><template x-if="line.photo"><img :src="line.photo" alt="" width="64" height="64" loading="lazy" decoding="async"></template></span>
											<span>
												<span class="tf-refund-name"><span x-text="line.name"></span> <span class="tf-refund-variant" x-text="line.variant"></span></span>
												<span class="tf-refund-meta"><span x-text="unitText(line)"></span> &middot; <span x-text="availableText(line)"></span></span>
											</span>
										</label>
										<div class="tf-refund-qty" role="group" x-show="line.qty > 0" :aria-label="line.name">
											<button type="button" aria-label="{{ $c['qtyDec'] }}" :disabled="busy || line.qty <= 1" @click="dec(line)"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14"></path></svg></button>
											<output aria-live="polite" x-text="line.qty"></output>
											<button type="button" aria-label="{{ $c['qtyInc'] }}" :disabled="busy || line.qty >= line.available" @click="inc(line)"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14"></path><path d="M12 5v14"></path></svg></button>
										</div>
									</li>
								</template>
							</ul>
						</div>

						<div class="tf-shop-card">
							<fieldset class="tf-refund-set">
								<legend><h2>{{ $c['reasonTitle'] }}</h2></legend>
								<div class="tf-shop-rates">
									<template x-for="option in reasonOptions" :key="option.value">
										<label :class="reason === option.value ? 'is-on' : ''" :aria-disabled="option.closed">
											<input type="radio" name="reason" :value="option.value" x-model="reason" :disabled="option.closed">
											<span x-text="option.label"></span>
										</label>
									</template>
								</div>
							</fieldset>
							<p class="tf-shop-note" x-show="deadlineText" x-text="deadlineText"></p>

							<div class="tf-auth-field">
								<label for="rf-description">{{ $c['descriptionLabel'] }}</label>
								<textarea id="rf-description" class="tf-refund-text" x-model="description" rows="4" maxlength="1000" required placeholder="{{ $c['descriptionPlaceholder'] }}"></textarea>
								<p class="tf-refund-count" x-text="descriptionCount"></p>
							</div>
						</div>

						{{-- Foto dan video bukti (D-244). Tidak wajib di form: video yang terlalu besar tetap bisa dikirim lewat WhatsApp atau email. --}}
						<div class="tf-shop-card">
							<div class="tf-refund-evhead"><h2>{{ $c['evidence']['title'] }}</h2><span class="tf-refund-evcount" x-text="fileCount"></span></div>
							<p class="tf-shop-note">{{ $c['evidence']['hint'] }}</p>
							@include('store.partials.refund-files')
							<label class="tf-refund-drop" x-show="canAddFile && !busy">
								<input type="file" accept="image/jpeg,image/png,video/mp4,video/quicktime" multiple class="visually-hidden" @change="addFiles($event)">
								<span class="tf-refund-drop-ico" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 15V4"/><path d="m7.5 8.5 4.5-4.5 4.5 4.5"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg></span>
								<span class="tf-refund-drop-text"><strong>{{ $c['evidence']['add'] }}</strong><small>{{ str_replace('{mb}', (string) intdiv(\App\Services\RefundService::evidenceMaxBytes(), 1048576), $c['evidence']['limits']) }}</small></span>
							</label>
							<template x-if="fileError"><p class="tf-auth-notice" role="alert" x-text="fileError"></p></template>
						</div>

						{{-- Barang dikirim balik (D-239): tarif dimuat lewat tombol, karena tiap cek ongkir memakai kuota Biteship. --}}
						<template x-if="needsReturn">
							<div class="tf-shop-card">
								<h2>{{ $c['return']['title'] }}</h2>
								<p class="tf-shop-note" x-text="payerNote"></p>
								<p class="tf-shop-note"><strong>{{ $c['return']['pickup'] }}</strong> <span x-text="order.pickup"></span></p>
								<button type="button" class="tf-btn tf-btn-block tf-refund-quote" x-show="!quoted" @click="loadRates" :disabled="quoteDisabled" :aria-busy="quoteBusy">{{ $c['return']['check'] }}</button>
								<p class="tf-shop-note" x-show="!selected.length">{{ $c['return']['pickItems'] }}</p>
								<template x-if="quoteError"><p class="tf-auth-notice" role="alert" x-text="quoteError"></p></template>
								<template x-if="noRates"><p class="tf-auth-notice" role="alert">{{ $c['return']['none'] }}</p></template>
								<fieldset class="tf-refund-set" x-show="rateOptions.length">
									<legend class="tf-shop-note">{{ $c['return']['choose'] }}</legend>
									<div class="tf-shop-rates">
										<template x-for="option in rateOptions" :key="option.key">
											<label :class="courier === option.key ? 'is-on' : ''" :aria-disabled="!option.allowed">
												<input type="radio" name="return_courier" :value="option.key" x-model="courier" :disabled="!option.allowed">
												<span><span x-text="option.label"></span><small class="tf-refund-rate-note" x-show="option.note" x-text="option.note"></small></span>
												<strong x-text="option.price"></strong>
											</label>
										</template>
									</div>
								</fieldset>
							</div>
						</template>

						<div class="tf-shop-card">
							<label class="tf-refund-terms">
								<input type="checkbox" x-model="terms">
								<span>{{ $c['termsLabel'] }} <a href="{{ $site->route('contact') }}#syarat" target="_blank" rel="noopener">{{ $c['termsLink'] }}</a> {{ $c['termsTail'] }}</span>
							</label>

							<template x-if="returnFee">
								<dl class="tf-refund-break">
									<div><dt>{{ $c['return']['items'] }}</dt><dd x-text="itemsText"></dd></div>
									<div><dt>{{ $c['return']['fee'] }}</dt><dd x-text="returnFeeText"></dd></div>
								</dl>
							</template>
							<div class="tf-refund-total">
								<div><strong>{{ $c['estimate'] }}</strong><span>{{ $c['estimateNote'] }}</span></div>
								<b x-text="totalText"></b>
							</div>

							<template x-if="error"><p class="tf-auth-notice" role="alert" x-text="error"></p></template>
							<button type="submit" class="tf-btn tf-btn-block tf-refund-submit" :disabled="submitDisabled" :aria-busy="busy" x-text="submitText">{{ $c['submit'] }}</button>
							<p class="tf-shop-note" role="status" x-show="uploading">{{ $c['evidence']['keepOpen'] }}</p>
						</div>
					</form>
				</template>
			</div>
		</template>

		{{-- Langkah 3: pengajuan diterima, lanjut ke CS --}}
		<template x-if="step === 'done'">
			<div class="tf-shop-card tf-refund-done tf-refund-reveal" role="status">
				<div class="tf-refund-donehead">
					<span class="tf-refund-ok" aria-hidden="true">{{ $site->lineIcon('check', 28) }}</span>
					<h2>{{ $c['doneTitle'] }}</h2>
					<p class="tf-shop-note" x-text="doneText"></p>
				</div>
				<template x-if="hasUnsent">
					<div class="tf-refund-unsent">
						<p class="tf-auth-notice" role="alert" x-text="unsentText"></p>
						@include('store.partials.refund-files')
						<button type="button" class="tf-btn" :disabled="busy" :aria-busy="busy" @click="retryUpload"><span x-show="!uploading">{{ $c['evidence']['retry'] }}</span><span x-show="uploading" x-text="uploading"></span></button>
					</div>
				</template>
				<div class="tf-refund-ticket">
					<div>
						<p class="tf-refund-label">{{ $c['refundNumber'] }}</p>
						<p class="tf-refund-number" x-text="done.refund_number"></p>
					</div>
					<button type="button" class="tf-refund-copy" aria-label="{{ $c['copy'] }}" title="{{ $c['copy'] }}" @click="copyNumber">
						<span x-show="!copied">{{ $site->lineIcon('copy', 20) }}</span>
						<span x-show="copied">{{ $site->lineIcon('check', 20) }}</span>
					</button>
				</div>
				<h2 class="tf-refund-h">{{ $c['contactCs'] }}</h2>
				<p class="tf-shop-note">{{ $c['contactHint'] }}</p>
				<div class="tf-refund-pref">
					<a class="tf-btn" :href="done.contact_urls.whatsapp" target="_blank" rel="noopener noreferrer" x-show="done.contact_urls.whatsapp" @click="pickContact('whatsapp')">{{ $site->lineIcon('whatsapp', 18) }}<span>{{ $c['whatsapp'] }}</span></a>
					<a class="tf-btn is-alt" :href="done.contact_urls.email" target="_blank" rel="noopener noreferrer" x-show="done.contact_urls.email" @click="pickContact('email')">{{ $site->lineIcon('mail', 18) }}<span>{{ $c['email'] }}</span></a>
				</div>
				<h2 class="tf-refund-h">{{ $c['nextTitle'] }}</h2>
				<ol class="tf-refund-next">
					@foreach ($c['next'] as $step)
						<li>{{ $step }}</li>
					@endforeach
					<li x-show="needsReturn">{{ $c['return']['next'] }}</li>
				</ol>
				<button type="button" class="tf-btn is-alt tf-refund-again" @click="another">{{ $c['another'] }}</button>
			</div>
		</template>
		</div>
		</div>
	</main>
@endsection
