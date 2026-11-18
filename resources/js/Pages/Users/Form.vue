<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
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
    password: '',
    role: props.user?.role ?? 'editor',
    client_id: props.user?.client_id ?? '',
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

const toggleAssignment = (clientId) => {
    const index = form.assigned_client_ids.indexOf(clientId);
    if (index === -1) {
        form.assigned_client_ids.push(clientId);
        return;
    }
    form.assigned_client_ids.splice(index, 1);
};

const submit = () => {
    if (props.mode === 'edit') {
        form.put(route('users.update', props.user.id));
        return;
    }
    form.post(route('users.store'));
};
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
                    <div>
                        <InputLabel for="password" :value="mode === 'edit' ? 'Password (lascia vuoto per non cambiare)' : 'Password'" />
                        <TextInput id="password" v-model="form.password" type="password" class="mt-1 block w-full" :required="mode === 'create'" />
                        <InputError class="mt-1" :message="form.errors.password" />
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
                        <InputLabel for="client_id" value="Azienda del cliente" />
                        <select id="client_id" v-model="form.client_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona azienda</option>
                            <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                        </select>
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
                                    @change="toggleAssignment(client.id)"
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
            </div>
        </div>
    </AuthenticatedLayout>
</template>
