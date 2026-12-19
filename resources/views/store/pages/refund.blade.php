@extends('store.layouts.app', ['legacy' => false])

{{-- Ajukan refund atau retur (D-031, D-097). Tiga langkah dalam satu halaman: cari pesanan, pilih barang dan masalah, konfirmasi.
     Harga, jumlah, dan batas waktu dihitung server; angka di layar hanya perkiraan. Video unboxing tidak diunggah ke situs. --}}
@section('content')
	<script type="application/json" id="tf-refund-data">{{ $site->json(\Illuminate\Support\Arr::only($c, ['orderLine', 'windowOpen', 'windowClosed', 'reasons', 'available', 'unavailable', 'errors', 'tooMany', 'failed', 'copied', 'return'])) }}</script>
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
									<li class="tf-refund-item">
										<div>
											<p class="tf-refund-name"><span x-text="line.name"></span> <span class="tf-refund-variant" x-text="line.variant"></span></p>
											<p class="tf-refund-meta"><span x-text="unitText(line)"></span> &middot; <span x-text="availableText(line)"></span></p>
										</div>
										<div class="tf-refund-qty" role="group" :aria-label="line.name">
											<button type="button" aria-label="{{ $c['qtyDec'] }}" :disabled="busy || line.qty <= 0" @click="dec(line)"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14"></path></svg></button>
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
							<fieldset class="tf-refund-set">
								<legend><h2>{{ $c['contactPref'] }}</h2></legend>
								<div class="tf-shop-rates tf-refund-pref">
									<label :class="pref === 'whatsapp' ? 'is-on' : ''"><input type="radio" name="pref" value="whatsapp" x-model="pref"><span>{{ $c['whatsapp'] }}</span></label>
									<label :class="pref === 'email' ? 'is-on' : ''"><input type="radio" name="pref" value="email" x-model="pref"><span>{{ $c['email'] }}</span></label>
								</div>
							</fieldset>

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
							<button type="submit" class="tf-btn tf-btn-block tf-refund-submit" :disabled="submitDisabled">{{ $c['submit'] }}</button>
						</div>
					</form>
				</template>
			</div>
		</template>

		{{-- Langkah 3: pengajuan diterima, lanjut ke CS --}}
		<template x-if="step === 'done'">
			<div class="tf-shop-card tf-refund-done tf-refund-reveal" role="status">
				<h2>{{ $c['doneTitle'] }}</h2>
				<p class="tf-shop-note">{{ $c['doneText'] }}</p>
				<p class="tf-refund-label">{{ $c['refundNumber'] }}</p>
				<p class="tf-refund-number" x-text="done.refund_number"></p>
				<div class="tf-refund-actions">
					<a class="tf-btn" :href="done.contact_url" target="_blank" rel="noopener noreferrer" x-show="done.contact_url">{{ $c['contactCs'] }}</a>
					<button type="button" class="tf-shop-link" @click="copyNumber">{{ $c['copy'] }}</button>
				</div>
				<h2 class="tf-refund-h">{{ $c['nextTitle'] }}</h2>
				<ol class="tf-refund-next">
					@foreach ($c['next'] as $step)
						<li>{{ $step }}</li>
					@endforeach
					<li x-show="needsReturn">{{ $c['return']['next'] }}</li>
				</ol>
				<button type="button" class="tf-shop-link" @click="another">{{ $c['another'] }}</button>
			</div>
		</template>
		</div>
		</div>
	</main>
@endsection
