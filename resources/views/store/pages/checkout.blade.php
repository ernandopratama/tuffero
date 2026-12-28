@extends('store.layouts.app', ['bottomNav' => false, 'legacy' => false])

@php
	$cartWords = $pg['cart'];
@endphp

{{-- Tata letak FigCraft "04 Checkout" dan "04b Checkout / Modal Pengiriman". Pembayaran tetap lewat Snap (D-096): metode dipilih di jendela Midtrans setelah pesanan dibuat. --}}
@section('content')
	<script type="application/json" id="tf-checkout-data">{{ $site->json([...\Illuminate\Support\Arr::only($c, ['errors', 'tooMany', 'failed', 'lead', 'leadSignedIn', 'submit', 'submitting', 'shippingPending', 'saveLabelDefault', 'savedCount', 'voucher', 'search', 'map', 'etd', 'hint', 'barNoShipping', 'grandTotal', 'submitShort', 'addressSaved', 'variant', 'qty', 'each', 'itemsTitle', 'productsTotal', 'shippingTotal']), 'map' => [...\Illuminate\Support\Arr::except($c['map'], 'checkout'), ...$c['map']['checkout']], 'customer' => $storeUser && ! $storeRole, 'otp' => config('services.whatsapp.otp_required') && ! ($storeUser && ! $storeRole) ? [...$c['otp'], 'siteKey' => config('services.turnstile.site_key')] : null, 'captchaSiteKey' => config('services.whatsapp.otp_required') || ($storeUser && ! $storeRole) ? null : config('services.turnstile.site_key')]) }}</script>
	<main class="tf-co" x-data="checkoutPage">
		@include('store.partials.flow-steps', ['steps' => $c['flow'], 'label' => $c['flowLabel'], 'current' => 1, 'variant' => 'stack'])

		<div class="tf-wrap tf-co-wrap tf-checkout">
			<h1 class="tf-sr">{{ $c['title'] }}</h1>

			<template x-if="loading"><p class="tf-co-state" role="status">{{ $cartWords['loading'] }}</p></template>
			<template x-if="loadFailed">
				<div class="tf-co-state" role="alert">
					<p>{{ $c['failed'] }}</p>
					<button type="button" class="tf-btn" @click="loadCart">{{ $cartWords['retry'] }}</button>
				</div>
			</template>
			<template x-if="empty">
				@include('store.partials.empty-state', ['art' => 'bag', 'title' => $cartWords['empty'], 'text' => $cartWords['emptyHint'], 'href' => $site->route('products'), 'cta' => $cartWords['browse']])
			</template>
			<template x-if="blocked">
				<div class="tf-co-state" role="alert">
					<h2>{{ $c['cartProblem'] }}</h2>
					<a href="{{ $site->route('cart') }}" class="tf-btn">{{ $c['backToCart'] }}</a>
				</div>
			</template>

			<template x-if="canFill">
				<form class="tf-co-grid" novalidate @submit.prevent="submit">
					<div class="tf-co-main">
						<section class="tf-co-card" id="co-ship" aria-labelledby="co-ship-title">
							<header class="tf-co-head">
								<span class="tf-co-head-icon">{{ $site->lineIcon('truck', 20) }}</span>
								<h2 id="co-ship-title">{{ $c['shipTitle'] }}</h2>
								<template x-if="addressConfirmed"><button type="button" class="tf-co-head-link" @click="editAddress">{{ $c['editData'] }}</button></template>
							</header>

							<div class="tf-co-edit" :hidden="addressConfirmed" :aria-busy="confirming">
								{{-- Selimut loading satu halaman (kecuali navbar) berisi modal konfirmasi alamat; tampil bersama saat tarif ongkir dimuat. Dipindah ke body karena leluhur bertransformasi menjebak position: fixed. --}}
								<template x-teleport="body">
								<div class="tf-busy" :class="confirming ? 'is-busy' : ''" @keydown.escape.window="onEscape">
									<div class="tf-confirm" role="dialog" aria-modal="true" aria-labelledby="co-confirm-title">
										<h2 id="co-confirm-title">{{ $c['confirmTitle'] }}</h2>
										<p class="tf-confirm-lead">{{ $c['confirmLead'] }}</p>
										<div class="tf-confirm-card">
											<p class="tf-confirm-name" x-text="form.customer_name"></p>
											<p x-text="phoneText"></p>
											<template x-for="line in addressSummary" :key="line"><p x-text="line"></p></template>
											<p x-show="form.customer_email" x-text="form.customer_email"></p>
										</div>
										{{-- Titik rumah ikut dipastikan pembeli sebelum ongkir: titik yang meleset membuat kurir salah tujuan. --}}
										<div class="tf-confirm-pin">
											{{ $site->lineIcon('pin', 18) }}
											<template x-if="pin"><p><strong>{{ $c['map']['confirmPin'] }}</strong> <span x-text="confirmPinText"></span><small>{{ $c['map']['confirmPinCheck'] }}</small></p></template>
											<template x-if="!pin"><p>{{ $c['map']['confirmNoPin'] }}</p></template>
										</div>
										<div class="tf-confirm-status" role="status">
											<template x-if="confirmChecking"><span class="tf-confirm-wait">@include('store.partials.dot-wave') {{ $c['confirmChecking'] }}</span></template>
											<template x-if="confirmDone"><span class="tf-confirm-ok">{{ $site->lineIcon('shieldCheck', 16) }} {{ $c['confirmReady'] }}</span></template>
											<template x-if="confirmFailed"><span class="tf-confirm-bad">{{ $c['courierFailed'] }}</span></template>
										</div>
										<div class="tf-confirm-actions">
											<button type="button" class="tf-confirm-edit" @click="editAddress">{{ $c['confirmEdit'] }}</button>
											<button type="button" class="tf-btn" id="co-confirm-yes" :disabled="accepting" @click="acceptAddress">{{ $c['confirmYes'] }}</button>
										</div>
									</div>
								</div>
								</template>
								<p class="tf-co-hint" x-text="leadText">{{ $c['lead'] }}</p>
								<p class="tf-co-req-note">{{ $c['requiredNote'] }}</p>
								<div class="tf-shop-fields">
									<div class="tf-auth-field is-wide" :class="fieldClass('customer_name')">
										<label for="co-name">{{ $c['name'] }}<span class="tf-req" aria-hidden="true">*</span></label>
										<div class="tf-auth-input"><input id="co-name" aria-required="true" x-model="form.customer_name" autocomplete="name" maxlength="120" :aria-invalid="invalid('customer_name')" @input="clearError('customer_name')"></div>
										<template x-if="invalid('customer_name')"><p role="alert" x-text="errorFor('customer_name')"></p></template>
									</div>
									{{-- Member: email pemesan selalu email akun yang terverifikasi (server mengabaikan isian browser), jadi kolomnya tidak tampil. --}}
									<template x-if="!isCustomer">
									<div class="tf-auth-field" :class="fieldClass('customer_email')">
										<label for="co-email">{{ $c['email'] }} <span class="tf-opt">({{ $c['optional'] }})</span></label>
										<div class="tf-auth-input"><input id="co-email" x-model="form.customer_email" type="email" autocomplete="email" inputmode="email" autocapitalize="off" spellcheck="false" maxlength="190" :aria-invalid="invalid('customer_email')" @input="clearError('customer_email')"></div>
										<template x-if="invalid('customer_email')"><p role="alert" x-text="errorFor('customer_email')"></p></template>
									</div>
									</template>
									<div class="tf-auth-field" :class="fieldClass('customer_phone')">
										<label for="co-phone">{{ $c['phone'] }}<span class="tf-req" aria-hidden="true">*</span></label>
										<div class="tf-auth-input"><input id="co-phone" aria-required="true" x-model="form.customer_phone" type="tel" autocomplete="tel-national" inputmode="tel" maxlength="20" placeholder="0812-3456-7890" aria-describedby="co-phone-hint co-phone-note" :aria-invalid="invalid('customer_phone')" @input="clearError('customer_phone')" @blur="tidyPhone"></div>
										<p id="co-phone-hint" class="tf-field-hint">{{ $c['phoneHint'] }}</p>
										<p id="co-phone-note" class="tf-field-hint">{{ $c['phoneActiveNote'] }}</p>
										<template x-if="invalid('customer_phone')"><p role="alert" x-text="errorFor('customer_phone')"></p></template>
									</div>
								</div>

								{{-- Tombol GPS sejajar judul: langkah termudah ditaruh paling depan, terutama bagi pembeli lanjut usia. --}}
								<div class="tf-co-subrow">
									<h3 class="tf-co-sub">{{ $c['addressTitle'] }}</h3>
									@include('store.partials.gps-button', ['prefix' => 'co', 'words' => $c])
								</div>
								{{-- D-221: peta tidak tampil di checkout, jadi status GPS dan galat titik tampil di bawah tombol GPS. data-tf-error = id yang difokuskan goToError(). --}}
								<template x-if="pinFinding"><p class="tf-map-gps-note" role="status" x-text="mapBusyText"></p></template>
								<template x-if="invalid('latitude') || invalid('longitude')"><p class="tf-shop-issue" role="alert" data-tf-error="co-map-gps" x-text="errorFor('latitude') || errorFor('longitude')"></p></template>
								<template x-if="hasSaved">
									<button type="button" class="tf-co-saved" @click="openAddresses" aria-haspopup="dialog">
										<span class="tf-co-saved-ico">{{ $site->lineIcon('pin', 20) }}</span>
										<span class="tf-co-saved-text"><strong>{{ $c['pickSaved'] }}</strong><small x-text="savedCountText"></small></span>
										<span class="tf-co-saved-go">{{ $site->lineIcon('chevronRight', 18) }}</span>
									</button>
								</template>
								<div class="tf-shop-fields">
									<div class="tf-auth-field is-wide" :class="fieldClass('street')">
										<label for="co-street">{{ $c['street'] }}<span class="tf-req" aria-hidden="true">*</span></label>
										{{-- Kotak bertambah tinggi mengikuti isi; Enter tidak membuat baris baru supaya alamat tetap satu baris untuk label kurir. --}}
										<div class="tf-auth-input is-area"><textarea id="co-street" rows="1" aria-required="true" x-model="form.street" autocomplete="street-address" maxlength="255" aria-describedby="co-street-hint" :aria-invalid="invalid('street')" @input="clearError('street')" @keydown.enter.prevent x-init="fitArea($el)"></textarea></div>
										<p id="co-street-hint" class="tf-field-hint">{{ $c['streetHint'] }}</p>
										<template x-if="invalid('street')"><p role="alert" x-text="errorFor('street')"></p></template>
									</div>
									@include('store.partials.region-combo', ['field' => 'province', 'label' => $c['province'], 'prefix' => 'co', 'words' => $c, 'required' => true])
									@include('store.partials.region-combo', ['field' => 'district', 'label' => $c['district'], 'prefix' => 'co', 'words' => $c, 'required' => true])
									@include('store.partials.region-combo', ['field' => 'city', 'label' => $c['city'], 'prefix' => 'co', 'words' => $c, 'required' => true])
									<div class="tf-auth-field" :class="fieldClass('postal_code')">
										<label for="co-postal">{{ $c['postal'] }}<span class="tf-req" aria-hidden="true">*</span></label>
										<div class="tf-auth-input"><input id="co-postal" aria-required="true" x-model="form.postal_code" list="co-postal-list" autocomplete="postal-code" inputmode="numeric" maxlength="5" :aria-invalid="invalid('postal_code')" @input="clearError('postal_code')"></div>
										<datalist id="co-postal-list"><template x-for="code in postalOptions" :key="code"><option :value="code"></option></template></datalist>
										<template x-if="invalid('postal_code')"><p role="alert" x-text="errorFor('postal_code')"></p></template>
									</div>
								</div>
								<template x-if="canSaveAddress">
									<div style="display: contents">
										<label class="tf-account-check"><input x-model="saveAddress" type="checkbox"> {{ $c['saveAddress'] }}</label>
										<template x-if="saveAddress">
											<div class="tf-auth-field">
												<label for="co-save-label">{{ $c['saveLabel'] }} <span class="tf-opt">({{ $c['optional'] }})</span></label>
												<div class="tf-auth-input"><input id="co-save-label" x-model="saveLabel" maxlength="50"></div>
											</div>
										</template>
									</div>
								</template>
							</div>

							<template x-if="addressConfirmed">
								<div class="tf-co-confirmed" aria-live="polite">
									{{-- Verifikasi WhatsApp tamu (D-051, D-093). Tampil hanya bila WHATSAPP_OTP_REQUIRED aktif dan pengunjung belum masuk sebagai member. Kartu penuh di atas alamat dan kurir; kurir terkunci sampai nomor terverifikasi. --}}
									<template x-if="otpRequired">
										<div class="tf-co-tile tf-co-otp" :class="otpIsVerified && 'is-verified'" id="co-otp" aria-labelledby="co-otp-title">
											<span class="tf-co-tile-top">
												<span class="tf-co-tile-meta" id="co-otp-title">{{ $site->lineIcon('shieldCheck', 14) }} {{ $c['otp']['title'] }}</span>
											</span>
											<div aria-live="polite" style="display: contents">
												<template x-if="otpIsVerified">
													<div class="tf-co-verified" role="status">
														<span class="tf-co-verified-badge" aria-hidden="true">{{ $site->lineIcon('check', 22) }}</span>
														<span class="tf-co-verified-text"><strong x-text="otpVerifiedTitle"></strong><span><b class="tf-co-otp-phone" x-text="otpTarget"></b> <span x-text="otpVerifiedNote"></span></span></span>
													</div>
												</template>
												<template x-if="otpNeedsLogin">
													<span style="display: contents">
														<p class="tf-co-tile-text">{{ $c['otp']['loginRequired'] }}</p>
														<a href="{{ $site->route('account') }}" class="tf-btn">{{ $c['otp']['signIn'] }}</a>
													</span>
												</template>
												<template x-if="otpShowForm">
													<span style="display: contents">
														<p class="tf-co-tile-text tf-co-otp-lead"><span x-text="otpLeadBefore"></span><strong class="tf-co-otp-phone" x-text="otpTarget"></strong><span x-text="otpLeadAfter"></span></p>
														<template x-if="otpSent">
														<div class="tf-co-otp-field">
															{{-- Label dan Tempel satu baris: tombol bantu tepat di samping yang dibantunya, kotak kode di tengah di bawahnya. --}}
															<div class="tf-co-otp-head">
																<label for="co-otp-code" class="tf-co-otp-label">{{ $c['otp']['code'] }}</label>
																<button type="button" class="tf-co-paste" :disabled="otpBusy" @click="pasteOtp">{{ $site->lineIcon('clipboard', 16) }} {{ $c['otp']['paste'] }}</button>
															</div>
															<div class="tf-otp tf-co-otp-cells" :class="otpCellsClass">
																<input id="co-otp-code" :value="otpCode" @input="onOtpInput" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" aria-describedby="co-otp-hint" :aria-invalid="otpInvalid" :disabled="otpBusy">
																<template x-for="i in otpCells" :key="i"><span :class="otpCellClass(i)" aria-hidden="true" x-text="otpCellText(i)"></span></template>
															</div>
															<p id="co-otp-hint" class="tf-co-otp-hint"><span class="tf-co-otp-hint-icon" aria-hidden="true">{{ $site->lineIcon('whatsapp', 16) }}</span><span x-text="otpCodeHint"></span></p>
														</div>
													</template>
														<div id="co-turnstile"></div>
														<button type="button" class="tf-wa-btn" :disabled="!otpCanSend" @click="sendOtp"><span class="tf-wa-fly"><span class="tf-wa-icon">{{ $site->lineIcon('whatsapp', 22) }}</span></span><span class="tf-wa-label" x-text="otpSendText"></span></button>
													</span>
												</template>
												<template x-if="otpBusy"><span class="tf-confirm-wait" role="status">@include('store.partials.dot-wave') <span x-text="otpBusyText"></span></span></template>
												<template x-if="otpError"><p class="tf-shop-issue" role="alert" x-text="otpError"></p></template>
											</div>
										</div>
									</template>

									<div class="tf-co-tile">
										<div class="tf-co-tile-top">
											<span class="tf-co-pill" x-text="addressBadge"></span>
											<span class="tf-co-tile-meta" x-text="phoneText"></span>
										</div>
										<p class="tf-co-tile-name" x-text="form.customer_name"></p>
										<template x-for="line in addressSummary" :key="line"><p class="tf-co-tile-text" x-text="line"></p></template>
										<p class="tf-co-tile-text" x-show="form.customer_email" x-text="form.customer_email"></p>
										<template x-if="hasSaved"><button type="button" class="tf-co-tile-change" @click="openAddresses" aria-haspopup="dialog">{{ $c['changeAddress'] }} {{ $site->lineIcon('chevronRight', 14) }}</button></template>
									</div>

									<button type="button" class="tf-co-tile tf-co-courier" id="co-courier" :class="courierTileClass" :disabled="!phoneOk" @click="openShipping" aria-haspopup="dialog">
										<span class="tf-co-tile-top">
											<span class="tf-co-tile-meta">{{ $site->lineIcon('truck', 14) }} {{ $c['courierLabel'] }}</span>
											<span class="tf-co-tile-link">{{ $c['courierChange'] }} {{ $site->lineIcon('chevronDown', 14) }}</span>
										</span>
										<template x-if="!phoneOk"><span class="tf-co-tile-text">{{ $c['otp']['courierLocked'] }}</span></template>
											<template x-if="phoneOk && ratesLoading"><span class="tf-co-tile-text" role="status">{{ $c['courierLoading'] }}</span></template>
										<template x-if="phoneOk && !ratesLoading && ratesFailed"><span class="tf-co-tile-text is-issue">{{ $c['courierFailed'] }} {{ $c['courierRetry'] }}</span></template>
										<template x-if="phoneOk && noRates"><span class="tf-co-tile-text">{{ $c['courierNone'] }}</span></template>
										<template x-if="phoneOk && !ratesLoading && !ratesFailed && hasRates && !selected">
											<span style="display: contents">
												<span class="tf-co-tile-name">{{ $c['courierChoose'] }}</span>
												<span class="tf-co-tile-text">{{ $c['courierChooseHint'] }}</span>
											</span>
										</template>
										<template x-if="phoneOk && selected">
											<span style="display: contents">
												<span class="tf-co-tile-name" x-text="selected.label"></span>
												<template x-if="etdText(selected)"><span class="tf-co-tile-text">{{ $site->lineIcon('clock', 14) }} <span x-text="etdText(selected)"></span></span></template>
												<span class="tf-co-tile-fee" x-text="rupiah(selected.fee)"></span>
											</span>
										</template>
									</button>
									{{-- Turnstile tamu tanpa OTP (D-208): biasanya tidak terlihat, tampil hanya bila Cloudflare meminta interaksi. --}}
									<template x-if="!isCustomer && words.captchaSiteKey"><div id="co-captcha" x-init="renderGuestCaptcha($el)"></div></template>
								</div>
							</template>
							<template x-if="invalid('courier')"><p class="tf-shop-issue" role="alert" x-text="errorFor('courier')"></p></template>
						</section>

						{{-- Kartu Metode Pembayaran disembunyikan sementara (Midtrans tetap dipakai setelah pesanan dibuat); hapus tanda komentar ini untuk menampilkannya lagi.
						<section class="tf-co-card" aria-labelledby="co-pay-title">
							<header class="tf-co-head">
								<span class="tf-co-head-icon">{{ $site->lineIcon('card', 20) }}</span>
								<h2 id="co-pay-title">{{ $c['payTitle'] }}</h2>
								<span class="tf-co-pill">{{ $c['payBadge'] }}</span>
							</header>
							<div class="tf-co-method">
								<span class="tf-co-radio is-on" aria-hidden="true"></span>
								<div class="tf-co-method-body">
									<p class="tf-co-method-name">{{ $c['payName'] }}</p>
									<p class="tf-co-method-text">{{ $c['payText'] }}</p>
									<div class="tf-co-method-note">
										<small>{{ $c['payNote'] }}</small>
										<strong>{{ $c['payNoteSub'] }}</strong>
									</div>
								</div>
								<span class="tf-co-chip">Midtrans</span>
							</div>
							<p class="tf-co-secure">{{ $site->lineIcon('shieldCheck', 16) }} {{ $c['paySecure'] }}</p>
						</section>
						--}}

						<section class="tf-co-card" aria-labelledby="co-items-title">
							<header class="tf-co-head">
								<span class="tf-co-head-icon">{{ $site->lineIcon('basket', 20) }}</span>
								<h2 id="co-items-title" x-text="itemsTitle"></h2>
							</header>
							<ul class="tf-co-items">
								<template x-for="item in lines" :key="item.sku">
									<li>
										<span class="tf-co-photo">
											<template x-if="item.photo"><img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" aria-label="{{ __('store.photoZoom.open') }}" :src="photoUrl(item)" alt="" width="64" height="64" loading="lazy" decoding="async"></template>
										</span>
										<span class="tf-co-item-info">
											<span class="tf-co-item-name" x-text="item.product_name"></span>
											<template x-if="hasVariant(item)"><span class="tf-co-item-variant" x-text="variantText(item)"></span></template>
											<span class="tf-co-item-qty" x-text="qtyText(item)"></span>
										</span>
										<span class="tf-co-item-price">
											<strong x-text="rupiah(item.line_total)"></strong>
											<small x-text="eachText(item)"></small>
										</span>
									</li>
								</template>
							</ul>
						</section>
					</div>

					<aside class="tf-co-side">
						<div class="tf-co-card tf-co-bill">
							<header class="tf-co-head is-plain">
								<h2>{{ $c['billTitle'] }}</h2>
							</header>
							<dl class="tf-co-rows">
								<div><dt x-text="productsTotalText"></dt><dd x-text="subtotalText"></dd></div>
								<template x-if="hasSaving"><div class="is-note"><dt>{{ $c['saving'] }}</dt><dd x-text="savingText"></dd></div></template>
								<div><dt x-text="shippingText"></dt><dd x-text="feeText"></dd></div>
								<template x-for="a in applied" :key="a.code">
									<div class="is-minus" :class="isShippingVoucher(a) && 'is-ship'">
										<dt><template x-if="isShippingVoucher(a)"><span>{{ $site->lineIcon('truck', 14) }}</span></template><template x-if="!isShippingVoucher(a)"><span>{{ $site->lineIcon('gift', 14) }}</span></template> <span x-text="appliedLine(a)"></span> <button type="button" class="tf-co-inline" @click="removeVoucher(a)">{{ $c['voucher']['remove'] }}</button></dt>
										<dd x-text="appliedText(a)"></dd>
									</div>
								</template>
							</dl>
							<button type="button" class="tf-co-voucher" aria-haspopup="dialog" @click="openVouchers">{{ $site->lineIcon('gift', 16) }} <span x-text="voucherButtonText"></span></button>
							<template x-if="voucherNotice">
								<div class="tf-shop-issue" role="alert">
									<p x-text="voucherNotice"></p>
									<p class="tf-co-note"><button type="button" class="tf-co-inline" @click="openVouchers">{{ $c['voucher']['usedOthers'] }}</button> · <a class="tf-co-inline" href="/masuk">{{ $c['voucher']['usedLogin'] }}</a></p>
								</div>
							</template>
							<div class="tf-co-total">
								<span>{{ $c['grandTotal'] }}</span>
								<strong x-text="totalText"></strong>
							</div>
							<template x-if="formError"><p class="tf-shop-issue" id="co-form-error" tabindex="-1" role="alert" data-tf-error="co-form-error" x-text="formError"></p></template>
							{{-- D-161: tautan umum saja (member ke Pesanan Saya, tamu ke Cek Pesanan), tanpa nomor pesanan atau token. --}}
							<template x-if="unpaidLimit">
								<div class="tf-shop-issue" id="co-unpaid" role="alert">
									<p>{{ $c['errors']['unpaid_limit_reached'] }}</p>
									@if ($storeUser && ! $storeRole)
										<p class="tf-co-note"><a class="tf-co-inline" href="{{ $site->route('orders') }}">{{ $c['unpaidLimit']['member'] }}</a></p>
									@else
										<p class="tf-co-note"><a class="tf-co-inline" href="{{ $site->route('track') }}">{{ $c['unpaidLimit']['guest'] }}</a></p>
									@endif
								</div>
							</template>
								<template x-if="submitHint"><p class="tf-co-next" x-text="submitHint"></p></template>
							<button type="submit" class="tf-btn tf-btn-block tf-co-submit" :class="submitClass" :disabled="lockSubmit" :aria-disabled="submitBlocked" :aria-busy="submitting">
								{{ $site->lineIcon('lock', 16) }}<span x-text="submitText"></span>{{ $site->lineIcon('arrowRight', 18) }}
							</button>
							<div class="tf-co-links">
								@include('store.partials.back-button', ['click' => 'backToEdit', 'label' => $c['backToEdit']])
								@include('store.partials.back-button', ['href' => $site->route('cart'), 'label' => $c['backToCart']])
							</div>
							<p class="tf-co-note">{{ $c['serverNote'] }}</p>
						</div>
						<div class="tf-co-help">
							<span class="tf-co-help-icon">{{ $site->lineIcon('headset', 18) }}</span>
							<div><strong>{{ $c['helpTitle'] }}</strong><small>{{ $c['helpText'] }}</small></div>
							<a href="{{ $site->route('contact') }}" class="tf-co-help-link">{{ $c['helpCta'] }}</a>
						</div>
					</aside>
					{{-- HP dan tablet: ringkasan ada di bawah daftar item, jadi total dan tombol bayar ikut menempel di bawah layar sampai tombol bayar di ringkasan terlihat. --}}
					<div class="tf-co-bar" :class="barClass" :inert="!barOn">
						<div><span x-text="barLabel"></span><strong x-text="totalText"></strong></div>
						<button type="submit" class="tf-btn tf-co-submit-bar" :class="submitClass" :disabled="lockSubmit" :aria-disabled="submitBlocked" :aria-busy="submitting"><span x-text="barButtonText"></span></button>
					</div>
				</form>
			</template>
		</div>

		<dialog x-ref="shipDialog" class="tf-co-dialog tf-co-ship-dialog" aria-labelledby="co-ship-dialog-title" @click="shippingBackdrop" @close="clearDraft">
			<div class="tf-co-dialog-sheet">
				<header class="tf-co-dialog-head">
					<div>
						<h2 id="co-ship-dialog-title">{{ $site->lineIcon('truck', 20) }} {{ $c['modalTitle'] }}</h2>
						<p>{{ $c['modalLead'] }}</p>
					</div>
					<button type="button" class="tf-co-dialog-close" aria-label="{{ $c['modalClose'] }}" @click="closeShipping">{{ $site->lineIcon('close', 20) }}</button>
				</header>
				<div class="tf-co-dialog-body">
					<template x-if="ratesLoading"><p class="tf-shop-note" role="status">{{ $c['courierLoading'] }}</p></template>
					<template x-if="!ratesLoading && ratesFailed"><p class="tf-shop-issue" role="alert">{{ $c['courierFailed'] }} <button type="button" class="tf-shop-link" @click="retryRates">{{ $c['courierRetry'] }}</button></p></template>
					<template x-if="noRates"><p class="tf-shop-note">{{ $c['courierNone'] }}</p></template>
					<div class="tf-co-options" role="radiogroup" aria-labelledby="co-ship-dialog-title">
						<template x-for="rate in sortedRates" :key="rateKey(rate)">
							<label class="tf-co-option">
								<input type="radio" name="co-courier-draft" class="tf-sr" :checked="isDraft(rate)" @change="pickDraft(rate)">
								<span class="tf-co-radio" aria-hidden="true"></span>
								<span class="tf-co-option-logo">
									<template x-if="courierLogo(rate)"><img :src="courierLogo(rate)" alt="" width="56" height="32" loading="lazy" decoding="async"></template>
									<template x-if="!courierLogo(rate)"><b x-text="courierInitials(rate)"></b></template>
								</span>
								<span class="tf-co-option-info">
									<span class="tf-co-option-name"><span x-text="rate.label"></span><template x-if="isCheapest(rate)"><em class="tf-co-option-tag">{{ $c['courierCheapest'] }}</em></template></span>
									<template x-if="etdText(rate)"><small>{{ $site->lineIcon('clock', 14) }}<span x-text="etdText(rate)"></span></small></template>
								</span>
								<strong class="tf-co-option-fee" x-text="rupiah(rate.fee)"></strong>
							</label>
						</template>
					</div>
				</div>
				<footer class="tf-co-dialog-foot">
					<button type="button" class="tf-co-ghost" @click="closeShipping">{{ $c['modalCancel'] }}</button>
					<button type="button" class="tf-btn" :disabled="!draft" @click="applyShipping">{{ $c['modalApply'] }} {{ $site->lineIcon('check', 16) }}</button>
				</footer>
			</div>
		</dialog>

		<dialog x-ref="addrDialog" class="tf-co-dialog tf-co-addr-dialog" aria-labelledby="co-addr-title" @click="addrBackdrop" @close="clearAddrDraft">
			<div class="tf-co-dialog-sheet">
				<header class="tf-co-dialog-head">
					<div>
						<h2 id="co-addr-title">{{ $site->lineIcon('pin', 20) }} {{ $c['addrModalTitle'] }}</h2>
						<p>{{ $c['addrModalLead'] }}</p>
					</div>
					<button type="button" class="tf-co-dialog-close" aria-label="{{ $c['modalClose'] }}" @click="closeAddresses">{{ $site->lineIcon('close', 20) }}</button>
				</header>
				<div class="tf-co-dialog-body">
					<div class="tf-co-options" role="radiogroup" aria-labelledby="co-addr-title">
						<template x-for="address in addresses" :key="address.id">
							<label class="tf-co-option is-address">
								<input type="radio" name="co-address-draft" class="tf-sr" :checked="isAddrDraft(address)" @change="pickAddrDraft(address)">
								<span class="tf-co-radio" aria-hidden="true"></span>
								<span class="tf-co-option-info">
									<span class="tf-co-option-name"><span x-text="address.label"></span><template x-if="address.is_default"><em class="tf-co-option-tag">{{ $c['addrDefault'] }}</em></template></span>
									<span class="tf-co-addr-who" x-text="addrWho(address)"></span>
									<template x-for="line in addrLines(address)" :key="line"><small x-text="line"></small></template>
								</span>
							</label>
						</template>
					</div>
					<a href="{{ $site->route('addresses') }}" class="tf-shop-link tf-co-addr-manage">{{ $c['addrManage'] }}</a>
				</div>
				<footer class="tf-co-dialog-foot">
					<button type="button" class="tf-co-ghost" @click="manualAddress">{{ $site->lineIcon('plus', 16) }} {{ $c['addrManual'] }}</button>
					<button type="button" class="tf-btn" :disabled="addrDraft === ''" @click="applyAddress">{{ $c['addrApply'] }} {{ $site->lineIcon('check', 16) }}</button>
				</footer>
			</div>
		</dialog>

		@include('store.partials.voucher-picker', ['v' => $c['voucher']])
	</main>
@endsection
