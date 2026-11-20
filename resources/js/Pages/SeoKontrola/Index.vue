<template>
    <Head title="SEO kontrola" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <h2 class="text-xl font-semibold text-gray-800 dark:text-gray-200">SEO kontrola e-shopu</h2>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                    Body SEO/GEO auditu, ktoré sa dajú overiť strojovo, kontrolované na živom webe {{ eshop }}.
                    Z kategórií a produktov sa berie náhodná vzorka, aby kontrola e-shop nezaťažila.
                </p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 space-y-6">

                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-4 flex flex-wrap gap-4 items-center justify-between">
                    <div class="text-sm text-gray-600 dark:text-gray-300">
                        <template v-if="last">
                            Posledná kontrola <span class="font-semibold text-gray-900 dark:text-white">{{ dateTime(last.created_at) }}</span>
                            · {{ last.checked_urls }} adries · {{ (last.duration_ms / 1000).toFixed(0) }} s
                        </template>
                        <template v-else>Kontrola ešte nebežala.</template>
                    </div>
                    <button type="button" @click="run" :disabled="running"
                        class="px-4 py-2 text-sm font-medium rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-60 disabled:cursor-wait transition-colors">
                        {{ running ? 'Kontrolujem, potrvá to do minúty…' : 'Spustiť kontrolu' }}
                    </button>
                </div>

                <div v-if="!stored" class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-xl p-5 text-sm text-amber-800 dark:text-amber-300">
                    V databáze e-shopu chýba tabuľka <code>titi_seo_check</code>, preto sa drží len posledný výsledok a história sa neukladá.
                </div>

                <template v-if="last">
                    <div v-if="!last.reachable" class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-xl p-5 text-sm text-red-800 dark:text-red-300">
                        E-shop bol pri kontrole nedostupný, body sa nepodarilo overiť.
                    </div>

                    <template v-else>
                        <div class="grid grid-cols-2 lg:grid-cols-3 gap-4">
                            <StatsCard label="V poriadku" :value="last.total - last.failed"
                                :sublabel="`z ${last.total} bodov`"
                                icon-bg="bg-green-50 dark:bg-green-900/30" icon-color="text-green-600 dark:text-green-400" />
                            <StatsCard label="Na opravu" :value="last.failed"
                                :sublabel="last.failed ? 'Podrobnosti pri každom bode nižšie' : 'Nič nenájdené'"
                                icon-bg="bg-red-50 dark:bg-red-900/30" icon-color="text-red-600 dark:text-red-400" />
                            <StatsCard label="Zmena oproti minulej kontrole" :value="zmeny.length"
                                :sublabel="zmenySublabel"
                                icon-bg="bg-indigo-50 dark:bg-indigo-900/30" icon-color="text-indigo-600 dark:text-indigo-400" />
                        </div>

                        <div v-if="zmeny.length" class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
                            <h3 class="font-semibold text-gray-900 dark:text-white mb-3">Čo sa zmenilo od minulej kontroly</h3>
                            <ul class="flex flex-col gap-2">
                                <li v-for="z in zmeny" :key="z.label" class="flex items-center gap-3 text-sm text-gray-900 dark:text-white">
                                    <span :class="badge(z.ok)">{{ z.ok ? 'Opravené' : 'Pokazilo sa' }}</span>
                                    {{ z.label }}
                                </li>
                            </ul>
                        </div>

                        <div v-for="group in groups" :key="group.name"
                            class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                            <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                                <h3 class="font-semibold text-gray-900 dark:text-white">{{ group.name }}</h3>
                            </div>
                            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                                <li v-for="check in group.checks" :key="check.key" class="px-5 py-3.5">
                                    <div class="flex items-start gap-3">
                                        <span :class="badge(check.ok)" class="mt-0.5">{{ check.ok ? 'V poriadku' : 'Chyba' }}</span>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ check.label }}</p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ check.summary }}</p>
                                            <ul v-if="check.problems.length" class="mt-2 flex flex-col gap-1">
                                                <li v-for="problem in check.problems" :key="problem"
                                                    class="text-xs text-red-700 dark:text-red-300 break-words">{{ problem }}</li>
                                            </ul>
                                        </div>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </template>
                </template>

                <div v-if="historia.length > 1" class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                    <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                        <h3 class="font-semibold text-gray-900 dark:text-white">Posledné kontroly</h3>
                    </div>
                    <table class="min-w-full">
                        <thead class="bg-gray-50 dark:bg-gray-700/50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400">Kedy</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">V poriadku</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Na opravu</th>
                                <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400">Adries</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            <tr v-for="h in historia" :key="h.created_at">
                                <td class="px-4 py-2.5 text-sm text-gray-900 dark:text-white">{{ dateTime(h.created_at) }}</td>
                                <template v-if="h.reachable">
                                    <td class="px-4 py-2.5 text-sm text-right tabular-nums text-gray-900 dark:text-white">{{ h.total - h.failed }}</td>
                                    <td class="px-4 py-2.5 text-sm text-right tabular-nums font-semibold"
                                        :class="h.failed ? 'text-red-600 dark:text-red-400' : 'text-gray-400'">{{ h.failed }}</td>
                                </template>
                                <td v-else colspan="2" class="px-4 py-2.5 text-sm text-right text-gray-400">e-shop nedostupný</td>
                                <td class="px-4 py-2.5 text-sm text-right tabular-nums text-gray-500 dark:text-gray-400">{{ h.checked_urls }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>

<script setup>
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import StatsCard from '@/Components/StatsCard.vue'

const props = defineProps({
    stored: Boolean,
    eshop: String,
    last: Object,
    zmeny: Array,
    historia: Array,
})

const running = ref(false)

const groups = computed(() => {
    const byName = new Map()
    for (const check of props.last?.checks ?? []) {
        if (!byName.has(check.group)) byName.set(check.group, [])
        byName.get(check.group).push(check)
    }
    return [...byName].map(([name, checks]) => ({ name, checks }))
})

const zmenySublabel = computed(() => {
    if (props.historia.length < 2) return 'Prvá uložená kontrola'
    if (!props.zmeny.length) return 'Všetko rovnako ako minule'
    const pokazene = props.zmeny.filter((z) => !z.ok).length
    return `${props.zmeny.length - pokazene} opravené · ${pokazene} pokazené`
})

function run() {
    router.post(route('seo-kontrola.run'), {}, {
        preserveScroll: true,
        onStart: () => (running.value = true),
        onFinish: () => (running.value = false),
    })
}

function badge(ok) {
    return [
        'inline-flex shrink-0 items-center px-2 py-0.5 rounded-full text-xs font-medium',
        ok
            ? 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300'
            : 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-300',
    ]
}

function dateTime(value) {
    return new Date(value.replace(' ', 'T')).toLocaleString('sk-SK', {
        day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit',
    })
}
</script>
