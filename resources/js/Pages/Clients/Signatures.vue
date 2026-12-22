<script setup>
/*
 * Deleghe, timbri e firme di un'azienda (§10, usi autorizzati il 27/11/2026).
 *
 * Tre parti: il registro delle deleghe, l'archivio cifrato di timbro e firma
 * grafica, e l'applicazione a un modulo generato dalla piattaforma. Chi non ha
 * il permesso dedicato vede che timbro e firma ci sono, non com'è fatto.
 */
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    delegations: { type: Array, required: true },
    assets: { type: Array, required: true },
    usages: { type: Array, required: true },
    applications: { type: Array, required: true },
    documents: { type: Array, required: true },
    staff: { type: Array, required: true },
    modules: { type: Object, required: true },
    kinds: { type: Object, required: true },
    can: { type: Object, required: true },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');
const formatDate = (v) => (v ? new Date(v).toLocaleDateString('it-IT') : '—');

// --- Deleghe ---
const showDelegation = ref(false);
const delegationForm = useForm({
    grantor_name: '',
    grantor_role: '',
    agent_user_id: '',
    agent_name: '',
    scope: '',
    limits: '',
    covers_signature_use: false,
    valid_from: '',
    valid_to: '',
    signed_document_id: '',
    grant_application_id: '',
});
const submitDelegation = () =>
    delegationForm.post(route('clients.signatures.delegations.store', props.client.id), {
        preserveScroll: true,
        onSuccess: () => {
            delegationForm.reset();
            showDelegation.value = false;
        },
    });

const revokeNote = ref({});
const revokeDelegation = (id) =>
    router.post(
        route('clients.signatures.delegations.revoke', [props.client.id, id]),
        { note: revokeNote.value[id] || '' },
        { preserveScroll: true },
    );

// --- Archivio ---
const assetForm = useForm({ kind: 'timbro', file: null });
const submitAsset = () =>
    assetForm.post(route('clients.signatures.assets.store', props.client.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => assetForm.reset(),
    });
const previewing = ref({});
const revokeAsset = (id) =>
    router.post(route('clients.signatures.assets.revoke', [props.client.id, id]), {}, { preserveScroll: true });

// --- Applicazione ---
const applyForm = useForm({
    grant_application_id: '',
    module: 'piano_investimenti',
    delegation_id: '',
    kinds: ['timbro'],
    confirm: false,
});
const selectedApplication = computed(() =>
    props.applications.find((a) => a.id === Number(applyForm.grant_application_id)),
);
const submitApply = () =>
    applyForm.post(route('clients.signatures.apply', props.client.id), {
        preserveScroll: true,
        onSuccess: () => {
            applyForm.confirm = false;
        },
    });
</script>

