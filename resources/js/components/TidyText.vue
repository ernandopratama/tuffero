<script setup>
// Menampilkan teks bebas dari AI dengan rapi (lihat utils/tidyText.js). Ukuran huruf mengikuti kelas dari pemanggil.
import { computed, h } from 'vue';
import { linkParts, tidyText } from '../utils/tidyText';

const props = defineProps({ text: { type: String, default: '' } });
const blocks = computed(() => tidyText(props.text));

const link = 'break-all underline underline-offset-2 hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';
const Line = (p) => [
    p.line.label ? h('span', { class: 'font-semibold' }, `${p.line.label}: `) : null,
    ...linkParts(p.line.text).map((part) => (part.url ? h('a', { href: part.url, target: '_blank', rel: 'noopener noreferrer nofollow', class: link }, part.text) : part.text)),
];
Line.props = ['line'];
</script>

<template>
  <div class="space-y-2 break-words">
    <template v-for="(block, i) in blocks" :key="i">
      <p v-if="block.type === 'p'" :class="block.answer ? 'border-t border-current/15 pt-2 font-semibold' : ''"><Line :line="block" /></p>
      <ol v-else-if="block.type === 'ol'" class="space-y-2 pl-6">
        <li v-for="(item, j) in block.items" :key="j" :value="item.n" class="list-decimal pl-1 marker:font-semibold">
          <Line :line="item" />
          <ul v-if="item.sub.length" class="mt-1 space-y-0.5">
            <li v-for="(sub, k) in item.sub" :key="k"><Line :line="sub" /></li>
          </ul>
        </li>
      </ol>
      <ul v-else class="list-disc space-y-1 pl-6">
        <li v-for="(item, j) in block.items" :key="j" class="pl-1"><Line :line="item" /></li>
      </ul>
    </template>
  </div>
</template>
