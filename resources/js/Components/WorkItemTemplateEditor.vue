<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    // I modelli da mostrare, nell'ordine in cui verranno generati.
    templates: { type: Array, required: true },

    // Dove si crea: la rotta del bando, o quella dello studio.
    storeUrl: { type: String, required: true },

    canManage: { type: Boolean, default: false },

    // Sola lettura: i generici visti dalla pagina di un bando, dove non si
    // modificano. Modificarli da lì cambierebbe il processo di OGNI bando
    // senza che la pagina lo dica.
    readOnly: { type: Boolean, default: false },
});

const form = useForm({
    title: '',
    description: '',
    category: 'istruttoria',
    weight: 3,
    days_before_reference: 10,
});

const inModifica = ref(null);

const modifica = useForm({
    title: '',
    description: '',
    category: '',
    weight: 1,
    days_before_reference: 0,
    sort_order: 0,
    is_active: true,
});

const pesoTotale = computed(() =>
    props.templates
        .filter((t) => t.is_active)
        .reduce((somma, t) => somma + Number(t.weight || 0), 0),
);

const aggiungi = () => {
    form.post(props.storeUrl, {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const apriModifica = (template) => {
    inModifica.value = template.id;
    modifica.title = template.title;
    modifica.description = template.description || '';
    modifica.category = template.category || '';
    modifica.weight = template.weight;
    modifica.days_before_reference = template.days_before_reference;
    modifica.sort_order = template.sort_order;
    modifica.is_active = template.is_active;
};

const salva = (template) => {
    modifica.patch(route('work-item-templates.update', template.id), {
        preserveScroll: true,
        onSuccess: () => {
            inModifica.value = null;
        },
    });
};

const elimina = (template) => {
    modifica.delete(route('work-item-templates.destroy', template.id), {
        preserveScroll: true,
    });
};

const scadenza = (giorni) =>
    giorni === 0
        ? 'il giorno della scadenza'
        : `${giorni} ${giorni === 1 ? 'giorno' : 'giorni'} prima`;
</script>

<template>
    <div>
        <ul
            v-if="templates.length > 0"
            class="divide-y divide-gray-100 rounded-md ring-1 ring-gray-100"
        >
            <li
                v-for="template in templates"
                :key="template.id"
                class="px-4 py-3"
                :class="template.is_active ? '' : 'bg-gray-50'"
            >
                <div
                    v-if="inModifica !== template.id"
                    class="flex flex-wrap items-start justify-between gap-3"
                >
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="text-sm font-medium"
                                :class="
                                    template.is_active
                                        ? 'text-gray-800'
                                        : 'text-gray-500 line-through'
                                "
                            >
                                {{ template.title }}
                            </span>
                            <span
                                v-if="template.category"
                                class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600"
                            >
                                {{ template.category }}
                            </span>
                            <span
                                v-if="!template.is_active"
                                class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700 ring-1 ring-amber-200"
                            >
                                disattivato
                            </span>
                        </div>
                        <p
                            v-if="template.description"
                            class="mt-1 text-xs text-gray-600"
                        >
                            {{ template.description }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            Peso {{ template.weight }} ·
                            {{ scadenza(template.days_before_reference) }}
                            <span v-if="template.uses > 0">
                                · usato da {{ template.uses }}
                                {{
                                    template.uses === 1
                                        ? 'attività'
                                        : 'attività'
                                }}
                                già create
                            </span>
                        </p>
                    </div>

                    <div
                        v-if="canManage && !readOnly"
                        class="flex items-center gap-2"
                    >
                        <SecondaryButton
                            class="!px-2 !py-1 !text-xs"
                            @click="apriModifica(template)"
                        >
                            Modifica
                        </SecondaryButton>
                    </div>
                </div>

                <!-- La modifica apre in riga: perdere di vista l'elenco mentre
                     si cambia un peso significa non poterlo confrontare con
                     gli altri, ed e' proprio il confronto che decide il peso. -->
                <div v-else class="space-y-3">
                    <div>
                        <InputLabel :for="`titolo-${template.id}`" value="Titolo" />
                        <TextInput
                            :id="`titolo-${template.id}`"
                            v-model="modifica.title"
                            type="text"
                            class="mt-1 block w-full"
                        />
                        <InputError :message="modifica.errors.title" class="mt-1" />
                    </div>

                    <div>
                        <InputLabel
                            :for="`descrizione-${template.id}`"
                            value="Descrizione"
                        />
                        <textarea
                            :id="`descrizione-${template.id}`"
                            v-model="modifica.description"
                            rows="2"
                            class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        ></textarea>
                        <InputError
                            :message="modifica.errors.description"
                            class="mt-1"
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                        <div>
                            <InputLabel
                                :for="`categoria-${template.id}`"
                                value="Categoria"
                            />
                            <TextInput
                                :id="`categoria-${template.id}`"
                                v-model="modifica.category"
                                type="text"
                                class="mt-1 block w-full"
                            />
                        </div>
                        <div>
                            <InputLabel :for="`peso-${template.id}`" value="Peso" />
                            <TextInput
                                :id="`peso-${template.id}`"
                                v-model="modifica.weight"
                                type="number"
                                min="1"
                                max="100"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                :message="modifica.errors.weight"
                                class="mt-1"
                            />
                        </div>
                        <div>
                            <InputLabel
                                :for="`giorni-${template.id}`"
                                value="Giorni prima"
                            />
                            <TextInput
                                :id="`giorni-${template.id}`"
                                v-model="modifica.days_before_reference"
                                type="number"
                                min="0"
                                max="730"
                                class="mt-1 block w-full"
                            />
                            <InputError
                                :message="modifica.errors.days_before_reference"
                                class="mt-1"
                            />
                        </div>
                        <div>
                            <InputLabel
                                :for="`ordine-${template.id}`"
                                value="Ordine"
                            />
                            <TextInput
                                :id="`ordine-${template.id}`"
                                v-model="modifica.sort_order"
                                type="number"
                                min="0"
                                class="mt-1 block w-full"
                            />
                        </div>
                    </div>

                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input
                            v-model="modifica.is_active"
                            type="checkbox"
                            class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        Attivo
                    </label>

                    <div class="flex flex-wrap items-center gap-2">
                        <PrimaryButton
                            class="!px-3 !py-1 !text-xs"
                            :disabled="modifica.processing"
                            @click="salva(template)"
                        >
                            Salva
                        </PrimaryButton>
                        <SecondaryButton
                            class="!px-3 !py-1 !text-xs"
                            @click="inModifica = null"
                        >
                            Annulla
                        </SecondaryButton>
                        <DangerButton
                            class="!ml-auto !px-3 !py-1 !text-xs"
                            :disabled="modifica.processing"
                            @click="elimina(template)"
                        >
                            {{
                                template.uses > 0
                                    ? 'Disattiva'
                                    : 'Elimina'
                            }}
                        </DangerButton>
                    </div>

                    <!-- Si dice prima cosa succedera': un modello gia' usato
                         non si cancella, perche' le scadenze delle attivita'
                         esistenti smetterebbero di seguire la data di
                         riferimento. -->
                    <p
                        v-if="template.uses > 0"
                        class="text-xs text-amber-700"
                    >
                        {{ template.uses }} attività già create usano questo
                        modello: non verrà cancellato ma disattivato, così le
                        loro scadenze continuano a funzionare.
                    </p>
                </div>
            </li>
        </ul>

        <p v-else class="py-4 text-center text-sm text-gray-500">
            Nessun modello.
        </p>

        <p
            v-if="templates.length > 0"
            class="mt-2 text-xs text-gray-500"
        >
            Peso totale delle attività attive: {{ pesoTotale }} punti.
        </p>

        <form
            v-if="canManage && !readOnly"
            class="mt-4 space-y-3 rounded-md bg-gray-50 p-4"
            @submit.prevent="aggiungi"
        >
            <p class="text-sm font-medium text-gray-700">Aggiungi un'attività</p>

            <div>
                <InputLabel for="nuovo-titolo" value="Titolo" />
                <TextInput
                    id="nuovo-titolo"
                    v-model="form.title"
                    type="text"
                    class="mt-1 block w-full"
                    placeholder="Es. Raccolta dei preventivi"
                />
                <InputError :message="form.errors.title" class="mt-1" />
            </div>

            <div>
                <InputLabel for="nuova-descrizione" value="Descrizione" />
                <textarea
                    id="nuova-descrizione"
                    v-model="form.description"
                    rows="2"
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    placeholder="Cosa va fatto, e dove si trova quello che serve"
                ></textarea>
                <InputError :message="form.errors.description" class="mt-1" />
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <InputLabel for="nuova-categoria" value="Categoria" />
                    <TextInput
                        id="nuova-categoria"
                        v-model="form.category"
                        type="text"
                        class="mt-1 block w-full"
                    />
                </div>
                <div>
                    <InputLabel for="nuovo-peso" value="Peso" />
                    <TextInput
                        id="nuovo-peso"
                        v-model="form.weight"
                        type="number"
                        min="1"
                        max="100"
                        class="mt-1 block w-full"
                    />
                    <InputError :message="form.errors.weight" class="mt-1" />
                </div>
                <div>
                    <InputLabel for="nuovi-giorni" value="Giorni prima" />
                    <TextInput
                        id="nuovi-giorni"
                        v-model="form.days_before_reference"
                        type="number"
                        min="0"
                        max="730"
                        class="mt-1 block w-full"
                    />
                    <InputError
                        :message="form.errors.days_before_reference"
                        class="mt-1"
                    />
                </div>
            </div>

            <p class="text-xs text-gray-500">
                Il peso è in punti, non in ore: conta solo quanto un'attività
                pesa <em>rispetto alle altre</em>. I giorni si contano a
                ritroso dalla data di riferimento della pratica — la chiusura
                dello sportello, o il protocollo se già presentata.
            </p>

            <PrimaryButton :disabled="form.processing">Aggiungi</PrimaryButton>
        </form>
    </div>
</template>
