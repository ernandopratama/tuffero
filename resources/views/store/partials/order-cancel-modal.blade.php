{{-- Modal pengajuan pembatalan pesanan dibayar (D-043, D-044, D-155) di halaman pesanan; logika di orderPage (resources/js/store/shop.js). Gaya: .tf-cx di public/css/tuffero-landing.css. --}}
<template x-if="order.can_cancel">
	<dialog x-ref="cancelDialog" class="tf-cmodal tf-cx" aria-labelledby="cm-title" aria-describedby="cm-lead" @click="cancelBackdrop">
		<form class="tf-cmodal-sheet" @submit.prevent="requestCancellation">
			<header>
				<span class="tf-cmodal-icon" aria-hidden="true">{{ $site->lineIcon('alert', 22) }}</span>
				<div>
					<h2 id="cm-title">{{ $c['cancel']['title'] }}</h2>
					<p id="cm-lead">{{ $c['cancel']['lead'] }}</p>
				</div>
				<button type="button" class="tf-voucher-close" aria-label="{{ $c['cancel']['close'] }}" @click="closeCancel">&times;</button>
			</header>
			<div class="tf-cmodal-body">
				{{-- Nomor pesanan hanya baca; server tetap mencocokkannya dengan kontak. --}}
				<div class="tf-cx-stub">
					<span class="tf-cx-stub-icon" aria-hidden="true">{{ $site->lineIcon('receipt', 20) }}</span>
					<span class="tf-cx-stub-text">
						<small>{{ $c['cancel']['orderNumber'] }}</small>
						<strong x-text="order.order_number"></strong>
					</span>
					<span class="tf-cx-stub-lock" aria-hidden="true">{{ $site->lineIcon('lock', 16) }}</span>
				</div>

				<fieldset class="tf-cx-group">
					<legend>{{ $c['cancel']['replyTo'] }}</legend>
					<div class="tf-cx-contact">
						<div class="tf-cx-seg">
							<label><input x-model="channel" type="radio" name="cancel-channel" value="whatsapp" @change="prefillContact"><span>{{ $site->lineIcon('headset', 16) }} WhatsApp</span></label>
							<label><input x-model="channel" type="radio" name="cancel-channel" value="email" @change="prefillContact"><span>{{ $site->lineIcon('mail', 16) }} Email</span></label>
						</div>
						<input id="cancel-contact" type="text" x-model="contact" required maxlength="190" autocomplete="off" inputmode="email" aria-label="{{ $c['cancel']['replyTo'] }}" aria-describedby="cancel-contact-hint">
					</div>
					<p id="cancel-contact-hint" class="tf-cx-hint">{{ $c['cancel']['replyHint'] }}</p>
				</fieldset>

				<fieldset class="tf-cx-group">
					<legend>{{ $c['cancel']['category'] }}</legend>
					<div class="tf-cx-chips">
						@foreach ($c['cancel']['reasons'] as $code => $label)
							<label><input x-model="reasonCode" type="radio" name="cancel-category" value="{{ $code }}" required><span>{{ $site->lineIcon('check', 14) }}{{ $label }}</span></label>
						@endforeach
					</div>
				</fieldset>

				<div class="tf-cx-group">
					<label for="cancel-reason" class="tf-cx-label">{{ $c['cancel']['reason'] }}</label>
					<textarea id="cancel-reason" x-model="reason" class="tf-cx-text" rows="3" required maxlength="500" placeholder="{{ $c['cancel']['placeholder'] }}"></textarea>
					<small class="tf-cmodal-count" x-text="reasonCount"></small>
				</div>

				<template x-if="cancelError"><p class="tf-cx-error" role="alert" x-text="cancelError"></p></template>
			</div>
			<footer>
				<button type="button" class="tf-od-outline" @click="closeCancel">{{ $c['cancel']['back'] }}</button>
				<button type="submit" class="tf-btn" :disabled="cancelBusy" :aria-busy="cancelBusy">{{ $c['cancel']['submit'] }}</button>
			</footer>
		</form>
	</dialog>
</template>

{{-- Pengajuan diterima: pelanggan memilih lanjut ke CS (WhatsApp atau email sesuai kontak) atau kembali. Member kembali ke Pesanan Saya, tamu menutup. --}}
<template x-if="cancelDone">
	<dialog x-ref="doneDialog" class="tf-cmodal tf-cx tf-cx-done" aria-labelledby="cd-title" aria-describedby="cd-lead" @click="doneBackdrop">
		<div class="tf-cmodal-sheet">
			<header>
				<span class="tf-cmodal-icon" aria-hidden="true">{{ $site->lineIcon('check', 28) }}</span>
				<div>
					<h2 id="cd-title">{{ $c['cancel']['done']['title'] }}</h2>
					<p id="cd-lead">{{ $c['cancel']['done']['lead'] }}</p>
				</div>
				<button type="button" class="tf-voucher-close" aria-label="{{ $c['cancel']['close'] }}" @click="closeDone">&times;</button>
			</header>
			<div class="tf-cmodal-body">
				<div class="tf-cx-stub">
					<span class="tf-cx-stub-icon" aria-hidden="true">{{ $site->lineIcon('receipt', 20) }}</span>
					<span class="tf-cx-stub-text">
						<small>{{ $c['cancel']['number'] }}</small>
						<strong x-text="cancelDone.request_number"></strong>
					</span>
				</div>
				<p class="tf-cx-done-note">{{ $c['cancel']['done']['next'] }}</p>
			</div>
			<footer>
				<template x-if="order.is_guest">
					<button type="button" class="tf-od-outline" @click="closeDone">{{ $c['cancel']['done']['close'] }}</button>
				</template>
				<template x-if="isMemberOrder">
					<a class="tf-od-outline" href="{{ $site->route('orders') }}">{{ $c['cancel']['done']['toOrders'] }}</a>
				</template>
				<template x-if="cancelDone.contact_url">
					<a class="tf-btn" :href="cancelDone.contact_url" target="_blank" rel="noopener noreferrer" x-text="doneContactLabel"></a>
				</template>
			</footer>
		</div>
	</dialog>
</template>
