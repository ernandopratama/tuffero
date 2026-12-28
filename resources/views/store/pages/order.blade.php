@extends('store.layouts.app', ['legacy' => false])

{{-- Satu halaman, beberapa tampilan menurut status pesanan dari server:
     menunggu bayar = FigCraft "11 Pembayaran" (Snap, D-096), Snap gagal = "11c", kedaluwarsa = "11b",
     dibayar/diproses/dikirim = "05 Status Pesanan", selesai = "06 Pesanan Selesai". --}}
@section('content')
	{{-- Cetak resi retur (D-239): hanya gambar label, selebar 100 mm, supaya pas di kertas A4 maupun printer label. --}}
	<style nonce="{{ Vite::cspNonce() }}">
		@media screen { .tf-print-label{ display: none; } }
		@media print {
			body:has(> .tf-print-label) > *:not(.tf-print-label){ display: none !important; }
			.tf-print-label{ display: block; width: 100mm; height: auto; margin: 0; }
		}
	</style>
	<script type="application/json" id="tf-order-data">{{ $site->json(['ref' => $ref, 'section' => $section, 'words' => ['sections' => $c['sections'], 'status' => $c['status'], 'cancelStatus' => $c['cancel']['status'], 'cancelErrors' => $c['cancel']['errors'], 'tooMany' => $c['cancel']['tooMany'], 'review' => $c['review'], 'cancelDone' => $c['cancel']['done'], 'cancelHold' => $c['cancel']['hold'],'cancelFailed' => $c['cancel']['failed'], 'cancelNowErrors' => $c['cancel']['now']['errors'], 'cancelNowFailed' => $c['cancel']['now']['failed'], 'changeMethod' => $c['changeMethod'], 'payFailed' => $c['payFailed'], 'payExpired' => $c['payExpired'], ...\Illuminate\Support\Arr::only($c, ['payEyebrow', 'payBefore', 'reviewDue', 'how', 'products', 'shippingWith', 'expiredText', 'failedText', 'heading', 'carrierHeading', 'carrierStage', 'carrierEnd', 'thanks', 'stageLabel', 'stageState', 'itemsCount', 'doneTitle', 'itemsBadge', 'stillPending', 'checking', 'paidCheck', 'copy', 'copied', 'stages', 'link', 'proofAlt']), 'returns' => [...$c['returns'], 'reasons' => trans('store.pages.refund.reasons'), 'choices' => trans('store.pages.refund.choices')], 'track' => $c['track'], 'payout' => $c['payout']], 'pay' => $pay]) }}</script>
	<main class="tf-co tf-od" x-data="orderPage">
		<template x-if="showFlow">
			<div>@include('store.partials.flow-steps', ['steps' => $c['flow'], 'label' => $c['flowLabel'], 'variant' => 'inline'])</div>
		</template>

		<div class="tf-wrap tf-co-wrap">
			<template x-if="loading"><p class="tf-co-state" role="status">{{ $pg['cart']['loading'] }}</p></template>
			<template x-if="notFound">
				<div class="tf-od-status">
					<span class="tf-od-status-icon">{{ $site->lineIcon('alert', 28) }}</span>
					<h1>{{ $c['notFoundTitle'] }}</h1>
					<p>{{ $c['notFoundText'] }}</p>
					<div class="tf-od-actions"><a href="{{ $site->route('track') }}" class="tf-btn">{{ $c['lookup'] }}</a></div>
				</div>
			</template>
			<template x-if="failed">
				<div class="tf-od-status" role="alert">
					<span class="tf-od-status-icon">{{ $site->lineIcon('alert', 28) }}</span>
					<h1>{{ $c['loadFailed'] }}</h1>
					<div class="tf-od-actions"><button type="button" class="tf-btn" @click="load">{{ $c['retry'] }}</button></div>
				</div>
			</template>

			{{-- D-272: dibuka dari tautan WhatsApp atau email. --}}
			<template x-if="isLimited">
				<p class="tf-od-muted tf-od-limited">{{ $c['limited'] }} <a :href="lookupUrl" class="tf-od-link">{{ $c['limitedCta'] }}</a></p>
			</template>

			{{-- D-252: /pesanan/{ref}/retur dan /pesanan/{ref}/penilaian. view = 'sub' sehingga tampilan status pesanan tidak ikut tampil. --}}
			<template x-if="view === 'sub'">
				<div class="tf-od-done tf-od-enter tf-od-sub">
					@include('store.partials.back-button', ['bindHref' => 'orderHref', 'label' => $c['sections']['back'], 'class' => 'tf-od-back'])
					<section :class="section === 'returns' ? 'tf-rq-page' : 'tf-od-card'">
						<h1 class="tf-od-title" x-text="subTitle"></h1>
						<p class="tf-od-muted">{{ $c['sections']['order'] }} <strong x-text="order.order_number"></strong></p>
						<template x-if="section === 'returns'">
							<div>
								@include('store.partials.order-returns')
								<template x-if="!returnCards.length">@include('store.partials.empty-state', ['art' => 'receipt', 'title' => $c['sections']['returnsEmptyTitle'], 'text' => $c['sections']['returnsEmpty'], 'href' => null])</template>
								{{-- Tombol hanya bila masih ada barang yang bisa diajukan; selain itu cukup keterangan. --}}
								<template x-if="canRefund"><div class="tf-od-sub-actions">@include('store.partials.order-refund-button')</div></template>
								<template x-if="order.refund_state === 'claimed'"><p class="tf-od-muted tf-rq-note">{{ $c['returns']['allClaimed'] }}</p></template>
								<template x-if="order.refund_state === 'closed'"><p class="tf-od-muted tf-rq-note">{{ $c['refundClosed'] }}</p></template>
							</div>
						</template>
						<template x-if="section === 'reviews' && !reviewItems.length">@include('store.partials.empty-state', ['art' => 'star', 'title' => $c['sections']['reviewsEmptyTitle'], 'text' => $c['sections']['reviewsEmpty'], 'href' => null])</template>
					</section>
					<template x-if="section === 'reviews'">
						<div>
							<template x-if="reviewItems.length">
								<section class="tf-od-card tf-od-rate" aria-labelledby="od-rate-title">
									<h2 class="tf-od-h2 is-ruled" id="od-rate-title">{{ $c['review']['title'] }}</h2>
									<p class="tf-od-muted">{{ $c['review']['hint'] }}</p>
									<ul class="tf-od-rate-list">
										<template x-for="item in reviewItems" :key="item.sku">
											<li>
												<strong x-text="productName(item)"></strong>
												<template x-if="item.review">
													<p class="tf-od-muted"><span class="tf-od-rate-stars"><template x-for="n in 5" :key="n"><i :class="{ 'is-on': n <= item.review.rating }">{{ $site->icon('star', 18) }}</i></template></span> <span>{{ $c['review']['done'] }}</span></p>
												</template>
												<template x-if="!item.review">
													@include('store.partials.review-form', ['r' => $c['review'], 'single' => false])
												</template>
											</li>
										</template>
									</ul>
									{{-- Satu tombol untuk semua barang yang belum dinilai. --}}
									<template x-if="pendingReviewCount">
										<div class="tf-od-rate-send">
											<button type="button" class="tf-btn" :disabled="reviewBusy === 'all'" :aria-busy="reviewBusy === 'all'" @click="sendAllReviews()">
												<span x-show="reviewBusy !== 'all'">{{ $c['review']['send'] }}</span>
												<span x-show="reviewBusy === 'all'">{{ $c['review']['sending'] }}</span>
											</button>
											<p class="tf-od-muted" x-show="manyPendingReviews">{{ $c['review']['sendAllHint'] }}</p>
										</div>
									</template>
								</section>
							</template>
						</div>
					</template>
				</div>
			</template>

			{{-- 11 Pembayaran · Menunggu --}}
			<template x-if="view === 'pay'">
				<div class="tf-od-pay tf-od-enter">
					<div class="tf-od-intro">
						<p class="tf-od-eyebrow" x-text="payEyebrow"></p>
						<h1 class="tf-od-title">{{ $c['payTitle'] }}</h1>
						<p class="tf-od-lead">{{ $c['payLead'] }}</p>
					</div>
					<div class="tf-od-cols">
						<div class="tf-od-left">
							<template x-if="order.cancel_pending">
								<div class="tf-od-card" role="status">
									<p class="tf-od-strong">{{ $c['cancelPending'][0] }}</p>
									<p class="tf-od-muted">{{ $c['cancelPending'][1] }}</p>
								</div>
							</template>
							<div class="tf-od-card tf-od-deadline">
								<span class="tf-od-deadline-icon">{{ $site->lineIcon('clock', 20) }}</span>
								<div>
									<p class="tf-od-strong" x-text="payBeforeText"></p>
									<p class="tf-od-muted">{{ $c['holdNote'] }}</p>
								</div>
								<strong class="tf-od-clock" role="timer" aria-label="{{ $c['countdown'] }}" x-text="clock"></strong>
							</div>

							<div class="tf-od-card tf-od-bill">
								<p class="tf-od-eyebrow">{{ $c['payMethod'] }}</p>
								<div class="tf-od-bill-row">
									<p class="tf-od-bill-big" x-text="gatewayName"></p>
									@if ($pay)
										<template x-if="canPayNow"><button type="button" class="tf-btn tf-od-paynow" @click="pay" :disabled="payBusy" :aria-busy="payBusy">{{ $site->lineIcon('lock', 16) }} {{ $c['payNow'] }}</button></template>
									@endif
								</div>
								@unless ($pay)
									<p class="tf-shop-issue">{{ $c['paymentPending'] }}</p>
								@endunless
								<template x-if="payError"><p class="tf-shop-issue" role="alert" x-text="payError"></p></template>
								{{-- Panel pembayaran ditanam di halaman (Midtrans snap.embed atau iframe DOKU), bukan popup melayang. --}}
								<template x-if="embedded"><div class="tf-od-embed" id="snap-container"></div></template>
								@if ($pay)
									<div class="tf-od-actions is-start">@include('store.partials.order-change-method')</div>
								@endif
								<hr>
								<div class="tf-od-bill-row">
									<span class="tf-od-muted is-lg">{{ $c['amount'] }}</span>
									<strong class="tf-od-amount" x-text="rupiah(order.total)"></strong>
								</div>
							</div>

							<div class="tf-od-card">
								<h2 class="tf-od-h2">{{ $c['howTitle'] }}</h2>
								<ol class="tf-od-how">
									<template x-for="(step, i) in howSteps" :key="i">
										<li><span x-text="stepNumber(i)"></span><p x-text="step"></p></li>
									</template>
								</ol>
							</div>

							<div class="tf-od-actions is-start">
								<template x-if="payStarted"><button type="button" class="tf-btn tf-od-wide" @click="checkPaid" :disabled="checking" x-text="checkText"></button></template>
								<template x-if="order.can_cancel">@include('store.partials.order-cancel-button')</template>
								@include('store.partials.order-cancel-now')
							</div>
							<template x-if="stillPending"><p class="tf-od-muted" role="status">{{ $c['stillPending'] }}</p></template>
							@include('store.partials.order-cancel', ['withForm' => false])
							@include('store.partials.order-cancel-modal')
						</div>

						<aside class="tf-od-card tf-od-summary">
							<h2 class="tf-od-h2">{{ $c['summaryTitle'] }}</h2>
							<dl class="tf-od-rows">
								<div><dt x-text="productsText"></dt><dd x-text="rupiah(order.subtotal)"></dd></div>
								<div><dt x-text="shippingWithText"></dt><dd x-text="rupiah(order.shipping_fee)"></dd></div>
								<template x-if="hasDiscount"><div><dt>{{ $c['discount'] }} <small x-text="order.voucher_label"></small></dt><dd x-text="discountText"></dd></div></template>
							</dl>
							<div class="tf-od-sum-total"><span>{{ $c['total'] }}</span><strong x-text="rupiah(order.total)"></strong></div>
							<div class="tf-od-verified">
								{{ $site->lineIcon('shieldCheck', 20) }}
								<div><strong>{{ $c['verifiedTitle'] }}</strong><p>{{ $c['verifiedText'] }}</p></div>
							</div>
							<p class="tf-od-muted">{{ $c['saveLink'] }}</p>
							@include('store.partials.copy-button', ['label' => $c['copy'], 'click' => 'copyLink', 'class' => 'is-block'])
						</aside>
					</div>
				</div>
			</template>

			{{-- Menunggu persetujuan Admin Toko (D-132): pesanan sudah bernomor, pembayaran belum dibuka. --}}
			<template x-if="view === 'review'">
				<div class="tf-od-pay tf-od-enter">
					<div class="tf-od-intro">
						<p class="tf-od-eyebrow" x-text="payEyebrow"></p>
						<h1 class="tf-od-title">{{ $c['reviewTitle'] }}</h1>
						<p class="tf-od-lead">{{ $c['reviewLead'] }}</p>
					</div>
					<div class="tf-od-cols">
						<div class="tf-od-left">
							<div class="tf-od-card tf-od-deadline" role="status">
								<span class="tf-od-deadline-icon">{{ $site->lineIcon('clock', 20) }}</span>
								<div>
									<p class="tf-od-strong" x-text="reviewDueText"></p>
									<p class="tf-od-muted">{{ $c['reviewHold'] }}</p>
								</div>
							</div>

							<div class="tf-od-card">
								<h2 class="tf-od-h2">{{ $c['reviewStepsTitle'] }}</h2>
								<ol class="tf-od-how">
									@foreach ($c['reviewSteps'] as $i => $step)
										<li><span>{{ $i + 1 }}</span><p>{{ $step }}</p></li>
									@endforeach
								</ol>
								<p class="tf-od-muted">{{ $c['reviewCheck'] }}</p>
							</div>

							<div class="tf-od-actions is-start">
								@include('store.partials.slide-button', ['href' => $site->route('contact'), 'label' => $c['help']])
								<template x-if="order.can_cancel">@include('store.partials.order-cancel-button')</template>
								@include('store.partials.order-cancel-now')
							</div>
							@include('store.partials.order-cancel', ['withForm' => false])
							@include('store.partials.order-cancel-modal')
						</div>

						<aside class="tf-od-card tf-od-summary">
							<h2 class="tf-od-h2">{{ $c['summaryTitle'] }}</h2>
							<dl class="tf-od-rows">
								<div><dt x-text="productsText"></dt><dd x-text="rupiah(order.subtotal)"></dd></div>
								<div><dt x-text="shippingWithText"></dt><dd x-text="rupiah(order.shipping_fee)"></dd></div>
								<template x-if="hasDiscount"><div><dt>{{ $c['discount'] }} <small x-text="order.voucher_label"></small></dt><dd x-text="discountText"></dd></div></template>
							</dl>
							<div class="tf-od-sum-total"><span>{{ $c['total'] }}</span><strong x-text="rupiah(order.total)"></strong></div>
							<p class="tf-od-muted">{{ $c['saveLink'] }}</p>
							@include('store.partials.copy-button', ['label' => $c['copy'], 'click' => 'copyLink', 'class' => 'is-block'])
						</aside>
					</div>
				</div>
			</template>

			{{-- 11c Pembayaran · Gagal (jendela Snap melaporkan galat; status tetap dari server) --}}
			<template x-if="view === 'payFailed'">
				<div class="tf-od-status tf-od-enter" role="alert">
					<span class="tf-od-status-icon">{{ $site->lineIcon('alert', 28) }}</span>
					<h1>{{ $c['failedTitle'] }}</h1>
					<p x-text="failedText"></p>
					<div class="tf-od-actions">
						<button type="button" class="tf-btn tf-od-wide" @click="retryPay" :disabled="payBusy">{{ $c['tryAgain'] }}</button>
						@include('store.partials.slide-button', ['href' => $site->route('contact'), 'label' => $c['help']])
					</div>
				</div>
			</template>

			{{-- 11b Pembayaran · Waktu habis --}}
			<template x-if="view === 'expired'">
				<div class="tf-od-status tf-od-enter">
					<span class="tf-od-status-icon">{{ $site->lineIcon('alert', 28) }}</span>
					<h1>{{ $c['expiredTitle'] }}</h1>
					<p x-text="expiredText"></p>
					<div class="tf-od-actions">
						<a href="{{ $site->route('products') }}" class="tf-btn tf-od-wide">{{ $c['shopAgain'] }}</a>
						@include('store.partials.slide-button', ['href' => $site->route('contact'), 'label' => $c['help']])
					</div>
				</div>
			</template>

			{{-- Dibatalkan atau dana dikembalikan --}}
			<template x-if="view === 'closed'">
				<div class="tf-od-status tf-od-enter">
					<span class="tf-od-status-icon">{{ $site->lineIcon('info', 28) }}</span>
					<h1 x-text="statusTitle"></h1>
					<p x-text="statusNote"></p>
					<template x-if="order.cancellation">
						<p class="tf-od-muted">{{ $c['cancel']['number'] }}: <strong x-text="order.cancellation.request_number"></strong> · <span x-text="cancelStatus"></span></p>
					</template>
					@include('store.partials.refund-payout', ['rows' => 'cancelPayoutRows'])
					<div class="tf-od-actions">
						<a href="{{ $site->route('products') }}" class="tf-btn tf-od-wide">{{ $c['shop'] }}</a>
						@include('store.partials.slide-button', ['href' => $site->route('contact'), 'label' => $c['help']])
					</div>
				</div>
			</template>

			{{-- 05 Status Pesanan --}}
			<template x-if="view === 'progress'">
				<div class="tf-od-progress tf-od-enter">
					<section class="tf-od-card tf-od-hero">
						<div class="tf-od-hero-top">
							<div>
								<span class="tf-od-badge" :class="{ 'is-hold': cancelOpen }"><i aria-hidden="true"></i><span x-text="statusTitle"></span></span>
								<h1 class="tf-od-title" x-text="headingText"></h1>
								<p class="tf-od-lead"><span x-text="thanksText"></span> <span x-text="statusNote"></span></p>
							</div>
							<div class="tf-od-ref">
								<p><span>{{ $c['orderNo'] }}</span><strong x-text="order.order_number"></strong></p>
								<template x-if="cancelOpen"><p class="tf-od-ref-hold"><span>{{ $c['cancel']['hold']['number'] }}</span><strong x-text="order.cancellation.request_number"></strong></p></template>
								<small x-text="createdText"></small>
							</div>
						</div>
						<ol class="tf-od-stages">
							<template x-for="(stage, i) in stages" :key="i">
								<li :class="stageClass(i)" :aria-current="stageCurrent(i)">
									<span class="tf-od-stage-icon" aria-hidden="true">
										<template x-if="i < stageIndex">{{ $site->lineIcon('check', 18) }}</template>
										<template x-if="i >= stageIndex && i === 0">{{ $site->lineIcon('receipt', 18) }}</template>
										<template x-if="i >= stageIndex && i === 1">{{ $site->lineIcon('chef', 18) }}</template>
										<template x-if="i >= stageIndex && i === 2">{{ $site->lineIcon('truck', 18) }}</template>
										<template x-if="i >= stageIndex && i === 3">{{ $site->lineIcon('pin', 18) }}</template>
									</span>
									<small x-text="stageTag(i)"></small>
									<strong x-text="stage[0]"></strong>
									<span x-text="stage[1]"></span>
								</li>
							</template>
						</ol>
					</section>

					<div class="tf-od-cols is-even">
						<div class="tf-od-left">
							<section class="tf-od-card">
								<h2 class="tf-od-h2 is-ruled">{{ $site->lineIcon('truck', 20) }} {{ $c['shipDetails'] }}</h2>
								<div class="tf-od-ship">
									<div>
										<p class="tf-od-label">{{ $c['recipient'] }}</p>
										<p class="tf-od-strong" x-text="recipientText"></p>
										<address class="tf-od-muted"><template x-for="line in streetLines" :key="line"><span x-text="line"></span></template></address>
									</div>
									<div>
										<p class="tf-od-label">{{ $c['method'] }}</p>
										<p><span class="tf-od-tag" x-text="courierText"></span> <strong class="tf-od-strong" x-text="rupiah(order.shipping_fee)"></strong></p>
									</div>
								</div>
							</section>
							{{-- Lacak Paket (FigCraft 05 "Live Delivery Radar" untuk kurir instan, disesuaikan untuk J&T dan SiCepat: tanpa peta live; nama dan WA kurir tampil hanya saat dropping_off, D-261). --}}
							<section class="tf-od-card tf-od-track" aria-labelledby="od-track-title">
								<header class="tf-od-track-head">
									<h2 class="tf-od-h2" id="od-track-title">{{ $site->lineIcon('truck', 20) }} {{ $c['track']['title'] }}</h2>
									<span class="tf-od-track-chip" :class="routeClass"><i aria-hidden="true"></i><span x-text="trackChip"></span></span>
								</header>
								<div class="tf-od-route" :class="routeClass" :style="routeStyle" role="img" :aria-label="trackMessage">
									<div class="tf-od-route-pin is-from"><span class="tf-od-route-dot" aria-hidden="true"></span><small>{{ $c['track']['origin'] }}</small></div>
									<div class="tf-od-route-line" aria-hidden="true"><i class="tf-od-route-fill"></i><span class="tf-od-route-truck"><span>{{ $site->lineIcon('truck', 16) }}</span></span></div>
									<div class="tf-od-route-pin is-to"><span class="tf-od-route-dot" aria-hidden="true">{{ $site->lineIcon('pin', 14) }}{{ $site->lineIcon('check', 14) }}</span><small x-text="destinationText"></small></div>
								</div>
								<div class="tf-od-track-msg" role="status">
									<span class="tf-od-track-msg-icon">{{ $site->lineIcon('send', 16) }}</span>
									<p x-text="trackMessage"></p>
									<small x-text="trackUpdatedText"></small>
								</div>
								<div class="tf-od-track-courier">
									<span class="tf-co-option-logo">
										<template x-if="courierLogoUrl"><img :src="courierLogoUrl" alt="" width="56" height="32" loading="lazy" decoding="async"></template>
										<template x-if="!courierLogoUrl"><b x-text="courierInitials"></b></template>
									</span>
									<div>
										<p class="tf-od-label">{{ $c['track']['courier'] }}</p>
										<p class="tf-od-strong" x-text="courierText"></p>
									</div>
									<div class="tf-od-waybill">
										<p class="tf-od-label">{{ $c['track']['waybill'] }}</p>
										<template x-if="waybill">
											<div class="tf-od-waybill-row"><strong x-text="waybill"></strong>@include('store.partials.copy-button', ['label' => $c['track']['copyWaybill'], 'click' => 'copyWaybill'])</div>
										</template>
										<template x-if="!waybill"><p class="tf-od-muted">{{ $c['track']['waybillPending'] }}</p></template>
									</div>
								</div>
								<template x-if="driverName || driverPhone">
									<div class="tf-od-track-courier">
										<span class="tf-co-option-logo" aria-hidden="true">{{ $site->lineIcon('user', 20) }}</span>
											<div><p class="tf-od-label">{{ $c['track']['driverName'] }}</p><p class="tf-od-strong" x-text="driverName || '-'"></p></div>
										<template x-if="driverWaUrl">
											<div class="tf-od-waybill"><p class="tf-od-label">{{ $c['track']['driverWa'] }}</p><a class="tf-od-mini is-wa" :href="driverWaUrl" target="_blank" rel="noopener noreferrer">{{ $site->lineIcon('send', 14) }} <span x-text="driverPhone"></span></a></div>
										</template>
									</div>
								</template>
								{{-- Riwayat per hub/kota dari kurir (Biteship) bila tersedia; kalau tidak, empat tahap dari data pesanan kita. --}}
								<template x-if="hubLoading"><p class="tf-od-muted" role="status">{{ $c['track']['hubLoading'] }}</p></template>
								<template x-if="hasHub">
									<ol class="tf-od-events tf-od-hub" aria-label="{{ $c['track']['hubTitle'] }}">
										<template x-for="(event, i) in hubEvents" :key="event.at + i">
											<li :class="event.latest ? 'is-done is-now' : ''" :aria-current="event.latest ? 'step' : null"><span class="tf-od-event-dot" aria-hidden="true"></span><strong x-text="event.note"></strong><small x-text="event.time"></small></li>
										</template>
									</ol>
								</template>
								<template x-if="!hasHub">
									<ol class="tf-od-events">
										<template x-for="event in trackEvents" :key="event.key">
											<li :class="eventClass(event)" :aria-current="event.current ? 'step' : null"><span class="tf-od-event-dot" aria-hidden="true"></span><strong x-text="event.label"></strong><small x-text="event.time"></small></li>
										</template>
									</ol>
								</template>
								<template x-if="hubFailed"><p class="tf-od-muted">{{ $c['track']['hubUnavailable'] }}</p></template>
								<div class="tf-od-track-share">
									<p>{{ $c['track']['share'] }}</p>
									<div class="tf-od-track-share-actions">
										@include('store.partials.copy-button', ['label' => $c['track']['copyLink'], 'click' => 'copyTrack'])
										<a class="tf-od-mini is-wa" :href="shareUrl" target="_blank" rel="noopener noreferrer">{{ $site->lineIcon('send', 14) }} {{ $c['track']['shareWa'] }}</a>
									</div>
								</div>
							</section>
							@include('store.partials.order-section-links', ['reviews' => false])
							{{-- Pembatalan: tombol yang membuka modal, sama dengan halaman pembayaran. --}}
							<template x-if="order.can_cancel"><div class="tf-od-actions is-start">@include('store.partials.order-cancel-button')</div></template>
							@include('store.partials.order-cancel', ['withForm' => false])
							@include('store.partials.order-cancel-modal')
						</div>

						<aside class="tf-od-card tf-od-summary">
							<h2 class="tf-od-h2 is-ruled">{{ $site->lineIcon('receipt', 20) }} <span x-text="itemsCountText"></span> <span class="tf-od-paid">{{ $c['paidBadge'] }}</span></h2>
							@include('store.partials.order-items')
							@include('store.partials.order-totals', ['totalLabel' => $c['totalPaid']])
							<div class="tf-od-stack">
								<a href="{{ $site->route('contact') }}" class="tf-od-ghost is-block">{{ $site->lineIcon('headset', 18) }} {{ $c['contactUs'] }}</a>
								@include('store.partials.copy-button', ['label' => $c['copy'], 'click' => 'copyLink', 'class' => 'is-block'])
								@include('store.partials.back-button', ['href' => '/', 'label' => $c['home']])
							</div>
						</aside>
					</div>
				</div>
			</template>

			{{-- 06 Pesanan Selesai --}}
			<template x-if="view === 'done'">
				<div class="tf-od-done tf-od-enter">
					<section class="tf-od-card tf-od-thanks">
						<span class="tf-od-badge is-gold">{{ $site->lineIcon('check', 14) }} {{ $c['doneBadge'] }}</span>
						<h1 class="tf-od-title" x-text="doneTitleText"></h1>
						<p class="tf-od-lead">{{ $c['doneText'] }}</p>
						<div class="tf-od-chips">
							<span class="is-ref">{{ $site->lineIcon('receipt', 14) }} {{ $c['refLabel'] }} <strong x-text="order.order_number"></strong></span>
							<span class="is-courier">{{ $site->lineIcon('truck', 14) }} {{ $c['courierLabel'] }} <strong x-text="courierText"></strong></span>
						</div>
					</section>

					@include('store.partials.order-section-links', ['reviews' => true])

					<div class="tf-od-cols is-even">
						<section class="tf-od-card">
							<h2 class="tf-od-h2 is-ruled">{{ $c['productsTitle'] }} <span class="tf-od-pill" x-text="itemsBadgeText"></span></h2>
							@include('store.partials.order-items')
							<div class="tf-od-address">
								{{ $site->lineIcon('pin', 18) }}
								<div>
									<p class="tf-od-strong">{{ $c['shipAddress'] }}</p>
									<p x-text="recipientText"></p>
									<address class="tf-od-muted"><template x-for="line in streetLines" :key="line"><span x-text="line"></span></template></address>
								</div>
							</div>
							{{-- Foto bukti terima kurir (D-236), dimuat lewat fetch dengan akses halaman ini. --}}
							<template x-if="proofUrls.length">
								<div class="tf-od-proof">
									<p class="tf-od-strong">{{ $site->lineIcon('image', 18) }} {{ $c['proofTitle'] }}</p>
									<p class="tf-od-muted">{{ $c['proofHint'] }}</p>
									<ul data-tf-zoom-set>
										<template x-for="(url, i) in proofUrls" :key="url">
											<li><a :href="url" data-tf-zoom target="_blank" rel="noopener"><img :src="url" :alt="proofAlt(i)" width="112" height="112" loading="lazy"></a></li>
										</template>
									</ul>
								</div>
							</template>
						</section>

						<aside class="tf-od-card tf-od-summary">
							<h2 class="tf-od-h2 is-ruled">{{ $c['invoiceTitle'] }} <span class="tf-od-paid">{{ $c['paidBadge'] }}</span></h2>
							@include('store.partials.order-totals', ['totalLabel' => $c['totalPaid']])
							<div class="tf-od-stack">
								<a href="{{ $site->route('products') }}" class="tf-btn tf-btn-block">{{ $c['shop'] }}</a>
								<a href="{{ $site->route('contact') }}" class="tf-od-ghost is-block">{{ $site->lineIcon('headset', 18) }} {{ $c['contactUs'] }}</a>
								{{-- Email pemesan ikut terisi di form: pembuka halaman ini sudah terbukti berhak melihat pesanannya. Form refund tetap memeriksa ulang.
								     D-250: sama dengan Pesanan Saya, tombol mati bila semua barang sudah diajukan atau batas klaim lewat. --}}
								@include('store.partials.order-refund-button')
								@include('store.partials.back-button', ['href' => $site->route('products'), 'label' => $c['browse']])
							</div>
						</aside>
					</div>
				</div>
			</template>
		</div>

		{{-- Tamu: tautan bertoken adalah kunci pesanan. Sebelum membayar, tautan disimpan dulu (WhatsApp atau salin), baru tombol Lanjut aktif; diingat per pesanan di perangkat ini.
		     Modal yang sama menampilkan tautan untuk disalin manual bila tombol salin di halaman gagal. --}}
		<template x-if="showLinkDialog">
			<dialog x-ref="linkDialog" class="tf-lm" aria-labelledby="lm-title" aria-describedby="lm-lead" x-init="openLink" @cancel.prevent="closeLink">
				<div class="tf-lm-sheet">
					<h2 id="lm-title" tabindex="-1">{{ $c['link']['title'] }}</h2>
					<p id="lm-lead" class="tf-lm-lead" x-text="needsLinkSave ? words.link.lead : words.link.manualLead"></p>
					<template x-if="needsLinkSave">
						<div class="tf-lm-way">
							<p class="tf-lm-pick">{{ $c['link']['pick'] }}</p>
							<a class="tf-lm-wa" :href="linkWaUrl" target="_blank" rel="noopener noreferrer" aria-describedby="lm-wa-hint" @click="markLinkCopied">{{ $site->lineIcon('whatsapp', 20) }}<span>{{ $c['link']['wa'] }}</span></a>
							<p id="lm-wa-hint" class="tf-lm-small">{{ $c['link']['waHint'] }}</p>
						</div>
					</template>
					<div class="tf-lm-field">
						<label for="lm-url">{{ $c['link']['field'] }}</label>
						<div class="tf-lm-url">
							<input id="lm-url" x-ref="linkField" type="text" readonly :value="linkFieldUrl" @focus="$event.target.select()" @copy="markLinkCopied">
							@include('store.partials.copy-button', ['label' => $c['link']['copy'], 'click' => 'copyLinkField'])
						</div>
						<template x-if="linkCopyFailed"><p class="tf-shop-issue" role="alert">{{ $c['link']['copyFailed'] }}</p></template>
					</div>
					<p class="tf-lm-small">{{ $c['link']['privacy'] }}</p>
					<div class="tf-lm-next">
						<p role="status" :class="linkLocked ? '' : 'is-ok'" x-text="linkStatus"></p>
						<button type="button" class="tf-btn" :disabled="linkLocked" @click="closeLink" x-text="linkNextText"></button>
					</div>
				</div>
			</dialog>
		</template>
	</main>
@endsection
