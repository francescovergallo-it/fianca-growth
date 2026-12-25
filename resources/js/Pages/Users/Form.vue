<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    mode: { type: String, required: true },
    user: { type: Object, default: null },
    clients: { type: Array, required: true },
    roles: { type: Array, required: true },
    subRoles: { type: Array, default: () => [] },
});

const form = useForm({
    name: props.user?.name ?? '',
    email: props.user?.email ?? '',
    role: props.user?.role ?? 'editor',
    client_ids: props.user?.client_ids ?? [],
    client_sub_role: props.user?.client_sub_role ?? '',
    assigned_client_ids: props.user?.assigned_client_ids ?? [],
});

const selectedRoleDescription = computed(
    () => props.roles.find((item) => item.value === form.role)?.description ?? '',
);

// Quali ruoli hanno una lista di clienti assegnati lo dice il server
// (`needs_assignments` su ogni ruolo): un elenco scritto qui resterebbe
// indietro al primo ruolo nuovo.
const needsAssignments = computed(
    () => props.roles.find((item) => item.value === form.role)?.needs_assignments ?? false,
);

const toggle = (list, clientId) => {
    const index = list.indexOf(clientId);
    if (index === -1) {
        list.push(clientId);
        return;
    }
    list.splice(index, 1);
};

// Il link per la password: l'unico intervento dello studio su una password.
const linkForm = useForm({});
const sendPasswordLink = () => {
    linkForm.post(route('users.password-link', props.user.id), { preserveScroll: true });
};

const submit = () => {
    if (props.mode === 'edit') {
        form.put(route('users.update', props.user.id));
        return;
    }
    form.post(route('users.store'));
};

// Il permesso «Valida bandi», anche per un amministratore: non viene dal ruolo.
const toggleValidation = () =>
    router.post(route('users.grant-validation-permission', props.user.id), {}, { preserveScroll: true });

