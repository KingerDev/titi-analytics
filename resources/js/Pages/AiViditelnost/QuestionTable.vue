<template>
    <DataTable :columns="columns" :rows="rows" row-key="cislo">
        <template #otazka="{ row }">
            <button type="button" @click="$emit('open', row)" class="text-left text-indigo-600 dark:text-indigo-400 hover:underline">{{ row.otazka }}</button>
            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ row.skupina }}{{ retired(row) ? ' · vyradená zo stálych' : '' }}</span>
        </template>
        <template v-for="(label, engine) in nastroje" :key="engine" #[engine]="{ row }">
            <AnswerCell :answer="row.nastroje[engine]" />
        </template>
    </DataTable>
</template>

<script setup>
import { h } from 'vue'
import DataTable from '@/Components/DataTable.vue'

const props = defineProps({
    rows: Array,
    nastroje: Object, // kľúč => názov
    ostatne: Boolean, // otázky, ktoré sa nerátajú do hlavných čísel
})
defineEmits(['open'])

const retired = row => props.ostatne && !row.variabilna

const columns = [
    { key: 'otazka', label: 'Otázka', text: true },
    ...Object.entries(props.nastroje).map(([key, label]) => ({ key, label, text: true })),
]

const CELLS = {
    waiting: ['čaká', 'text-gray-500 dark:text-gray-400'],
    failed: ['chyba', 'text-red-600 dark:text-red-400'],
    empty: ['nezobrazila sa', 'text-gray-500 dark:text-gray-400'],
}

/** Titi spomenuté = poradie, inak koho AI odporučila namiesto nás. */
const AnswerCell = ({ answer }) => {
    if (!answer) return '–'
    if (CELLS[answer.stav]) return h('span', { class: `text-xs ${CELLS[answer.stav][1]}` }, CELLS[answer.stav][0])
    if (answer.poradie) {
        return h('span', { class: 'font-semibold text-green-700 dark:text-green-400' }, [
            `${answer.poradie}.`,
            answer.nas_web ? h('span', { class: 'block text-xs font-normal' }, 'z nášho webu') : null,
        ])
    }
    return h('span', { class: 'text-xs text-gray-500 dark:text-gray-400' }, answer.znacky.length ? answer.znacky.join(', ') : 'nikto')
}
AnswerCell.props = ['answer']
</script>
