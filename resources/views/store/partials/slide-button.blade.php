{{-- Tautan geser "Hubungi bantuan" (gaya .tf-slide-btn di public/css/tuffero-landing.css). Tombol salin memakai partials/copy-button.
     $href = tautan, $label = teks, $icon = nama lineIcon, $block = selebar wadah, $class = kelas tambahan. --}}
@php($classes = trim('tf-slide-btn '.(($block ?? false) ? 'is-block ' : '').($class ?? '')))
<a href="{{ $href }}" class="{{ $classes }}"><span class="tf-slide-btn-text">{{ $label }}</span><span class="tf-slide-btn-fill" aria-hidden="true"></span><span class="tf-slide-btn-icon" aria-hidden="true">{{ $site->lineIcon($icon ?? 'headset', 18) }}</span></a>
