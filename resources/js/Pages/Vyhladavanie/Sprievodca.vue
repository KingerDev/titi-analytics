<template>
    <Head title="Sprievodca nákupom" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">Sprievodca nákupom – využíva sa?</h2>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    Karta sprievodcu nad výsledkami hľadania → otvorenie → košík → objednávka. Zisk aj tržba bez DPH.
                    Sprievodca otvorený priamym odkazom (bez hľadania) sa nemeria.
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 space-y-6">

                <!-- Obdobie -->
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4 flex flex-wrap gap-3 items-end">
                    <div>
                        <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Rýchly výber</p>
                        <div class="flex gap-1">
                            <button v-for="p in presets" :key="p.label"
                                @click="setPreset(p)"
                                :class="[
                                    'px-3 py-1.5 text-xs rounded-lg border transition-colors',
                                    isActivePreset(p)
                                        ? 'bg-indigo-600 border-indigo-600 text-white'
                                        : 'border-gray-300 dark:border-gray-600 text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700'
                                ]"
                            >{{ p.label }}</button>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Od</label>
                        <input type="date" v-model="period.date_from" @change="applyPeriod"
                            class="text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Do</label>
                        <input type="date" v-model="period.date_to" @change="applyPeriod"
                            class="text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                    </div>
                </div>

                <div v-if="!ready" class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-5 text-sm text-amber-800 dark:text-amber-300">
                    E-shop ešte nezapisuje cestu od hľadania k objednávke (chýba <code>titi_search_event</code> alebo <code>titi_search_order</code>).
                </div>

                <template v-else>
                    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <StatsCard label="Karta sa ukázala" :value="funnel.zobrazene"
                            sublabel="Hľadaní, pri ktorých sme sprievodcu ponúkli"
                            icon-bg="bg-indigo-50 dark:bg-indigo-900/30" icon-color="text-indigo-600 dark:text-indigo-400" />
                        <StatsCard label="Otvorili sprievodcu" :value="funnel.otvorene"
                            :sublabel="funnel.zobrazene ? `${pct(funnel.otvorene, funnel.zobrazene)} % zo zobrazení karty` : 'Zatiaľ bez zobrazení'"
                            icon-bg="bg-purple-50 dark:bg-purple-900/30" icon-color="text-purple-600 dark:text-purple-400" />
                        <StatsCard label="Pridali do košíka" :value="funnel.kosik"
                            :sublabel="funnel.kosik ? `${pct(funnel.kosik, funnel.otvorene)} % z otvorení · ⌀ ${(funnel.produktov_v_kosiku / funnel.kosik).toFixed(1)} produktu` : 'Zatiaľ nikto'"
                            icon-bg="bg-amber-50 dark:bg-amber-900/30" icon-color="text-amber-600 dark:text-amber-400" />
                        <StatsCard label="Zisk zo sprievodcu" :value="eur(funnel.zisk)"
                            :sublabel="`${funnel.objednavok} objednávok · ${funnel.kusov} ks · tržba ${eur(funnel.trzba)}`"
                            icon-bg="bg-green-50 dark:bg-green-900/30" icon-color="text-green-600 dark:text-green-400" />
                    </div>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                            <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                                <h3 class="font-semibold text-gray-900 dark:text-white">Pri ktorých hľadaniach</h3>
                                <p class="text-xs text-gray-400 mt-0.5">Veľa zobrazení a málo otvorení = karta k hľadaniu nesedí alebo nezaujme</p>
                            </div>
                            <div class="max-h-96 overflow-y-auto">
                                <table class="min-w-full">
                                    <thead class="bg-gray-50 dark:bg-gray-700/50 sticky top-0">
                                        <tr>
                                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400">Hľadanie</th>
                                            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Karta</th>
                                            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Otvorené</th>
                                            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Košík</th>
                                            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Zisk</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        <tr v-for="q in hladania" :key="q.query">
                                            <td class="px-4 py-2.5 text-sm text-gray-900 dark:text-white">{{ q.query }}</td>
                                            <td class="px-4 py-2.5 text-sm text-right tabular-nums text-gray-500 dark:text-gray-400">{{ q.zobrazene }}×</td>
                                            <td class="px-4 py-2.5 text-sm text-right tabular-nums text-gray-900 dark:text-white">
                                                {{ q.otvorene }} <span v-if="q.zobrazene" class="text-xs text-gray-400">({{ pct(q.otvorene, q.zobrazene) }} %)</span>
                                            </td>
                                            <td class="px-4 py-2.5 text-sm text-right tabular-nums text-gray-900 dark:text-white">{{ q.kosik }}</td>
                                            <td class="px-4 py-2.5 text-sm text-right tabular-nums font-semibold"
                                                :class="q.zisk > 0 ? 'text-green-600 dark:text-green-400' : 'text-gray-400'">{{ eur(q.zisk) }}</td>
                                        </tr>
                                        <tr v-if="!hladania?.length">
                                            <td colspan="5" class="px-4 py-6 text-center text-sm text-gray-400">Sprievodca sa zatiaľ nikomu neukázal (prepínač <code>TITI_AI_GUIDE</code> v e-shope)</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                            <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                                <h3 class="font-semibold text-gray-900 dark:text-white">Čo si zo sprievodcu vyberajú</h3>
                                <p class="text-xs text-gray-400 mt-0.5">Produkty pridané do košíka zo sprievodcu</p>
                            </div>
                            <div class="max-h-96 overflow-y-auto">
                                <table class="min-w-full">
                                    <thead class="bg-gray-50 dark:bg-gray-700/50 sticky top-0">
                                        <tr>
                                            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400">Produkt</th>
                                            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Do košíka</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        <tr v-for="p in produkty" :key="p.product_id">
                                            <td class="px-4 py-2.5 text-sm text-gray-900 dark:text-white">{{ p.name }}</td>
                                            <td class="px-4 py-2.5 text-sm text-right tabular-nums text-gray-900 dark:text-white">{{ p.pocet }}×</td>
                                        </tr>
                                        <tr v-if="!produkty?.length">
                                            <td colspan="2" class="px-4 py-6 text-center text-sm text-gray-400">Zatiaľ nič v košíku</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </template>

            </div>
        </div>
    </AuthenticatedLayout>
</template>

<script setup>
import { reactive } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import StatsCard from '@/Components/StatsCard.vue'

const props = defineProps({
    ready: Boolean,
    obdobie: Object,
    funnel: Object,
    hladania: Array,
    produkty: Array,
})

const period = reactive({
    date_from: props.obdobie?.date_from ?? '',
    date_to: props.obdobie?.date_to ?? '',
})

const presets = [
    { label: '7 dní', days: 7 },
    { label: '30 dní', days: 30 },
    { label: '90 dní', days: 90 },
]

function isoDate(d) {
    return d.toISOString().slice(0, 10)
}

function presetRange(days) {
    const to = new Date()
    const from = new Date()
    if (days > 0) from.setDate(from.getDate() - (days - 1))
    return [isoDate(from), isoDate(to)]
}

function setPreset({ days }) {
    ;[period.date_from, period.date_to] = presetRange(days)
    applyPeriod()
}

function isActivePreset({ days }) {
    const [from, to] = presetRange(days)
    return period.date_from === from && period.date_to === to
}

function applyPeriod() {
    router.get(route('vyhladavanie.sprievodca'), { ...period }, { preserveState: false, replace: true })
}

function eur(v) {
    return Number(v || 0).toLocaleString('sk-SK', { style: 'currency', currency: 'EUR' })
}

function pct(part, whole) {
    return whole ? Math.round((part / whole) * 100) : 0
}
</script>
