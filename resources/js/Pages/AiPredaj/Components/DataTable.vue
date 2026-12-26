<template>
    <table class="min-w-full">
        <thead class="bg-gray-50 dark:bg-gray-700 sticky top-0">
            <tr>
                <th v-for="column in columns" :key="column.key" scope="col"
                    class="px-4 py-2 text-xs font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap"
                    :class="column.text ? 'text-left' : 'text-right'">{{ column.label }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
            <tr v-for="row in rows" :key="row[rowKey]" :class="row[rowKey] === highlight ? 'bg-indigo-50 dark:bg-indigo-900/20' : ''">
                <td v-for="column in columns" :key="column.key"
                    class="px-4 py-2.5 text-sm text-gray-900 dark:text-white"
                    :class="[column.text ? 'text-left' : 'text-right tabular-nums', { 'whitespace-nowrap': !column.text || column.nowrap }]">
                    <slot :name="column.key" :row="row">{{ column.format ? column.format(row[column.key], row) : row[column.key] }}</slot>
                </td>
            </tr>
        </tbody>
    </table>
</template>

<script setup>
defineProps({
    columns: Array, // { key, label, text?: zarovnať vľavo, nowrap?: nezalamovať, format?: (hodnota, riadok) => string }
    rows: Array,
    rowKey: { type: String, default: 'key' },
    highlight: String,
})
</script>
