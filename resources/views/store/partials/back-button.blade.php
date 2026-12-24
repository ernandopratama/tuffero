{{-- Tombol kembali ke halaman atau langkah sebelumnya, satu gaya untuk seluruh toko. Gaya: .tf-back di tuffero-landing.css.
     From Uiverse.io by AKAspidey01 - https://uiverse.io/AKAspidey01/orange-donkey-78
     MIT License, Copyright (c) AKAspidey01 (Sai Ganesh)
     $href (tautan) atau $bindHref (tautan Alpine) atau $click (tombol Alpine). $label atau $bindLabel (Alpine).
     $compact = true: hanya panah 44 px, label untuk pembaca layar. $class dan $disabled (Alpine) opsional. --}}
@php $isLink = ! isset($click); @endphp
<{{ $isLink ? 'a' : 'button' }} @if ($isLink && isset($href)) href="{{ $href }}" @elseif ($isLink) :href="{{ $bindHref }}" @else type="button" @click="{{ $click }}" @endif @if ($isLink) data-tf-back @endif @isset($disabled) :disabled="{{ $disabled }}" @endisset class="tf-back{{ ! empty($compact) ? ' is-icon' : '' }}{{ isset($class) ? ' '.$class : '' }}">
	<span class="tf-back-fill" aria-hidden="true"><i>{{ $site->lineIcon('arrowLeft', 20) }}</i></span>
	<span class="{{ ! empty($compact) ? 'visually-hidden' : 'tf-back-text' }}" @isset($bindLabel) x-text="{{ $bindLabel }}" @endisset>{{ $label ?? '' }}</span>
</{{ $isLink ? 'a' : 'button' }}>