<template>
    <Head title="Deleghe, timbri e firme" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="text-xs uppercase tracking-wide text-gray-500">{{ client.company_name }}</p>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800">Deleghe, timbri e firme</h2>
                </div>
                <Link :href="route('clients.show', client.id)">
                    <SecondaryButton>Torna all'azienda</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ flashSuccess }}</div>
                <div v-if="flashError" class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">{{ flashError }}</div>

                <p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900">
                    Usi autorizzati dal parere legale: <strong>conservare</strong> timbro e firma grafica,
                    e <strong>apporli a moduli generati dalla piattaforma</strong> — con il permesso dedicato,
                    una delega in vigore che lo preveda e la conferma esplicita di chi applica. Ogni uso è
                    registrato. La firma digitale resta fuori: nessun PIN, OTP o credenziale qui.
                </p>

                <!-- ============ DELEGHE ============ -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-gray-800">Registro delle deleghe</h3>
                        <PrimaryButton v-if="can.update" type="button" @click="showDelegation = !showDelegation">
                            Nuova delega
                        </PrimaryButton>
                    </div>

                    <form v-if="showDelegation" class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="submitDelegation">
                        <div>
                            <InputLabel value="Chi delega (nome)" />
                            <TextInput v-model="delegationForm.grantor_name" class="mt-1 block w-full" />
                            <InputError :message="delegationForm.errors.grantor_name" />
                        </div>
                        <div>
                            <InputLabel value="Con quale ruolo" />
                            <TextInput v-model="delegationForm.grantor_role" class="mt-1 block w-full" placeholder="Legale rappresentante" />
                        </div>
                        <div>
                            <InputLabel value="A chi (persona dello studio)" />
                            <select v-model="delegationForm.agent_user_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">— scegli —</option>
                                <option v-for="u in staff" :key="u.id" :value="u.id">{{ u.name }}</option>
                            </select>
                            <InputError :message="delegationForm.errors.agent_name" />
                        </div>
                        <div>
                            <InputLabel value="Solo per una pratica (facoltativo)" />
                            <select v-model="delegationForm.grant_application_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">— tutte le pratiche dell'azienda —</option>
                                <option v-for="a in applications" :key="a.id" :value="a.id">{{ a.code }}</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Oggetto: che cosa autorizza" />
                            <textarea v-model="delegationForm.scope" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm"></textarea>
                            <InputError :message="delegationForm.errors.scope" />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Limiti (come scritti nell'atto)" />
                            <textarea v-model="delegationForm.limits" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm"></textarea>
                        </div>
                        <div>
                            <InputLabel value="Dal" />
                            <TextInput v-model="delegationForm.valid_from" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="delegationForm.errors.valid_from" />
                        </div>
                        <div>
                            <InputLabel value="Al" />
                            <TextInput v-model="delegationForm.valid_to" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full" />
                            <InputError :message="delegationForm.errors.valid_to" />
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="Atto firmato (in archivio)" />
                            <select v-model="delegationForm.signed_document_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">— non ancora: resta un appunto —</option>
                                <option v-for="d in documents" :key="d.id" :value="d.id">{{ d.title }}</option>
                            </select>
                            <InputError :message="delegationForm.errors.signed_document_id" />
                        </div>
                        <label class="flex items-start gap-2 text-sm text-gray-700 sm:col-span-2">
                            <input v-model="delegationForm.covers_signature_use" type="checkbox" class="mt-1 rounded border-gray-300" />
                            <span>L'atto autorizza espressamente l'uso di timbro e firma su moduli della piattaforma.</span>
                        </label>
                        <div class="sm:col-span-2">
                            <PrimaryButton :disabled="delegationForm.processing">Registra</PrimaryButton>
                        </div>
                    </form>

                    <p v-if="!delegations.length" class="mt-3 text-sm text-gray-500">Nessuna delega registrata.</p>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm">
                        <li v-for="d in delegations" :key="d.id" class="py-3">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <p class="font-medium text-gray-800">
                                        n. {{ d.id }} · {{ d.grantor_name }} <span v-if="d.grantor_role" class="text-gray-500">({{ d.grantor_role }})</span>
                                        → {{ d.agent_name }}
                                    </p>
                                    <p class="text-xs text-gray-600">{{ d.scope }}</p>
                                    <p v-if="d.limits" class="text-xs text-gray-500">Limiti: {{ d.limits }}</p>
                                    <p class="text-xs text-gray-500">
                                        {{ formatDate(d.valid_from) }} → {{ formatDate(d.valid_to) }}
                                        <span v-if="d.covers_signature_use"> · autorizza timbro e firma</span>
                                    </p>
                                    <p v-if="d.problem" class="text-xs text-amber-700">{{ d.problem }}</p>
                                </div>
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs"
                                    :class="d.in_force ? 'bg-emerald-50 text-emerald-800' : 'bg-gray-100 text-gray-600'"
                                >
                                    {{ d.in_force ? 'in vigore' : 'non utilizzabile' }}
                                </span>
                            </div>
                            <div v-if="can.update && d.in_force" class="mt-2 flex flex-wrap gap-2">
                                <TextInput v-model="revokeNote[d.id]" placeholder="Motivo della revoca" class="w-64 py-1 text-xs" />
                                <DangerButton type="button" @click="revokeDelegation(d.id)">Revoca</DangerButton>
                            </div>
                        </li>
                    </ul>
                </section>

                <!-- ============ ARCHIVIO ============ -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">Timbro e firma grafica (cifrati)</h3>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm">
                        <li v-for="a in assets" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2" :class="a.is_active ? '' : 'opacity-50'">
                            <div>
                                <span class="font-medium">{{ a.kind_label }}</span>
                                <span class="text-xs text-gray-500">
                                    · caricato {{ a.uploaded_via === 'cliente' ? "dall'impresa" : 'dallo studio' }} il {{ formatDate(a.uploaded_at) }}
                                    <span v-if="!a.is_active"> · revocato: {{ a.revoke_reason }}</span>
                                </span>
                            </div>
                            <div v-if="a.is_active" class="flex items-center gap-2">
                                <template v-if="can.use_signatures">
                                    <img
                                        v-if="previewing[a.id]"
                                        :src="route('clients.signatures.preview', [client.id, a.id])"
                                        alt="Anteprima"
                                        class="max-h-16 rounded border border-gray-200"
                                    />
                                    <SecondaryButton v-else type="button" @click="previewing[a.id] = true">Anteprima</SecondaryButton>
                                </template>
                                <DangerButton v-if="can.update" type="button" @click="revokeAsset(a.id)">Revoca</DangerButton>
                            </div>
                        </li>
                    </ul>
                    <p v-if="!assets.length" class="mt-2 text-sm text-gray-500">L'impresa non ha caricato né timbro né firma.</p>

                    <form v-if="can.use_signatures" class="mt-4 flex flex-wrap items-end gap-2" @submit.prevent="submitAsset">
                        <div>
                            <InputLabel value="Carica per conto dell'impresa" />
                            <select v-model="assetForm.kind" class="mt-1 rounded-md border-gray-300 text-sm">
                                <option v-for="(label, value) in kinds" :key="value" :value="value">{{ label }}</option>
                            </select>
                        </div>
                        <input type="file" accept="image/png,image/jpeg" class="text-sm" @input="assetForm.file = $event.target.files[0]" />
                        <PrimaryButton :disabled="assetForm.processing || !assetForm.file">Carica</PrimaryButton>
                        <InputError :message="assetForm.errors.file" />
                    </form>
                </section>

                <!-- ============ APPLICAZIONE ============ -->
                <section v-if="can.use_signatures" class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">Applica a un modulo</h3>
                    <form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="submitApply">
                        <div>
                            <InputLabel value="Pratica" />
                            <select v-model="applyForm.grant_application_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">— scegli —</option>
                                <option v-for="a in applications" :key="a.id" :value="a.id">{{ a.code }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel value="Modulo" />
                            <select v-model="applyForm.module" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option v-for="(label, value) in modules" :key="value" :value="value">{{ label }}</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <InputLabel value="In base alla delega" />
                            <select v-model="applyForm.delegation_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                <option value="">— scegli —</option>
                                <option v-for="d in selectedApplication?.delegations || []" :key="d.id" :value="d.id">{{ d.label }}</option>
                            </select>
                            <p v-if="selectedApplication && !selectedApplication.delegations.length" class="mt-1 text-xs text-amber-700">
                                Nessuna delega in vigore intestata a te che autorizzi timbro e firma per questa pratica.
                            </p>
                        </div>
                        <div class="flex gap-4 text-sm sm:col-span-2">
                            <label v-for="(label, value) in kinds" :key="value" class="flex items-center gap-1">
                                <input v-model="applyForm.kinds" type="checkbox" :value="value" class="rounded border-gray-300" /> {{ label }}
                            </label>
                        </div>
                        <label class="flex items-start gap-2 text-sm text-gray-700 sm:col-span-2">
                            <input v-model="applyForm.confirm" type="checkbox" class="mt-1 rounded border-gray-300" />
                            <span>
                                Confermo di apporre timbro e/o firma dell'impresa su questo modulo, in base alla delega
                                scelta. L'uso viene registrato a mio nome.
                            </span>
                        </label>
                        <InputError :message="applyForm.errors.confirm" class="sm:col-span-2" />
                        <div class="sm:col-span-2">
                            <PrimaryButton :disabled="applyForm.processing || !applyForm.confirm || !applyForm.delegation_id">
                                Genera il modulo con timbro e firma
                            </PrimaryButton>
                        </div>
                    </form>
                </section>

                <!-- ============ REGISTRO DEGLI USI ============ -->
                <section class="rounded-lg bg-white p-4 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">Registro degli usi</h3>
                    <p v-if="!usages.length" class="mt-2 text-sm text-gray-500">Nessun uso.</p>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm">
                        <li v-for="u in usages" :key="u.id" class="py-2">
                            {{ u.kind }} su «{{ u.module }}» · {{ u.used_by }} · {{ formatDate(u.used_at) }}
                            <span class="text-xs text-gray-500">(delega n. {{ u.delegation_id }})</span>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
