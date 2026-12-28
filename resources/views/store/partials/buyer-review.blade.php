{{-- Satu ulasan pembeli (detail produk dan halaman semua ulasan). Nama sudah disingkat saat disimpan; teks lewat escaping biasa. --}}
<li>
	<span class="tf-pd-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($r->author_name, 0, 1)) }}</span>
	<div>
		<strong>{{ $r->author_name }}</strong>
		<span class="tf-stars-bar" style="--pct: {{ $r->rating * 20 }}%" role="img" aria-label="{{ $r->rating }} {{ $p['reviewsOutOf'] }}"><i>@for ($n = 0; $n < 5; $n++){{ $site->icon('star', 14) }}@endfor</i><b>@for ($n = 0; $n < 5; $n++){{ $site->icon('star', 14) }}@endfor</b></span>
		@if ($r->body)<p lang="id">{{ $r->body }}</p>@endif
		@if ($r->photos->isNotEmpty())
			<div class="tf-rv-gallery" data-tf-zoom-set>
				@foreach ($r->photos as $i => $photo)
					<a href="/storage/{{ $photo->path }}" data-tf-zoom target="_blank" rel="noopener" aria-label="{{ $site->fill($p['reviewPhoto'], ['n' => $i + 1, 'name' => $r->author_name]) }}"><img src="/storage/{{ $photo->thumb_path }}" alt="" width="64" height="64" loading="lazy" decoding="async"></a>
				@endforeach
			</div>
		@endif
	</div>
</li>
