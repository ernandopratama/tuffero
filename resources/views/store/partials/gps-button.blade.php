{{-- Tombol "Gunakan lokasi saya sekarang" (GPS ponsel menjadi titik rumah). Butuh $prefix dan $words; logika useMyLocation di resources/js/store/addressPicker.js. --}}
<button type="button" id="{{ $prefix }}-map-gps" class="tf-map-gps" :disabled="locating" @click="useMyLocation">{{ $site->lineIcon('locate', 18) }} {{ $words['map']['gps'] }}</button>
<template x-if="gpsFilled"><p class="tf-map-gps-note tf-map-gps-error" role="status">{{ $site->lineIcon('info', 16) }} {{ $words['map']['gpsFilled'] }}</p></template>
<template x-if="gpsError"><p class="tf-shop-issue tf-map-gps-error" role="alert" x-text="gpsError"></p></template>
