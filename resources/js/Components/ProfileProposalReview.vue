<script setup>
/*
 * I dati proposti dal cliente, accanto a quelli in scheda.
 *
 * Una casella per riga: si può accettare il telefono e rifiutare l'ATECO.
 */
import { computed } from 'vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps({
    clientId: { type: Number, required: true },
    proposal: { type: Object, required: true },
    canReview: { type: Boolean, default: false },
});

const form = useForm({
    accepted: props.proposal.rows.map((row) => row.field),
    revision: props.proposal.revision,
    note: '',
});

const show = (field, value) =>
    field === 'share_capital' && value !== null
        ? Number(value).toLocaleString('it-IT', { style: 'currency', currency: 'EUR' })
        : value;

const refused = computed(() => props.proposal.rows.length - form.accepted.length);

const submit = () =>
    form.post(route('clients.profile-proposal.decide', [props.clientId, props.proposal.id]), {
        preserveScroll: true,
    });
</script>

<template>
    <form class="rounded border border-amber-300 bg-white p-6 shadow" @submit.prevent="submit">
        <h3 class="text-base font-semibold text-gray-900">Dati proposti dal cliente</h3>
        <p class="mt-1 text-sm text-gray-600">
            Inviati da {{ proposal.submitted_by ?? 'un utente non più presente' }} il
            {{ new Date(proposal.submitted_at).toLocaleDateString('it-IT') }}. In scheda non è ancora cambiato niente:
            togli la spunta a quello che non va bene.
        </p>

        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-gray-500">
                    <tr>
                        <th class="w-10 py-2"><span class="sr-only">Accetta</span></th>
                        <th class="py-2 pr-4 font-medium">Dato</th>
                        <th class="py-2 pr-4 font-medium">In scheda</th>
                        <th class="py-2 font-medium">Proposto</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr v-for="row in proposal.rows" :key="row.field">
                        <td class="py-2">
                            <input
                                :id="`accetta-${row.field}`"
                                v-model="form.accepted"
                                type="checkbox"
                                :value="row.field"
                                :disabled="!canReview"
                                class="rounded border-gray-300"
                            />
                        </td>
                        <td class="py-2 pr-4">
                            <label :for="`accetta-${row.field}`" class="text-gray-700">{{ row.label }}</label>
                        </td>
                        <td class="py-2 pr-4 text-gray-500">{{ show(row.field, row.current) ?? 'vuoto' }}</td>
                        <td class="py-2 font-medium text-gray-900">{{ show(row.field, row.proposed) ?? 'da svuotare' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <template v-if="canReview">
            <div v-if="refused" class="mt-4">
                <label for="nota-dati" class="block text-sm font-medium text-gray-700">
                    Perché {{ refused === 1 ? 'un dato non va' : `${refused} dati non vanno` }} bene (lo legge il cliente)
                </label>
                <textarea id="nota-dati" v-model="form.note" rows="2" required maxlength="1000" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
            </div>
            <button
                type="submit"
                class="mt-4 rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50"
                :disabled="form.processing"
            >
                {{ refused === 0 ? 'Conferma tutti i dati' : form.accepted.length ? 'Conferma solo quelli spuntati' : 'Non accettare nessun dato' }}
            </button>
        </template>
    </form>
</template>
