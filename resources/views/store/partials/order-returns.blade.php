{{-- Pengajuan retur/refund (D-245): status, langkah, barang, lalu isi pengajuan. Pengiriman balik barang (D-239): resi bisa diunduh dan dicetak setelah ACC Admin Toko. --}}
<template x-for="item in returnCards" :key="item.refund_number">
	<article class="tf-od-card tf-rq" :class="'is-' + item.badge" :aria-label="item.heading + ' ' + item.refund_number">
		<header class="tf-rq-head">
			<div>
				<h2 class="tf-od-h2" x-text="item.heading"></h2>
				<p class="tf-od-muted tf-rq-code" x-text="item.refund_number"></p>
			</div>
			<span class="tf-rq-badge" x-text="item.badgeText"></span>
		</header>
		<ol class="tf-rq-steps" aria-label="{{ $c['returns']['stepsLabel'] }}">
			<template x-for="step in item.steps" :key="step.key">
				<li :class="step.css" :aria-current="step.aria">
					<i aria-hidden="true">
						<template x-if="step.done">{{ $site->lineIcon('check', 14) }}</template>
						<template x-if="step.stop">{{ $site->lineIcon('close', 14) }}</template>
					</i>
					<span x-text="step.label"></span>
					<time x-show="step.day" x-text="step.day"></time>
				</li>
			</template>
		</ol>
		<p class="tf-rq-text" x-text="item.text" role="status"></p>
		<ul class="tf-rq-items" aria-label="{{ $c['returns']['items'] }}">
			<template x-for="line in item.lines" :key="line.name">
				<li>
					<template x-if="line.photo"><img data-tf-zoom role="button" tabindex="0" aria-haspopup="dialog" aria-label="{{ __('store.photoZoom.open') }}" :src="line.photo" alt="" width="48" height="48" loading="lazy"></template>
					<strong x-text="line.name"></strong>
					<span x-text="'× ' + line.quantity"></span>
				</li>
			</template>
		</ul>
		@include('store.partials.refund-payout', ['rows' => 'item.payoutRows'])
		<template x-if="item.tracked || item.sendByText">
			<dl class="tf-rq-rows tf-rq-ship">
				<template x-if="item.sendByText"><div><dt>{{ $c['returns']['sendBy'] }}</dt><dd x-text="item.sendByText"></dd></div></template>
				<template x-if="item.tracked"><div><dt>{{ $c['returns']['courier'] }}</dt><dd x-text="item.courier_label"></dd></div></template>
				<template x-if="item.tracked"><div><dt>{{ $c['returns']['fee'] }}</dt><dd x-text="item.feeText"></dd></div></template>
				<template x-if="item.waybill_id"><div><dt>{{ $c['returns']['waybill'] }}</dt><dd class="tf-rq-code"><span x-text="item.waybill_id"></span>@include('store.partials.copy-button', ['label' => $c['track']['copyWaybill'], 'click' => 'copyReturnWaybill(item, $event)'])</dd></div></template>
			</dl>
		</template>
		<template x-if="item.printable">
			<div class="tf-od-return-actions">
				<button type="button" class="tf-btn" @click="downloadReturn(item)" :disabled="labelBusy">{{ $site->lineIcon('download', 18) }} {{ $c['returns']['download'] }}</button>
				<button type="button" class="tf-od-ghost is-block" @click="printReturn(item)" :disabled="labelBusy">{{ $site->lineIcon('printer', 18) }} {{ $c['returns']['print'] }}</button>
			</div>
		</template>
		{{-- Posisi terakhir dari ekspedisi (D-284): per kota atau cabang, bukan GPS. Kurir hanya dikirim server selama menuju penjemputan. --}}
		<template x-if="item.moving">
			<div class="tf-rq-pos" x-init="loadReturnTrack(item)">
				<span class="tf-rq-pos-icon" aria-hidden="true">{{ $site->lineIcon('pin', 20) }}</span>
				<div role="status">
					<p class="tf-od-label">{{ $c['returns']['position'] }}</p>
					<template x-if="returnTrackState(item) === 'loading'"><p class="tf-od-muted">{{ $c['track']['hubLoading'] }}</p></template>
					<template x-if="returnTrackState(item) === 'failed'"><p class="tf-od-muted">{{ $c['returns']['positionEmpty'] }}</p></template>
					<template x-if="returnPosition(item)"><p><strong class="tf-od-strong" x-text="returnPosition(item).note"></strong><small x-text="returnPosition(item).time"></small></p></template>
				</div>
				<template x-if="returnDriver(item)">
					<div class="tf-rq-pos-driver">
						<div><p class="tf-od-label">{{ $c['track']['driverName'] }}</p><p class="tf-od-strong" x-text="returnDriver(item).name || '-'"></p></div>
						<template x-if="returnDriverWa(item)"><a class="tf-od-mini is-wa" :href="returnDriverWa(item)" target="_blank" rel="noopener noreferrer">{{ $site->lineIcon('send', 14) }} <span x-text="returnDriver(item).phone"></span></a></template>
					</div>
				</template>
			</div>
		</template>
		<template x-if="item.waybill_id">
			<details class="tf-rq-more tf-rq-track" @toggle="toggleReturnTrack(item, $event)">
				<summary>{{ $c['returns']['track'] }} {{ $site->lineIcon('chevronDown', 20) }}</summary>
				<div role="status">
					<template x-if="returnTrackState(item) === 'loading'"><p class="tf-od-muted">{{ $c['track']['hubLoading'] }}</p></template>
					<template x-if="returnTrackState(item) === 'failed'"><p class="tf-od-muted">{{ $c['returns']['trackEmpty'] }}</p></template>
				</div>
				<ol class="tf-od-events tf-od-hub" aria-label="{{ $c['track']['hubTitle'] }}">
					<template x-for="(event, i) in returnTrackEvents(item)" :key="event.at + i">
						<li :class="event.latest ? 'is-done is-now' : ''" :aria-current="event.latest ? 'step' : null"><span class="tf-od-event-dot" aria-hidden="true"></span><strong x-text="event.note"></strong><small x-text="event.time"></small></li>
					</template>
				</ol>
			</details>
		</template>
		<template x-if="item.detail">
			<details class="tf-rq-more" :open="item.openDetail">
				<summary>{{ $c['returns']['detail'] }} {{ $site->lineIcon('chevronDown', 20) }}</summary>
				<dl class="tf-rq-rows">
					<template x-for="row in item.rows" :key="row.label">
						<div :class="row.strong ? 'is-total' : ''"><dt x-text="row.label"></dt><dd x-text="row.value"></dd></div>
					</template>
				</dl>
				<p class="tf-od-muted" x-show="item.estimated">{{ $c['returns']['estimateNote'] }}</p>
				<template x-if="item.evidence.length">
					<div>
						<p class="tf-rq-label">{{ $c['returns']['evidence'] }}</p>
						<div class="tf-rq-proofs">
							<template x-for="file in item.evidence" :key="file.label">
								<button type="button" :aria-label="file.label" @click="openProof(file)">
									<template x-if="!file.video"><img :src="file.url" alt="" loading="lazy"></template>
									<template x-if="file.video"><i aria-hidden="true">{{ $site->lineIcon('play', 28) }}</i></template>
								</button>
							</template>
						</div>
					</div>
				</template>
				<p class="tf-rq-label">{{ $c['returns']['story'] }}</p>
				<blockquote x-text="item.detail.description"></blockquote>
			</details>
		</template>
	</article>
