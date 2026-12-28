@php
	$cs = trans('store.customerService');
@endphp
<script type="application/json" id="tf-chat-data">{{ $site->json(['words' => $cs, 'links' => config('store_catalog.answer_links')]) }}</script>
<div x-data="chatWidget" class="cs-dark" style="display: contents">
	<!-- Latar gelap berbur hanya tampil di layar HP (CSS). Mengetuknya memperkecil chat, sama seperti tombol Perkecil. -->
	<div class="cs-backdrop" :class="backdropClass" aria-hidden="true" @click="minimize"></div>
	<button x-ref="launcher" type="button" class="cs-launcher" data-status="idle" :data-status="status" :data-attention="attentionValue" aria-label="{{ $t['aria']['chat'] }}" aria-haspopup="dialog" aria-expanded="false" :aria-expanded="isOpen" :inert="isOpen" @click="open">
		<span class="cs-floor" aria-hidden="true"></span>
		<span x-ref="mascot" class="cs-mascot" aria-hidden="true">
			<span class="cs-react">
				<span class="cs-glow"></span>
				<span class="cs-ripple"></span>
				<span class="cs-float">
					<!-- Tiga pose bertumpuk; CSS memilih yang tampak: idle, wave saat attention, wink saat ditekan dan dibuka. -->
					<span class="cs-pose cs-pose-idle"><img src="/images/mascot/cs/cs-idle.webp" width="263" height="210" alt="" decoding="async" draggable="false"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><g class="cs-lid" x-show="lidOf('idle', 0).show"><ellipse :cx="lidOf('idle', 0).cx" :cy="lidOf('idle', 0).cy" :rx="lidOf('idle', 0).rx" :ry="lidOf('idle', 0).ry" :fill="lidOf('idle', 0).fill" /><path :d="lidOf('idle', 0).d" /></g><g class="cs-lid" x-show="lidOf('idle', 1).show"><ellipse :cx="lidOf('idle', 1).cx" :cy="lidOf('idle', 1).cy" :rx="lidOf('idle', 1).rx" :ry="lidOf('idle', 1).ry" :fill="lidOf('idle', 1).fill" /><path :d="lidOf('idle', 1).d" /></g></svg></span>
					<span class="cs-pose cs-pose-wave"><img src="/images/mascot/cs/cs-wave.webp" width="263" height="210" alt="" decoding="async" draggable="false"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><g class="cs-lid" x-show="lidOf('wave', 0).show"><ellipse :cx="lidOf('wave', 0).cx" :cy="lidOf('wave', 0).cy" :rx="lidOf('wave', 0).rx" :ry="lidOf('wave', 0).ry" :fill="lidOf('wave', 0).fill" /><path :d="lidOf('wave', 0).d" /></g><g class="cs-lid" x-show="lidOf('wave', 1).show"><ellipse :cx="lidOf('wave', 1).cx" :cy="lidOf('wave', 1).cy" :rx="lidOf('wave', 1).rx" :ry="lidOf('wave', 1).ry" :fill="lidOf('wave', 1).fill" /><path :d="lidOf('wave', 1).d" /></g></svg></span>
					<span class="cs-pose cs-pose-wink"><img src="/images/mascot/cs/cs-wink.webp" width="263" height="210" alt="" decoding="async" draggable="false"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><g class="cs-lid" x-show="lidOf('wink', 0).show"><ellipse :cx="lidOf('wink', 0).cx" :cy="lidOf('wink', 0).cy" :rx="lidOf('wink', 0).rx" :ry="lidOf('wink', 0).ry" :fill="lidOf('wink', 0).fill" /><path :d="lidOf('wink', 0).d" /></g><g class="cs-lid" x-show="lidOf('wink', 1).show"><ellipse :cx="lidOf('wink', 1).cx" :cy="lidOf('wink', 1).cy" :rx="lidOf('wink', 1).rx" :ry="lidOf('wink', 1).ry" :fill="lidOf('wink', 1).fill" /><path :d="lidOf('wink', 1).d" /></g></svg></span>
					<!-- Koordinat mengikuti kanvas pose (263 x 210), jadi percikan menempel di tempatnya pada ukuran apa pun. -->
					<svg class="cs-face" viewBox="0 0 263 210" fill="none" stroke-linejoin="round">
						<g class="cs-sparks">
							<path class="cs-spark" d="M226 2 L240 6 L224 30 Z" fill="#FFC21A" stroke="#FFFFFF" stroke-width="6" paint-order="stroke" />
							<path class="cs-spark" d="M252 18 L260 28 L234 36 Z" fill="#FFC21A" stroke="#FFFFFF" stroke-width="6" paint-order="stroke" />
						</g>
					</svg>
				</span>
			</span>
		</span>
	</button>
	<section x-ref="panel" x-show="panelVisible" class="cs-panel" role="dialog" aria-labelledby="cs-panel-title" tabindex="-1" style="display: none" @keydown.esc="minimize">
		<svg class="cs-panel-sparks" viewBox="0 0 40 34" aria-hidden="true">
			<path d="M8 2 L13 3 L7 18 Z" /><path d="M31 9 L35 13 L19 22 Z" />
		</svg>
		<header class="cs-head">
			<span x-ref="avatar" class="cs-avatar" :class="avatarClass" aria-hidden="true">
				<span class="cs-avatar-bob">
					<span class="cs-avatar-img" :class="headClassA"><img src="/images/mascot/cs/cs-listen.webp" :src="head.a" width="263" height="210" alt="" loading="lazy" decoding="async"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><g class="cs-lid" x-show="lidOf(head.a, 0).show"><ellipse :cx="lidOf(head.a, 0).cx" :cy="lidOf(head.a, 0).cy" :rx="lidOf(head.a, 0).rx" :ry="lidOf(head.a, 0).ry" :fill="lidOf(head.a, 0).fill" /><path :d="lidOf(head.a, 0).d" /></g><g class="cs-lid" x-show="lidOf(head.a, 1).show"><ellipse :cx="lidOf(head.a, 1).cx" :cy="lidOf(head.a, 1).cy" :rx="lidOf(head.a, 1).rx" :ry="lidOf(head.a, 1).ry" :fill="lidOf(head.a, 1).fill" /><path :d="lidOf(head.a, 1).d" /></g></svg></span>
					<span class="cs-avatar-img" :class="headClassB"><img src="/images/mascot/cs/cs-listen.webp" :src="head.b" width="263" height="210" alt="" loading="lazy" decoding="async"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><g class="cs-lid" x-show="lidOf(head.b, 0).show"><ellipse :cx="lidOf(head.b, 0).cx" :cy="lidOf(head.b, 0).cy" :rx="lidOf(head.b, 0).rx" :ry="lidOf(head.b, 0).ry" :fill="lidOf(head.b, 0).fill" /><path :d="lidOf(head.b, 0).d" /></g><g class="cs-lid" x-show="lidOf(head.b, 1).show"><ellipse :cx="lidOf(head.b, 1).cx" :cy="lidOf(head.b, 1).cy" :rx="lidOf(head.b, 1).rx" :ry="lidOf(head.b, 1).ry" :fill="lidOf(head.b, 1).fill" /><path :d="lidOf(head.b, 1).d" /></g></svg></span>
				</span>
			</span>
			<div class="cs-head-text">
				<h2 id="cs-panel-title" class="cs-title">{{ $cs['title'] }}</h2>
				<p class="cs-status">{{ $cs['status'] }}<button type="button" class="cs-info" aria-label="{{ $cs['noticeToggle'] }}" aria-controls="cs-notice" aria-expanded="false" :aria-expanded="noticeExpanded" @click="toggleNotice">{{ $site->lineIcon('info', 16) }}</button></p>
			</div>
			<button type="button" class="cs-head-btn" aria-label="{{ $cs['minimize'] }}" @click="minimize">{{ $site->lineIcon('minus', 20) }}</button>
			<button type="button" class="cs-head-btn" aria-label="{{ $cs['close'] }}" @click="closeAndReset">{{ $site->lineIcon('close', 20) }}</button>
		</header>

		<div x-ref="log" class="cs-log" role="log" aria-live="polite" aria-label="{{ $cs['log'] }}" tabindex="0">
			<template x-for="m in visibleMessages" :key="m.index">
				<div class="cs-msg" :class="isUser(m) ? 'cs-msg-user' : ''">
					<template x-if="isUser(m)"><div class="cs-bubble" x-text="m.text"></div></template>
					<template x-if="isCs(m)"><img class="cs-msg-avatar" :src="avatarFor(m)" width="263" height="210" alt=""></template>
					<template x-if="isCs(m)">
						<div class="cs-bubble">
							<p x-text="answerText(m)"></p>
							<template x-if="cardsFor(m).length">
								<div class="cs-cards">
									<template x-for="card in cardsFor(m)" :key="card.sku">
										<a class="cs-card" :href="card.path">
											<template x-if="card.photo"><img :src="card.photo" alt="" width="48" height="48" loading="lazy" decoding="async"></template>
											<span class="cs-card-text">
												<span class="cs-card-name" x-text="card.name"></span>
												<span class="cs-card-price"><b x-text="cardPrice(card)"></b> <s x-text="cardNormal(card)"></s></span>
												<template x-if="!card.in_stock"><span class="cs-card-out">{{ $cs['outOfStock'] }}</span></template>
											</span>
										</a>
									</template>
								</div>
							</template>
							<template x-for="link in linksFor(m)" :key="link.key">
								<a class="cs-link" :href="link.href" x-text="link.label"></a>
							</template>
						</div>
					</template>
				</div>
			</template>
			<template x-if="lastSuggestions.length">
				<div class="cs-suggest" role="group" aria-label="{{ $cs['suggestLabel'] }}">
					<template x-for="text in lastSuggestions" :key="text"><button type="button" class="cs-chip cs-chip-faq" @click="askSuggestion(text)" x-text="text"></button></template>
				</div>
			</template>
			<template x-if="typing">
				<div class="cs-msg">
					<img class="cs-msg-avatar" :src="typingAvatar" width="263" height="210" alt="">
					<div class="cs-bubble cs-typing" role="status" aria-label="{{ $cs['typing'] }}"><i></i><i></i><i></i></div>
				</div>
			</template>
			<template x-if="hasMessages && !isCompact">
				<div class="cs-chips" :class="chipsClass" role="group" aria-label="{{ $cs['quickReplies'] }}">
					@foreach (config('store_catalog.quick_replies') as $reply)
						<button type="button" class="cs-chip" :disabled="typing" @click="choose('{{ $reply['key'] }}', labelFor('{{ $reply['key'] }}'))">{{ $site->lineIcon($reply['icon'], 16) }}{{ $cs['labels'][$reply['key']] }}</button>
					@endforeach
					<template x-if="suggested.length"><p class="cs-chips-label">{{ $cs['faqHeading'] }}</p></template>
					<template x-for="faq in suggested" :key="faq.id">
						<button type="button" class="cs-chip cs-chip-faq" :disabled="typing" @click="askFaq(faq)" x-text="faq.title"></button>
					</template>
				</div>
			</template>
			<form class="cs-flow" x-show="isTrack" style="display: none" @submit.prevent="submitTrack" novalidate>
				<label class="cs-field"><span>{{ $cs['flow']['orderNumber'] }}</span>
					<input type="text" x-model="orderNumber" maxlength="20" autocomplete="off" autocapitalize="characters" placeholder="{{ $cs['flow']['orderNumberHint'] }}">
				</label>
				<label class="cs-field"><span>{{ $cs['flow']['contact'] }}</span>
					<input type="text" x-model="contact" maxlength="190" autocomplete="off" inputmode="email">
				</label>
				<p class="cs-flow-error" role="alert" x-show="formError" x-text="formError"></p>
				<div class="cs-flow-actions">
					<button type="submit" class="cs-flow-submit" :disabled="busy" x-text="submitLabel"></button>
					<button type="button" class="cs-flow-cancel" @click="endFlow">{{ $cs['flow']['cancel'] }}</button>
				</div>
			</form>
			<form class="cs-flow" x-show="isRates" style="display: none" @submit.prevent="submitRates" novalidate>
				<label class="cs-field"><span>{{ $cs['flow']['product'] }}</span>
					<select x-model="sku">
						<option value="">{{ $cs['flow']['chooseProduct'] }}</option>
						<template x-for="product in products" :key="product.sku"><option :value="product.sku" x-text="product.label"></option></template>
					</select>
				</label>
				<div class="cs-field-row">
					<label class="cs-field"><span>{{ $cs['flow']['quantity'] }}</span>
						<input type="number" x-model="quantity" min="1" max="999" inputmode="numeric">
					</label>
					<label class="cs-field"><span>{{ $cs['flow']['postal'] }}</span>
						<input type="text" x-model="postal" maxlength="5" inputmode="numeric" autocomplete="postal-code">
					</label>
				</div>
				<p class="cs-flow-error" role="alert" x-show="formError" x-text="formError"></p>
				<div class="cs-flow-actions">
					<button type="submit" class="cs-flow-submit" :disabled="busy" x-text="submitLabel"></button>
					<button type="button" class="cs-flow-cancel" @click="endFlow">{{ $cs['flow']['cancel'] }}</button>
				</div>
			</form>
		</div>

		<!-- Setelah percakapan berjalan, menu dan FAQ dipindah ke sini dan dirapatkan: dua tombol, masing-masing membuka satu baris tombol yang bisa digeser. -->
		<div class="cs-dock" x-show="isCompact" style="display: none">
			<div class="cs-dock-row" id="cs-dock-row" x-show="dock" x-transition.opacity.duration.150ms role="group" :aria-label="dock === 'faq' ? c.faqHeading : c.quickReplies" @wheel="onDockWheel">
				<template x-if="dock === 'menu'">
					<div class="cs-dock-chips">
						@foreach (config('store_catalog.quick_replies') as $reply)
							<button type="button" class="cs-chip" :disabled="typing" @click="choose('{{ $reply['key'] }}', labelFor('{{ $reply['key'] }}'))">{{ $site->lineIcon($reply['icon'], 16) }}{{ $cs['labels'][$reply['key']] }}</button>
						@endforeach
					</div>
				</template>
				<template x-if="dock === 'faq'">
					<div class="cs-dock-chips">
						<template x-for="faq in suggested" :key="faq.id">
							<button type="button" class="cs-chip cs-chip-faq" :disabled="typing" @click="askFaq(faq)" x-text="faq.title"></button>
						</template>
					</div>
				</template>
			</div>
			<div class="cs-dock-tabs">
				<button type="button" class="cs-dock-tab" aria-controls="cs-dock-row" :aria-expanded="dock === 'menu'" @click="toggleDock('menu')">{{ $cs['quickReplies'] }}</button>
				<template x-if="suggested.length"><button type="button" class="cs-dock-tab" aria-controls="cs-dock-row" :aria-expanded="dock === 'faq'" @click="toggleDock('faq')">{{ $cs['faqShort'] }}</button></template>
			</div>
		</div>
		<!-- D-283: jalan ke manusia selalu terlihat, kecuali jendela CS sudah terbuka di sebelahnya. -->
		<div class="cs-ask" x-show="!csOpen"><button type="button" class="cs-ask-btn" @click="talkToCs">{{ $site->lineIcon('headset', 20) }}<span x-text="askLabel">{{ $cs['cs']['talk'] }}</span></button></div>
		<form class="cs-form" @submit.prevent="submit">
			<textarea x-ref="input" x-model="draft" class="cs-input" rows="1" maxlength="500" aria-label="{{ $cs['inputLabel'] }}" placeholder="{{ $cs['placeholder'] }}" @keydown.enter="onEnter"></textarea>
			<span x-ref="seat" class="dt-seat"><button type="submit" class="dt-btn" :class="sendClass" :disabled="!canSend" aria-label="{{ $cs['send'] }}"><span class="dt-label">{{ $cs['cs']['sendShort'] }}</span></button></span>
		</form>
		<p id="cs-notice" class="cs-notice" :class="noticeClass"><span x-text="ai ? c.noticeAi : c.notice">{{ $cs['notice'] }}</span><template x-if="ai"><span> <a class="cs-notice-link" href="{{ $site->route('contact') }}#privasi">{{ $cs['privacyLink'] }}</a></span></template></p>
	</section>
</div>
@include('store.partials.support-chat')
