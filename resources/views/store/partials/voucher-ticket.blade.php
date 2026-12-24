{{-- Tiket voucher (komponen vouchersPage dan accountVouchersPage, di dalam x-for `v`). $c = teks voucher. Potongan kanan disobek atau diketuk; gerak: resources/js/store/tear.js. --}}
<li class="tf-tix" :class="cardClass(v)">
	<div class="tf-tix-body">
		<div class="tf-tix-head">
			<span class="tf-tix-chip" aria-hidden="true">
				<template x-if="v.kind === 'shipping'"><span>{{ $site->lineIcon('truck', 18) }}</span></template>
				<template x-if="v.kind !== 'shipping'"><span>{{ $site->lineIcon('ticket', 18) }}</span></template>
			</span>
			<strong x-text="title(v)"></strong>
		</div>
		<p class="tf-tix-desc" x-show="description(v)" x-text="description(v)"></p>
		<ul class="tf-tix-meta">
			<template x-for="line in terms(v)" :key="line"><li x-text="line"></li></template>
		</ul>
		<button type="button" class="tf-tix-code" :aria-label="copyLabel(v)" @click="copyCode(v, $event)"><span x-text="v.code"></span>{{ $site->lineIcon('copy', 14) }}</button>
	</div>
	<template x-if="canTear(v)">
		<button type="button" class="tf-tix-stub" x-tear :aria-label="tearLabel(v)" @torn="onTorn(v, $event)">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6c6 0 12 3 12 11M14 14l4 4 4-4" /></svg>
			<span>{{ $action }}</span>
		</button>
	</template>
	<template x-if="!canTear(v)"><span class="tf-tix-stub is-static" x-text="stubText(v)"></span></template>
</li>
