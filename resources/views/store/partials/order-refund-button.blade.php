{{-- Tombol ajukan retur/refund (D-250): mati bila semua barang sudah diajukan atau batas klaim lewat. Email pemesan dititipkan lewat rememberRefundContact. --}}
<template x-if="order.refund_state === 'open'"><a :href="refundUrl" class="tf-od-ghost is-block" @click="rememberRefundContact">{{ $site->lineIcon('receipt', 18) }} {{ $c['refundCta'] }}</a></template>
<template x-if="order.refund_state === 'claimed'"><span class="tf-od-ghost is-block is-off" role="link" aria-disabled="true">{{ $site->lineIcon('receipt', 18) }} {{ $c['refundClaimed'] }}</span></template>
<template x-if="order.refund_state === 'closed'"><span class="tf-od-ghost is-block is-off" role="link" aria-disabled="true">{{ $site->lineIcon('receipt', 18) }} {{ $c['refundClosed'] }}</span></template>
