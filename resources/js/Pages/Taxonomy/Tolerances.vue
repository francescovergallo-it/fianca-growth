<script setup>
/*
 * Le tolleranze sugli scostamenti.
 *
 * Senza righe ogni scostamento è rilevante. Le righe si applicano dalla più
 * specifica alla più generica (sottocategoria del bando prima di tutto), e
 * l'elenco è ordinato così: la prima riga che corrisponde è quella che vale.
 */
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    rules: { type: Array, required: true },
    programs: { type: Array, required: true },
    categories: { type: Array, required: true },
    subcategories: { type: Array, required: true },
    comparisons: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

const form = useForm({
    grant_program_id: '',
    expense_taxonomy_category_id: '',
    expense_taxonomy_subcategory_id: '',
    comparison: 'importo_assoluto',
    amount_threshold: '',
    percent_threshold: '',
    severity: 'warning',
    note: '',
});
const submit = () =>
    form.post(route('taxonomy.tolerances.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });

const toggle = (id) =>
    router.post(route('taxonomy.tolerances.toggle', id), {}, { preserveScroll: true });
const validateRule = (id) =>
    router.post(route('taxonomy.tolerances.validate', id), {}, { preserveScroll: true });
</script>

<template>
    <Head title="Tolleranze sugli scostamenti" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">Censimento delle spese</p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">
                        Tolleranze sugli scostamenti
                    </h2>
                </div>
                <Link :href="route('taxonomy.index')">
                    <SecondaryButton>Torna al censimento</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ flashSuccess }}
                </div>
                <div v-if="flashError" class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ flashError }}
                </div>

                <p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900">
                    Senza righe, <strong>ogni scostamento è rilevante</strong>.
                    Non ci sono valori di partenza: le soglie si decidono sui casi
                    veri della prova sul campo, e ogni riga nasce da validare. Vale
                    la riga più specifica che corrisponde, nell'ordine qui sotto.
                </p>

                <div class="rounded-lg bg-white shadow-sm">
                    <p v-if="!rules.length" class="p-6 text-sm text-gray-500">
                        Nessuna tolleranza: ogni scostamento è rilevante.
                    </p>
                    <ul class="divide-y divide-gray-100">
                        <li
                            v-for="r in rules"
                            :key="r.id"
                            class="flex flex-wrap items-start justify-between gap-2 p-4 text-sm"
                            :class="r.is_active ? '' : 'opacity-50'"
                        >
                            <div>
                                <p class="font-medium text-gray-800">{{ r.scope }}</p>
                                <p class="text-gray-700">{{ r.describe }}</p>
                                <p class="text-xs text-gray-500">Fonte: {{ r.note }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs"
                                    :class="r.validated ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'"
                                >
                                    {{ r.validated ? 'validata' : 'DA VALIDARE' }}
                                </span>
                                <template v-if="can.update">
                                    <SecondaryButton v-if="!r.validated" type="button" @click="validateRule(r.id)">
                                        Verificata su fonte
                                    </SecondaryButton>
                                    <SecondaryButton type="button" @click="toggle(r.id)">
                                        {{ r.is_active ? 'Disattiva' : 'Riattiva' }}
                                    </SecondaryButton>
                                </template>
                            </div>
                        </li>
                    </ul>
                </div>

                <form
                    v-if="can.update"
                    class="grid gap-4 rounded-lg bg-white p-4 shadow-sm sm:grid-cols-3"
                    @submit.prevent="submit"
                >
                    <h3 class="text-sm font-semibold text-gray-800 sm:col-span-3">Nuova tolleranza</h3>
                    <div>
                        <InputLabel value="Bando (vuoto = tutti)" />
                        <select v-model="form.grant_program_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                            <option value="">— tutti —</option>
                            <option v-for="p in programs" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Categoria (vuoto = tutte)" />
                        <select v-model="form.expense_taxonomy_category_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                            <option value="">— tutte —</option>
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Sottocategoria" />
                        <select v-model="form.expense_taxonomy_subcategory_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                            <option value="">— nessuna —</option>
                            <option v-for="s in subcategories" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel value="Confronto" />
                        <select v-model="form.comparison" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                            <option v-for="(label, value) in comparisons" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div v-if="form.comparison !== 'percentuale'">
                        <InputLabel value="Soglia in euro" />
                        <MoneyInput
                            v-model="form.amount_threshold"
                            :error="form.errors.amount_threshold"
                        />
                    </div>
                    <div v-if="form.comparison !== 'importo_assoluto'">
                        <InputLabel value="Soglia in percentuale" />
                        <TextInput v-model="form.percent_threshold" type="number" step="0.01" class="mt-1 block w-full" />
                        <InputError :message="form.errors.percent_threshold" />
                    </div>
                    <div>
                        <InputLabel value="Oltre la soglia" />
                        <select v-model="form.severity" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                            <option value="info">informativo</option>
                            <option value="warning">avviso</option>
                            <option value="blocking">bloccante</option>
                        </select>
                    </div>
                    <div class="sm:col-span-3">
                        <InputLabel value="Fonte (articolo dell'Avviso, decisione dello studio)" />
                        <TextInput v-model="form.note" class="mt-1 block w-full" />
                        <InputError :message="form.errors.note" />
                    </div>
                    <div class="sm:col-span-3">
                        <PrimaryButton :disabled="form.processing">Registra</PrimaryButton>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
