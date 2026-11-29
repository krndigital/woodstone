<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <!-- WoodStone mark: mountains with a fire, used when no logo is uploaded. -->
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="60 160 392 270"
        :class="className"
        v-bind="$attrs"
    >
        <path
            fill="currentColor"
            d="M72 372 L196 176 L252 260 L300 196 L440 372 Z"
        />
        <path
            fill="#f97316"
            d="M256 418 C214 400 196 362 214 326 C222 346 236 350 240 340 C232 306 248 278 278 262 C272 292 300 306 306 334 C312 324 312 312 308 300 C334 324 340 364 318 392 C306 408 284 418 256 418 Z"
        />
        <path
            fill="#fbbf24"
            d="M258 410 C236 398 230 378 240 360 C246 372 256 372 258 362 C256 346 266 332 280 326 C278 344 292 352 292 368 C292 392 278 406 258 410 Z"
        />
    </svg>
</template>
