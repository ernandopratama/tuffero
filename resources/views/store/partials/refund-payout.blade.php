{{-- Keterangan dana kembali (D-290): $rows = ekspresi Alpine berisi baris label dan nilai. --}}
<template x-if="{{ $rows }}.length">
	<section class="tf-rq-ship tf-rq-payout" aria-label="{{ $c['payout']['title'] }}">
		<h3>{{ $c['payout']['title'] }}</h3>
		<dl class="tf-rq-rows">
			<template x-for="row in {{ $rows }}" :key="row.label"><div><dt x-text="row.label"></dt><dd x-text="row.value"></dd></div></template>
		</dl>
		<p>{{ $c['payout']['note'] }}</p>
	</section>
</template>
