<template>
    <Head title="AI predaj" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">AI predaj – koľko nám prinášajú ChatGPT, Gemini a ďalšie</h2>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    Zaplatené objednávky z webu (bez appky a interných účtov). Tržba a zisk sú bez DPH.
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
                        <label for="date_from" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Od</label>
                        <input id="date_from" type="date" v-model="period.date_from" @change="applyPeriod"
                            class="text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                    </div>
                    <div>
                        <label for="date_to" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Do</label>
                        <input id="date_to" type="date" v-model="period.date_to" @change="applyPeriod"
                            class="text-sm rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white" />
                    </div>
                </div>

                <div v-if="notice" class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-4 text-sm text-amber-800 dark:text-amber-300">
                    {{ notice }}
                </div>

                <template v-if="predaj">
                    <!-- Karty -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <StatsCard label="Podiel AI na tržbách webu" :value="percent(s.podiel_trzieb)"
                            :sublabel="`${eur(s.ai_trzba)} z ${eur(s.trzba)}`" />
                        <StatsCard label="Objednávky z AI" :value="s.ai_objednavok"
                            :sublabel="`Zisk ${eur(s.ai_zisk)}${s.priemer_ai !== null ? ` · priemer ${eur(s.priemer_ai)}` : ''}`" />
                        <StatsCard label="AI pomohla" :value="s.pomohla_objednavok"
                            :sublabel="`${eur(s.pomohla_trzba)} – z AI prišli skôr, kúpili cez iný zdroj`" />
                        <StatsCard label="Návštevy z AI" :value="s.ai_navstev"
                            :sublabel="`${percent(s.podiel_navstev)} návštev · kúpi ${percent(s.konverzia_ai)}, ostatní ${percent(s.konverzia_ostatne)}`" />
                    </div>
                    <p v-if="s.ai_navstev < 100" class="text-xs text-amber-600 dark:text-amber-400">
                        Zatiaľ len {{ s.ai_navstev }} návštev z AI. Percentá môžu pri takom počte veľmi skákať, porovnávaj ich až od približne 100 návštev.
                    </p>

                    <Panel title="Odkiaľ prichádzajú zákazníci"
                        note="Objednávka patrí poslednému zdroju za 7 dní, ktorý nebol „priamo“. AI Overviews v Googli sa od bežného vyhľadávania nedajú odlíšiť, sú v riadku Vyhľadávače."
                        :empty="!predaj.kanaly.length && 'V tomto období nie sú žiadne návštevy ani objednávky.'">
                        <DataTable :columns="sourceColumns('Zdroj')" :rows="predaj.kanaly" highlight="ai" />
                    </Panel>

                    <Panel title="Ktorá AI predáva" note="To isté, len návštevy z AI rozdelené podľa nástroja."
                        :empty="!predaj.nastroje.length && 'Z AI zatiaľ nikto neprišiel.'">
                        <DataTable :columns="sourceColumns('Nástroj')" :rows="predaj.nastroje" />
                    </Panel>

                    <Panel title="Kto prišiel z AI a kade po webe išiel"
                        note="Najnovšie hore, najviac 100. Pri stránke je, ako dlho na nej človek bol; pri poslednej sa to nedá zistiť."
                        :empty="!cesty.navstevy.length && 'Z AI zatiaľ nikto neprišiel.'">
                        <DataTable :columns="journeyColumns" :rows="cesty.navstevy">
                            <template #cas="{ row }">
                                {{ dateTime(row.cas) }}
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ row.nastroj }} · {{ DEVICES[row.zariadenie] ?? row.zariadenie }}</span>
                            </template>
                            <template #kroky="{ row }">
                                <ol class="flex flex-wrap gap-x-2 gap-y-1">
                                    <li v-for="(step, i) in row.kroky" :key="i" class="flex gap-x-2">
                                        <span v-if="i" aria-hidden="true" class="text-gray-400 dark:text-gray-500">→</span>
                                        <span>
                                            <template v-if="step.typ === 'kosik'">do košíka: <span class="font-medium">{{ step.nazov }}</span></template>
                                            <template v-else-if="step.typ === 'hladanie'">hľadanie <span class="font-medium">„{{ step.nazov }}“</span></template>
                                            <PagePath v-else :path="step.path" :label="step.nazov" />
                                            <span v-if="step.chyba" class="ml-1 text-xs font-medium text-red-600 dark:text-red-400">stránka neexistuje</span>
                                            <span v-if="step.sekund !== null" class="ml-1 text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap">({{ duration(step.sekund) }})</span>
                                        </span>
                                    </li>
                                </ol>
                            </template>
                            <template #vysledok="{ row }">
                                <Link v-if="row.objednavka" :href="route('objednavky.show', row.objednavka)" class="text-indigo-600 dark:text-indigo-400 hover:underline">{{ RESULTS[row.vysledok] }}</Link>
                                <template v-else>{{ RESULTS[row.vysledok] }}</template>
                            </template>
                        </DataTable>
                    </Panel>

                    <Panel title="Objednávky, pri ktorých bola AI" note="Najnovšie hore, najviac 100. Vstup je stránka, na ktorú AI zákazníka poslala."
                        :empty="!predaj.objednavky.length && 'V tomto období žiadna objednávka z AI.'">
                        <DataTable :columns="orderColumns" :rows="predaj.objednavky" row-key="order_id">
                            <template #order_id="{ row }">
                                <Link :href="route('objednavky.show', row.order_id)" class="text-indigo-600 dark:text-indigo-400 hover:underline">{{ row.order_id }}</Link>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ dateTime(row.datum) }}</span>
                            </template>
                            <template #nastroj="{ row }">
                                {{ row.nastroj }}
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ row.priamo ? 'kúpil po príchode z AI' : `AI pomohla, kúpil cez: ${row.zdroj}` }}</span>
                            </template>
                            <template #vstup="{ row }"><PagePath :path="row.vstup" /></template>
                            <template #produkty="{ row }">
                                <span :title="row.produkty.join('\n')">{{ row.produkty.slice(0, 2).join(', ') }}<template v-if="row.produkty.length > 2"> a ďalšie {{ row.produkty.length - 2 }}</template></span>
                            </template>
                        </DataTable>
                    </Panel>

                    <Panel title="Po mesiacoch" note="Najviac 6 mesiacov ku koncu obdobia, od začiatku merania." :empty="!mesiace.length && 'Zatiaľ bez údajov.'">
                        <DataTable :columns="monthColumns" :rows="mesiace" row-key="mesiac" />
                    </Panel>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <Panel title="Kam AI ľudí posiela" note="Prvá stránka návštevy z AI." :empty="!predaj.vstupne.length && 'Z AI zatiaľ nikto neprišiel.'">
                            <DataTable :columns="landingColumns" :rows="predaj.vstupne" row-key="path">
                                <template #path="{ row }">
                                    <PagePath :path="row.path" />
                                    <span v-if="row.chyba" class="block text-xs font-medium text-red-600 dark:text-red-400">Stránka neexistuje</span>
                                </template>
                            </DataTable>
                        </Panel>
                        <Panel title="Produkty pre ľudí z AI" note="Koľkí si ich pozreli, dali do košíka a koľko kusov sa predalo."
                            :empty="!predaj.produkty.length && 'Žiadny produkt zatiaľ nikto z AI neotvoril.'">
                            <DataTable :columns="productColumns" :rows="predaj.produkty" row-key="product_id">
                                <template #nazov="{ row }">
                                    <Link :href="route('produkty.show', row.product_id)" class="text-indigo-600 dark:text-indigo-400 hover:underline">{{ row.nazov }}</Link>
                                </template>
                            </DataTable>
                        </Panel>
                        <Panel title="Kategórie a stránky, ktoré si ľudia z AI pozreli" note="Bez produktov, tie sú vyššie."
                            :empty="!cesty.stranky.length && 'Zatiaľ žiadne.'">
                            <DataTable :columns="viewedColumns" :rows="cesty.stranky" row-key="path">
                                <template #nazov="{ row }"><PagePath :path="row.path" :label="row.nazov" /></template>
                            </DataTable>
                        </Panel>
                        <Panel title="Čo ľudia z AI na webe hľadali" :empty="!cesty.hladania.length && 'Zatiaľ nič.'">
                            <DataTable :columns="searchColumns" :rows="cesty.hladania" row-key="hladane" />
                        </Panel>
                    </div>
                </template>

                <!-- Roboty -->
                <Panel title="Čo AI z e-shopu číta"
                    note="Otázka = AI otvorila stránku, lebo sa jej niekto práve pýtal. Vyhľadávanie = podklad pre odpovede s odkazmi. Učenie = texty pre budúce modely."
                    :empty="!crawlery.roboty.length && 'V tomto období neprišiel žiadny AI robot.'">
                    <DataTable :columns="botColumns" :rows="crawlery.roboty" row-key="source" />
                </Panel>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <Panel title="Stránky otvorené kvôli otázke človeka" note="O tieto stránky sa ľudia v AI naozaj zaujímajú."
                        :empty="!crawlery.otazky.length && 'V tomto období žiadne.'">
                        <DataTable :columns="pageColumns" :rows="crawlery.otazky" row-key="path">
                            <template #path="{ row }"><PagePath :path="row.path" /></template>
                        </DataTable>
                    </Panel>
                    <Panel title="Kde AI dostala chybu" note="Roboty aj ľudia z AI na adresách, ktoré vrátili chybu."
                        :empty="crawlery.chyby === null ? 'Chyby sa zatiaľ nezapisujú (chýba stĺpec llm_visits.status).' : !crawlery.chyby.length && 'Žiadna chyba. Zapisujú sa až od nasadenia merania.'">
                        <DataTable :columns="pageColumns" :rows="crawlery.chyby" row-key="path">
                            <template #path="{ row }"><PagePath :path="row.path" /></template>
                        </DataTable>
                    </Panel>
                </div>

                <Panel title="Čo AI za obdobie nečítala">
                    <div class="px-5 py-4 text-sm text-gray-900 dark:text-white space-y-3">
                        <p>Produkty: AI roboty otvorili {{ number(pokrytie.produktov) }} rôznych produktov, v e-shope ich je teraz {{ number(pokrytie.produktov_v_eshope) }}.</p>
                        <p v-if="pokrytie.kategorii === null">Kategórie: sitemapu e-shopu sa nepodarilo načítať, skús stránku obnoviť.</p>
                        <p v-else-if="!pokrytie.neprecitanych">Kategórie: prečítali všetkých {{ pokrytie.kategorii }}.</p>
                        <template v-else>
                            <p>Kategórie: neprečítali {{ pokrytie.neprecitanych }} z {{ pokrytie.kategorii }}<template v-if="pokrytie.neprecitanych > pokrytie.neprecitane.length"> (prvých {{ pokrytie.neprecitane.length }})</template>:</p>
                            <ul class="space-y-1">
                                <li v-for="path in pokrytie.neprecitane" :key="path"><PagePath :path="path" /></li>
                            </ul>
                        </template>
                    </div>
                </Panel>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<script setup>
