<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import NoticeList from '@/Components/NoticeList.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { formatEuro } from '@/utils/money';
import axios from 'axios';
import { ref, watch } from 'vue';

const props = defineProps({
    applicationId: { type: Number, required: true },
    planItems: { type: Array, required: true },
    chapters: { type: Array, required: true },
    canPropose: { type: Boolean, default: false },
});
const emit = defineEmits(['propose']);

const form = ref({ investment_plan_item_id: '', grant_expense_category_id: '', amount: '' });
const result = ref(null);
const error = ref('');
const busy = ref(false);

// Un risultato vecchio accanto a dati nuovi trarrebbe in inganno.
watch(form, () => (result.value = null), { deep: true });

const simulate = async () => {
    busy.value = true;
    error.value = '';
    try {
        result.value = (await axios.post(route('grant-applications.dossier.purchase.simulate', props.applicationId), form.value)).data;
    } catch (failure) {
        error.value = Object.values(failure.response?.data?.errors ?? {}).flat()[0] || failure.response?.data?.message || 'La simulazione non è riuscita: riprova.';
    } finally {
        busy.value = false;
    }
};

const propose = () => {
    const over = result.value.rows.filter((row) => row.available < 0).map((row) => -row.available);

    emit('propose', {
        type: 'cambio_categoria',
        to_grant_expense_category_id: result.value.category_id,
        amount: Math.max(...over, 0) || result.value.amount,
        description: `Più spesa su «${result.value.item || result.value.category}»: acquisto simulato di ${formatEuro(result.value.amount)}`,
    });
};
</script>

<template>
    <div>
        <form class="grid gap-3 sm:grid-cols-4" @submit.prevent="simulate">
            <div>
                <InputLabel for="sim_item" value="Voce del piano" />
                <select id="sim_item" v-model="form.investment_plan_item_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    <option value="">Non è nel piano</option>
                    <option v-for="item in planItems" :key="item.id" :value="item.id">{{ item.description }} ({{ formatEuro(item.planned_amount) }})</option>
                </select>
            </div>
            <div v-if="!form.investment_plan_item_id">
                <InputLabel for="sim_category" value="Capitolo" />
                <select id="sim_category" v-model="form.grant_expense_category_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                    <option value="">Scegli</option>
                    <option v-for="chapter in chapters" :key="chapter.id" :value="chapter.id">{{ chapter.name }}</option>
                </select>
            </div>
            <div>
                <InputLabel for="sim_amount" value="Quanto costa, senza IVA" />
                <MoneyInput id="sim_amount" v-model="form.amount" />
            </div>
            <div class="flex items-end"><PrimaryButton :disabled="busy">Simula l'acquisto</PrimaryButton></div>
        </form>
        <p v-if="error" class="mt-2 text-sm text-rose-700" role="alert">{{ error }}</p>

        <div v-if="result" class="mt-4 space-y-4 text-sm" role="status">
            <p class="font-medium" :class="result.notices.length ? 'text-amber-900' : 'text-emerald-800'">
                {{ result.notices.length ? 'Con questo acquisto qualcosa non torna.' : 'Con questo acquisto si resta nei limiti.' }}
            </p>
            <p v-if="!result.has_plan" class="text-gray-700">Il piano non c'è ancora: si controllano solo i limiti del bando.</p>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left">
                    <thead class="text-xs text-gray-600">
                        <tr>
                            <th class="py-1 pr-4">Limite</th>
                            <th class="py-1 pr-4 text-right">Importo massimo</th>
                            <th class="py-1 pr-4 text-right">Impegnato oggi</th>
                            <th class="py-1 pr-4 text-right">Con l'acquisto</th>
                            <th class="py-1 text-right">Resterebbe</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        <tr v-for="row in result.rows" :key="row.label">
                            <td class="py-2 pr-4">{{ row.label }}</td>
                            <td class="whitespace-nowrap py-2 pr-4 text-right">{{ formatEuro(row.limit) }}</td>
                            <td class="whitespace-nowrap py-2 pr-4 text-right">{{ formatEuro(row.before) }}</td>
                            <td class="whitespace-nowrap py-2 pr-4 text-right">{{ formatEuro(row.after) }}</td>
                            <td class="whitespace-nowrap py-2 text-right font-semibold" :class="row.available < 0 ? 'text-rose-700' : 'text-emerald-800'">{{ formatEuro(row.available) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <NoticeList v-if="result.notices.length" :notices="result.notices" />
            <p class="text-gray-700">
                Contributo (stima):
                <template v-if="result.aid.after.amount === null">non calcolabile. {{ result.aid.after.reason }}</template>
                <template v-else>da {{ formatEuro(result.aid.before.amount) }} a <strong>{{ formatEuro(result.aid.after.amount) }}</strong>.</template>
            </p>
            <SecondaryButton v-if="canPropose" type="button" @click="propose">Prepara una richiesta di variazione</SecondaryButton>
        </div>
    </div>
</template>
