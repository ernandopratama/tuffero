{{-- Kepala ringkas untuk subhalaman akun: tombol kembali, lalu ikon dan judul. --}}
@include('store.partials.back-button', ['href' => $site->route('profile'), 'label' => $back])
<header class="tf-acct-hero is-compact">
	<span class="tf-acct-hero-ico">@include('store.partials.account-icon', ['name' => $icon])</span>
	<div class="tf-acct-hero-text">
		<h1 class="tf-acct-title">{{ $title }}</h1>
	</div>
</header>