import { computed, h, reactive } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import StatsCard from '@/Components/StatsCard.vue'
import DataTable from '@/Components/DataTable.vue'
import Panel from '@/Components/Panel.vue'

const props = defineProps({
    ready: Boolean, // e-shop má tabuľky na meranie zdroja návštevy
    obdobie: Object,
    meranieOd: String, // prvá zmeraná návšteva
    predaj: Object, // null, kým sa nič nezmeralo
    cesty: Object, // null, kým sa nič nezmeralo
    mesiace: Array,
    crawlery: Object,
})

const s = computed(() => props.predaj?.suhrn)
const pokrytie = computed(() => props.crawlery.pokrytie)

const notice = computed(() => {
    if (!props.ready) {
        return 'E-shop ešte nezapisuje, odkiaľ zákazníci prichádzajú – treba spustiť SQL na produkcii a nasadiť e-shop. AI roboty nižšie sa merajú už teraz.'
    }
    if (!props.meranieOd) {
        return 'Tabuľky sú pripravené, ale e-shop zatiaľ nezapísal žiadnu návštevu.'
    }
    if (props.obdobie.date_from < props.meranieOd.slice(0, 10)) {
        return `Predaj sa meria od ${dateTime(props.meranieOd)}. Staršie objednávky v číslach nie sú.`
    }
    return null
})

