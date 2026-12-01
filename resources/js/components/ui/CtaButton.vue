<!--
From Uiverse.io by mobinkakei - https://uiverse.io/mobinkakei/cold-bat-89
MIT License, Copyright (c) mobinkakei (Mobeen)
-->
<script setup>
// Tombol aksi utama bergaya miring dengan panah tiga lapis yang bergerak saat disorot (desain Uiverse di atas).
// Warna memakai token Tuffero (bukan ungu/kuning asli) supaya ikut tema terang dan gelap. Isi tombol lewat slot.
defineProps({
    type: { type: String, default: 'button' },
    disabled: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
});
</script>

<template>
  <button :type="type" class="tf-cta" :disabled="disabled || busy" :aria-busy="busy || undefined">
    <span class="tf-cta-label"><slot /></span>
    <span class="tf-cta-arrow" aria-hidden="true">
      <svg width="50" height="20" viewBox="0 0 66 43" xmlns="http://www.w3.org/2000/svg" focusable="false">
        <g fill="none" fill-rule="evenodd">
          <path class="one" d="M40.1543933,3.89485454 L43.9763149,0.139296592 C44.1708311,-0.0518420739 44.4826329,-0.0518571125 44.6771675,0.139262789 L65.6916134,20.7848311 C66.0855801,21.1718824 66.0911863,21.8050225 65.704135,22.1989893 C65.7000188,22.2031791 65.6958657,22.2073326 65.6916762,22.2114492 L44.677098,42.8607841 C44.4825957,43.0519059 44.1708242,43.0519358 43.9762853,42.8608513 L40.1545186,39.1069479 C39.9575152,38.9134427 39.9546793,38.5968729 40.1481845,38.3998695 C40.1502893,38.3977268 40.1524132,38.395603 40.1545562,38.3934985 L56.9937789,21.8567812 C57.1908028,21.6632968 57.193672,21.3467273 57.0001876,21.1497035 C56.9980647,21.1475418 56.9959223,21.1453995 56.9937605,21.1432767 L40.1545208,4.60825197 C39.9574869,4.41477773 39.9546013,4.09820839 40.1480756,3.90117456 C40.1501626,3.89904911 40.1522686,3.89694235 40.1543933,3.89485454 Z" />
          <path class="two" d="M20.1543933,3.89485454 L23.9763149,0.139296592 C24.1708311,-0.0518420739 24.4826329,-0.0518571125 24.6771675,0.139262789 L45.6916134,20.7848311 C46.0855801,21.1718824 46.0911863,21.8050225 45.704135,22.1989893 C45.7000188,22.2031791 45.6958657,22.2073326 45.6916762,22.2114492 L24.677098,42.8607841 C24.4825957,43.0519059 24.1708242,43.0519358 23.9762853,42.8608513 L20.1545186,39.1069479 C19.9575152,38.9134427 19.9546793,38.5968729 20.1481845,38.3998695 C20.1502893,38.3977268 20.1524132,38.395603 20.1545562,38.3934985 L36.9937789,21.8567812 C37.1908028,21.6632968 37.193672,21.3467273 37.0001876,21.1497035 C36.9980647,21.1475418 36.9959223,21.1453995 36.9937605,21.1432767 L20.1545208,4.60825197 C19.9574869,4.41477773 19.9546013,4.09820839 20.1480756,3.90117456 C20.1501626,3.89904911 20.1522686,3.89694235 20.1543933,3.89485454 Z" />
          <path class="three" d="M0.154393339,3.89485454 L3.97631488,0.139296592 C4.17083111,-0.0518420739 4.48263286,-0.0518571125 4.67716753,0.139262789 L25.6916134,20.7848311 C26.0855801,21.1718824 26.0911863,21.8050225 25.704135,22.1989893 C25.7000188,22.2031791 25.6958657,22.2073326 25.6916762,22.2114492 L4.67709797,42.8607841 C4.48259567,43.0519059 4.17082418,43.0519358 3.97628526,42.8608513 L0.154518591,39.1069479 C-0.0424848215,38.9134427 -0.0453206733,38.5968729 0.148184538,38.3998695 C0.150289256,38.3977268 0.152413239,38.395603 0.154556228,38.3934985 L16.9937789,21.8567812 C17.1908028,21.6632968 17.193672,21.3467273 17.0001876,21.1497035 C16.9980647,21.1475418 16.9959223,21.1453995 16.9937605,21.1432767 L0.15452076,4.60825197 C-0.0425130651,4.41477773 -0.0453206733,4.09820839 0.148075568,3.90117456 C0.150162624,3.89904911 0.152268631,3.89694235 0.154393339,3.89485454 Z" />
        </g>
      </svg>
    </span>
  </button>
</template>

<style scoped>
.tf-cta {
  display: inline-flex;
  align-items: center;
  min-height: 2.75rem;
  padding: 0.6rem 2rem;
  font-family: var(--font-sans, inherit);
  font-size: 1.25rem;
  font-weight: 600;
  color: var(--color-background);
  background: var(--color-primary);
  border: none;
  box-shadow: 6px 6px 0 var(--color-secondary);
  transform: skewX(-15deg);
  cursor: pointer;
  transition: box-shadow 1s, transform 160ms cubic-bezier(0.23, 1, 0.32, 1);
}
/* Tekan: tetap miring. Aturan tekan global admin (transform: scale) akan menghapus kemiringan tombol ini. */
.tf-cta:not(:disabled):active { transform: skewX(-15deg) scale(0.97); }
.tf-cta:focus { outline: none; }
/* Fokus keyboard tetap terlihat (desain asli menghapus outline). */
.tf-cta:focus-visible { outline: 2px solid var(--color-accent); outline-offset: 4px; }
.tf-cta:disabled { opacity: 0.6; cursor: not-allowed; }
.tf-cta-label { transform: skewX(15deg); white-space: nowrap; }
.tf-cta-arrow { position: relative; top: 12%; width: 20px; margin-left: 30px; margin-right: 0; transition: margin-right 0.5s; }
.tf-cta-arrow path { fill: var(--color-background); }
.one { transform: translateX(-60%); transition: transform 0.4s; }
.two { transform: translateX(-30%); transition: transform 0.5s; }

/* Sorot hanya di perangkat dengan hover sungguhan; di layar sentuh tombol tetap diam. */
@media (hover: hover) and (pointer: fine) {
  .tf-cta:not(:disabled):hover { transition: box-shadow 0.5s; box-shadow: 10px 10px 0 var(--color-accent); }
  .tf-cta:not(:disabled):hover .tf-cta-arrow { margin-right: 45px; }
  .tf-cta:not(:disabled):hover .one { transform: translateX(0%); animation: tf-cta-color 1s infinite 0.6s; }
  .tf-cta:not(:disabled):hover .two { transform: translateX(0%); animation: tf-cta-color 1s infinite 0.4s; }
  .tf-cta:not(:disabled):hover .three { animation: tf-cta-color 1s infinite 0.2s; }
}

@keyframes tf-cta-color {
  0%, 100% { fill: var(--color-background); }
  50% { fill: var(--color-accent); }
}

@media (prefers-reduced-motion: reduce) {
  .tf-cta, .tf-cta-arrow, .one, .two { transition: none; }
  .tf-cta:not(:disabled):active { transform: skewX(-15deg); }
  .tf-cta:hover .one, .tf-cta:hover .two, .tf-cta:hover .three { animation: none; }
}
</style>
