<script setup>
import { computed, nextTick, ref, useId } from 'vue';
import AdminIcon from '../AdminIcon.vue';

// Dropdown yang bisa dicari: ketik untuk menyaring, pilih dengan klik atau panah + Enter, Esc menutup. Nilai kosong = "semua".
const props = defineProps({
    options: { type: Array, required: true }, // daftar teks
    label: { type: String, required: true },
    allLabel: { type: String, default: 'Semua' },
});
const model = defineModel({ type: String, default: '' });

const id = useId();
const open = ref(false);
const query = ref('');
const active = ref(0);
const list = ref(null);

// Setiap kata yang diketik harus ada, jadi "nastar sultan" juga cocok dengan "Nastar Premium Sultan".
const matches = computed(() => {
    const words = query.value.toLowerCase().split(/\s+/).filter(Boolean);
    const found = props.options.filter((option) => words.every((word) => option.toLowerCase().includes(word)));
    return words.length ? found : ['', ...found];
});
const text = (option) => option || props.allLabel;

function show() {
    if (open.value) return;
    open.value = true;
    query.value = '';
    active.value = Math.max(0, matches.value.indexOf(model.value));
    scrollToActive();
}

function close() {
    open.value = false;
    query.value = '';
}

function choose(option) {
    model.value = option;
    close();
}

function type(event) {
    open.value = true;
    query.value = event.target.value;
    active.value = 0;
}

function move(step) {
    if (!open.value) return show();
    active.value = Math.min(Math.max(active.value + step, 0), matches.value.length - 1);
    scrollToActive();
}

// Enter memilih opsi yang disorot; tidak ikut mengirim formulir selagi daftar terbuka.
function enter(event) {
    if (!open.value) return;
    event.preventDefault();
    if (matches.value.length) choose(matches.value[active.value]);
}

function scrollToActive() {
    nextTick(() => list.value?.children[active.value]?.scrollIntoView({ block: 'nearest' }));
}
</script>

<template>
  <div class="relative">
    <input
      type="text"
      role="combobox"
      autocomplete="off"
      :aria-label="label"
      :aria-expanded="open"
      :aria-controls="`${id}-list`"
      :aria-activedescendant="open && matches.length ? `${id}-${active}` : undefined"
      :value="open ? query : text(model)"
      :placeholder="open ? `Cari… (${text(model)})` : ''"
      class="block min-h-11 w-full rounded-2xl border border-secondary bg-surface py-2 pl-3 pr-10 text-body-md font-normal focus:outline-2 focus:outline-primary"
      @focus="show"
      @click="show"
      @input="type"
      @blur="close"
      @keydown.down.prevent="move(1)"
      @keydown.up.prevent="move(-1)"
      @keydown.enter="enter"
      @keydown.esc.prevent="close"
    />
    <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-secondary"><AdminIcon :name="open ? 'search' : 'chevron-down'" :size="16" /></span>

    <ul v-show="open" :id="`${id}-list`" ref="list" role="listbox" :aria-label="label" class="absolute z-20 mt-1 max-h-60 w-full overflow-y-auto rounded-2xl border border-border bg-surface p-1 shadow-card">
      <!-- mousedown dicegah supaya input tidak blur dan menutup daftar sebelum klik sampai. -->
      <li
        v-for="(option, index) in matches"
        :id="`${id}-${index}`"
        :key="option"
        role="option"
        :aria-selected="option === model"
        class="flex min-h-11 cursor-pointer items-center justify-between gap-2 rounded-xl px-3 py-2 text-body-md font-normal"
        :class="index === active ? 'bg-accent-tint-15' : ''"
        @mousedown.prevent
        @mouseenter="active = index"
        @click.prevent="choose(option)"
      >
        <span class="min-w-0 break-words">{{ text(option) }}</span>
        <AdminIcon v-if="option === model" name="check" :size="16" class="shrink-0" />
      </li>
      <li v-if="!matches.length" role="presentation" class="px-3 py-2 text-body-sm font-normal text-secondary">Tidak ada produk yang cocok.</li>
    </ul>
  </div>
</template>
