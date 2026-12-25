<script setup>
// Le fonti ufficiali del bando: che cosa dicono, quando si sono lette, che cosa farne.
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onUnmounted, ref } from 'vue';

const props = defineProps({
    program: { type: Object, required: true },
    sources: { type: Object, required: true },
    canUpdate: { type: Boolean, default: false },
});

const reopening = computed(() => props.sources.items.some((item) => item.proposal?.reopening));
const changed = computed(() => props.sources.items.some((item) => item.text_changes.length));
const attention = computed(() => Boolean(props.sources.conflict) || props.sources.items.some((item) => item.proposal || item.text_changes.length));
const moment = (value) => new Date(value).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
const busy = ref(false);
const errors = computed(() => usePage().props.errors ?? {});

const send = (name, source, data = {}) =>
    router.post(route(`grant-programs.sources.${name}`, [props.program.id, source.id]), data, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });

// Una pagina può parlare anche d'altro: si riporta solo il dato giusto.
const skipped = ref([]);
const chosen = (source) => source.proposal.differences.map((row) => row.key).filter((key) => !skipped.value.includes(`${source.id}:${key}`));

const remove = (source) =>
    window.confirm(`Togliere «${source.name}» dalle fonti del bando? Growth non la ricontrollerà più.`) &&
    router.delete(route('grant-programs.sources.destroy', [props.program.id, source.id]), { preserveScroll: true });

// Il controllo gira in coda: la pagina si rilegge da sola qualche volta.
const timers = [];
onUnmounted(() => timers.forEach(clearTimeout));
const check = () =>
    router.post(route('grant-programs.sources.check', props.program.id), {}, {
        preserveScroll: true,
        onSuccess: () => [5, 15, 40].forEach((s) => timers.push(setTimeout(() => router.reload({ only: ['sources', 'program', 'windowHistory'] }), s * 1000))),
    });

const adding = ref(false);
const addForm = useForm({ name: '', role: 'info', url: '', is_manual: false });
const recognise = () => {
    const portal = props.sources.portals.find((p) => addForm.url.includes(`//${p.host}`));
    if (!portal) return;
    addForm.name ||= portal.name;
    addForm.role = portal.role;
    addForm.is_manual = portal.manual;
};
const add = () =>
    addForm.post(route('grant-programs.sources.store', props.program.id), {
        preserveScroll: true,
        onSuccess: () => {
            adding.value = false;
            addForm.reset();
        },
    });

const reading = ref(null);
const readForm = useForm({ status: '', deadline: '', note: '' });
const openReading = (source) => {
    readForm.reset();
    readForm.clearErrors();
    reading.value = source.id;
};
const saveReading = (source) =>
    readForm.post(route('grant-programs.sources.read', [props.program.id, source.id]), {
        preserveScroll: true,
        onSuccess: () => (reading.value = null),
    });

const editionOpen = ref(false);
const editionForm = useForm({ edition: '' });
const createEdition = () => editionForm.post(route('grant-programs.editions.store', props.program.id));
const field = 'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm';
</script>

