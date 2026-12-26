<script setup>
import FitBadge from '@/Components/FitBadge.vue';
import SizeDoubt from '@/Components/SizeDoubt.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { formatEuro } from '@/utils/number';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    programs: { type: Array, required: true },
    clients: { type: Array, required: true },
    selected: { type: Object, required: true },
    size_doubt: { type: Object, default: null },
    can_fix: { type: Boolean, default: false },
    comparison: { type: Object, default: null },
});

const MAX = 4;
const picked = ref([...props.selected.programs]);
const client = ref(props.selected.client ?? '');

const go = () =>
    router.get(
        route('grant-programs.compare'),
        { bandi: picked.value, azienda: client.value || undefined },
        { preserveState: true, preserveScroll: true, replace: true },
    );
const add = (event) => {
    picked.value.push(Number(event.target.value));
    event.target.value = '';
    go();
};
const remove = (id) => {
    picked.value = picked.value.filter((value) => value !== id);
    go();
};
const nameOf = (id) => {
    const program = props.programs.find((item) => item.id === id);
    return program ? [program.name, program.edition].filter(Boolean).join(' · ') : '';
};

const money = (value) => (value === null ? 'Non indicato' : formatEuro(value));
const range = (min, max) =>
    min === null && max === null ? 'Non indicato' : min === null ? `fino a ${formatEuro(max)}` : max === null ? `da ${formatEuro(min)}` : `da ${formatEuro(min)} a ${formatEuro(max)}`;
const limit = (chapter) =>
    [chapter.max_share_percent !== null && `massimo ${chapter.max_share_percent}%`, chapter.max_amount !== null && `massimo ${formatEuro(chapter.max_amount)}`]
        .filter(Boolean)
        .join(', ');
</script>

