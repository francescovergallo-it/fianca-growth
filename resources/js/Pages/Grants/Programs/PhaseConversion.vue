<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({ preview: { type: Object, required: true } });

const flashError = computed(() => usePage().props.flash?.error || '');
const form = useForm({});

const apply = () =>
    form
        .transform(() => ({ token: props.preview.token }))
        .post(route('grant-programs.phases.apply'), { preserveScroll: true });

const toReview = computed(
    () =>
        props.preview.programs.flatMap((p) => p.rows).filter((row) => row.review).length +
        props.preview.applications.flatMap((a) => a.review).length,
);
</script>

<template>
    <Head title="Documenti per fase" />
    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Passaggio ai documenti per fase</h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <p v-if="flashError" class="rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">
                    {{ flashError }}
                </p>

                <div v-if="preview.empty" class="rounded-lg bg-white p-6 text-sm text-gray-700 shadow-sm">
                    Non c'è niente da convertire: bandi e pratiche usano già le fasi.
                    <Link :href="route('grant-programs.index')" class="font-medium text-growth-700 underline">Torna ai bandi</Link>
                </div>

                <template v-else>
                    <div class="space-y-3 rounded-lg bg-white p-6 text-sm text-gray-800 shadow-sm">
                        <p>
                            Questa è un'anteprima: finché non premi «Applica» non cambia niente. File, note e collegamenti
                            restano al loro posto.
                        </p>
                        <p>
                            I documenti di «Valutazione» passano a «Domanda»: quelli obbligatori serviranno per presentare
                            la domanda. Sulle pratiche non ancora concesse il cliente vedrà solo la «Domanda».
                        </p>
                        <p v-if="toReview" class="font-medium text-amber-900">
                            {{ toReview === 1 ? 'Un documento resterà' : `${toReview} documenti resteranno` }} «da rivedere»:
                            li trovi segnati qui sotto.
                        </p>
                        <div class="flex flex-wrap gap-3 pt-2">
                            <PrimaryButton type="button" :disabled="form.processing" @click="apply">Applica</PrimaryButton>
                            <Link :href="route('grant-programs.index')"><SecondaryButton type="button">Non adesso</SecondaryButton></Link>
                        </div>
                    </div>

                    <section v-if="preview.programs.length" class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">Bandi ({{ preview.programs.length }})</h3>
                        <div v-for="program in preview.programs" :key="program.id" class="mt-4">
                            <h4 class="text-sm font-semibold text-gray-900">{{ program.name }}</h4>
                            <ul class="mt-1 divide-y divide-gray-100 text-sm">
                                <li v-for="row in program.rows" :key="row.id" class="grid gap-1 py-2 sm:grid-cols-[14rem_1fr]">
                                    <span class="text-gray-900">{{ row.document }}</span>
                                    <span class="text-gray-700">
                                        <span v-for="change in row.changes" :key="change" class="block">{{ change }}</span>
                                        <span v-if="row.review" class="block font-medium text-amber-900">Da rivedere: {{ row.review }}</span>
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </section>

                    <section v-if="preview.applications.length" class="rounded-lg bg-white p-6 shadow-sm">
                        <h3 class="text-base font-semibold text-gray-800">Pratiche ({{ preview.applications.length }})</h3>
                        <ul class="mt-2 divide-y divide-gray-100 text-sm">
                            <li v-for="item in preview.applications" :key="item.id" class="grid gap-1 py-2 sm:grid-cols-[14rem_1fr]">
                                <span>
                                    <Link :href="route('grant-applications.show', item.id)" class="font-medium text-growth-700 underline">{{ item.code }}</Link>
                                    <span class="block text-gray-600">{{ item.client }}</span>
                                </span>
                                <span class="text-gray-700">
                                    <span class="block">Fasi aperte: {{ item.open.join(', ') }}.</span>
                                    <span v-if="item.moved" class="block">
                                        {{ item.moved === 1 ? '1 documento passa' : `${item.moved} documenti passano` }} da «Valutazione» a «Domanda».
                                    </span>
                                    <span v-for="(row, index) in item.review" :key="index" class="block font-medium text-amber-900">
                                        Da rivedere, {{ row.document }}: {{ row.reason }}
                                    </span>
                                </span>
                            </li>
                        </ul>
                    </section>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
