<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import MoneyInput from '@/Components/MoneyInput.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { chapterLabel, chapterLimits } from '@/utils/grantRules';
import { parseItalianNumber } from '@/utils/number';

const props = defineProps({
    form: { type: Object, required: true },
    inUse: { type: Boolean, default: false },
});

const form = props.form;

const amount = (value) => (typeof value === 'number' ? value : parseItalianNumber(value));

const limits = (chapter) =>
    chapterLimits({
        ...chapter,
        min_amount: amount(chapter.min_amount),
        max_amount: amount(chapter.max_amount),
    });

const error = (index, field) => form.errors[`expense_categories.${index}.${field}`];

// Regole e intensità citano il capitolo per codice: se il codice cambia, lo seguono.
const setCode = (chapter, code) => {
    const old = chapter.code;
    const shared = form.expense_categories.some((c) => c !== chapter && c.code === old);

    chapter.code = code;

    if (!old || shared) return;

    form.rules.forEach((rule) => {
        rule.scope_category_codes = rule.scope_category_codes.map((c) => (c === old ? code : c));
    });
    form.aid_intensities.forEach((intensity) => {
        if (intensity.category_code === old) intensity.category_code = code;
    });
};

const add = () => {
    form.expense_categories.push({
        id: null,
        code: '',
        name: '',
        description: '',
        min_share_percent: '',
        max_share_percent: '',
        min_amount: '',
        max_amount: '',
        counts_toward_threshold: false,
        threshold_group: '',
        is_active: true,
    });
};
</script>

<template>
    <div class="space-y-4 rounded-lg bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="max-w-3xl">
                <h3 class="text-base font-semibold text-gray-800">Capitoli di spesa</h3>
                <p class="text-sm text-gray-500">
                    Qui si scrive quanto si può spendere in ogni capitolo. Quanto contributo spetta si scrive più
                    sotto, in «Intensità di aiuto».
                </p>
                <p v-if="inUse" class="mt-1 text-sm text-amber-800">
                    Il bando ha già delle pratiche: i codici non si cambiano più, i nomi sì.
                </p>
            </div>
            <SecondaryButton type="button" @click="add">Aggiungi capitolo</SecondaryButton>
        </div>

        <div
            v-for="(category, index) in form.expense_categories"
            :key="index"
            class="space-y-3 rounded-md border border-gray-200 p-4"
        >
            <p class="text-sm font-semibold text-gray-800">
                {{ chapterLabel(category) || 'Nuovo capitolo' }}
                <span v-if="limits(category)" class="block font-normal text-gray-600">{{ limits(category) }}</span>
            </p>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                <div>
                    <InputLabel :for="`cat_code_${index}`" value="Codice" />
                    <TextInput
                        :id="`cat_code_${index}`"
                        :model-value="category.code"
                        class="mt-1 block w-full font-mono read-only:bg-gray-100"
                        maxlength="50"
                        :readonly="inUse && Boolean(category.id)"
                        @update:model-value="setCode(category, $event)"
                    />
                    <InputError class="mt-1" :message="error(index, 'code')" />
                </div>
                <div class="sm:col-span-3">
                    <InputLabel :for="`cat_name_${index}`" value="Nome" />
                    <TextInput :id="`cat_name_${index}`" v-model="category.name" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="error(index, 'name')" />
                </div>
                <div class="sm:col-span-4">
                    <InputLabel :for="`cat_desc_${index}`" value="Descrizione: che cosa comprende" />
                    <textarea
                        :id="`cat_desc_${index}`"
                        v-model="category.description"
                        rows="2"
                        class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                    ></textarea>
                    <InputError class="mt-1" :message="error(index, 'description')" />
                </div>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <InputLabel :for="`cat_min_${index}`" value="Quota minima (% dell'investimento totale)" />
                    <TextInput :id="`cat_min_${index}`" v-model="category.min_share_percent" type="number" min="0" max="100" step="0.01" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="error(index, 'min_share_percent')" />
                </div>
                <div>
                    <InputLabel :for="`cat_max_${index}`" value="Quota massima (% dell'investimento totale)" />
                    <TextInput :id="`cat_max_${index}`" v-model="category.max_share_percent" type="number" min="0" max="100" step="0.01" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="error(index, 'max_share_percent')" />
                </div>
                <div>
                    <InputLabel :for="`cat_min_amount_${index}`" value="Spesa minima in euro" />
                    <MoneyInput :id="`cat_min_amount_${index}`" v-model="category.min_amount" :error="error(index, 'min_amount')" />
                </div>
                <div>
                    <InputLabel :for="`cat_amount_${index}`" value="Spesa massima in euro" />
                    <MoneyInput :id="`cat_amount_${index}`" v-model="category.max_amount" :error="error(index, 'max_amount')" />
                </div>
            </div>

            <div>
                <InputLabel :for="`cat_group_${index}`" value="Gruppo con limite comune (facoltativo)" />
                <TextInput
                    :id="`cat_group_${index}`"
                    v-model="category.threshold_group"
                    list="chapter-groups"
                    class="mt-1 block w-full sm:max-w-md"
                />
                <p class="mt-1 text-xs text-gray-500">
                    Serve quando il bando mette un limite alla somma di più capitoli. Esempio: «innovazione e marketing
                    insieme almeno il 10%». Scrivi lo stesso nome nei due capitoli, poi scegli il gruppo nella regola.
                </p>
            </div>

            <label class="flex items-center gap-2 text-sm">
                <Checkbox v-model:checked="category.is_active" />
                Attivo. Per togliere un capitolo leva la spunta: le spese già inserite restano al loro posto.
            </label>
        </div>

        <datalist id="chapter-groups">
            <option
                v-for="group in [...new Set(form.expense_categories.map((c) => c.threshold_group).filter(Boolean))]"
                :key="group"
                :value="group"
            />
        </datalist>
    </div>
</template>
