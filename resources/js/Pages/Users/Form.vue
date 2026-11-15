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
});

const form = useForm({
    name: props.user?.name ?? '',
    email: props.user?.email ?? '',
    password: '',
    role: props.user?.role ?? 'editor',
    client_id: props.user?.client_id ?? '',
});

const selectedRoleDescription = computed(
    () => props.roles.find((item) => item.value === form.role)?.description ?? '',
);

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
                        <InputLabel for="client_id" value="Cliente associato" />
                        <select id="client_id" v-model="form.client_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
                            <option value="">Seleziona cliente</option>
                            <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                        </select>
                        <InputError class="mt-1" :message="form.errors.client_id" />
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
