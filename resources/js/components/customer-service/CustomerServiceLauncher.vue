<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '../../composables/useLocale';
import { enableLauncherDrag } from '../../utils/chatDrag';
import { lidOf } from '../../utils/chatShared';

const props = defineProps({ status: { type: String, required: true } });
defineEmits(['activate', 'prefetch']);

// Sapaan hanya beberapa kali per muat halaman, dan tidak saat tab tersembunyi.
const FIRST_ATTENTION = 8000;
const NEXT_ATTENTION = 40000;
const ATTENTION_LENGTH = 2200;
const MAX_ATTENTION = 3;

const button = ref(null);
const mascot = ref(null);
const attention = ref(false);
let timer;
let shown = 0;

const schedule = (delay) => {
    clearTimeout(timer);
    if (shown >= MAX_ATTENTION) return;
    timer = setTimeout(() => {
        if (document.hidden || props.status !== 'idle') return schedule(NEXT_ATTENTION);
        shown += 1;
        attention.value = true;
        timer = setTimeout(() => {
            attention.value = false;
            schedule(NEXT_ATTENTION);
        }, ATTENTION_LENGTH);
    }, delay);
};

watch(() => props.status, (status) => {
    if (status !== 'idle') attention.value = false;
});

let stopDrag;
onMounted(() => {
    if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) schedule(FIRST_ATTENTION);
    stopDrag = enableLauncherDrag(button.value);
});
onBeforeUnmount(() => {
    clearTimeout(timer);
    stopDrag?.();
});

defineExpose({ button, mascot });
</script>

<template>
<button
    ref="button"
    type="button"
    class="cs-launcher"
    :data-status="status"
    :data-attention="attention || undefined"
    :aria-label="t.aria.chat"
    aria-haspopup="dialog"
    :aria-expanded="status === 'open'"
    :inert="status === 'open'"
    @click="$emit('activate', $event)"
    @pointerenter.once="$emit('prefetch')"
    @focus.once="$emit('prefetch')"
>
    <span class="cs-floor" aria-hidden="true"></span>
    <span ref="mascot" class="cs-mascot" aria-hidden="true">
        <span class="cs-react">
            <span class="cs-glow"></span>
            <span class="cs-ripple"></span>
            <span class="cs-float">
                <!-- Tiga pose bertumpuk; CSS memilih yang tampak: idle, wave saat attention, wink saat ditekan dan dibuka. -->
                <span class="cs-pose cs-pose-idle"><img src="/images/mascot/cs/cs-idle.webp" width="263" height="210" alt="" decoding="async" draggable="false"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><template v-for="i in [0, 1]" :key="i"><g v-if="lidOf('idle', i).show" class="cs-lid"><ellipse :cx="lidOf('idle', i).cx" :cy="lidOf('idle', i).cy" :rx="lidOf('idle', i).rx" :ry="lidOf('idle', i).ry" :fill="lidOf('idle', i).fill" /><path :d="lidOf('idle', i).d" /></g></template></svg></span>
                <span class="cs-pose cs-pose-wave"><img src="/images/mascot/cs/cs-wave.webp" width="263" height="210" alt="" decoding="async" draggable="false"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><template v-for="i in [0, 1]" :key="i"><g v-if="lidOf('wave', i).show" class="cs-lid"><ellipse :cx="lidOf('wave', i).cx" :cy="lidOf('wave', i).cy" :rx="lidOf('wave', i).rx" :ry="lidOf('wave', i).ry" :fill="lidOf('wave', i).fill" /><path :d="lidOf('wave', i).d" /></g></template></svg></span>
                <span class="cs-pose cs-pose-wink"><img src="/images/mascot/cs/cs-wink.webp" width="263" height="210" alt="" decoding="async" draggable="false"><svg class="cs-lids" viewBox="0 0 263 210" aria-hidden="true" focusable="false"><template v-for="i in [0, 1]" :key="i"><g v-if="lidOf('wink', i).show" class="cs-lid"><ellipse :cx="lidOf('wink', i).cx" :cy="lidOf('wink', i).cy" :rx="lidOf('wink', i).rx" :ry="lidOf('wink', i).ry" :fill="lidOf('wink', i).fill" /><path :d="lidOf('wink', i).d" /></g></template></svg></span>
                <!-- Koordinat mengikuti kanvas pose (263 x 210), jadi percikan menempel di tempatnya pada ukuran apa pun. -->
                <svg class="cs-face" viewBox="0 0 263 210" fill="none" stroke-linejoin="round">
                    <g class="cs-sparks">
                        <path class="cs-spark" d="M226 2 L240 6 L224 30 Z" fill="#FFC21A" stroke="#FFFFFF" stroke-width="6" paint-order="stroke" />
                        <path class="cs-spark" d="M252 18 L260 28 L234 36 Z" fill="#FFC21A" stroke="#FFFFFF" stroke-width="6" paint-order="stroke" />
                    </g>
                </svg>
            </span>
        </span>
    </span>
</button>
</template>
