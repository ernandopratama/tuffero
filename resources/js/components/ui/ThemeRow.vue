<script setup>
// Baris tema di panel menu: checkbox "Otomatis" (ikuti perangkat) dan saklar siang/malam (D-171).
import { onBeforeUnmount, useId } from 'vue';
import ThemeSwitch from './ThemeSwitch.vue';
import { useTheme } from '../../composables/useTheme';
import { hideTip, showTip } from '../../composables/useActionTip';

const { isDark, followsDevice, followDevice, setDark } = useTheme();
const hintId = useId();
const HINT = 'Ikuti tema perangkat';

// Dilepas centangnya: tema yang sedang tampil dikunci, jadi layar tidak mendadak berubah.
const toggle = (checked) => (checked ? followDevice() : setDark(isDark.value));
const show = (event) => showTip(event.currentTarget, HINT);

onBeforeUnmount(hideTip);
</script>

<template>
  <div class="flex items-center justify-between gap-3 px-2">
    <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded-full text-body-sm text-secondary transition-colors duration-150 hover:text-primary pointer-coarse:min-h-11" @pointerenter="show" @pointerleave="hideTip" @focusin="show" @focusout="hideTip">
      <input type="checkbox" class="size-4 cursor-pointer accent-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary" :checked="followsDevice" :aria-describedby="hintId" @change="toggle($event.target.checked)">
      Otomatis
    </label>
    <span :id="hintId" class="sr-only">{{ HINT }}</span>
    <ThemeSwitch />
  </div>
</template>
