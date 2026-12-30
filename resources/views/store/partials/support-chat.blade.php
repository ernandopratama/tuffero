{{-- D-283: chat dengan CS (manusia). Logika di resources/js/store/supportChat.js, gaya di resources/css/support-chat.css. --}}
@php
	$sc = trans('store.customerService.cs');
	$scIcons = ['refund' => 'receipt', 'order' => 'truck', 'payment' => 'card', 'product' => 'basket', 'other' => 'chat'];
	// Nama status saja; penjelasannya ada di halaman pesanan.
	$sc['orderStatus'] = array_map(fn ($status) => $status[0], trans('store.pages.order.status'));
	$scOpen = $site->openStatus()['open'];
	$scHours = $scOpen ? $sc['hours'] : $sc['hoursClosed'];
	// Tanpa percakapan, halaman tidak memanggil server sama sekali.
	$scKnown = request()->hasCookie(\App\Http\Controllers\Api\V1\Store\SupportChatController::COOKIE)
		|| ($storeUser && \App\Models\SupportChat::where('user_id', $storeUser->id)->exists());
@endphp
<script type="application/json" id="tf-support-chat-data">{{ $site->json(['words' => $sc, 'member' => (bool) $storeUser, 'known' => $scKnown]) }}</script>
<div x-data="supportChat" class="cs-dark" style="display: contents">
	<button type="button" class="sc-toast" x-show="toast" x-transition.opacity.duration.200ms style="display: none" @click="open()"><strong>{{ $sc['name'] }}</strong><span x-text="toast"></span></button>
	<span class="sc-sr" role="status" x-text="toast"></span>
	<button x-ref="bubble" type="button" class="sc-bubble" x-show="bubbleShown" style="display: none" aria-haspopup="dialog" aria-label="{{ $sc['bubble'] }}" :aria-label="bubbleLabel" @click="open()">
		<span class="sc-photo" aria-hidden="true">{{ $site->lineIcon('headset', 34) }}</span>
		<span class="sc-badge" x-show="unread" x-text="badge" aria-hidden="true"></span>
	</button>
	<section x-ref="win" x-show="visible" class="sc-win" :style="windowStyle" role="dialog" aria-labelledby="sc-title" tabindex="-1" style="display: none" @keydown.esc="onEscape">
		<header class="sc-top" :inert="ending">
			<span class="sc-photo" aria-hidden="true">{{ $site->lineIcon('headset', 24) }}</span>
			<div class="sc-name">
				<span id="sc-title">{{ $sc['name'] }}</span>
				<small>{{ $sc['human'] }}<button type="button" class="sc-info" aria-label="{{ $sc['privacyToggle'] }}" aria-controls="sc-privacy" :aria-expanded="noticeExpanded" @click="toggleNotice">{{ $site->lineIcon('info', 16) }}</button></small>
			</div>
			<button type="button" class="cs-head-btn" aria-label="{{ $sc['minimize'] }}" @click="minimize">{{ $site->lineIcon('minus', 20) }}</button>
			<button x-ref="close" type="button" class="cs-head-btn" aria-label="{{ $sc['close'] }}" :aria-label="closeLabel" @click="close">{{ $site->lineIcon('close', 20) }}</button>
		</header>

		<div x-ref="log" class="sc-log" :inert="ending" role="log" aria-live="polite" aria-label="{{ $sc['log'] }}" tabindex="0">
			<div class="sc-profile">
				<span class="sc-photo" aria-hidden="true">{{ $site->lineIcon('headset', 48) }}</span>
				<strong>{{ $sc['name'] }}</strong>
				<span class="sc-pill">{{ $sc['human'] }}</span>
				<p class="sc-hours">{{ $site->lineIcon('clock', 16) }}<span>{{ $scHours }}</span></p>
			</div>
			<p class="sc-system" x-show="isLoading" role="status">{{ $sc['loading'] }}</p>
			<template x-for="m in messages" :key="m.id">
				<div class="sc-row">
					<template x-if="isSystem(m)"><p class="sc-system" x-text="systemText(m)"></p></template>
					<template x-if="isMine(m)"><p class="sc-msg is-mine" x-text="m.body"></p></template>
					<template x-if="isReply(m)"><div class="sc-them"><span class="sc-ava" aria-hidden="true">{{ $site->lineIcon('headset', 16) }}</span><p class="sc-msg" x-text="m.body"></p></div></template>
					<template x-if="isPhoto(m)"><a class="sc-pic" :class="photoClass(m)" :href="m.url" data-tf-zoom target="_blank" rel="noopener"><img :src="m.url" alt="{{ $sc['photo'] }}" @load="scrollToEnd"></a></template>
					<template x-if="isCard(m)">
						<div class="sc-card"><template x-if="!m.product"><p x-text="cardText(m)"></p></template>
							{{-- Isi kartu sama dengan kartu produk chat AI (customer-service.css). --}}
							<template x-if="m.product"><div class="cs-card">
								<template x-if="m.product.photo"><img :src="m.product.photo" alt="" width="64" height="64" decoding="async"></template>
								<span class="cs-card-text"><span class="cs-card-name" x-text="m.product.name"></span><span class="cs-card-price"><b x-text="productPrice(m)"></b> <s x-text="productNormal(m)"></s></span><template x-if="!m.product.in_stock"><span class="cs-card-out">{{ $sc['productOut'] }}</span></template></span>
							</div></template>
							<template x-if="isUsable(m)"><a class="sc-cta" :data-kind="m.type" :href="m.url" :target="cardTarget(m)" rel="noopener noreferrer" @click="followCard(m)"><span x-text="cardButton(m)"></span><i aria-hidden="true">{{ $site->lineIcon('arrowRight', 18) }}</i></a></template><template x-if="isUsed(m)"><span class="sc-cta-used"><span x-text="cardButton(m)"></span><i aria-hidden="true">{{ $site->lineIcon('check', 18) }}</i></span></template></div>
					</template>
				</div>
			</template>
			{{-- Perihal chat (D-293), juga saat mulai lagi setelah chat berakhir. Nama dan kontak hanya untuk tamu yang belum dikenal. --}}
			<template x-if="choosing">
				<form class="sc-guest" novalidate @submit.prevent="start">
					<div class="sc-topics" role="group" aria-labelledby="sc-topic-title">
						<p id="sc-topic-title" class="sc-ask-title">{{ $sc['topicTitle'] }}</p>
						@foreach ($sc['topics'] as $key => $label)
							<button type="button" class="sc-topic" x-show="topicShown('{{ $key }}')" :class="topicClass('{{ $key }}')" :aria-pressed="topic === '{{ $key }}'" @click="chooseTopic('{{ $key }}')">
								<span class="sc-topic-ico" aria-hidden="true">{{ $site->lineIcon($scIcons[$key], 20) }}</span>
								<span class="sc-topic-text"><strong>{{ $label }}</strong><small>{{ $sc['topicHints'][$key] }}</small></span>
								<span class="sc-topic-go" x-show="!topic" aria-hidden="true">{{ $site->lineIcon('chevronRight', 18) }}</span>
								<span class="sc-topic-change" x-show="topic">{{ $sc['topicChange'] }}</span>
							</button>
						@endforeach
					</div>
					<p class="sc-hint" x-show="ordersLoading" role="status">{{ $sc['ordersLoading'] }}</p>
					<p class="sc-hint" x-show="noRefundable">{{ $sc['ordersNone'] }}</p>
					<template x-if="showsPicker">
						<div class="sc-picks" role="group" aria-labelledby="sc-pick-title">
							<p id="sc-pick-title" class="sc-ask-title">{{ $sc['ordersTitle'] }}</p>
							<template x-for="o in pickable" :key="o.public_ref">
								<button type="button" class="sc-pick" :class="pickClass(o)" :aria-pressed="isPicked(o)" @click="pickOrder(o)">
									<span class="sc-pick-img"><template x-if="orderPhoto(o)"><img :src="orderPhoto(o)" alt="" loading="lazy"></template></span>
									<span class="sc-topic-text"><strong x-text="orderTitle(o)"></strong><small x-text="o.order_number"></small><small x-text="orderMeta(o)"></small></span>
									<span class="sc-tick" aria-hidden="true">{{ $site->lineIcon('check', 14) }}</span>
								</button>
							</template>
							<button type="button" class="sc-pick is-other" :class="otherClass" :aria-pressed="otherOrder" @click="pickOther">{{ $sc['ordersOther'] }}<span class="sc-tick" aria-hidden="true">{{ $site->lineIcon('check', 14) }}</span></button>
						</div>
					</template>
					<template x-if="asksName"><label>{{ $sc['guestName'] }}<input type="text" x-model="name" maxlength="100" autocomplete="name"></label></template>
					<template x-if="asksName"><label>{{ $sc['guestContact'] }}<input type="text" x-model="contact" maxlength="190" autocomplete="email" inputmode="email"></label></template>
					<template x-if="showsNumber"><label class="sc-number">{{ $sc['topicOrder'] }}<input type="text" x-model="orderNumber" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="TF2612-000123" aria-describedby="sc-order-hint"><small id="sc-order-hint">{{ $sc['topicOrderHint'] }}</small></label></template>
					<template x-if="topic"><div class="sc-start"><button type="submit" class="sc-btn" :disabled="busy" x-text="startLabel"></button></div></template>
				</form>
			</template>
			<div class="sc-receipt" x-show="receipt" style="display: none">
				<button type="button" :class="tipClass" :aria-label="receipt" @click="toggleTip" @mouseleave="hideTip" @blur="hideTip">
					<svg viewBox="0 0 20 14" width="18" height="13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1.5 7.5 5.5 11.5 13 3"/><path x-show="isSeen" d="M8.5 10 10 11.5 17.5 3"/></svg>
					<span class="sc-tip" role="tooltip" x-text="receipt"></span>
				</button>
			</div>
		</div>

		<p class="sc-error" role="alert" x-show="error" x-text="error"></p>
		<div class="sc-chip" x-show="photo" style="display: none">
			<img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" aria-label="{{ __('store.photoZoom.open') }}" :src="photoUrl" alt="">
			<span>{{ $sc['photo'] }}</span>
			<button type="button" class="cs-head-btn" aria-label="{{ $sc['removePhoto'] }}" @click="dropPhoto">{{ $site->lineIcon('close', 18) }}</button>
		</div>
		<form class="cs-form sc-compose" :inert="ending" x-show="canWrite" @submit.prevent="send">
			<input x-ref="file" type="file" accept="image/jpeg,image/png" hidden @change="choosePhoto">
			<button type="button" class="sc-tool" aria-label="{{ $sc['attach'] }}" title="{{ $sc['attach'] }}" @click="pickPhoto">{{ $site->lineIcon('photo', 22) }}</button>
			<div class="sc-field">
				<textarea x-ref="input" x-model="draft" class="cs-input" rows="1" maxlength="1000" aria-label="{{ $sc['placeholder'] }}" placeholder="{{ $sc['placeholder'] }}" @keydown.enter="onEnter"></textarea>
				<button type="button" class="sc-tool sc-smile" aria-label="{{ $sc['emoji'] }}" title="{{ $sc['emoji'] }}" aria-controls="sc-emojis" :aria-expanded="picker" @click.stop="togglePicker">{{ $site->lineIcon('smile', 22) }}</button>
			</div>
			<div id="sc-emojis" class="sc-emojis" x-show="picker" style="display: none" @click.outside="closePicker">
				<template x-for="e in emojis" :key="e"><button type="button" x-text="e" @click="addEmoji(e)"></button></template>
			</div>
			<span x-ref="seat" class="dt-seat"><button type="submit" class="dt-btn" :class="sendClass" :disabled="!canSend" aria-label="{{ $sc['send'] }}"><span class="dt-label">{{ $site->lineIcon('send', 18) }}</span></button></span>
		</form>
		<p id="sc-privacy" class="sc-privacy" :inert="ending" x-show="noticeShown" x-transition.opacity.duration.200ms>{{ $sc['privacy'] }} <a href="{{ $site->route('contact') }}#privasi">{{ $cs['privacyLink'] }}</a></p>
		<div x-ref="quit" class="sc-quit" :class="quitClass" @click.self="cancelEnd">
			<div class="sc-quit-card" role="alertdialog" aria-modal="true" aria-labelledby="sc-quit-title" aria-describedby="sc-quit-text">
				<span class="sc-quit-icon" aria-hidden="true">{{ $site->lineIcon('chat', 24) }}</span>
				<strong id="sc-quit-title">{{ $sc['endTitle'] }}</strong>
				<p id="sc-quit-text">{{ $sc['holdHint'] }}</p>
				<button x-ref="hold" type="button" class="sc-hold" :class="holdClass" :disabled="busy" @pointerdown="holdStart" @pointerup="holdCancel" @pointerleave="holdCancel" @pointercancel="holdCancel" @keydown="holdKey" @keyup="holdCancel" @blur="holdCancel" @contextmenu.prevent>
					<span class="sc-hold-face" x-text="holdText">{{ $sc['holdEnd'] }}</span>
					<span class="sc-hold-face sc-hold-fill" aria-hidden="true" x-text="holdText">{{ $sc['holdEnd'] }}</span>
				</button>
				<button type="button" class="sc-quit-back" @click="cancelEnd">{{ $sc['endBack'] }}</button>
			</div>
		</div>
	</section>
</div>
