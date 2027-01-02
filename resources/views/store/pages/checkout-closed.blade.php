{{-- Kunci pemesanan (D-304): pengganti halaman checkout selama pemesanan belum dibuka. --}}
@extends('store.layouts.app', ['legacy' => false])

@section('content')
	<main class="tf-wrap tf-shop">
		<h1 class="visually-hidden">{{ $pg['checkout']['title'] }}</h1>
		@include('store.partials.empty-state', ['art' => 'bag', 'title' => $c['title'], 'text' => $c['text'], 'href' => $site->route('products'), 'cta' => $c['browse']])
	</main>
@endsection