<template>
    <section class="rounded-lg bg-white p-6 text-sm shadow-sm" :class="attention ? 'ring-1 ring-amber-300' : ''" aria-labelledby="fonti-ufficiali">
        <div class="flex flex-col items-start justify-between gap-3 sm:flex-row">
            <div class="min-w-0 flex-1">
                <h3 id="fonti-ufficiali" class="text-base font-semibold text-gray-800">Fonti ufficiali</h3>
                <p class="mt-1 text-gray-600">Growth le rilegge e ti avvisa. Stato e scadenza cambiano solo se confermi.</p>
                <p v-if="sources.previous_edition" class="mt-1">
                    Edizione precedente:
                    <Link :href="route('grant-programs.show', sources.previous_edition.id)" class="text-indigo-600 hover:underline">{{ sources.previous_edition.edition || sources.previous_edition.name }}</Link>
                </p>
                <p v-for="next in sources.next_editions" :key="next.id" class="mt-1">
                    Edizione successiva:
                    <Link :href="route('grant-programs.show', next.id)" class="text-indigo-600 hover:underline">{{ next.edition }}</Link>
                </p>
            </div>
            <div v-if="canUpdate" class="flex shrink-0 flex-wrap gap-2">
                <SecondaryButton v-if="sources.items.some((i) => i.is_active && !i.is_manual)" type="button" @click="check">Controlla ora</SecondaryButton>
                <SecondaryButton type="button" @click="adding = !adding">Aggiungi fonte</SecondaryButton>
            </div>
        </div>

        <form v-if="adding" class="mt-4 grid gap-3 rounded-md bg-gray-50 p-4 sm:grid-cols-2" @submit.prevent="add">
            <div class="sm:col-span-2">
                <label for="fonte_url" class="font-medium text-gray-700">Indirizzo della pagina di questo bando</label>
                <input id="fonte_url" v-model="addForm.url" type="url" :class="field" placeholder="https://" @change="recognise" />
                <p class="mt-1 text-xs text-gray-500">Non l'elenco dei bandi: conterebbe anche gli altri.</p>
                <InputError class="mt-1" :message="addForm.errors.url" />
            </div>
            <div>
                <label for="fonte_nome" class="font-medium text-gray-700">Nome</label>
                <input id="fonte_nome" v-model="addForm.name" list="portali" :class="field" />
                <datalist id="portali"><option v-for="p in sources.portals" :key="p.host" :value="p.name" /></datalist>
                <InputError class="mt-1" :message="addForm.errors.name" />
            </div>
            <div>
                <label for="fonte_tipo" class="font-medium text-gray-700">Tipo</label>
                <select id="fonte_tipo" v-model="addForm.role" :class="field">
                    <option v-for="(label, key) in sources.roles" :key="key" :value="key">{{ label }}</option>
                </select>
            </div>
            <label class="flex items-start gap-2 sm:col-span-2">
                <input v-model="addForm.is_manual" type="checkbox" class="mt-0.5 rounded border-gray-300 text-growth-700" />
                <span>La guardo io: la pagina chiede l'accesso o si vede solo nel browser</span>
            </label>
            <div class="flex gap-2 sm:col-span-2">
                <PrimaryButton :disabled="addForm.processing">Aggiungi</PrimaryButton>
                <SecondaryButton type="button" @click="adding = false">Annulla</SecondaryButton>
            </div>
        </form>

        <InputError class="mt-3" :message="errors.source" />
        <p v-if="!sources.items.length" class="mt-4 text-gray-500">Nessuna fonte. Aggiungi la pagina ufficiale per essere avvisato se cambia.</p>

        <ul class="mt-4 divide-y divide-gray-100">
            <li v-for="source in sources.items" :key="source.id" class="py-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0 flex-1">
                        <p>
                            <a :href="source.url" target="_blank" rel="noopener" class="font-medium text-indigo-600 hover:underline">{{ source.name }}</a>
                            <span class="text-gray-500"> · {{ source.role_label }}</span>
                        </p>
                        <p class="mt-0.5 text-gray-800">
                            <template v-if="source.status_label || source.deadline">
                                Dice: {{ [source.status_label, source.deadline && `scadenza ${source.deadline}`].filter(Boolean).join(', ') }}
                            </template>
                            <template v-else-if="source.last_success_at">Non dice stato né scadenza.</template>
                            <template v-else>Mai letta.</template>
                        </p>
                        <p class="mt-0.5 text-xs text-gray-500">
                            <template v-if="!source.is_active">Non si controlla più: vale per l'edizione successiva.</template>
                            <template v-else>
                                <template v-if="source.last_success_at">
                                    {{ source.read_by ? `Guardata da ${source.read_by}` : 'Letta' }} il {{ moment(source.last_success_at) }}.
                                </template>
                                <template v-if="source.is_manual"> Da guardare a mano.</template>
                                <template v-if="source.kept"> Hai scelto di non seguire questa lettura.</template>
                            </template>
                        </p>
                        <p v-if="source.error" class="mt-1 text-xs text-amber-800">
                            Controllo non riuscito il {{ moment(source.last_checked_at) }}: {{ source.error }}<template v-if="source.last_success_at"> Vale l'ultima lettura riuscita.</template>
                        </p>
                        <details v-if="source.excerpt" :open="Boolean(source.proposal)" class="mt-1 text-xs text-gray-600">
                            <summary class="cursor-pointer">{{ source.read_by ? 'Nota' : 'Dove l\'ho letto' }}</summary>
                            <p class="mt-1 whitespace-pre-line break-words">{{ source.excerpt }}</p>
                        </details>
                    </div>
                    <div v-if="canUpdate" class="flex gap-3 text-xs">
                        <button v-if="source.is_active && (source.is_manual || source.error)" type="button" class="text-indigo-600 hover:underline" @click="openReading(source)">Scrivi cosa dice</button>
                        <button type="button" class="text-gray-500 hover:underline" @click="remove(source)">Togli</button>
                    </div>
                </div>

                <div v-if="source.proposal" class="mt-2 rounded-md bg-amber-50 p-3 text-amber-900">
                    <p class="font-semibold">{{ source.proposal.reopening ? 'Possibile riapertura' : 'Questa fonte dice altro' }}</p>
                    <component :is="canUpdate && source.proposal.differences.length > 1 ? 'label' : 'p'" v-for="row in source.proposal.differences" :key="row.key" class="mt-1 flex items-start gap-2">
                        <input
                            v-if="canUpdate && source.proposal.differences.length > 1"
                            type="checkbox"
                            class="mt-0.5 rounded border-gray-300 text-growth-700"
                            :checked="!skipped.includes(`${source.id}:${row.key}`)"
                            @change="skipped = $event.target.checked ? skipped.filter((k) => k !== `${source.id}:${row.key}`) : [...skipped, `${source.id}:${row.key}`]"
                        />
                        <span>{{ row.label }}: qui «{{ row.here }}», sulla fonte «{{ row.there }}»</span>
                    </component>
                    <p v-if="source.proposal.reopening && sources.has_applications" class="mt-1">
                        Le pratiche aperte non cambiano. Se sono cambiate anche le regole, crea una nuova edizione.
                    </p>
                    <div v-if="canUpdate" class="mt-2 flex flex-wrap gap-2">
                        <PrimaryButton type="button" :disabled="busy || !chosen(source).length" @click="send('follow', source, { token: source.token, only: chosen(source) })">Aggiorna il bando</PrimaryButton>
                        <SecondaryButton type="button" :disabled="busy" @click="send('keep', source, { token: source.token })">Lascia com'è</SecondaryButton>
                    </div>
                    <p v-else class="mt-1">Lo conferma chi amministra il catalogo.</p>
                </div>

                <div v-if="source.text_changes.length" class="mt-2 rounded-md bg-amber-50 p-3 text-amber-900">
                    <p class="font-semibold">Novità su regole, dotazione, requisiti o documenti</p>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        <li v-for="(line, index) in source.text_changes" :key="index" class="break-words">{{ line }}</li>
                    </ul>
                    <p class="mt-2">Se è un bando nuovo, crea una nuova edizione: questo resta com'è, con le sue pratiche.</p>
                    <div v-if="canUpdate" class="mt-2">
                        <SecondaryButton type="button" :disabled="busy" @click="send('acknowledge', source)">Ho visto, non serve</SecondaryButton>
                    </div>
                </div>

                <form v-if="reading === source.id" class="mt-2 grid gap-3 rounded-md bg-gray-50 p-3 sm:grid-cols-2" @submit.prevent="saveReading(source)">
                    <div>
                        <label :for="`stato_${source.id}`" class="font-medium text-gray-700">Stato indicato</label>
                        <select :id="`stato_${source.id}`" v-model="readForm.status" :class="field">
                            <option value="">Non lo dice</option>
                            <option v-for="(label, key) in sources.statuses" :key="key" :value="key">{{ label }}</option>
                        </select>
                        <InputError class="mt-1" :message="readForm.errors.status" />
                    </div>
                    <div>
                        <label :for="`scadenza_${source.id}`" class="font-medium text-gray-700">Scadenza indicata</label>
                        <input :id="`scadenza_${source.id}`" v-model="readForm.deadline" type="date" min="1900-01-01" max="9999-12-31" :class="field" />
                        <InputError class="mt-1" :message="readForm.errors.deadline" />
                    </div>
                    <div class="sm:col-span-2">
                        <label :for="`nota_${source.id}`" class="font-medium text-gray-700">Nota (facoltativa)</label>
                        <input :id="`nota_${source.id}`" v-model="readForm.note" maxlength="1000" :class="field" />
                    </div>
                    <div class="flex gap-2 sm:col-span-2">
                        <PrimaryButton :disabled="readForm.processing">Salva</PrimaryButton>
                        <SecondaryButton type="button" @click="reading = null">Annulla</SecondaryButton>
                    </div>
                </form>
            </li>
        </ul>

        <div v-if="canUpdate" class="mt-3 border-t border-gray-100 pt-3">
            <button v-if="!editionOpen" type="button" class="hover:underline" :class="changed || reopening ? 'font-semibold text-growth-700' : 'text-gray-600'" @click="editionOpen = true">
                Crea una nuova edizione di questo bando
            </button>
            <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="createEdition">
                <div>
                    <label for="nuova_edizione" class="font-medium text-gray-700">Nome della nuova edizione</label>
                    <input id="nuova_edizione" v-model="editionForm.edition" maxlength="100" :class="field" placeholder="per esempio 2027" />
                </div>
                <PrimaryButton :disabled="editionForm.processing">Crea</PrimaryButton>
                <SecondaryButton type="button" @click="editionOpen = false">Annulla</SecondaryButton>
                <InputError class="w-full" :message="editionForm.errors.edition" />
                <p class="w-full text-xs text-gray-500">Copia regole, spese e documenti in un bando nuovo, spento e da validare. Questo e le sue pratiche non cambiano.</p>
            </form>
        </div>
    </section>
</template>
