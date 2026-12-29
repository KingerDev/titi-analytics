<template>
    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
        <h3 class="font-semibold text-gray-900 dark:text-white">Čo sa opýtame nabudúce</h3>
        <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
            Meria sa v pondelok nad ránom: {{ stalych }} stálych a {{ active.length }} variabilných otázok<template v-if="cost">, spolu asi {{ cost }} $</template>.
            Stále otázky sa nemenia, aby sa týždne dali porovnať. Variabilné si píšeme sami, keď chceme niečo zistiť, naraz ich môže byť najviac {{ limit }}.
        </p>

        <p v-if="!ready" class="mt-4 text-sm text-amber-800 dark:text-amber-300">
            V databáze ešte nie je tabuľka na variabilné otázky – treba spustiť SQL ai-viditelnost-2-otazky.sql. Stále otázky sa merajú aj bez nej.
        </p>
        <template v-else>
            <form @submit.prevent="add" class="mt-4 grid grid-cols-1 sm:grid-cols-6 gap-2 items-end">
                <div class="sm:col-span-3">
                    <label for="otazka" class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Otázka tak, ako by ju napísal zákazník</label>
                    <input id="otazka" v-model="form.otazka" type="text" maxlength="200" placeholder="Kde kúpim fixky Posca na Slovensku?" :class="INPUT" />
                </div>
                <div class="sm:col-span-2">
                    <label for="tema" class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Téma – čo chceme zistiť</label>
                    <input id="tema" v-model="form.tema" type="text" maxlength="50" list="temy" :class="INPUT" />
                    <datalist id="temy">
                        <option v-for="topic in topics" :key="topic" :value="topic" />
                    </datalist>
                </div>
                <button type="submit" :disabled="form.processing"
                    class="px-4 py-2 text-sm rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">Pridať</button>
            </form>
            <p v-for="message in errors" :key="message" class="mt-2 text-xs text-red-600 dark:text-red-400">{{ message }}</p>

            <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700 text-sm">
                <li v-for="question in active" :key="question.id" class="py-2 flex items-center justify-between gap-3">
                    <span class="text-gray-900 dark:text-white">
                        {{ question.question }}
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ question.topic }}{{ question.measured ? '' : ' · ešte nemeraná' }}</span>
                    </span>
                    <button type="button" @click="remove(question)" class="shrink-0 text-xs text-red-600 dark:text-red-400 hover:underline">
                        {{ question.measured ? 'Vypnúť' : 'Odstrániť' }}
                    </button>
                </li>
                <li v-if="!active.length" class="py-2 text-gray-500 dark:text-gray-400">Žiadna variabilná otázka nie je zapnutá.</li>
            </ul>

            <details v-if="inactive.length" class="mt-3 text-sm">
                <summary class="cursor-pointer text-xs text-gray-500 dark:text-gray-400">Vypnuté otázky ({{ inactive.length }})</summary>
                <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                    <li v-for="question in inactive" :key="question.id" class="py-2 flex items-center justify-between gap-3">
                        <span class="text-gray-500 dark:text-gray-400">{{ question.question }}</span>
                        <button type="button" @click="enable(question)" class="shrink-0 text-xs text-indigo-600 dark:text-indigo-400 hover:underline">Zapnúť</button>
                    </li>
                </ul>
            </details>
        </template>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'

const props = defineProps({
    ready: Boolean, // tabuľka titi_ai_question existuje
    stalych: Number,
    variabilne: Array,
    limit: Number,
    cenaOtazky: Number, // USD za jednu otázku vo všetkých nástrojoch, podľa zobrazeného merania
})

const INPUT = 'w-full text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white'

const active = computed(() => props.variabilne.filter(q => q.active))
const inactive = computed(() => props.variabilne.filter(q => !q.active))
const topics = computed(() => [...new Set(props.variabilne.map(q => q.topic))])
const cost = computed(() => props.cenaOtazky
    && ((props.stalych + active.value.length) * props.cenaOtazky).toLocaleString('sk-SK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

const form = useForm({ otazka: '', tema: '' })
const errors = computed(() => Object.values(usePage().props.errors ?? {}))

function add() {
    form.post(route('ai-viditelnost.otazky.store'), { preserveScroll: true, onSuccess: () => form.reset('otazka') })
}

function remove(question) {
    router.delete(route('ai-viditelnost.otazky.destroy', question.id), { preserveScroll: true, preserveState: true })
}

function enable(question) {
    router.post(route('ai-viditelnost.otazky.zapnut', question.id), {}, { preserveScroll: true, preserveState: true })
}
</script>