// Il permesso dedicato a timbri e firme: un atto a sé, registrato.
const toggleSignatures = () =>
    router.post(route('users.signature-permission', props.user.id), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="mode === 'edit' ? 'Modifica Utente' : 'Nuovo Utente'" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">
                {{ mode === 'edit' ? 'Modifica Utente' : 'Nuovo Utente' }}
            </h2>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-3xl sm:px-6 lg:px-8">
                <form class="space-y-4 rounded bg-white p-6 shadow" @submit.prevent="submit">
                    <div>
                        <InputLabel for="name" value="Nome" />
                        <TextInput id="name" v-model="form.name" class="mt-1 block w-full" required />
                        <InputError class="mt-1" :message="form.errors.name" />
                    </div>
                    <div>
                        <InputLabel for="email" value="Email" />
                        <TextInput id="email" v-model="form.email" type="email" class="mt-1 block w-full" required />
                        <InputError class="mt-1" :message="form.errors.email" />
                    </div>
                    <!--
                        La password non la sceglie chi crea l'utente: l'utente
                        riceve un link e la sceglie da solo. Lo studio al
                        massimo gli rimanda il link.
                    -->
                    <div class="rounded-md border border-fianca-bordo bg-fianca-carta px-4 py-3 text-sm text-gray-700">
                        <template v-if="$page.props.hubAccesso && !user?.local_client">
                            <p class="font-medium text-fianca-blu">Password e accesso</p>
                            <p class="mt-1">
                                Nome, email, password e secondo fattore stanno sul profilo FIANCA della persona.
                                Se ha dimenticato la password la rimette da sola dalla pagina di accesso; per
                                togliere l'accesso si usa il cruscotto FIANCA. Qui decidi ruolo e azienda.
                            </p>
                            <a :href="$page.props.hubAccesso.persone" target="_blank" rel="noopener" class="mt-2 inline-block font-semibold underline">Le persone su FIANCA</a>
                        </template>
                        <template v-else-if="$page.props.hubAccesso && user?.local_client">
                            <p class="font-medium text-fianca-blu">Password e accesso</p>
                            <p class="mt-1">
                                È un cliente locale: accede con una password sua, scelta dall'invito, non dal
                                profilo FIANCA. Se l'ha dimenticata, invitalo di nuovo dall'elenco Utenti; per
                                togliergli l'accesso, eliminalo da lì.
                            </p>
                        </template>
                        <template v-else-if="mode === 'create'">
                            <p class="font-medium text-fianca-blu">Password</p>
                            <p class="mt-1">
                                La sceglie l'utente. Appena salvi gli mandiamo per email il link per
                                sceglierla (vale 72 ore).
                            </p>
                        </template>
                        <template v-else>
                            <p class="font-medium text-fianca-blu">Password</p>
                            <p class="mt-1">
                                La conosce solo l'utente. Se l'ha dimenticata, mandagli il link per
                                sceglierne una nuova.
                            </p>
                            <button
                                type="button"
                                class="mt-2 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                :disabled="linkForm.processing"
                                @click="sendPasswordLink"
                            >
                                Manda il link per la password
                            </button>
                        </template>
                    </div>
                    <div>
                        <InputLabel for="role" value="Livello utente" />
                        <select id="role" v-model="form.role" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option v-for="item in roles" :key="item.value" :value="item.value">{{ item.label }}</option>
                        </select>
                        <p v-if="selectedRoleDescription" class="mt-1 text-xs text-gray-500">{{ selectedRoleDescription }}</p>
                        <InputError class="mt-1" :message="form.errors.role" />
                    </div>
                    <div v-if="form.role === 'client'">
                        <InputLabel value="Aziende del cliente" />
                        <p class="mt-1 text-xs text-gray-500">
                            Di solito una. Con più aziende, la persona sceglie in alto
                            quale aprire: pratiche e documenti restano separati.
                        </p>
                        <div v-if="clients.length === 0" class="mt-2 text-sm text-gray-500">
                            Nessun cliente presente in anagrafica.
                        </div>
                        <div v-else class="mt-2 max-h-64 space-y-1 overflow-y-auto rounded border border-gray-200 p-3">
                            <label
                                v-for="client in clients"
                                :key="client.id"
                                class="flex items-center gap-2 text-sm text-gray-700"
                            >
                                <input
                                    type="checkbox"
                                    class="rounded border-gray-300"
                                    :checked="form.client_ids.includes(client.id)"
                                    @change="toggle(form.client_ids, client.id)"
                                />
                                {{ client.company_name }}
                            </label>
                        </div>
                        <InputError class="mt-1" :message="form.errors.client_id" />
                    </div>

                    <div v-if="form.role === 'client' && subRoles.length">
                        <InputLabel for="client_sub_role" value="Profilo nell'azienda (facoltativo)" />
                        <select id="client_sub_role" v-model="form.client_sub_role" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Non specificato</option>
                            <option v-for="item in subRoles" :key="item.value" :value="item.value">{{ item.label }}</option>
                        </select>
                        <p class="mt-1 text-xs text-gray-500">
                            Predisposizione per l'Area Cliente: in questa fase non cambia i permessi.
                        </p>
                        <InputError class="mt-1" :message="form.errors.client_sub_role" />
                    </div>

                    <div v-if="needsAssignments">
                        <InputLabel value="Clienti assegnati" />
                        <p class="mt-1 text-xs text-gray-500">
                            Questo utente vedrà soltanto i clienti selezionati. Senza
                            nessuna selezione non accede a nessun dato.
                        </p>
                        <div v-if="clients.length === 0" class="mt-2 text-sm text-gray-500">
                            Nessun cliente presente in anagrafica.
                        </div>
                        <div v-else class="mt-2 max-h-64 space-y-1 overflow-y-auto rounded border border-gray-200 p-3">
                            <label
                                v-for="client in clients"
                                :key="client.id"
                                class="flex items-center gap-2 text-sm text-gray-700"
                            >
                                <input
                                    type="checkbox"
                                    class="rounded border-gray-300"
                                    :checked="form.assigned_client_ids.includes(client.id)"
                                    @change="toggle(form.assigned_client_ids, client.id)"
                                />
                                {{ client.company_name }}
                            </label>
                        </div>
                        <InputError class="mt-1" :message="form.errors.assigned_client_ids" />
                    </div>
                    <div class="flex items-center gap-3">
                        <PrimaryButton :disabled="form.processing">{{ mode === 'edit' ? 'Salva modifiche' : 'Crea utente' }}</PrimaryButton>
                        <Link :href="route('users.index')" class="text-sm text-gray-600 hover:underline">Annulla</Link>
                    </div>
                </form>

                <p v-if="$page.props.flash?.success" class="mt-6 rounded-md bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">
                    {{ $page.props.flash.success }}
                </p>
                <p v-if="$page.props.flash?.error" class="mt-6 rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">
                    {{ $page.props.flash.error }}
                </p>

                <div v-if="mode === 'edit' && user && user.can_write" class="mt-6 rounded-lg bg-white p-6 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-800">Valida bandi</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Chi ha questo permesso conferma che i dati di un bando sono stati controllati sul bando
                        ufficiale. Non viene dal ruolo: anche un amministratore deve darselo.
                    </p>
                    <p class="mt-2 text-sm">
                        Oggi: <strong>{{ user.can_validate_grants ? 'concesso' : 'non concesso' }}</strong>
                    </p>
                    <button
                        type="button"
                        class="mt-3 rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        @click="toggleValidation"
                    >
                        {{ user.can_validate_grants ? 'Togli il permesso' : 'Concedi il permesso' }}
                    </button>
                </div>

                <div
                    v-if="mode === 'edit' && user && user.role !== 'client' && $page.props.auth?.can?.signatures_module"
                    class="mt-6 rounded-lg bg-white p-6 shadow-sm"
                >
                    <h3 class="text-sm font-semibold text-gray-800">Timbri e firme dei clienti</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Permesso dedicato: chi lo ha può vedere e applicare timbro e firma grafica dei clienti
                        a moduli della piattaforma, sempre con una delega in vigore e una conferma per ogni uso.
                        Non viene dal ruolo, nemmeno per l'amministrazione.
                    </p>
                    <p class="mt-2 text-sm">
                        Oggi: <strong>{{ user.can_use_client_signatures ? 'concesso' : 'non concesso' }}</strong>
                    </p>
                    <button
                        type="button"
                        class="mt-3 rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        @click="toggleSignatures"
                    >
                        {{ user.can_use_client_signatures ? 'Togli il permesso' : 'Concedi il permesso' }}
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
