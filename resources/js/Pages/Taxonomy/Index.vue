<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    tree: { type: Array, required: true },
    natures: { type: Object, required: true },
    programs: { type: Array, default: () => [] },
    mappings: { type: Array, default: () => [] },
    pendingValidation: { type: Object, default: () => ({}) },
    pending_validation: { type: Object, default: () => ({}) },
    can: { type: Object, default: () => ({}) },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const flashWarning = computed(() => page.props.flash?.warning || '');

// I problemi dell'import arrivano tutti: sono le righe su cui c'era qualcosa
// da guardare, e troncarle nasconde quello che serve per correggere il foglio.
const importProblems = computed(() => page.props.flash?.import_problems || []);

const daValidare = computed(() => props.pending_validation || props.pendingValidation || {});

const totaleDaValidare = computed(
    () =>
        (daValidare.value.categories || 0) +
        (daValidare.value.subcategories || 0) +
        (daValidare.value.mappings || 0),
);

const formatNumber = (valore) =>
    valore === null || valore === undefined || valore === ''
        ? '—'
        : new Intl.NumberFormat('it-IT').format(valore);

// --- Categorie e sottocategorie ---------------------------------------

const categoriaForm = useForm({ name: '', description: '', sort_order: '' });

const submitCategoria = () =>
    categoriaForm.post(route('taxonomy.categories.store'), {
        preserveScroll: true,
        onSuccess: () => categoriaForm.reset(),
    });

const categoriaAperta = ref(null);

const sottoForm = useForm({
    name: '',
    nature: 'bene_fisico',
    potential_technical_requirements: '',
    default_tolerance_amount: '',
    default_tolerance_percent: '',
    notes: '',
});

const apriSotto = (categoriaId) => {
    categoriaAperta.value = categoriaId;
    sottoForm.reset();
    sottoForm.clearErrors();
};

const submitSotto = (categoriaId) =>
    sottoForm.post(route('taxonomy.subcategories.store', categoriaId), {
        preserveScroll: true,
        onSuccess: () => {
            sottoForm.reset();
            categoriaAperta.value = null;
        },
    });

const rimuoviSotto = (sotto) => {
    if (sotto.mappings_count > 0 || sotto.items_count > 0) {
        if (
            !window.confirm(
                `«${sotto.name}» è usata in ${sotto.mappings_count} mappature e ha ` +
                    `${sotto.items_count} voci: verrà DISATTIVATA, non eliminata. Procedo?`,
            )
        ) {
            return;
        }
    }

    useForm({}).delete(route('taxonomy.subcategories.destroy', sotto.id), {
        preserveScroll: true,
    });
};

// --- Unione dei duplicati ---------------------------------------------

const mergeForm = useForm({ survivor_id: '', absorbed_id: '' });

const tutteLeSotto = computed(() =>
    props.tree.flatMap((categoria) =>
        (categoria.subcategories || []).map((sotto) => ({
            ...sotto,
            categoryName: categoria.name,
        })),
    ),
);

const submitMerge = () =>
    mergeForm.post(route('taxonomy.merge'), {
        preserveScroll: true,
        onSuccess: () => mergeForm.reset(),
    });

// --- Ammissibilità -----------------------------------------------------

const eligForm = useForm({
    grant_expense_category_id: '',
    expense_taxonomy_category_id: '',
    expense_taxonomy_subcategory_id: '',
    is_eligible: '',
    eligibility_note: '',
    source_reference: '',
});

const programmaScelto = ref('');

const capitoliDelProgramma = computed(() => {
    const programma = props.programs.find(
        (p) => String(p.id) === String(programmaScelto.value),
    );

    return programma ? programma.categories : [];
});

const sottoDellaCategoria = computed(() => {
    const categoria = props.tree.find(
        (c) => String(c.id) === String(eligForm.expense_taxonomy_category_id),
    );

    return categoria ? categoria.subcategories || [] : [];
});

const submitElig = () =>
    eligForm.post(route('taxonomy.eligibility.store'), {
        preserveScroll: true,
        onSuccess: () => {
            eligForm.reset();
            eligForm.is_eligible = '';
        },
    });

