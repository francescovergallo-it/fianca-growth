<script setup>
/*
 * Come avvisare il cliente, e con quali parole.
 *
 * Il testo c'è solo dove l'avviso lo propone il sistema: altrove il messaggio
 * lo si è già scritto lì accanto.
 */
const notice = defineModel('notice', { type: String, default: 'platform_email' });
const text = defineModel('text', { type: String, default: null });

defineProps({ textError: { type: String, default: null } });
</script>

<template>
    <div class="space-y-2 text-sm text-gray-800">
        <label v-if="text !== null" class="block">
            <span class="font-medium">Testo che il cliente legge</span>
            <textarea
                v-model="text"
                rows="3"
                maxlength="1000"
                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-growth-700 focus:ring-growth-700"
            ></textarea>
            <span v-if="textError" class="text-red-700">{{ textError }}</span>
        </label>
        <p class="font-medium">Come avvisare il cliente</p>
        <label class="flex items-center gap-2">
            <input v-model="notice" type="radio" value="platform" class="border-gray-300 text-growth-700" />
            Solo in piattaforma
        </label>
        <label class="flex items-center gap-2">
            <input v-model="notice" type="radio" value="platform_email" class="border-gray-300 text-growth-700" />
            In piattaforma e nel prossimo riepilogo email
        </label>
        <p class="text-xs text-gray-600">L'email dice solo che ci sono novità: il contenuto si legge nell'area cliente.</p>
    </div>
</template>
