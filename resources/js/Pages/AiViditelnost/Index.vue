<template>
    <Head title="AI viditeľnosť" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">AI viditeľnosť – či nás ChatGPT, Gemini a ďalšie odporúčajú</h2>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    Raz týždenne sa ich pýtame to, čo zákazníci. Názov Titi v stálych otázkach nie je, aby sme videli, či nás AI odporučí sama.
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 space-y-6">

                <div v-if="merania.length" class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4">
                    <label for="datum" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Meranie</label>
                    <select id="datum" :value="datum" @change="selectDate($event.target.value)"
                        class="text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                        <option v-for="d in merania" :key="d" :value="d">{{ date(d) }}</option>
                    </select>
                </div>

                <div v-if="notice" class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-4 text-sm text-amber-800 dark:text-amber-300">
                    {{ notice }}
                </div>

                <template v-if="vysledky">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <StatsCard label="Odpovede, kde nás AI spomenula" :value="percent(s.podiel)"
                            :sublabel="sublabel(`${s.zmienok} z ${s.odpovedi}`, 'podiel', percent)" />
                        <StatsCard label="Otázky, kde nás spomenul aspoň jeden nástroj" :value="`${s.otazok_titi} z ${s.otazok}`"
                            :sublabel="sublabel(null, 'otazok_titi')" />
                        <StatsCard label="Priemerné poradie" :value="decimal(s.poradie)"
                            :sublabel="sublabel('1 = prví spomedzi obchodov', 'poradie', decimal)" />
                        <StatsCard label="AI čerpala z nášho webu" :value="s.citovane"
                            :sublabel="sublabel(`z ${s.odpovedi} odpovedí`, 'citovane')" />
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Čísla sú zo stálych otázok, variabilné sa do nich nerátajú. AI odpovedá zakaždým trochu inak a ChatGPT si k otázke vyberie niektoré slovenské mesto. Jedno meranie nič nedokazuje, dôležitý je vývoj po týždňoch.
                        <template v-if="s.nezobrazene || s.chyb">
                            Do podielu sa neráta {{ s.nezobrazene }}× nezobrazená AI odpoveď v Googli a {{ s.chyb }}× chyba nástroja.
                        </template>
                    </p>

                    <Panel title="Po týždňoch" note="Posledných 12 meraní, len stále otázky. Cena je za celé meranie, návštevy a tržba z AI (bez DPH) sú za 7 dní pred meraním.">
                        <DataTable :columns="weekColumns" :rows="tyzdne" row-key="datum" :highlight="datum" />
                    </Panel>

                    <Panel title="Stále otázky" note="Zelené číslo je poradie Titi. Kde nás AI nespomenula, je vypísané, ktorý sledovaný obchod odporučila. Klikni na otázku a uvidíš celé odpovede.">
                        <QuestionTable :rows="vysledky.otazky" :nastroje="nastroje" @open="open" />
                    </Panel>

                    <Panel title="Variabilné otázky" note="Čo sme chceli zistiť navyše. Do hlavných čísel ani do vývoja sa nerátajú."
                        :empty="!vysledky.ostatne.length && 'V tomto meraní žiadne neboli.'">
                        <QuestionTable :rows="vysledky.ostatne" :nastroje="nastroje" ostatne @open="open" />
                    </Panel>
                </template>

                <VariableQuestions v-bind="otazky" :cena-otazky="vysledky?.cena_otazky" />

                <template v-if="vysledky">
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <Panel title="My a konkurencia" note="Koľkokrát AI spomenula sledované obchody a aký je to podiel zo všetkých zmienok.">
                            <DataTable :columns="brandColumns" :rows="vysledky.znacky" highlight="Titi Papiernictvo" />
                        </Panel>
                        <Panel title="Podľa skupiny otázok">
                            <DataTable :columns="groupColumns" :rows="vysledky.skupiny" />
                        </Panel>
                    </div>

                    <Panel title="Podľa nástroja" note="Nezobrazená odpoveď: Google AI Overviews sa neukáže pri každej otázke.">
                        <DataTable :columns="engineColumns" :rows="vysledky.nastroje" />
                    </Panel>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <Panel title="Odkiaľ AI čerpá" note="Weby, ktoré AI uviedla ako zdroj, a v koľkých odpovediach. Najviac 25."
                            :empty="!vysledky.zdroje.length && 'Žiadna odpoveď neuviedla zdroj.'">
                            <DataTable :columns="sourceColumns" :rows="vysledky.zdroje">
                                <template #key="{ row }">
                                    {{ row.key }}<span v-if="row.nas" class="ml-2 text-xs font-medium text-green-700 dark:text-green-400">náš web</span>
                                </template>
                            </DataTable>
                        </Panel>
                        <Panel title="Naše stránky medzi zdrojmi" note="Tieto stránky AI naozaj použila v odpovedi."
                            :empty="!vysledky.stranky.length && 'Z nášho webu AI v tomto meraní nečerpala.'">
                            <DataTable :columns="pageColumns" :rows="vysledky.stranky" row-key="path">
                                <template #path="{ row }">
                                    <a :href="`https://titi.shopweb.sk${encodeURI(row.path)}`" target="_blank" rel="noopener" class="break-all hover:underline">{{ row.path }}</a>
                                </template>
                            </DataTable>
                        </Panel>
                    </div>
                </template>
            </div>
        </div>

        <Modal :show="opened !== null" @close="opened = null">
            <div v-if="opened" class="p-6 space-y-5">
                <div class="flex items-start justify-between gap-4">
                    <h3 class="font-semibold text-gray-900 dark:text-white">{{ opened.otazka }}</h3>
                    <button type="button" @click="opened = null" class="shrink-0 text-sm text-gray-500 dark:text-gray-400 hover:underline">Zavrieť</button>
                </div>
                <p v-if="failed" class="text-sm text-red-600 dark:text-red-400">Odpovede sa nepodarilo načítať, skús to znova.</p>
                <p v-else-if="!answers" class="text-sm text-gray-500 dark:text-gray-400">Načítavam odpovede…</p>
                <section v-for="a in answers" :key="a.nastroj" class="border-t border-gray-200 dark:border-gray-700 pt-4 space-y-2">
                    <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ a.nastroj }}</h4>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        {{ a.znacky.length ? `Spomenuté: ${a.znacky.join(', ')}` : 'Nespomenul žiadny sledovaný obchod' }}
                    </p>
                    <p v-if="a.text" class="text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap break-words">{{ a.text }}</p>
                    <p v-else class="text-sm text-gray-500 dark:text-gray-400">{{ missing(a) }}</p>
                    <ul v-if="a.zdroje.length" class="text-xs space-y-0.5">
                        <li v-for="z in a.zdroje" :key="z.url">
                            <a :href="z.url" target="_blank" rel="noopener noreferrer" class="hover:underline"
                                :class="z.nas ? 'font-medium text-green-700 dark:text-green-400' : 'text-gray-500 dark:text-gray-400'">{{ z.domena }}</a>
                        </li>
                    </ul>
                </section>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import DataTable from '@/Components/DataTable.vue'