// --- Foglio Excel ------------------------------------------------------

const sheetForm = useForm({ file: null, dry_run: true });

const submitSheet = () =>
    sheetForm.post(route('taxonomy.sheet.import'), {
        preserveScroll: true,
        forceFormData: true,
    });

// --- Validazione -------------------------------------------------------

const valida = (tipo, id) =>
    useForm({ type: tipo, id }).post(route('taxonomy.validate'), {
        preserveScroll: true,
    });
</script>

<template>
    <Head title="Censimento delle spese" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                Censimento delle spese
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div
                    v-if="flashSuccess"
                    class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800 ring-1 ring-emerald-200"
                >
                    {{ flashSuccess }}
                </div>
                <div
                    v-if="flashWarning"
                    class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200"
                >
                    {{ flashWarning }}
                </div>
                <div
                    v-if="flashError"
                    class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800 ring-1 ring-rose-200"
                >
                    {{ flashError }}
                </div>

                <!--
                    I problemi dell'import, tutti e non i primi tre: sono
                    esattamente le righe da correggere nel foglio.
                -->
                <div
                    v-if="importProblems.length"
                    class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200"
                >
                    <p class="font-medium">
                        {{ importProblems.length }} righe da sistemare nel foglio:
                    </p>
                    <ul class="mt-2 list-disc space-y-1 pl-5">
                        <li v-for="(problema, i) in importProblems" :key="i">
                            {{ problema }}
                        </li>
                    </ul>
                </div>

                <!-- Due domande diverse: il cartello che tiene separate le cose -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-900">
                        Due domande, e solo la seconda è una regola
                    </h3>
                    <dl class="mt-3 grid gap-4 text-sm md:grid-cols-2">
                        <div class="rounded-md bg-gray-50 p-4">
                            <dt class="font-medium text-gray-900">
                                «Che cosa è questo bene?»
                            </dt>
                            <dd class="mt-1 text-gray-600">
                                Stessa risposta su ogni bando. La dà la
                                tassonomia qui sotto, ed è un catalogo.
                            </dd>
                        </div>
                        <div class="rounded-md bg-gray-50 p-4">
                            <dt class="font-medium text-gray-900">
                                «È ammissibile?»
                            </dt>
                            <dd class="mt-1 text-gray-600">
                                Cambia da avviso ad avviso. Sta nella
                                mappatura, con la nota e l'articolo da cui
                                viene. Finché nessuno l'ha registrata la
                                risposta è «non si sa», che non è un sì.
                            </dd>
                        </div>
                    </dl>

                    <p
                        v-if="totaleDaValidare > 0"
                        class="mt-4 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900 ring-1 ring-amber-200"
                    >
                        <strong>{{ totaleDaValidare }} voci da validare</strong>
                        ({{ daValidare.categories || 0 }} categorie,
                        {{ daValidare.subcategories || 0 }} sottocategorie,
                        {{ daValidare.mappings || 0 }} mappature). Un catalogo
                        con metà delle voci da validare, usato come se fosse
                        completo, è il modo in cui una classificazione
                        sbagliata entra in rendicontazione.
                    </p>
                </div>

                <!-- Il foglio -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-900">
                        Il censimento su foglio
                    </h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Il foglio esce già strutturato, si compila e torna. Il
                        <strong>codice è la chiave</strong>: reimportando lo
                        stesso foglio le righe si aggiornano invece di
                        duplicarsi.
                    </p>

                    <div class="mt-4 flex flex-wrap items-end gap-4">
                        <a
                            :href="route('taxonomy.sheet.export')"
                            class="inline-flex items-center rounded-md bg-gray-800 px-4 py-2 text-xs font-semibold uppercase tracking-widest text-white hover:bg-gray-700"
                        >
                            Scarica il foglio
                        </a>
                        <a
                            :href="route('taxonomy.tolerances.index')"
                            class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 hover:bg-gray-50"
                        >
                            Tolleranze sugli scostamenti
                        </a>
                        <a
                            :href="route('taxonomy.matching-stats')"
                            class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 hover:bg-gray-50"
                        >
                            Statistiche dell'abbinamento
                        </a>

                        <form
                            v-if="can.manage"
                            class="flex flex-wrap items-end gap-3"
                            @submit.prevent="submitSheet"
                        >
                            <div>
                                <InputLabel for="sheet" value="Carica il foglio compilato" />
                                <input
                                    id="sheet"
                                    type="file"
                                    accept=".xlsx,.xls"
                                    class="mt-1 block text-sm"
                                    @input="sheetForm.file = $event.target.files[0]"
                                />
                                <InputError class="mt-1" :message="sheetForm.errors.file" />
                            </div>
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input
                                    v-model="sheetForm.dry_run"
                                    type="checkbox"
                                    class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                />
                                Prova a vuoto
                            </label>
                            <PrimaryButton :disabled="sheetForm.processing">
                                {{ sheetForm.dry_run ? 'Prova' : 'Importa' }}
                            </PrimaryButton>
                        </form>
                    </div>

                    <p class="mt-3 text-xs text-gray-500">
                        La prova a vuoto conta che cosa entrerebbe senza
                        scrivere niente: su centinaia di righe è la differenza
                        fra correggere il foglio e correggere il database.
                        Quello che entra resta «da validare»: il foglio dice
                        cosa, non dice «verificato su fonte».
                    </p>
                </div>

                <!-- La tassonomia -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <div class="flex items-center justify-between">
                        <h3 class="text-base font-semibold text-gray-900">
                            Tassonomia
                        </h3>
                        <span class="text-xs text-gray-500">
                            {{ tree.length }} categorie
                        </span>
                    </div>

                    <p v-if="!tree.length" class="mt-3 text-sm text-gray-500">
                        Nessuna categoria: il censimento non è ancora stato
                        compilato. Finché è vuoto, nessuna classificazione può
                        appoggiarsi a niente.
                    </p>

                    <div
                        v-for="categoria in tree"
                        :key="categoria.id"
                        class="mt-5 border-t border-gray-100 pt-4 first:border-0 first:pt-0"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <h4 class="text-sm font-semibold text-gray-900">
                                {{ categoria.name }}
                            </h4>
                            <code class="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600">
                                {{ categoria.code }}
                            </code>
                            <span
                                v-if="categoria.validation_state !== 'validata'"
                                class="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-900 ring-1 ring-amber-200"
                            >
                                da validare
                            </span>
                            <button
                                v-if="can.manage && categoria.validation_state !== 'validata'"
                                type="button"
                                class="text-xs text-indigo-600 hover:underline"
                                @click="valida('category', categoria.id)"
                            >
                                dichiara verificata
                            </button>
                            <span v-if="!categoria.is_active" class="text-xs text-gray-400">
                                (disattivata)
                            </span>
                        </div>

                        <table
                            v-if="categoria.subcategories.length"
                            class="mt-3 min-w-full divide-y divide-gray-200 text-sm"
                        >
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wide text-gray-500">
                                    <th class="py-2 pr-3">Sottocategoria</th>
                                    <th class="py-2 pr-3">Natura</th>
                                    <th class="py-2 pr-3">Consegna</th>
                                    <th class="py-2 pr-3">Titoli possibili</th>
                                    <th class="py-2 pr-3">Tolleranza</th>
                                    <th class="py-2 pr-3">Usi</th>
                                    <th class="py-2" />
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr
                                    v-for="sotto in categoria.subcategories"
                                    :key="sotto.id"
                                    :class="sotto.is_active ? '' : 'text-gray-400'"
                                >
                                    <td class="py-2 pr-3">
                                        {{ sotto.name }}
                                        <span
                                            v-if="sotto.validation_state !== 'validata'"
                                            class="ml-1 text-xs text-amber-700"
                                            >·&nbsp;da validare</span
                                        >
                                    </td>
                                    <td class="py-2 pr-3">{{ sotto.nature_label }}</td>
                                    <td class="py-2 pr-3">
                                        <span v-if="sotto.requires_delivery_proof">
                                            DDT richiesto
                                        </span>
                                        <span v-else class="text-gray-400">—</span>
                                    </td>
                                    <td class="py-2 pr-3 text-xs">
                                        {{
                                            sotto.potential_technical_requirements.length
                                                ? sotto.potential_technical_requirements.join(', ')
                                                : '—'
                                        }}
                                    </td>
                                    <td class="py-2 pr-3 text-xs">
                                        <!--
                                            Vuoto significa qualcosa: nessuna
                                            soglia decisa, quindi ogni
                                            scostamento e' rilevante.
                                        -->
                                        <span v-if="!sotto.has_tolerance" class="text-gray-500">
                                            nessuna: ogni scostamento è rilevante
                                        </span>
                                        <span v-else>
                                            {{
                                                sotto.default_tolerance_amount
                                                    ? formatNumber(sotto.default_tolerance_amount) + ' €'
                                                    : ''
                                            }}
                                            {{
                                                sotto.default_tolerance_percent
                                                    ? '· ' + sotto.default_tolerance_percent + '%'
                                                    : ''
                                            }}
                                        </span>
                                    </td>
                                    <td class="py-2 pr-3 text-xs text-gray-500">
                                        {{ sotto.items_count }} voci ·
                                        {{ sotto.mappings_count }} bandi
                                    </td>
                                    <td class="py-2 text-right">
                                        <button
                                            v-if="can.manage && sotto.validation_state !== 'validata'"
                                            type="button"
                                            class="text-xs text-indigo-600 hover:underline"
                                            @click="valida('subcategory', sotto.id)"
                                        >
                                            valida
                                        </button>
                                        <button
                                            v-if="can.manage && sotto.is_active"
                                            type="button"
                                            class="ml-3 text-xs text-rose-600 hover:underline"
                                            @click="rimuoviSotto(sotto)"
                                        >
                                            rimuovi
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <p v-else class="mt-2 text-xs text-gray-500">
                            Nessuna sottocategoria: su questa categoria non si
                            può ancora classificare niente.
                        </p>

                        <div v-if="can.manage" class="mt-3">
                            <button
                                type="button"
                                class="text-xs text-indigo-600 hover:underline"
                                @click="apriSotto(categoria.id)"
                            >
                                + aggiungi sottocategoria
                            </button>

                            <form
                                v-if="categoriaAperta === categoria.id"
                                class="mt-3 grid gap-3 rounded-md bg-gray-50 p-4 md:grid-cols-2"
                                @submit.prevent="submitSotto(categoria.id)"
                            >
                                <div>
                                    <InputLabel for="sub_name" value="Nome" />
                                    <TextInput
                                        id="sub_name"
                                        v-model="sottoForm.name"
                                        class="mt-1 block w-full"
                                        required
                                    />
                                    <InputError class="mt-1" :message="sottoForm.errors.name" />
                                </div>
                                <div>
                                    <InputLabel for="sub_nature" value="Natura" />
                                    <select
                                        id="sub_nature"
                                        v-model="sottoForm.nature"
                                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                                    >
                                        <option
                                            v-for="(label, valore) in natures"
                                            :key="valore"
                                            :value="valore"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                    <p class="mt-1 text-xs text-gray-500">
                                        Decide quali documenti chiede il ciclo:
                                        il DDT solo per i beni fisici.
                                    </p>
                                </div>
                                <div>
                                    <InputLabel
                                        for="sub_titles"
                                        value="Titoli tecnici possibili"
                                    />
                                    <TextInput
                                        id="sub_titles"
                                        v-model="sottoForm.potential_technical_requirements"
                                        class="mt-1 block w-full"
                                        placeholder="SCIA (possibile); autorizzazione paesaggistica"
                                    />
                                    <p class="mt-1 text-xs text-gray-500">
                                        Separati da punto e virgola. Sono
                                        <strong>possibilità</strong>: generano
                                        un suggerimento da confermare, non un
                                        requisito.
                                    </p>
                                </div>
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <InputLabel
                                            for="sub_tol_amount"
                                            value="Tolleranza (€)"
                                        />
                                        <MoneyInput
                                            id="sub_tol_amount"
                                            v-model="sottoForm.default_tolerance_amount"
                                            :error="sottoForm.errors.default_tolerance_amount"
                                        />
                                    </div>
                                    <div>
                                        <InputLabel
                                            for="sub_tol_percent"
                                            value="Tolleranza (%)"
                                        />
                                        <TextInput
                                            id="sub_tol_percent"
                                            v-model="sottoForm.default_tolerance_percent"
                                            class="mt-1 block w-full"
                                            inputmode="decimal"
                                        />
                                    </div>
                                    <p class="col-span-2 text-xs text-gray-500">
                                        Lasciale vuote se nessuno ha deciso una
                                        soglia: vuoto significa «ogni
                                        scostamento è rilevante», che è il
                                        verso prudente.
                                    </p>
                                </div>
                                <div class="md:col-span-2">
                                    <PrimaryButton :disabled="sottoForm.processing">
                                        Aggiungi
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>

                    <form
                        v-if="can.manage"
                        class="mt-6 grid gap-3 border-t border-gray-100 pt-5 md:grid-cols-3"
                        @submit.prevent="submitCategoria"
                    >
                        <div class="md:col-span-2">
                            <InputLabel for="cat_name" value="Nuova categoria" />
                            <TextInput
                                id="cat_name"
                                v-model="categoriaForm.name"
                                class="mt-1 block w-full"
                                placeholder="Macchinari e attrezzature"
                                required
                            />
                            <InputError class="mt-1" :message="categoriaForm.errors.name" />
                        </div>
                        <div class="flex items-end">
                            <PrimaryButton :disabled="categoriaForm.processing">
                                Aggiungi categoria
                            </PrimaryButton>
                        </div>
                    </form>
                </div>

                <!-- Unione duplicati -->
                <div v-if="can.manage && tutteLeSotto.length > 1" class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-900">
                        Unisci due sottocategorie doppie
                    </h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Il censimento lo compila una persona su un foglio: i
                        duplicati sono inevitabili. L'unione sposta voci e
                        mappature sulla superstite e <strong>disattiva</strong>
                        l'altra, perché le pratiche che la citano devono
                        continuare a leggerla.
                    </p>

                    <form class="mt-4 grid gap-3 md:grid-cols-3" @submit.prevent="submitMerge">
                        <div>
                            <InputLabel for="survivor" value="Da tenere" />
                            <select
                                id="survivor"
                                v-model="mergeForm.survivor_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Seleziona</option>
                                <option v-for="s in tutteLeSotto" :key="s.id" :value="s.id">
                                    {{ s.categoryName }} → {{ s.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="absorbed" value="Da unire" />
                            <select
                                id="absorbed"
                                v-model="mergeForm.absorbed_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Seleziona</option>
                                <option v-for="s in tutteLeSotto" :key="s.id" :value="s.id">
                                    {{ s.categoryName }} → {{ s.name }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="mergeForm.errors.absorbed_id" />
                        </div>
                        <div class="flex items-end">
                            <PrimaryButton :disabled="mergeForm.processing">
                                Unisci
                            </PrimaryButton>
                        </div>
                    </form>
                </div>

                <!-- Ammissibilità -->
                <div class="rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-base font-semibold text-gray-900">
                        Ammissibilità per bando
                    </h3>
                    <p class="mt-1 text-sm text-gray-600">
                        La riga su una sottocategoria <strong>vince</strong> su
                        quella di tutta la categoria: è il caso «la categoria
                        sì, ma questa voce no», che è quello che fa cadere le
                        domande.
                    </p>

                    <form
                        v-if="can.manage"
                        class="mt-4 grid gap-3 md:grid-cols-3"
                        @submit.prevent="submitElig"
                    >
                        <div>
                            <InputLabel for="elig_program" value="Bando" />
                            <select
                                id="elig_program"
                                v-model="programmaScelto"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Seleziona</option>
                                <option v-for="p in programs" :key="p.id" :value="p.id">
                                    {{ p.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="elig_chapter" value="Capitolo del bando" />
                            <select
                                id="elig_chapter"
                                v-model="eligForm.grant_expense_category_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Seleziona</option>
                                <option v-for="c in capitoliDelProgramma" :key="c.id" :value="c.id">
                                    {{ c.code }} — {{ c.name }}
                                </option>
                            </select>
                            <InputError
                                class="mt-1"
                                :message="eligForm.errors.grant_expense_category_id"
                            />
                        </div>
                        <div>
                            <InputLabel for="elig_eligible" value="Ammissibile?" />
                            <select
                                id="elig_eligible"
                                v-model="eligForm.is_eligible"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">—</option>
                                <option :value="true">sì</option>
                                <option :value="false">no</option>
                            </select>
                            <InputError class="mt-1" :message="eligForm.errors.is_eligible" />
                        </div>
                        <div>
                            <InputLabel
                                for="elig_tax_cat"
                                value="Categoria della tassonomia"
                            />
                            <select
                                id="elig_tax_cat"
                                v-model="eligForm.expense_taxonomy_category_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Seleziona</option>
                                <option v-for="c in tree" :key="c.id" :value="c.id">
                                    {{ c.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel
                                for="elig_tax_sub"
                                value="Sottocategoria (vuoto = tutta la categoria)"
                            />
                            <select
                                id="elig_tax_sub"
                                v-model="eligForm.expense_taxonomy_subcategory_id"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">tutta la categoria</option>
                                <option v-for="s in sottoDellaCategoria" :key="s.id" :value="s.id">
                                    {{ s.name }}
                                </option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="elig_source" value="Fonte (articolo)" />
                            <TextInput
                                id="elig_source"
                                v-model="eligForm.source_reference"
                                class="mt-1 block w-full"
                                placeholder="Avviso art. 7 c. 3"
                            />
                        </div>
                        <div class="md:col-span-3">
                            <InputLabel for="elig_note" value="Nota" />
                            <TextInput
                                id="elig_note"
                                v-model="eligForm.eligibility_note"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div class="md:col-span-3">
                            <PrimaryButton :disabled="eligForm.processing">
                                Registra ammissibilità
                            </PrimaryButton>
                        </div>
                    </form>

                    <div v-if="mappings.length" class="mt-6 overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wide text-gray-500">
                                    <th class="py-2 pr-3">Bando</th>
                                    <th class="py-2 pr-3">Capitolo</th>
                                    <th class="py-2 pr-3">Voce della tassonomia</th>
                                    <th class="py-2 pr-3">Ammissibile</th>
                                    <th class="py-2 pr-3">Fonte</th>
                                    <th class="py-2" />
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="m in mappings" :key="m.id">
                                    <td class="py-2 pr-3">{{ m.program }}</td>
                                    <td class="py-2 pr-3">{{ m.grant_category }}</td>
                                    <td class="py-2 pr-3">
                                        {{ m.taxonomy_category }}
                                        <span v-if="m.taxonomy_subcategory">
                                            → <strong>{{ m.taxonomy_subcategory }}</strong>
                                        </span>
                                        <span v-else class="text-xs text-gray-500">
                                            (tutta la categoria)
                                        </span>
                                    </td>
                                    <td class="py-2 pr-3">
                                        <span
                                            :class="
                                                m.is_eligible
                                                    ? 'text-emerald-700'
                                                    : 'font-medium text-rose-700'
                                            "
                                        >
                                            {{ m.is_eligible ? 'sì' : 'NO' }}
                                        </span>
                                        <span v-if="m.note" class="block text-xs text-gray-500">
                                            {{ m.note }}
                                        </span>
                                    </td>
                                    <td class="py-2 pr-3 text-xs">
                                        {{ m.source_reference || '—' }}
                                        <span
                                            v-if="m.validation_state !== 'validata'"
                                            class="block text-amber-700"
                                            >da validare</span
                                        >
                                    </td>
                                    <td class="py-2 text-right">
                                        <button
                                            v-if="can.manage && m.validation_state !== 'validata'"
                                            type="button"
                                            class="text-xs text-indigo-600 hover:underline"
                                            @click="valida('mapping', m.id)"
                                        >
                                            valida
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <p v-else class="mt-4 text-sm text-gray-500">
                        Nessuna ammissibilità registrata. Finché è così, per
                        ogni voce la risposta è «non si sa»: non è un sì, e
                        rimanda all'Avviso.
                    </p>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
