<script setup>
/*
 * La data che serve per sapere fino a quando un documento è valido.
 *
 * Si chiede solo ai tipi che scadono, e una sola: la data del documento quando
 * la durata è fissa (visura, DURC), la scadenza quando è stampata sopra (carta
 * d'identità).
 */
import { useId } from 'vue';

defineProps({
    form: { type: Object, required: true },
    // 'document_date', 'expires_at' oppure null se il tipo non scade.
    needed: { type: String, default: null },
});

const id = useId();
const today = new Date().toLocaleDateString('sv-SE');
</script>

<template>
    <div v-if="needed === 'document_date'">
        <label :for="id" class="block text-sm font-medium text-gray-700">
            Data scritta sul documento
        </label>
        <input
            :id="id"
            v-model="form.document_date"
            type="date"
            min="1900-01-01"
            :max="today"
            required
            class="mt-1 block w-full rounded-lg border-gray-300 py-3 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
        />
        <p class="mt-1 text-sm text-gray-600">
            Ci serve per sapere fino a quando è valido.
        </p>
        <p v-if="form.errors.document_date" class="mt-1 text-sm text-red-600">
            {{ form.errors.document_date }}
        </p>
    </div>

    <div v-else-if="needed === 'expires_at'">
        <label :for="id" class="block text-sm font-medium text-gray-700">
            Scadenza scritta sul documento
        </label>
        <input
            :id="id"
            v-model="form.expires_at"
            type="date"
            min="1900-01-01"
            max="9999-12-31"
            :required="!form.has_no_expiry"
            :disabled="form.has_no_expiry"
            class="mt-1 block w-full rounded-lg border-gray-300 py-3 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:bg-gray-100"
        />
        <label class="mt-2 flex items-center gap-2 text-sm text-gray-700">
            <input
                v-model="form.has_no_expiry"
                type="checkbox"
                class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                @change="form.expires_at = ''"
            />
            Questo documento non ha una scadenza
        </label>
        <p v-if="form.errors.expires_at" class="mt-1 text-sm text-red-600">
            {{ form.errors.expires_at }}
        </p>
    </div>
</template>