import Modal from '@/Components/Modal.vue'
import Panel from '@/Components/Panel.vue'
import StatsCard from '@/Components/StatsCard.vue'
import QuestionTable from './QuestionTable.vue'
import VariableQuestions from './VariableQuestions.vue'

const props = defineProps({
    ready: Boolean, // tabuľka titi_ai_answer existuje
    configured: Boolean, // prístup k DataForSEO je v .env
    nastroje: Object, // kľúč => názov
    merania: Array, // dni od najnovšieho
    datum: String,
    vysledky: Object, // null, kým nie je žiadne meranie
    tyzdne: Array,
    otazky: Object, // čo sa bude merať nabudúce, pozri VariableQuestions.vue
})

const s = computed(() => props.vysledky?.suhrn)

const notice = computed(() => {
    if (!props.ready) return 'V databáze ešte nie je tabuľka na odpovede – treba spustiť SQL ai-viditelnost-1-tabulka.sql.'
    if (!props.configured) return 'V .env analytiky chýba DATAFORSEO_LOGIN alebo DATAFORSEO_PASSWORD, nové meranie sa nespustí.'
    if (!props.merania.length) return 'Zatiaľ neprebehlo žiadne meranie. Spúšťa sa samo v pondelok nad ránom.'
    if (s.value.caka) return `Meranie ešte beží, čaká sa na ${s.value.caka} odpovedí. Čísla sa budú meniť.`
    return null
})

function selectDate(value) {
    router.get(route('ai-viditelnost'), { datum: value }, { preserveScroll: true, replace: true })
}

// --- Celé odpovede ---
const opened = ref(null)
const answers = ref(null)
const failed = ref(false)

