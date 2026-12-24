@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<script type="application/json" id="tf-account-data">{{ $site->json([...\Illuminate\Support\Arr::only($c, ['hello', 'title', 'errors', 'failed', 'tooMany', 'saved', 'verified', 'unverified', 'noPhone', 'complete', 'whatsapp']), 'passwordSaved' => $c['password']['saved'], 'status' => $pg['order']['status'], 'itemCount' => $c['itemCount'], 'prompt' => $prompt, 'siteKey' => config('services.turnstile.site_key')]) }}</script>
	<main class="tf-wrap tf-shop tf-acct" x-data="accountPage">
		{{-- Kepala halaman: inisial nama, sapaan, dan ringkasan isi halaman. --}}
		<header class="tf-acct-hero">
			<span class="tf-acct-avatar" aria-hidden="true" x-text="initials"></span>
			<div class="tf-acct-hero-text">
				<p class="tf-eyebrow tf-eyebrow-gold">{{ $c['eyebrow'] }}</p>
				<h1 class="tf-acct-title" x-text="heading">{{ $c['title'] }}</h1>
				<p class="tf-acct-lead">{{ $c['lead'] }}</p>
			</div>
		</header>

		<template x-if="loadingProfile">
			<div class="tf-acct-skel" role="status">
				<span class="visually-hidden">{{ $c['loading'] }}</span>
				<div></div><div></div><div></div>
			</div>
		</template>
		<template x-if="loadFailed">
			<div class="tf-auth-notice" role="alert">
				{{ $c['loadFailed'] }}
				<button type="button" class="tf-shop-link" @click="load">{{ $c['retry'] }}</button>
			</div>
		</template>

		<template x-if="ready">
			<div>
				<div class="tf-acct-tiles">
					<section class="tf-acct-tile" aria-labelledby="ac-t-order">
						<div class="tf-acct-tile-head">
							<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'order'])</span>
							<h2 id="ac-t-order">{{ $c['lastOrder'] }}</h2>
						</div>
						<template x-if="lastOrder">
							<a :href="lastHref" class="tf-acct-order">
								<span class="tf-acct-order-top"><span class="tf-acct-order-no" x-text="lastOrder.order_number"></span><span class="tf-acct-pill" :class="lastClass" x-text="lastLabel"></span></span>
								<span class="tf-acct-order-sum"><strong x-text="rupiah(lastOrder.total)"></strong><span class="tf-acct-order-go" aria-hidden="true">@include('store.partials.account-icon', ['name' => 'chevron'])</span></span>
								<span class="tf-acct-order-meta"><span x-text="orderDate(lastOrder)"></span><span x-text="lastCount"></span></span>
								{{-- Perjalanan pesanan; status sudah dibacakan lewat lencana, jadi garis ini disembunyikan dari pembaca layar. --}}
								<span class="tf-acct-rail" :class="railClass" aria-hidden="true" x-show="hasRail">
									@foreach ($c['orderSteps'] as $n => $step)
										<span :class="stepClass({{ $n + 1 }})">{{ $step }}</span>
									@endforeach
								</span>
							</a>
						</template>
						<template x-if="showNoOrders"><p class="tf-acct-empty">{{ $c['noOrders'] }}</p></template>
						<div class="tf-acct-quick">
							<a href="{{ $site->route('orders') }}">@include('store.partials.account-icon', ['name' => 'order'])<span>{{ $c['allOrders'] }}</span></a>
							<a href="{{ $site->route('myReviews') }}">@include('store.partials.account-icon', ['name' => 'star'])<span>{{ $c['myReviews'] }}</span></a>
						</div>
					</section>
					<section class="tf-acct-tile" aria-labelledby="ac-t-address">
						<div class="tf-acct-tile-head">
							<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'address'])</span>
							<h2 id="ac-t-address">{{ $c['mainAddress'] }}</h2>
						</div>
						<template x-if="mainAddress"><p class="tf-acct-text" x-text="addressText"></p></template>
						<template x-if="showNoAddress"><p class="tf-acct-empty">{{ $c['noAddress'] }}</p></template>
						<a href="{{ $site->route('addresses') }}" class="tf-acct-more">{{ $c['manageAddresses'] }}@include('store.partials.account-icon', ['name' => 'arrow'])</a>
					</section>
					<section class="tf-acct-tile" aria-labelledby="ac-t-voucher">
						<div class="tf-acct-tile-head">
							<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'voucher'])</span>
							<h2 id="ac-t-voucher">{{ $c['vouchersCard'] }}</h2>
						</div>
						<p class="tf-acct-text">{{ $c['vouchersNote'] }}</p>
						<a href="{{ $site->route('myVouchers') }}" class="tf-acct-more">{{ $c['myVouchers'] }}@include('store.partials.account-icon', ['name' => 'arrow'])</a>
					</section>
				</div>

				<h2 class="tf-acct-section-title">{{ $c['settings'] }}</h2>
				<div class="tf-acct-settings">
					<section class="tf-shop-card tf-acct-card" aria-labelledby="ac-s-profile">
						<div class="tf-acct-tile-head">
							<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'profile'])</span>
							<h2 id="ac-s-profile">{{ $c['profile'] }}</h2>
						</div>
						<form novalidate @submit.prevent="saveName">
							<div class="tf-auth-field" :class="nameError ? 'is-error' : ''">
								<label for="ac-name">{{ $c['name'] }}</label>
								<div class="tf-auth-input"><input id="ac-name" x-model="name" maxlength="120" autocomplete="name" :aria-invalid="!!nameError" :aria-describedby="nameError ? 'ac-name-error' : null"></div>
								<template x-if="nameError"><p id="ac-name-error" role="alert" x-text="nameError"></p></template>
							</div>
							<template x-if="nameFailed"><p class="tf-auth-notice" role="alert" x-text="nameFailed"></p></template>
							<template x-if="nameStatus"><p class="tf-auth-notice" role="status" x-text="nameStatus"></p></template>
							<button type="submit" class="tf-btn tf-btn-block" :disabled="savingName">{{ $c['save'] }}</button>
						</form>
						<dl class="tf-acct-facts">
							<div>
								<dt>{{ $c['email'] }}</dt>
								<dd><span class="tf-acct-value" x-text="profile.email"></span> <span class="tf-acct-state" :class="profile.email_verified ? 'is-ok' : ''" x-text="emailState"></span></dd>
							</div>
							<div>
								<dt>{{ $c['phone'] }}</dt>
								<dd><span class="tf-acct-value" x-text="phoneText"></span> <span class="tf-acct-state" :class="profile.phone_verified ? 'is-ok' : ''" x-text="phoneState"></span></dd>
							</div>
						</dl>
						<p class="tf-shop-note">{{ $c['contactNote'] }}</p>
					</section>

					{{-- Verifikasi WhatsApp member. Kartu hanya tampil selagi nomor belum terverifikasi; setelahnya cukup baris WhatsApp di kartu Profil. Kode lewat Meta, dengan batas kirim dan Turnstile yang sama seperti checkout. --}}
					<template x-if="phoneNeedsVerify">
						<section class="tf-shop-card tf-acct-card tf-acct-wa" id="ac-s-whatsapp" aria-labelledby="ac-s-wa">
							<div class="tf-acct-tile-head">
								<span class="tf-acct-ico">{{ $site->fa('whatsapp', 18, 'brands') }}</span>
								<h2 id="ac-s-wa">{{ $c['whatsapp']['title'] }}</h2>
							</div>
							<p class="tf-shop-note">{{ $c['whatsapp']['note'] }}</p>
							<div class="tf-auth-field" :class="phoneFieldClass">
								<label for="ac-phone">{{ $c['whatsapp']['phone'] }}</label>
								<div class="tf-auth-input"><span aria-hidden="true">+62</span><input id="ac-phone" :value="phoneInput" @input="onPhoneInput" type="tel" inputmode="tel" autocomplete="tel-national" maxlength="16" placeholder="812-3456-7890" :disabled="phoneBusy" :aria-invalid="phoneError && !phoneSent"></div>
							</div>
							<template x-if="phoneSent">
								<div class="tf-co-otp-field" aria-live="polite">
									<div class="tf-co-otp-head">
										<label for="ac-code" class="tf-co-otp-label">{{ $c['whatsapp']['code'] }}</label>
										<button type="button" class="tf-co-paste" :disabled="phoneBusy" @click="pasteCode">{{ $site->lineIcon('clipboard', 16) }} {{ $c['whatsapp']['paste'] }}</button>
									</div>
									<div class="tf-otp tf-co-otp-cells" :class="phoneCellsClass">
										<input id="ac-code" :value="phoneCode" @input="onCodeInput" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" aria-describedby="ac-code-hint" :aria-invalid="!!phoneError" :disabled="phoneBusy">
										<template x-for="i in phoneCells" :key="i"><span :class="phoneCellClass(i)" aria-hidden="true" x-text="phoneCellText(i)"></span></template>
									</div>
									<p id="ac-code-hint" class="tf-co-otp-hint"><span class="tf-co-otp-hint-icon" aria-hidden="true">{{ $site->lineIcon('whatsapp', 16) }}</span><span x-text="phoneSentText"></span></p>
								</div>
							</template>
							<div id="ac-turnstile"></div>
							<template x-if="phoneBusy"><span class="tf-confirm-wait" role="status">@include('store.partials.dot-wave') <span x-text="phoneBusyText"></span></span></template>
							<template x-if="phoneError"><p class="tf-shop-issue" role="alert" x-text="phoneError"></p></template>
							<button type="button" class="tf-wa-btn tf-acct-wa-send" :disabled="!phoneCanSend" @click="sendPhone"><span class="tf-wa-fly"><span class="tf-wa-icon">{{ $site->lineIcon('whatsapp', 22) }}</span></span><span class="tf-wa-label" x-text="phoneSendText"></span></button>
						</section>
					</template>

					{{-- Akun dari masuk Google memakai kata sandi acak yang tidak diketahui pemiliknya: form ini buntu, jadi disembunyikan. --}}
					<template x-if="hasPassword">
					<section class="tf-shop-card tf-acct-card" aria-labelledby="ac-s-password">
						<div class="tf-acct-tile-head">
							<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'password'])</span>
							<h2 id="ac-s-password">{{ $c['password']['title'] }}</h2>
						</div>
						<p class="tf-shop-note">{{ $c['password']['note'] }}</p>
						<form novalidate @submit.prevent="savePassword">
							<div class="tf-auth-field" :class="pwClass('current_password')">
								<label for="ac-current">{{ $c['password']['current'] }}</label>
								<div class="tf-auth-input"><input id="ac-current" x-model="pw.current_password" type="password" autocomplete="current-password"></div>
								<template x-if="pwError('current_password')"><p role="alert" x-text="pwError('current_password')"></p></template>
							</div>
							<div class="tf-auth-field" :class="pwClass('password')">
								<label for="ac-new">{{ $c['password']['new'] }}</label>
								<div class="tf-auth-input"><input id="ac-new" x-model="pw.password" type="password" autocomplete="new-password"></div>
								<template x-if="pwError('password')"><p role="alert" x-text="pwError('password')"></p></template>
								<template x-if="!pwError('password')"><p>{{ $c['password']['hint'] }}</p></template>
							</div>
							<div class="tf-auth-field">
								<label for="ac-confirm">{{ $c['password']['confirm'] }}</label>
								<div class="tf-auth-input"><input id="ac-confirm" x-model="pw.password_confirmation" type="password" autocomplete="new-password"></div>
							</div>
							<template x-if="pwFailed"><p class="tf-auth-notice" role="alert" x-text="pwFailed"></p></template>
							<template x-if="pwStatus"><p class="tf-auth-notice" role="status" x-text="pwStatus"></p></template>
							<button type="submit" class="tf-btn tf-btn-block" :disabled="savingPw">{{ $c['password']['submit'] }}</button>
						</form>
					</section>
					</template>

					{{-- D-186: permintaan data pribadi (UU PDP). Salinan diunduh lewat API dengan sesi pemilik akun. --}}
					<section class="tf-shop-card tf-acct-card" aria-labelledby="ac-s-privacy" x-data="privacyCard" data-words="{{ json_encode($c['privacy']) }}">
						<div class="tf-acct-tile-head">
							<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'password'])</span>
							<h2 id="ac-s-privacy">{{ $c['privacy']['title'] }}</h2>
						</div>
						<p class="tf-shop-note">{{ $c['privacy']['note'] }}</p>
						<div class="tf-acct-privacy-actions">
							<button type="button" class="tf-btn tf-btn-block" :disabled="busy" @click="requestExport">{{ $c['privacy']['export'] }}</button>
							<button type="button" class="tf-od-outline tf-btn-block" :disabled="busy" @click="requestErase">{{ $c['privacy']['erase'] }}</button>
						</div>
						<div aria-live="polite">
							<template x-if="status"><p class="tf-auth-notice" role="status" x-text="status"></p></template>
							<template x-if="failed"><p class="tf-auth-notice" role="alert" x-text="failed"></p></template>
						</div>
						<template x-if="hasItems">
							<div class="tf-acct-privacy-list">
								<h3>{{ $c['privacy']['history'] }}</h3>
								<ul>
									<template x-for="item in items" :key="item.id">
										<li>
											<span><strong x-text="item.typeText"></strong> · <span x-text="item.date"></span> · <span x-text="item.statusText"></span></span>
											<template x-if="item.download"><a class="tf-acct-link" :href="item.href" download>{{ $c['privacy']['download'] }}</a></template>
											<template x-if="item.download"><small x-text="item.untilText"></small></template>
											<template x-if="item.decision_note"><small x-text="item.decision_note"></small></template>
										</li>
									</template>
								</ul>
							</div>
						</template>
					</section>

					@if ($inApp ?? false)
						{{-- D-224: notifikasi push aplikasi toko. Menggantikan kartu pasang PWA di dalam aplikasi. --}}
						<section class="tf-shop-card tf-acct-card" aria-labelledby="ac-s-push" x-data="appPush">
							<div class="tf-acct-tile-head">
								<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'phone'])</span>
								<h2 id="ac-s-push">{{ $c['appPush']['title'] }}</h2>
							</div>
							<p class="tf-shop-note">{{ $c['appPush']['note'] }}</p>
							<div aria-live="polite">
								<template x-if="state === 'off'"><button type="button" class="tf-btn tf-btn-block" :disabled="busy" @click="enable">{{ $c['appPush']['enable'] }}</button></template>
								<template x-if="state === 'denied'"><p class="tf-auth-notice">{{ $c['appPush']['denied'] }}</p></template>
								<template x-if="state === 'failed'"><p class="tf-auth-notice">{{ $c['appPush']['failed'] }}</p></template>
								<template x-if="state === 'on'">
									<div>
										<p class="tf-auth-notice">{{ $c['appPush']['on'] }}</p>
										<label class="tf-account-check">
											<input type="checkbox" :checked="promo" :disabled="busy" @change="togglePromo">
											<span>{{ $c['appPush']['promo'] }}</span>
										</label>
										<p class="tf-shop-note">{{ $c['appPush']['promoNote'] }}</p>
									</div>
								</template>
							</div>
						</section>
					@endif

					@if ($pwaStore)
						{{-- D-144: pasang aplikasi toko. Android dan Chrome memakai dialog bawaan; iPhone hanya petunjuk. --}}
						<section class="tf-shop-card tf-acct-card" aria-labelledby="ac-s-app" x-data="installApp">
							<div class="tf-acct-tile-head">
								<span class="tf-acct-ico">@include('store.partials.account-icon', ['name' => 'phone'])</span>
								<h2 id="ac-s-app">{{ $c['app']['title'] }}</h2>
							</div>
							<p class="tf-shop-note">{{ $c['app']['note'] }}</p>
							<div aria-live="polite">
								<template x-if="state === 'installed'"><p class="tf-auth-notice">{{ $c['app']['installed'] }}</p></template>
								<template x-if="state === 'ready'"><button type="button" class="tf-btn tf-btn-block tf-acct-install" :disabled="busy" @click="install">{{ $c['app']['install'] }}</button></template>
								<template x-if="state === 'ios'"><p class="tf-auth-notice">{{ $c['app']['ios'] }}</p></template>
								<template x-if="state === 'unsupported'"><p class="tf-auth-notice">{{ $c['app']['unsupported'] }}</p></template>
							</div>
						</section>
					@endif
				</div>
			</div>
		</template>

		{{-- Popup kelengkapan akun: tampil sekali setelah masuk bila email, WhatsApp, atau alamat belum lengkap. Baris yang kurang bisa diketuk langsung. --}}
		<dialog x-ref="completeDialog" class="tf-cmodal tf-comp" aria-labelledby="cp-title" aria-describedby="cp-lead" @click="completeBackdrop">
			<div class="tf-cmodal-sheet">
				<header>
					<div class="tf-comp-head">
						<h2 id="cp-title">{{ $c['complete']['title'] }}</h2>
						<p id="cp-lead">{{ $c['complete']['lead'] }}</p>
					</div>
					<button type="button" class="tf-voucher-close" aria-label="{{ $c['complete']['later'] }}" @click="closeComplete">{{ $site->fa('xmark', 16) }}</button>
				</header>
				<div class="tf-comp-progress" role="group" aria-label="{{ $c['complete']['title'] }}">
					<span class="tf-comp-segs" aria-hidden="true"><template x-for="i in segments" :key="i"><i :class="segClass(i)"></i></template></span>
					<span class="tf-comp-count" x-text="progressText"></span>
				</div>
				<ul class="tf-comp-list">
					<li>
						<template x-if="emailDone"><div class="tf-comp-row is-done"><span class="tf-comp-ico">{{ $site->fa('envelope', 18) }}</span><span class="tf-comp-text"><strong>{{ $c['complete']['email']['label'] }}</strong><span x-text="emailNote"></span></span><span class="tf-comp-state">{{ $site->fa('circle-check', 20) }}</span></div></template>
						<template x-if="emailTodo"><a class="tf-comp-row" href="{{ $site->route('contact') }}"><span class="tf-comp-ico">{{ $site->fa('envelope', 18) }}</span><span class="tf-comp-text"><strong>{{ $c['complete']['email']['label'] }}</strong><span x-text="emailNote"></span></span><span class="tf-comp-state">{{ $site->fa('arrow-right', 16) }}</span></a></template>
					</li>
					<li>
						<template x-if="phoneDone"><div class="tf-comp-row is-done"><span class="tf-comp-ico">{{ $site->fa('whatsapp', 18, 'brands') }}</span><span class="tf-comp-text"><strong>{{ $c['complete']['phone']['label'] }}</strong><span x-text="phoneNote"></span></span><span class="tf-comp-state">{{ $site->fa('circle-check', 20) }}</span></div></template>
						<template x-if="phoneTodo"><button type="button" class="tf-comp-row" @click="goPhone"><span class="tf-comp-ico">{{ $site->fa('whatsapp', 18, 'brands') }}</span><span class="tf-comp-text"><strong>{{ $c['complete']['phone']['label'] }}</strong><span x-text="phoneNote"></span></span><span class="tf-comp-state">{{ $site->fa('arrow-right', 16) }}</span></button></template>
					</li>
					<li>
						<template x-if="addressDone"><div class="tf-comp-row is-done"><span class="tf-comp-ico">{{ $site->fa('location-dot', 18) }}</span><span class="tf-comp-text"><strong>{{ $c['complete']['address']['label'] }}</strong><span x-text="addressNote"></span></span><span class="tf-comp-state">{{ $site->fa('circle-check', 20) }}</span></div></template>
						<template x-if="addressTodo"><a class="tf-comp-row" href="{{ $site->route('addresses') }}"><span class="tf-comp-ico">{{ $site->fa('location-dot', 18) }}</span><span class="tf-comp-text"><strong>{{ $c['complete']['address']['label'] }}</strong><span x-text="addressNote"></span></span><span class="tf-comp-state">{{ $site->fa('arrow-right', 16) }}</span></a></template>
					</li>
				</ul>
				<footer>
					<button type="button" class="tf-od-outline" @click="closeComplete">{{ $c['complete']['later'] }}</button>
				</footer>
			</div>
		</dialog>
	</main>
@endsection
