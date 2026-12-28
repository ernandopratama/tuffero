{{-- D-283: chat dengan CS (manusia). Logika di resources/js/store/supportChat.js, gaya di resources/css/support-chat.css. --}}
@php
	$sc = trans('store.customerService.cs');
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
		<header class="sc-top">
			<span class="sc-photo" aria-hidden="true">{{ $site->lineIcon('headset', 24) }}</span>
			<div class="sc-name">
				<span id="sc-title">{{ $sc['name'] }}</span>
				<small>{{ $sc['human'] }}<button type="button" class="sc-info" aria-label="{{ $sc['privacyToggle'] }}" aria-controls="sc-privacy" :aria-expanded="noticeExpanded" @click="toggleNotice">{{ $site->lineIcon('info', 16) }}</button></small>
			</div>
			<button type="button" class="cs-head-btn sc-more" x-show="canEnd" style="display: none" aria-label="{{ $sc['menu'] }}" aria-controls="sc-menu" :aria-expanded="menu" @click="toggleMenu" x-ref="more"><span class="sc-caret" aria-hidden="true"></span></button>
			<button type="button" class="cs-head-btn" aria-label="{{ $sc['minimize'] }}" @click="minimize">{{ $site->lineIcon('minus', 20) }}</button>
			<button type="button" class="cs-head-btn" aria-label="{{ $sc['close'] }}" @click="close">{{ $site->lineIcon('close', 20) }}</button>
			<div id="sc-menu" class="sc-menu" x-show="menu" style="display: none" @click.outside="closeMenu">
				<button type="button" class="sc-hold" :class="holdClass" :disabled="busy" aria-describedby="sc-hold-hint" @pointerdown="holdStart" @pointerup="holdCancel" @pointerleave="holdCancel" @pointercancel="holdCancel" @keydown="holdKey" @keyup="holdCancel" @blur="holdCancel" @contextmenu.prevent>
					<span class="sc-hold-face">{{ $site->lineIcon('close', 16) }}<span x-text="holdText">{{ $sc['holdEnd'] }}</span></span>
					<span class="sc-hold-face sc-hold-fill" aria-hidden="true">{{ $site->lineIcon('close', 16) }}<span x-text="holdText">{{ $sc['holdEnd'] }}</span></span>
				</button>
				<small id="sc-hold-hint">{{ $sc['holdHint'] }}</small>
			</div>
		</header>

		<div x-ref="log" class="sc-log" role="log" aria-live="polite" aria-label="{{ $sc['log'] }}" tabindex="0">
			<div class="sc-profile">
				<span class="sc-photo" aria-hidden="true">{{ $site->lineIcon('headset', 48) }}</span>
				<strong>{{ $sc['name'] }}</strong>
				<span class="sc-pill">{{ $sc['human'] }}</span>
				<p class="sc-hours">{{ $site->lineIcon('clock', 16) }}<span>{{ $scHours }}</span></p>
			</div>
			<template x-if="needsForm">
				<form class="sc-guest" novalidate @submit.prevent="start">
					<p>{{ $sc['guestIntro'] }}</p>
					<label>{{ $sc['guestName'] }}<input x-ref="name" type="text" x-model="name" maxlength="100" autocomplete="name"></label>
					<label>{{ $sc['guestContact'] }}<input type="text" x-model="contact" maxlength="190" autocomplete="email" inputmode="email"></label>
					<button type="submit" class="sc-btn" :disabled="busy" x-text="startLabel"></button>
				</form>
			</template>
			<p class="sc-system" x-show="isLoading" role="status">{{ $sc['loading'] }}</p>
			<template x-for="m in messages" :key="m.id">
				<div class="sc-row">
					<template x-if="isSystem(m)"><p class="sc-system" x-text="systemText(m)"></p></template>
					<template x-if="isMine(m)"><p class="sc-msg is-mine" x-text="m.body"></p></template>
					<template x-if="isReply(m)"><div class="sc-them"><span class="sc-ava" aria-hidden="true">{{ $site->lineIcon('headset', 16) }}</span><p class="sc-msg" x-text="m.body"></p></div></template>
					<template x-if="isPhoto(m)"><a class="sc-pic" :class="photoClass(m)" :href="m.url" data-tf-zoom target="_blank" rel="noopener"><img :src="m.url" alt="{{ $sc['photo'] }}" @load="scrollToEnd"></a></template>
					<template x-if="isCard(m)">
						<div class="sc-card"><p x-text="cardText(m)"></p><a class="sc-cta" :href="m.url" :target="cardTarget(m)" rel="noopener noreferrer" @click="followCard(m)"><span x-text="cardButton(m)"></span><i aria-hidden="true">{{ $site->lineIcon('arrowRight', 18) }}</i></a></div>
					</template>
				</div>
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
		<form class="cs-form sc-compose" x-show="canWrite" @submit.prevent="send">
			<input x-ref="file" type="file" accept="image/jpeg,image/png" hidden @change="choosePhoto">
			<button type="button" class="sc-tool" aria-label="{{ $sc['attach'] }}" title="{{ $sc['attach'] }}" @click="pickPhoto">{{ $site->lineIcon('photo', 22) }}</button>
			<div class="sc-field">
				<textarea x-ref="input" x-model="draft" class="cs-input" rows="1" maxlength="1000" aria-label="{{ $sc['placeholder'] }}" placeholder="{{ $sc['placeholder'] }}" :placeholder="placeholder" @keydown.enter="onEnter"></textarea>
				<button type="button" class="sc-tool sc-smile" aria-label="{{ $sc['emoji'] }}" title="{{ $sc['emoji'] }}" aria-controls="sc-emojis" :aria-expanded="picker" @click.stop="togglePicker">{{ $site->lineIcon('smile', 22) }}</button>
			</div>
			<div id="sc-emojis" class="sc-emojis" x-show="picker" style="display: none" @click.outside="closePicker">
				<template x-for="e in emojis" :key="e"><button type="button" x-text="e" @click="addEmoji(e)"></button></template>
			</div>
			<span x-ref="seat" class="dt-seat"><button type="submit" class="dt-btn" :class="sendClass" :disabled="!canSend" aria-label="{{ $sc['send'] }}"><span class="dt-label">{{ $site->lineIcon('send', 18) }}</span></button></span>
		</form>
		<p id="sc-privacy" class="sc-privacy" x-show="noticeShown" x-transition.opacity.duration.200ms>{{ $sc['privacy'] }} <a href="{{ $site->route('contact') }}#privasi">{{ $cs['privacyLink'] }}</a></p>
	</section>
</div>