</template>
{{-- Resi siap (D-239): pratinjau dan cadangan bila peramban tidak menyimpan atau mencetak (unduh ulang dan lembar Bagikan). --}}
<template x-if="label">
	<dialog x-ref="labelDialog" class="tf-resi" aria-label="{{ $c['returns']['labelAlt'] }}" x-init="openLabel" @click="labelBackdrop" @close="closeLabel">
		<div class="tf-resi-body">
			<button type="button" class="tf-resi-close" @click="dismissLabel" aria-label="{{ $c['returns']['labelClose'] }}">&times;</button>
			<img :src="label.image" alt="{{ $c['returns']['labelAlt'] }}" width="200" height="300">
			<p x-text="labelHint"></p>
			<template x-if="canSaveLabel"><a class="tf-od-ghost is-block" :href="label.url" :download="label.name">{{ $c['returns']['savePdf'] }}</a></template>
			<template x-if="canShareLabel"><button type="button" class="tf-od-ghost is-block" @click="shareLabel">{{ $c['returns']['sharePdf'] }}</button></template>
		</div>
	</dialog>
</template>
<dialog x-ref="proofDialog" class="tf-rq-dialog" aria-label="{{ $c['returns']['evidence'] }}" @click="proofBackdrop" @close="clearProof">
	<template x-if="proof">
		<div>
			<template x-if="!proof.video"><img :src="proof.url" :alt="proof.label"></template>
			<template x-if="proof.video"><video :src="proof.url" controls playsinline autoplay :aria-label="proof.label"></video></template>
			<div class="tf-rq-dialog-bar">
				<a :href="proof.url" download class="tf-od-ghost is-block">{{ $c['returns']['downloadProof'] }}</a>
				<button type="button" class="tf-btn" @click="closeProof">{{ $c['returns']['closeProof'] }}</button>
			</div>
		</div>
	</template>
</dialog>
