{{-- Status tiap pengajuan refund (D-245). Pengiriman balik barang retur (D-239): status, lalu resi yang bisa diunduh dan dicetak setelah ACC Admin Toko. --}}
<template x-for="item in returnCards" :key="item.refund_number">
	<section class="tf-od-return" :aria-label="item.heading">
		<p class="tf-od-strong">{{ $site->lineIcon('receipt', 18) }} <span x-text="item.heading"></span></p>
		<p class="tf-od-muted" x-text="item.text" role="status"></p>
		<dl>
			<div><dt>{{ $c['returns']['items'] }}</dt><dd x-text="item.itemsText"></dd></div>
			<div><dt>{{ $c['returns']['filed'] }}</dt><dd x-text="item.filedText"></dd></div>
			<template x-if="item.tracked"><div><dt>{{ $c['returns']['courier'] }}</dt><dd x-text="item.courier_label"></dd></div></template>
			<template x-if="item.sendByText"><div><dt>{{ $c['returns']['sendBy'] }}</dt><dd x-text="item.sendByText"></dd></div></template>
			<template x-if="item.tracked"><div><dt>{{ $c['returns']['fee'] }}</dt><dd x-text="item.feeText"></dd></div></template>
			<template x-if="item.waybill_id"><div><dt>{{ $c['returns']['waybill'] }}</dt><dd class="tf-od-return-code" x-text="item.waybill_id"></dd></div></template>
		</dl>
		<template x-if="item.printable">
			<div class="tf-od-return-actions">
				<button type="button" class="tf-btn" @click="downloadReturn(item)" :disabled="labelBusy">{{ $c['returns']['download'] }}</button>
				<button type="button" class="tf-od-ghost is-block" @click="printReturn(item)" :disabled="labelBusy">{{ $c['returns']['print'] }}</button>
			</div>
		</template>
	</section>
</template>
