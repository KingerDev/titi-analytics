<template>
    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="font-semibold text-gray-900 dark:text-white">{{ title }}</h3>
            <p v-if="note" class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ note }}</p>
        </div>
        <p v-if="empty" class="px-5 py-6 text-sm text-gray-500 dark:text-gray-400">{{ empty }}</p>
        <div v-else class="overflow-auto max-h-[32rem] dark:[color-scheme:dark]">
            <slot />
        </div>
    </div>
</template>

<script setup>
defineProps({
    title: String,
    note: String,
    empty: { type: [String, Boolean], default: false }, // text namiesto tabuľky, keď nie sú dáta
})
</script>
