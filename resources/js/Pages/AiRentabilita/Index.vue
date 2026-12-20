<template>
    <Head title="AI: náklady a výnosy" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">AI: náklady a výnosy</h2>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    Koľko stojí AI v e-shope a koľko zarobia objednávky, ku ktorým viedla. Náklady OpenAI sú presné z každého volania,
                    prepočítané kurzom {{ usdEur }} €/$. Tržba a zisk bez DPH, len zaplatené objednávky mimo interných účtov.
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
                            <button v-for="p in presets" :key="p.label" @click="setPreset(p)"
                                :class="[
                                    'px-3 py-1.5 text-xs rounded-lg border transition-colors',
                                    isActivePreset(p)
                                        ? 'bg-indigo-600 border-indigo-600 text-white'
                                        : 'border-gray-300 dark:border-gray-600 text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700'
                                ]">{{ p.label }}</button>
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

                <div v-if="!pripravene.chat || !pripravene.naklady"
                    class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-5 text-sm text-amber-800 dark:text-amber-300 space-y-1">
                    <p v-if="!pripravene.chat">
                        Chat ešte nezapisuje cenu ťahov ani objednávky po kliku – chýba SQL e-shopu
                        (<code>ai_conversation_logs.ai_cost</code>, <code>titi_chat_order</code>). Chat sa zatiaľ ráta s nulou.
                    </p>
                    <p v-if="!pripravene.naklady">
                        Chýbajú tabuľky <code>titi_ai_fixed_cost</code> a <code>titi_ai_openai_invoice</code> (SQL analytiky) –
                        bez nich sa nedajú zadať fixné náklady ani faktúra OpenAI.
                    </p>
                </div>

                <!-- Karty -->
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <StatsCard label="Náklady AI spolu" :value="eur(spolu.naklady)"
                        :sublabel="`OpenAI ${eur(openaiEur)} · fixné ${eur(fixneSpolu)}`"
                        icon-bg="bg-purple-50 dark:bg-purple-900/30" icon-color="text-purple-600 dark:text-purple-400" />
                    <StatsCard label="Zisk z objednávok cez AI" :value="eur(spolu.zisk)"
                        :sublabel="`Tržba ${eur(spolu.trzba)} · ${objednavokSpolu} objednávok`"
                        icon-bg="bg-green-50 dark:bg-green-900/30" icon-color="text-green-600 dark:text-green-400" />
                    <StatsCard label="Bilancia (zisk − náklady)" :value="eur(spolu.bilancia)"
                        sublabel="Horná hranica – časť by sa predala aj bez AI"
                        :icon-bg="spolu.bilancia >= 0 ? 'bg-green-50 dark:bg-green-900/30' : 'bg-red-50 dark:bg-red-900/30'"
                        :icon-color="spolu.bilancia >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'" />
                    <StatsCard label="Zisk na 1 € nákladov" :value="spolu.zisk_na_euro !== null ? eur(spolu.zisk_na_euro) : '–'"
                        :sublabel="spolu.zisk_na_euro === null ? 'Bez nákladov za obdobie' : (spolu.zisk_na_euro >= 1 ? 'AI sa oplatí' : 'AI zatiaľ stojí viac, než zarobí')"
                        icon-bg="bg-indigo-50 dark:bg-indigo-900/30" icon-color="text-indigo-600 dark:text-indigo-400" />
                </div>

                <!-- Po funkciách -->
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                    <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                        <h3 class="font-semibold text-gray-900 dark:text-white">Po funkciách</h3>
                        <p class="text-xs text-gray-400 mt-0.5">
                            Objednávka sa pripíše funkcii, ak zákazník na produkt klikol z nej (chat, AI výsledky, sprievodca) a objednal ho do 7 dní.
                            Ráta sa k obdobiu, keď sa pýtal alebo hľadal. Údržba a fixné náklady patria všetkým funkciám spolu.
                        </p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full">
                            <thead class="bg-gray-50 dark:bg-gray-700/50">
                                <tr>
                                    <th class="px-5 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400">Funkcia</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Náklady</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Objednávok</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Tržba</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Zisk</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Bilancia</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-sm tabular-nums">
                                <tr v-for="row in funkcie" :key="row.key">
                                    <td class="px-5 py-3 font-medium text-gray-900 dark:text-white">{{ row.label }}</td>
                                    <td class="px-5 py-3 text-right text-gray-900 dark:text-white">
                                        {{ eur(row.naklady) }}
                                        <span class="block text-xs text-gray-400">{{ usd(row.naklady_usd) }}</span>
                                    </td>
                                    <td class="px-5 py-3 text-right text-gray-900 dark:text-white">{{ row.objednavok }}</td>
                                    <td class="px-5 py-3 text-right text-gray-900 dark:text-white">{{ eur(row.trzba) }}</td>
                                    <td class="px-5 py-3 text-right text-gray-900 dark:text-white">{{ eur(row.zisk) }}</td>
                                    <td :class="['px-5 py-3 text-right font-medium', row.bilancia >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400']">{{ eur(row.bilancia) }}</td>
                                </tr>
                                <tr v-for="row in udrzba" :key="row.job" class="text-gray-500 dark:text-gray-400">
                                    <td class="px-5 py-2">Údržba: {{ row.label }}</td>
                                    <td class="px-5 py-2 text-right">
                                        {{ eur(row.naklady) }}
                                        <span class="block text-xs text-gray-400">{{ usd(row.naklady_usd) }}</span>
                                    </td>
                                    <td colspan="4"></td>
                                </tr>
                                <tr v-for="row in fixne" :key="row.polozka" class="text-gray-500 dark:text-gray-400">
                                    <td class="px-5 py-2">Fixné: {{ row.polozka }}</td>
                                    <td class="px-5 py-2 text-right">{{ eur(row.naklady) }}</td>
                                    <td colspan="4"></td>
                                </tr>
                                <tr class="bg-gray-50 dark:bg-gray-700/50 font-semibold text-gray-900 dark:text-white">
                                    <td class="px-5 py-3">Spolu</td>
                                    <td class="px-5 py-3 text-right">{{ eur(spolu.naklady) }}</td>
                                    <td class="px-5 py-3 text-right">{{ objednavokSpolu }}</td>
                                    <td class="px-5 py-3 text-right">{{ eur(spolu.trzba) }}</td>
                                    <td class="px-5 py-3 text-right">{{ eur(spolu.zisk) }}</td>
                                    <td :class="['px-5 py-3 text-right', spolu.bilancia >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400']">{{ eur(spolu.bilancia) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="px-5 py-3 text-xs text-gray-400 border-t border-gray-100 dark:border-gray-700">
                        Sprievodca volá len vyhľadávanie (embedding ~0,0000001 $ za krok), preto má náklady prakticky nulové.
                    </p>
                </div>

                <!-- Skutočný prínos -->
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
                    <h3 class="font-semibold text-gray-900 dark:text-white">Skutočný prínos (kontrolná skupina)</h3>
                    <p class="text-xs text-gray-400 mt-0.5 mb-3">
                        Zisk v tabuľke je horná hranica. Koľko AI pridá naozaj, ukáže porovnanie s návštevníkmi, ktorí AI nevideli.
                    </p>
                    <div v-if="!holdout" class="text-sm text-gray-500 dark:text-gray-400">
                        Záchrana vyhľadávania: kontrolná skupina zatiaľ nebežala (e-shop <code>TITI_AI_HOLDOUT</code>).
                        Chat: má zmysel až po spustení pre všetkých zákazníkov, dovtedy ho používajú len testeri.
                    </div>
                    <div v-else class="grid sm:grid-cols-3 gap-4 text-sm">
                        <div>
                            <p class="text-xs text-gray-500 dark:text-gray-400">S AI: zisk na návštevníka</p>
                            <p class="text-lg font-semibold text-gray-900 dark:text-white tabular-nums">{{ eur(holdout.ai.zisk_na_navstevnika) }}</p>
                            <p class="text-xs text-gray-400">{{ holdout.ai.navstevnikov }} návštevníkov · konverzia {{ holdout.ai.konverzia ?? '–' }} %</p>
                        </div>
                        <div>
                            <p class="text-xs text-gray-500 dark:text-gray-400">Bez AI: zisk na návštevníka</p>
                            <p class="text-lg font-semibold text-gray-900 dark:text-white tabular-nums">{{ eur(holdout.bez_ai.zisk_na_navstevnika) }}</p>
                            <p class="text-xs text-gray-400">{{ holdout.bez_ai.navstevnikov }} návštevníkov · konverzia {{ holdout.bez_ai.konverzia ?? '–' }} %</p>
                        </div>
                        <div>
                            <p class="text-xs text-gray-500 dark:text-gray-400">Záchrana pridala navyše</p>
                            <p :class="['text-lg font-semibold tabular-nums', (holdout.navyse ?? 0) >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400']">
                                {{ holdout.navyse !== null ? eur(holdout.navyse) : '–' }}
                            </p>
                            <p class="text-xs text-gray-400">oproti nákladom záchrany {{ eur(zachranaNaklady) }}</p>
                        </div>
                    </div>
                </div>

                <!-- Po mesiacoch -->
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                    <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                        <h3 class="font-semibold text-gray-900 dark:text-white">Po mesiacoch a zladenie s faktúrou OpenAI</h3>
                        <p class="text-xs text-gray-400 mt-0.5">
                            Zapísané = súčet cien všetkých zapísaných volaní. Rozdiel oproti faktúre znamená zmenu cenníka OpenAI
                            alebo volania, ktoré sa nezapisujú (napr. ručné skripty) – vtedy treba upraviť cenník v agentovi.
                        </p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full">
                            <thead class="bg-gray-50 dark:bg-gray-700/50">
                                <tr>
                                    <th class="px-5 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400">Mesiac</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Náklady spolu</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">z toho fixné</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">OpenAI zapísané</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">OpenAI faktúra</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Rozdiel</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Zisk</th>
                                    <th class="px-5 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Bilancia</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700 text-sm tabular-nums text-gray-900 dark:text-white">
                                <tr v-for="m in mesiace" :key="m.mesiac">
                                    <td class="px-5 py-2 font-medium">{{ m.mesiac }}</td>
                                    <td class="px-5 py-2 text-right">{{ eur(m.naklady) }}</td>
                                    <td class="px-5 py-2 text-right text-gray-500 dark:text-gray-400">{{ eur(m.fixne) }}</td>
                                    <td class="px-5 py-2 text-right">{{ usd(m.openai_zapisane_usd) }}</td>
                                    <td class="px-5 py-2 text-right">{{ m.openai_faktura_usd !== null ? usd(m.openai_faktura_usd) : '–' }}</td>
                                    <td :class="['px-5 py-2 text-right', diffClass(m)]">{{ m.rozdiel_usd !== null ? usd(m.rozdiel_usd) : '–' }}</td>
                                    <td class="px-5 py-2 text-right">{{ eur(m.zisk) }}</td>
                                    <td :class="['px-5 py-2 text-right font-medium', m.bilancia >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400']">{{ eur(m.bilancia) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Správa nákladov -->
                <div v-if="pripravene.naklady" class="grid lg:grid-cols-2 gap-6">
                    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
                        <h3 class="font-semibold text-gray-900 dark:text-white">Fixné mesačné náklady</h3>
                        <p class="text-xs text-gray-400 mt-0.5 mb-4">Pinecone, Redis, server agenta… Platí od mesiaca, prázdne „do“ = stále. Pri zmene ceny starú ukonči a pridaj novú.</p>
                        <form @submit.prevent="saveFixed" class="grid grid-cols-2 sm:grid-cols-6 gap-2 items-end">
                            <div class="col-span-2">
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Služba</label>
                                <input v-model="fixedForm.polozka" type="text" maxlength="60" placeholder="Pinecone"
                                    class="w-full text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                            </div>
                            <div>
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Suma / mesiac</label>
                                <input v-model="fixedForm.suma" type="number" min="0" step="0.01"
                                    class="w-full text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                            </div>
                            <div>
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Mena</label>
                                <select v-model="fixedForm.mena" class="w-full text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                                    <option>EUR</option>
                                    <option>USD</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Od</label>
                                <input v-model="fixedForm.od" type="month"
                                    class="w-full text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                            </div>
                            <div>
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Do</label>
                                <input v-model="fixedForm.do" type="month"
                                    class="w-full text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                            </div>
                            <div class="col-span-2 sm:col-span-6 flex items-center gap-3">
                                <button type="submit" :disabled="fixedForm.processing"
                                    class="px-4 py-2 text-sm rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">Pridať</button>
                                <span v-for="(msg, field) in fixedForm.errors" :key="field" class="text-xs text-red-600 dark:text-red-400">{{ msg }}</span>
                            </div>
                        </form>
                        <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700 text-sm">
                            <li v-for="cost in fixneZoznam" :key="cost.id" class="py-2 flex items-center justify-between gap-3">
                                <span class="text-gray-900 dark:text-white">{{ cost.polozka }}</span>
                                <span class="text-gray-500 dark:text-gray-400 tabular-nums">
                                    {{ Number(cost.suma).toLocaleString('sk-SK', { minimumFractionDigits: 2 }) }} {{ cost.mena }} / mes. · {{ cost.od }} – {{ cost.do || 'stále' }}
                                </span>
                                <button @click="removeFixed(cost)" class="text-xs text-red-600 dark:text-red-400 hover:underline">Zmazať</button>
                            </li>
                            <li v-if="!fixneZoznam.length" class="py-2 text-gray-400">Zatiaľ žiadne fixné náklady.</li>
                        </ul>
                    </div>

                    <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
                        <h3 class="font-semibold text-gray-900 dark:text-white">Faktúra OpenAI</h3>
                        <p class="text-xs text-gray-400 mt-0.5 mb-4">
                            Raz mesačne zadaj sumu z platform.openai.com → Usage (alebo z faktúry) v USD. Tabuľka po mesiacoch ukáže rozdiel oproti zapísaným nákladom.
                        </p>
                        <form @submit.prevent="saveInvoice" class="flex flex-wrap gap-2 items-end">
                            <div>
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Mesiac</label>
                                <input v-model="invoiceForm.mesiac" type="month"
                                    class="text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                            </div>
                            <div>
                                <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Suma (USD)</label>
                                <input v-model="invoiceForm.suma_usd" type="number" min="0" step="0.01"
                                    class="w-32 text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                            </div>
                            <button type="submit" :disabled="invoiceForm.processing"
                                class="px-4 py-2 text-sm rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">Uložiť</button>
                        </form>
                        <p v-for="(msg, field) in invoiceForm.errors" :key="field" class="mt-2 text-xs text-red-600 dark:text-red-400">{{ msg }}</p>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<script setup>
import { computed, reactive } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import StatsCard from '@/Components/StatsCard.vue'

const props = defineProps({
    obdobie: Object,
    usdEur: Number,
    pripravene: Object,
    funkcie: Array,
    udrzba: Array,
    fixne: Array,
    spolu: Object,
    holdout: Object, // null, kým kontrolná skupina nebežala
    mesiace: Array,
    fixneZoznam: Array,
})

// --- Obdobie ---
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
    from.setDate(from.getDate() - (days - 1))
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
    router.get(route('ai-naklady'), { ...period }, { preserveState: false, replace: true })
}

// --- Formátovanie ---
function eur(v) {
    return Number(v || 0).toLocaleString('sk-SK', { style: 'currency', currency: 'EUR' })
}

function usd(v) {
    return Number(v || 0).toLocaleString('sk-SK', { style: 'currency', currency: 'USD', maximumFractionDigits: 4 })
}

/** Rozdiel nad 10 % zapísaných nákladov treba vysvetliť. */
function diffClass(m) {
    if (m.rozdiel_usd === null) return 'text-gray-400'
    return Math.abs(m.rozdiel_usd) > Math.max(0.5, m.openai_zapisane_usd * 0.1)
        ? 'text-amber-600 dark:text-amber-400 font-medium'
        : 'text-gray-500 dark:text-gray-400'
}

const fixneSpolu = computed(() => props.fixne.reduce((sum, row) => sum + row.naklady, 0))
const openaiEur = computed(() => props.spolu.naklady - fixneSpolu.value)
const objednavokSpolu = computed(() => props.funkcie.reduce((sum, row) => sum + row.objednavok, 0))
const zachranaNaklady = computed(() => props.funkcie.find(row => row.key === 'zachrana')?.naklady ?? 0)

// --- Správa nákladov ---
const thisMonth = new Date().toISOString().slice(0, 7)
const fixedForm = useForm({ polozka: '', suma: '', mena: 'USD', od: thisMonth, do: '' })
const invoiceForm = useForm({ mesiac: thisMonth, suma_usd: '' })

function saveFixed() {
    fixedForm.post(route('ai-naklady.fixne.store'), {
        preserveScroll: true,
        onSuccess: () => fixedForm.reset('polozka', 'suma', 'do'),
    })
}

function removeFixed(cost) {
    router.delete(route('ai-naklady.fixne.destroy', cost.id), { preserveScroll: true })
}

function saveInvoice() {
    invoiceForm.post(route('ai-naklady.faktura.store'), {
        preserveScroll: true,
        onSuccess: () => invoiceForm.reset('suma_usd'),
    })
}
</script>