<template>
    <Head title="Confronto fra bandi" />

    <AuthenticatedLayout>
        <template #header>
            <Link :href="route('grant-programs.index')" class="text-sm text-gray-600 hover:underline">← Catalogo bandi</Link>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Confronto fra bandi</h2>
            <p class="mt-1 text-sm text-gray-600">Da due a quattro bandi, affiancati per la stessa azienda.</p>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                <section class="grid gap-4 rounded-lg bg-white p-6 shadow-sm sm:grid-cols-2">
                    <div>
                        <label for="add_program" class="text-sm font-medium text-gray-800">Bandi da confrontare</label>
                        <ul v-if="picked.length" class="mt-1 space-y-1 text-sm">
                            <li v-for="id in picked" :key="id" class="flex items-center justify-between gap-3 rounded-md bg-gray-50 px-3 py-2">
                                <span>{{ nameOf(id) }}</span>
                                <button type="button" class="text-gray-700 underline" :aria-label="`Togli ${nameOf(id)}`" @click="remove(id)">Togli</button>
                            </li>
                        </ul>
                        <select v-if="picked.length < MAX" id="add_program" class="mt-2 block w-full rounded-md border-gray-300 text-sm shadow-sm" @change="add">
                            <option value="">Aggiungi un bando…</option>
                            <option v-for="program in programs.filter((item) => !picked.includes(item.id))" :key="program.id" :value="program.id">{{ nameOf(program.id) }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="compare_client" class="text-sm font-medium text-gray-800">Azienda</label>
                        <select id="compare_client" v-model="client" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" @change="go">
                            <option value="">Nessuna: solo i dati dei bandi</option>
                            <option v-for="item in clients" :key="item.id" :value="item.id">{{ item.company_name }}</option>
                        </select>
                        <p class="mt-1 text-xs text-gray-600">Con un'azienda vedi se può partecipare e le percentuali della sua dimensione.</p>
                    </div>
                </section>

                <SizeDoubt v-if="size_doubt" :doubt="size_doubt" :can-fix="can_fix" />

                <p v-if="!comparison" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">Scegli almeno due bandi.</p>

                <div v-else class="overflow-x-auto rounded-lg bg-white shadow-sm">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-left align-top">
                                <td class="w-36 px-4 py-3"></td>
                                <th v-for="p in comparison.columns" :key="p.id" scope="col" class="min-w-[15rem] px-4 py-3">
                                    <Link :href="route('grant-programs.show', p.id)" class="font-semibold text-gray-900 hover:underline">{{ p.name }}</Link>
                                    <p class="font-normal text-gray-600">{{ p.funding_entity || 'Ente non indicato' }}</p>
                                    <p v-if="!p.validated" class="mt-1 text-xs font-medium text-amber-900">Bando da validare</p>
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 [&_td]:px-4 [&_td]:py-3 [&_td]:align-top [&_td]:text-gray-800 [&_th]:px-4 [&_th]:py-3 [&_th]:text-left [&_th]:align-top [&_th]:font-medium [&_th]:text-gray-700">
                            <tr v-if="comparison.columns[0].fit">
                                <th scope="row">Per l'azienda</th>
                                <td v-for="p in comparison.columns" :key="p.id">
                                    <FitBadge :outcome="p.fit.outcome" :label="p.fit.label" />
                                    <ul class="mt-2 space-y-1">
                                        <li v-for="check in p.fit.required.filter((item) => item.outcome !== 'compatibile')" :key="check.key">{{ check.label }}: {{ check.text }}</li>
                                        <li v-if="p.fit.other_requirements">Altri requisiti: da leggere sull'Avviso.</li>
                                    </ul>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Scadenza</th>
                                <td v-for="p in comparison.columns" :key="p.id">{{ p.status_label }}<br />{{ p.deadline_text }}</td>
                            </tr>
                            <tr>
                                <th scope="row">Spese ammesse</th>
                                <td v-for="p in comparison.columns" :key="p.id">
                                    <ul v-if="p.chapters.length" class="list-disc space-y-1 pl-4">
                                        <li v-for="chapter in p.chapters" :key="chapter.name">
                                            {{ chapter.name }}<span v-if="limit(chapter)" class="text-gray-600"> ({{ limit(chapter) }})</span>
                                        </li>
                                    </ul>
                                    <template v-else>Non indicate</template>
                                    <p v-if="p.excluded_expenses" class="mt-2 whitespace-pre-line text-gray-600">Non ammesse: {{ p.excluded_expenses }}</p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Intensità</th>
                                <td v-for="p in comparison.columns" :key="p.id">
                                    <ul v-if="p.intensities.length" class="space-y-1"><li v-for="(text, i) in p.intensities" :key="i">{{ text }}</li></ul>
                                    <template v-else>Non indicata</template>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Contributo per progetto</th>
                                <td v-for="p in comparison.columns" :key="p.id">{{ range(p.min_aid_amount, p.max_aid_amount) }}</td>
                            </tr>
                            <tr>
                                <th scope="row">Investimento</th>
                                <td v-for="p in comparison.columns" :key="p.id">{{ range(p.min_investment_amount, p.max_investment_amount) }}</td>
                            </tr>
                            <tr>
                                <th scope="row">Importi diversi per tipo d'impresa</th>
                                <td v-for="p in comparison.columns" :key="p.id" class="whitespace-pre-line">{{ p.amount_notes || 'Non indicati' }}</td>
                            </tr>
                            <tr>
                                <th scope="row">Dotazione</th>
                                <td v-for="p in comparison.columns" :key="p.id">{{ money(p.total_budget) }}</td>
                            </tr>
                            <tr>
                                <th scope="row">Regime di aiuto</th>
                                <td v-for="p in comparison.columns" :key="p.id">{{ p.aid_scheme_label }}</td>
                            </tr>
                            <tr>
                                <th scope="row">Cumulabilità</th>
                                <td v-for="p in comparison.columns" :key="p.id">
                                    <template v-if="p.cumulation.documented">
                                        <p class="whitespace-pre-line">{{ p.cumulation.text }}</p>
                                        <p class="mt-1 break-words text-gray-600">Fonte: {{ p.cumulation.source }}</p>
                                    </template>
                                    <template v-else>
                                        <p class="font-medium text-amber-900">Da verificare</p>
                                        <p v-if="p.cumulation.text" class="mt-1 whitespace-pre-line text-gray-600">Appunto senza fonte: {{ p.cumulation.text }}</p>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="border-t border-gray-200 px-4 py-3 text-sm text-gray-800">
                        <strong>Si possono sommare?</strong> {{ comparison.cumulation.text }}
                    </p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
