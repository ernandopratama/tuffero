<script setup>
// Sisa kredit ElevenLabs di bawah pilihan suara. Angka dari laptop editor (server tidak memegang API key), jadi bisa terlambat sampai 10 menit.
import { computed } from 'vue';

const props = defineProps({
    balance: { type: Object, default: null },
    // Penyedia suara yang sedang dipilih, untuk peringatan bila ElevenLabs dipilih saat kredit rendah.
    provider: { type: String, default: '' },
});

const number = new Intl.NumberFormat('id-ID');
const day = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short' });
const time = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const reset = computed(() => (props.balance?.reset_at ? day.format(new Date(props.balance.reset_at)) : null));
const warn = computed(() => props.balance?.low && props.provider === 'ElevenLabs');
</script>

<template>
  <p v-if="!balance" class="text-body-sm text-secondary">Sisa kredit ElevenLabs belum dilaporkan laptop editor.</p>
  <div v-else class="rounded-xl px-3 py-2 text-body-sm" :class="balance.low ? 'bg-warning-surface text-warning' : 'text-secondary'" :role="warn ? 'alert' : undefined">
    <p>
      Sisa kredit ElevenLabs: <span class="font-semibold">{{ number.format(balance.remaining) }}</span> dari {{ number.format(balance.limit) }}<template v-if="reset">, reset {{ reset }}</template>.
      <span class="opacity-80">Dicek {{ time.format(new Date(balance.reported_at)) }}.</span>
    </p>
    <p v-if="balance.low" class="mt-1 font-semibold">
      Kredit hampir habis, jadi suara ElevenLabs dikunci. {{ warn ? 'Suara terpilih tidak bisa dipakai: pilih' : 'Pakai' }} suara Google<template v-if="reset"> atau tunggu reset {{ reset }}</template>.
    </p>
  </div>
</template>