// --- Obdobie ---
const period = reactive({ date_from: props.obdobie.date_from, date_to: props.obdobie.date_to })

const presets = [
    { label: '7 dní', days: 7 },
    { label: '30 dní', days: 30 },
    { label: '90 dní', days: 90 },
    { label: 'Rok', days: 365 },
]

function isoDate(d) {
    return d.toISOString().slice(0, 10)
}

function presetRange(days) {
    const from = new Date()
    from.setDate(from.getDate() - (days - 1))
    return [isoDate(from), isoDate(new Date())]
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
    router.get(route('ai-predaj'), { ...period }, { preserveState: false, replace: true })
}

// --- Formátovanie ---
const number = v => Number(v || 0).toLocaleString('sk-SK')
const eur = v => (v === null ? '–' : Number(v || 0).toLocaleString('sk-SK', { style: 'currency', currency: 'EUR' }))
const percent = v => (v === null || v === undefined ? '–' : `${Number(v).toLocaleString('sk-SK')} %`)
const withShare = (v, row) => (row.navstev ? `${number(v)} (${Math.round((v / row.navstev) * 100)} %)` : number(v))
// Časy z databázy e-shopu sú v UTC.
const dateTime = v => new Date(v.replace(' ', 'T') + 'Z').toLocaleString('sk-SK', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Bratislava' })
const duration = seconds => (seconds < 60 ? `${seconds} s` : `${Math.round(seconds / 60)} min`)

function delay(hours) {
    if (hours === null) return '–'
    if (hours < 1) return 'do hodiny'
    return hours < 48 ? `${hours} h` : `${Math.round(hours / 24)} dní`
}

const PagePath = ({ path, label }) => h('a', {
    href: `https://titi.shopweb.sk${encodeURI(path)}`,
    target: '_blank',
    rel: 'noopener',
    title: label ? path : undefined,
    class: label ? 'hover:underline' : 'break-all hover:underline',
}, label ?? path)
PagePath.props = ['path', 'label']

// --- Stĺpce ---
const sourceColumns = label => [
    { key: 'label', label, text: true, nowrap: true },
    { key: 'navstev', label: 'Návštev', format: number },
    { key: 'produkt', label: 'Otvorili produkt', format: withShare },
    { key: 'kosik', label: 'Do košíka', format: withShare },
    { key: 'pokladna', label: 'Pokladňa', format: withShare },
    { key: 'objednavok', label: 'Objednávok', format: number },
    { key: 'konverzia', label: 'Kúpi', format: percent },
    { key: 'trzba', label: 'Tržba', format: eur },
    { key: 'podiel', label: 'Podiel tržby', format: percent },
    { key: 'zisk', label: 'Zisk', format: eur },
    { key: 'priemer', label: 'Priem. objednávka', format: eur },
    { key: 'novi', label: 'Noví zákazníci', format: percent },
    { key: 'stran', label: 'Strán na návštevu', format: v => (v === null ? '–' : number(v)) },
    { key: 'mobil', label: 'Z mobilu', format: percent },
]

const DEVICES = { mobile: 'mobil', tablet: 'tablet', desktop: 'počítač' }
const RESULTS = {
    objednavka: 'Objednávka',
    nezaplatena: 'Nezaplatená objednávka',
    pokladna: 'Skončil v pokladni',
    kosik: 'Skončil s košíkom',
    nic: 'Nič nekúpil',
}

const journeyColumns = [
    { key: 'cas', label: 'Kedy a odkiaľ', text: true, nowrap: true },
    { key: 'kroky', label: 'Cesta po webe', text: true },
    { key: 'vysledok', label: 'Ako to skončilo', text: true, nowrap: true },
]

const viewedColumns = [
    { key: 'nazov', label: 'Stránka', text: true },
    { key: 'navstev', label: 'Návštev', format: number },
]

const searchColumns = [
    { key: 'hladane', label: 'Hľadané', text: true },
    { key: 'navstev', label: 'Návštev', format: number },
]

const orderColumns = [
    { key: 'order_id', label: 'Objednávka', text: true, nowrap: true },
    { key: 'nastroj', label: 'AI', text: true },
    { key: 'vstup', label: 'Vstup', text: true },
    { key: 'produkty', label: 'Kúpil', text: true },
    { key: 'novy', label: 'Zákazník', text: true, nowrap: true, format: v => (v ? 'nový' : 'vracia sa') },
    { key: 'hodin', label: 'Od AI po nákup', format: delay },
    { key: 'trzba', label: 'Tržba', format: eur },
    { key: 'zisk', label: 'Zisk', format: eur },
]

const monthColumns = [
    { key: 'mesiac', label: 'Mesiac', text: true },
    { key: 'ai_navstev', label: 'Návštev z AI', format: number },
    { key: 'navstev', label: 'Všetkých návštev', format: number },
    { key: 'ai_objednavok', label: 'Objednávok z AI', format: number },
    { key: 'ai_pomohla', label: 'AI pomohla', format: number },
    { key: 'objednavok', label: 'Všetkých objednávok', format: number },
    { key: 'ai_trzba', label: 'Tržba z AI', format: eur },
    { key: 'ai_zisk', label: 'Zisk z AI', format: eur },
    { key: 'podiel', label: 'Podiel na tržbách', format: percent },
]

const landingColumns = [
    { key: 'path', label: 'Stránka', text: true },
    { key: 'navstev', label: 'Návštev', format: number },
    { key: 'kosik', label: 'Do košíka', format: number },
    { key: 'objednavok', label: 'Objednávok', format: number },
    { key: 'trzba', label: 'Tržba', format: eur },
]

const productColumns = [
    { key: 'nazov', label: 'Produkt', text: true },
    { key: 'pozrelo', label: 'Pozreli', format: number },
    { key: 'kosik', label: 'Do košíka', format: number },
    { key: 'kusov', label: 'Predané ks', format: number },
    { key: 'trzba', label: 'Tržba', format: eur },
]

const PURPOSES = { otazka: 'Otázka človeka', vyhladavanie: 'Vyhľadávanie', ucenie: 'Učenie' }

const botColumns = [
    { key: 'label', label: 'Robot', text: true },
    { key: 'ucel', label: 'Prečo prišiel', text: true, format: v => PURPOSES[v] },
    { key: 'navstev', label: 'Návštev', format: number },
    { key: 'stranok', label: 'Rôznych stránok', format: number },
    { key: 'chyb', label: 'Chýb', format: v => (v === null ? '–' : number(v)) },
    { key: 'naposledy', label: 'Naposledy', format: dateTime },
]

const pageColumns = [
    { key: 'path', label: 'Stránka', text: true },
    { key: 'roboty', label: 'Kto', text: true, format: v => v.join(', ') },
    { key: 'navstev', label: 'Koľkokrát', format: number },
]
</script>
