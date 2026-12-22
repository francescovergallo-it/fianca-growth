<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

const props = defineProps({
    logs: { type: Object, required: true },
    filters: { type: Object, required: true },
    actions: { type: Array, required: true },
    users: { type: Array, required: true },
    clients: { type: Array, required: true },
});

const form = reactive({ ...props.filters });

// Le azioni si presentano raggruppate per categoria: l'elenco piatto è
// troppo lungo per essere scorribile.
const actionsByCategory = computed(() => {
    const groups = {};
    props.actions.forEach((action) => {
        groups[action.category] = groups[action.category] || [];
        groups[action.category].push(action);
    });
    return groups;
});

const applyFilters = () => {
    const query = {};
    Object.entries(form).forEach(([key, value]) => {
        if (value !== '' && value !== null) {
            query[key] = value;
        }
    });
    router.get(route('audit.index'), query, { preserveState: true, preserveScroll: true });
};

const resetFilters = () => {
    Object.keys(form).forEach((key) => {
        form[key] = '';
    });
    router.get(route('audit.index'));
};

const metaSummary = (meta) => {
    if (!meta) return '';
    return Object.entries(meta)
        .map(([key, value]) => `${key}: ${Array.isArray(value) ? value.join(', ') : value}`)
        .join(' · ');
};
</script>

<template>
    <Head title="Registro azioni" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Registro azioni</h2>
                <p class="text-sm text-gray-500">{{ logs.total }} voci</p>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-4 sm:px-6 lg:px-8">
                <div class="rounded bg-white p-4 shadow">
                    <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                        <div class="lg:col-span-2">
                            <InputLabel for="action" value="Azione" />
                            <select id="action" v-model="form.action" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                <option value="">Tutte</option>
                                <optgroup v-for="(items, category) in actionsByCategory" :key="category" :label="category">
                                    <option v-for="item in items" :key="item.value" :value="item.value">
                                        {{ item.label }}
                                    </option>
                                </optgroup>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="user_id" value="Utente" />
                            <select id="user_id" v-model="form.user_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                <option value="">Tutti</option>
                                <option v-for="user in users" :key="user.id" :value="user.id">{{ user.name }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="client_id" value="Cliente" />
                            <select id="client_id" v-model="form.client_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                <option value="">Tutti</option>
                                <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.name }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel for="from" value="Dal" />
                            <TextInput id="from" v-model="form.from" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="$page.props.errors.from" />
                        </div>
                        <div>
                            <InputLabel for="to" value="Al" />
                            <TextInput id="to" v-model="form.to" type="date" min="1900-01-01" max="9999-12-31" class="mt-1 block w-full" />
                            <InputError class="mt-2" :message="$page.props.errors.to" />
                        </div>
                        <div class="sm:col-span-2 lg:col-span-4">
                            <InputLabel for="search" value="Cerca (email, IP)" />
                            <TextInput id="search" v-model="form.search" type="text" class="mt-1 block w-full" />
                        </div>
                        <div class="flex items-end gap-2 sm:col-span-3 lg:col-span-2">
                            <PrimaryButton type="button" @click="applyFilters">Filtra</PrimaryButton>
                            <SecondaryButton type="button" @click="resetFilters">Azzera</SecondaryButton>
                        </div>
                    </div>
                </div>

                <div class="overflow-x-auto rounded bg-white shadow">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Data e ora</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Azione</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Chi</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Oggetto</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Cliente</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">IP</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Dettagli</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr v-for="log in logs.data" :key="log.id">
                                <td class="whitespace-nowrap px-4 py-2 text-sm text-gray-700">{{ log.at }}</td>
                                <td class="px-4 py-2 text-sm">
                                    <span :class="log.sensitive ? 'font-medium text-amber-800' : 'text-gray-900'">
                                        {{ log.action_label }}
                                    </span>
                                    <span class="ml-1 text-xs text-gray-400">{{ log.category }}</span>
                                </td>
                                <td class="px-4 py-2 text-sm text-gray-700">
                                    {{ log.actor }}
                                    <span v-if="log.actor_email && log.actor_email !== log.actor" class="block text-xs text-gray-400">
                                        {{ log.actor_email }}
                                    </span>
                                </td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ log.subject || '—' }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ log.client || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-xs text-gray-500">{{ log.ip || '—' }}</td>
                                <td class="px-4 py-2 text-xs text-gray-600">{{ metaSummary(log.meta) || '—' }}</td>
                            </tr>
                            <tr v-if="logs.data.length === 0">
                                <td colspan="7" class="px-4 py-6 text-center text-sm text-gray-500">
                                    Nessuna voce corrisponde ai filtri.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="logs.links && logs.links.length > 3" class="flex flex-wrap gap-1">
                    <component
                        :is="link.url ? Link : 'span'"
                        v-for="(link, index) in logs.links"
                        :key="index"
                        :href="link.url"
                        class="rounded px-3 py-1 text-sm"
                        :class="[
                            link.active ? 'bg-indigo-600 text-white' : 'bg-white text-gray-700 shadow',
                            link.url ? 'hover:bg-indigo-50' : 'opacity-50',
                        ]"
                        v-html="link.label"
                    />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