async function open(row) {
    opened.value = row
    answers.value = null
    failed.value = false
    try {
        const { data } = await axios.get(route('ai-viditelnost.odpovede', { datum: props.datum, otazka: row.cislo }))
        if (opened.value === row) answers.value = data
    } catch {
        if (opened.value === row) failed.value = true
    }
}

function missing(answer) {
    if (answer.stav === 'waiting') return 'Na odpoveď sa ešte čaká.'
    return answer.chyba ? `Chyba: ${answer.chyba}` : 'AI odpoveď sa nezobrazila.'
}

// --- Formátovanie ---
const number = v => (v === null || v === undefined ? '–' : Number(v).toLocaleString('sk-SK'))
const decimal = v => (v === null ? '–' : Number(v).toLocaleString('sk-SK', { minimumFractionDigits: 1 }))
const eur = v => (v === null ? '–' : Number(v).toLocaleString('sk-SK', { style: 'currency', currency: 'EUR' }))
const usd = v => `${Number(v).toLocaleString('sk-SK', { minimumFractionDigits: 2 })} $`
const percent = v => (v === null || v === undefined ? '–' : `${Number(v).toLocaleString('sk-SK')} %`)
const date = v => new Date(`${v}T00:00`).toLocaleDateString('sk-SK', { dateStyle: 'medium' })
const rival = v => (v ? `${v.nazov} (${v.zmienok}×)` : '–')

/** Keď sa stále otázky od minula zmenili, porovnávajú sa len tie, ktoré boli v oboch meraniach. */
function sublabel(text, key, format = number) {
    const { predtym, rovnake } = props.vysledky
    const before = predtym && `predtým ${format(predtym[key])}`
    return [text, rovnake ? `na ${rovnake.otazok} rovnakých otázkach ${format(rovnake[key])}, ${before}` : before].filter(Boolean).join(' · ')
}

// --- Stĺpce ---
const weekColumns = [
    { key: 'datum', label: 'Meranie', text: true, nowrap: true, format: date },
    { key: 'podiel', label: 'Spomenula nás', format: percent },
    { key: 'zmienok', label: 'Odpovedí s Titi', format: (v, row) => `${v} z ${row.odpovedi}` },
    { key: 'otazok_titi', label: 'Otázok s Titi', format: (v, row) => `${v} z ${row.otazok}` },
    { key: 'poradie', label: 'Poradie', format: decimal },
    { key: 'citovane', label: 'Z nášho webu', format: number },
    { key: 'konkurent', label: 'Najsilnejší konkurent', format: rival },
    { key: 'ai_navstev', label: 'Návštev z AI', format: number },
    { key: 'ai_objednavok', label: 'Objednávok z AI', format: number },
    { key: 'ai_trzba', label: 'Tržba z AI', format: eur },
    { key: 'cena', label: 'Cena merania', format: usd },
]

const brandColumns = [
    { key: 'key', label: 'Obchod', text: true },
    { key: 'zmienok', label: 'Zmienok', format: number },
    { key: 'podiel', label: 'Podiel', format: percent },
    { key: 'podiel_predtym', label: 'Predtým', format: percent },
    { key: 'poradie', label: 'Poradie', format: decimal },
]

const groupColumns = [
    { key: 'key', label: 'Skupina', text: true },
    { key: 'podiel', label: 'Spomenula nás', format: percent },
    { key: 'zmienok', label: 'Odpovedí s Titi', format: (v, row) => `${v} z ${row.odpovedi}` },
    { key: 'konkurent', label: 'Najsilnejší konkurent', format: rival },
]

const engineColumns = [
    { key: 'label', label: 'Nástroj', text: true, nowrap: true },
    { key: 'podiel', label: 'Spomenula nás', format: percent },
    { key: 'zmienok', label: 'Odpovedí s Titi', format: (v, row) => `${v} z ${row.odpovedi}` },
    { key: 'poradie', label: 'Poradie', format: decimal },
    { key: 'citovane', label: 'Z nášho webu', format: number },
    { key: 'konkurent', label: 'Najsilnejší konkurent', format: rival },
    { key: 'nezobrazene', label: 'Nezobrazených', format: number },
    { key: 'chyb', label: 'Chýb', format: number },
]

const sourceColumns = [
    { key: 'key', label: 'Web', text: true },
    { key: 'odpovedi', label: 'Odpovedí', format: number },
]

const pageColumns = [
    { key: 'path', label: 'Stránka', text: true },
    { key: 'nastroje', label: 'Kto', text: true, format: v => v.join(', ') },
    { key: 'odpovedi', label: 'Odpovedí', format: number },
]
</script>
