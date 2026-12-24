{{-- Ilustrasi keadaan kosong di lingkaran ivory, warna dari palet D-019. $art: voucher, promo, star, pin, search, receipt, atau tas belanja (bawaan). Dekoratif, jadi disembunyikan dari pembaca layar. --}}
<svg class="tf-ec-art" viewBox="0 0 240 220" width="240" height="220" fill="none" aria-hidden="true" focusable="false">
	<g class="tf-ec-halo">
		<circle cx="120" cy="116" r="92" fill="#C6A15B" fill-opacity="0.12"></circle>
		<circle cx="120" cy="116" r="70" fill="#FFFFFF" stroke="#C6A15B" stroke-opacity="0.35" stroke-width="2"></circle>
	</g>
	<g class="tf-ec-deco tf-ec-d1">
		<circle cx="46" cy="30" r="6" fill="#C6A15B"></circle>
		<path d="M46 40c-8 14 14 22 6 40" stroke="#6D4C3D" stroke-opacity="0.55" stroke-width="2" stroke-linecap="round" stroke-dasharray="4 6"></path>
	</g>
	<g class="tf-ec-deco tf-ec-d2">
		<circle cx="198" cy="26" r="6" fill="#C6A15B"></circle>
		<path d="M198 36c10 16-14 26-4 46" stroke="#6D4C3D" stroke-opacity="0.55" stroke-width="2" stroke-linecap="round" stroke-dasharray="4 6"></path>
	</g>
	<g class="tf-ec-deco tf-ec-d3">
		<circle cx="26" cy="100" r="6" stroke="#C6A15B" stroke-width="2.5"></circle>
		<path d="M30 152l10 10m0-10-10 10" stroke="#6D4C3D" stroke-width="3" stroke-linecap="round"></path>
	</g>
	<g class="tf-ec-deco tf-ec-d4">
		<circle cx="214" cy="128" r="6" stroke="#6D4C3D" stroke-opacity="0.7" stroke-width="2.5"></circle>
		<path d="M204 170c1 7 3 9 10 10-7 1-9 3-10 10-1-7-3-9-10-10 7-1 9-3 10-10Z" fill="#C6A15B"></path>
	</g>
	<g class="tf-ec-bag">
		@switch($art)
			@case('voucher')
		<g transform="rotate(-10 120 116)">
			<path d="M74 84h92a8 8 0 0 1 8 8v14a10 10 0 0 0 0 20v14a8 8 0 0 1-8 8H74a8 8 0 0 1-8-8v-14a10 10 0 0 0 0-20V92a8 8 0 0 1 8-8Z" fill="#C6A15B"></path>
			<path d="M144 84h22a8 8 0 0 1 8 8v14a10 10 0 0 0 0 20v14a8 8 0 0 1-8 8h-22V84Z" fill="#2B1B14" fill-opacity="0.16"></path>
			<path d="M144 92v50" stroke="#2B1B14" stroke-width="3" stroke-linecap="round" stroke-dasharray="1 8"></path>
			<path d="m92 130 26-28" stroke="#2B1B14" stroke-width="6" stroke-linecap="round"></path>
			<circle cx="93" cy="104" r="6.5" fill="#F6F0E5" stroke="#2B1B14" stroke-width="3"></circle>
			<circle cx="117" cy="128" r="6.5" fill="#F6F0E5" stroke="#2B1B14" stroke-width="3"></circle>
		</g>
				@break
			@case('promo')
		<g transform="rotate(-8 120 118)">
			<path d="M82 112h76v46a8 8 0 0 1-8 8H90a8 8 0 0 1-8-8v-46Z" fill="#C6A15B"></path>
			<path d="M82 112h76v10H82z" fill="#2B1B14" fill-opacity="0.16"></path>
			<rect x="74" y="92" width="92" height="22" rx="6" fill="#C6A15B"></rect>
			<path d="M113 92h14v74h-14z" fill="#2B1B14"></path>
			<path d="M120 90c-6-20-32-24-32-10 0 9 16 11 32 10Zm0 0c6-20 32-24 32-10 0 9-16 11-32 10Z" fill="#F6F0E5" stroke="#2B1B14" stroke-width="5" stroke-linejoin="round"></path>
		</g>
				@break
			@case('star')
		<path d="m120 74 13.5 28.5 31 4-22.8 21.6 5.9 30.9-27.6-15.2-27.6 15.2 5.9-30.9-22.8-21.6 31-4L120 74Z" fill="#C6A15B" stroke="#C6A15B" stroke-width="8" stroke-linejoin="round"></path>
		<path d="M108 118q12 12 24 0" stroke="#2B1B14" stroke-width="5" stroke-linecap="round"></path>
				@break
			@case('pin')
		<g>
			<path d="M120 172c-22-24-36-42-36-61a36 36 0 0 1 72 0c0 19-14 37-36 61Z" fill="#C6A15B"></path>
			<circle cx="120" cy="110" r="14" fill="#F6F0E5" stroke="#2B1B14" stroke-width="4"></circle>
		</g>
				@break
			@case('search')
		<g>
			<circle cx="112" cy="108" r="36" fill="#F6F0E5" stroke="#C6A15B" stroke-width="12"></circle>
			<path d="m140 138 26 26" stroke="#2B1B14" stroke-width="12" stroke-linecap="round"></path>
			<path d="M101 112h22" stroke="#2B1B14" stroke-width="5" stroke-linecap="round"></path>
		</g>
				@break
			@case('receipt')
		<g transform="rotate(-8 120 118)">
			<path d="M88 76h64v90l-10.7-7-10.6 7-10.7-7-10.7 7-10.6-7-10.7 7V76Z" fill="#C6A15B" stroke="#C6A15B" stroke-width="6" stroke-linejoin="round"></path>
			<path d="M102 98h36M102 114h36M102 130h20" stroke="#2B1B14" stroke-width="5" stroke-linecap="round"></path>
		</g>
				@break
			@default
		<g transform="rotate(-8 120 130)">
			<path d="M80 98h80l6 64a10 10 0 0 1-10 11H84a10 10 0 0 1-10-11l6-64Z" fill="#C6A15B"></path>
			<path d="M80 98h80l1.2 12H78.8L80 98Z" fill="#2B1B14" fill-opacity="0.16"></path>
			<path d="M100 108V90a20 20 0 0 1 40 0v18" stroke="#2B1B14" stroke-width="7" stroke-linecap="round"></path>
			<circle cx="100" cy="110" r="6.5" fill="#F6F0E5" stroke="#2B1B14" stroke-width="3"></circle>
			<circle cx="140" cy="110" r="6.5" fill="#F6F0E5" stroke="#2B1B14" stroke-width="3"></circle>
		</g>
		@endswitch
	</g>
</svg>
