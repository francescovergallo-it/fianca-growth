<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    users: { type: Object, required: true },
    invitations: { type: Array, default: () => [] },
    roles: { type: Array, default: () => [] },
    clients: { type: Array, default: () => [] },
    showTenant: { type: Boolean, default: false },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

// Dalla scheda cliente si arriva qui con ?invita=<id>: l'azienda e' gia'
// scelta, resta solo l'email.
const invitaCliente = new URLSearchParams(window.location.search).get('invita') || '';

const inviteForm = useForm({
    email: '',
    role: 'client',
    client_id: invitaCliente,
});

const sendInvite = () => {
    inviteForm.post(route('users.invitations.store'), {
        preserveScroll: true,
        onSuccess: () => inviteForm.reset('email', 'client_id'),
    });
};

const resendInvite = (id) => {
    router.post(route('users.invitations.resend', id), {}, { preserveScroll: true });
};

const revokeInvite = (id) => {
    if (!confirm('Annullare questo invito? Il link smetterà di funzionare.')) {
        return;
    }
    router.delete(route('users.invitations.destroy', id), { preserveScroll: true });
};

/*
 * Sblocco del secondo fattore di un collega.
 *
 * Al prossimo accesso dovra' riconfigurarlo: e' il gesto da fare quando
 * qualcuno ha perso il telefono e non ha i codici di recupero.
 */
const unlockTwoFactor = (user) => {
    if (
        confirm(
            `Sbloccare il secondo fattore di ${user.name}? Al prossimo accesso dovrà riconfigurarlo.`
        )
    ) {
        router.delete(route('users.two-factor.destroy', user.id), { preserveScroll: true });
    }
};

/*
 * Revoca del canale Telegram di un collega.
 *
 * Accanto allo sblocco del 2FA perche' e' lo stesso gesto: un telefono perso
 * si chiude da qui, senza cercare in due posti diversi.
 */
const revokeTelegram = (user) => {
    if (
        confirm(
            `Revocare il canale Telegram di ${user.name}? Per riaprirlo servirà un codice nuovo generato da ${user.name}.`
        )
    ) {
        router.delete(route('users.telegram.destroy', user.id), { preserveScroll: true });
    }
};

const removeUser = (id) => {
    if (!confirm('Confermi eliminazione utente?')) {
        return;
    }
    router.delete(route('users.destroy', id));
};

const statusClass = (status) => {
    switch (status) {
        case 'in attesa':
            return 'text-amber-700';
        case 'accettato':
            return 'text-green-700';
        default:
            return 'text-gray-500';
    }
};
</script>

<template>
    <Head title="Utenti" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Utenti</h2>
                <!-- Con l'identità dall'hub le persone si creano sul cruscotto FIANCA, come in Contract. -->
                <a
                    v-if="$page.props.hubAccesso"
                    :href="$page.props.hubAccesso.persone"
                    target="_blank"
                    rel="noopener"
                    class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white"
                >
                    Le persone su FIANCA
                </a>
                <Link v-else :href="route('users.create')" class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white">
                    Nuovo utente
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-6 sm:px-6 lg:px-8">
                <div v-if="flashSuccess" class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ flashSuccess }}</div>
                <div v-if="flashError" class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ flashError }}</div>

                <div class="overflow-hidden rounded bg-white shadow">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th
                                    v-if="showTenant"
                                    class="px-4 py-3 text-left text-xs uppercase text-gray-500"
                                >
                                    Studio
                                </th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Nome</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Email</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Ruolo</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Azienda / clienti assegnati</th>
                                <th class="px-4 py-3 text-left text-xs uppercase text-gray-500">Accessi</th>
                                <th class="px-4 py-3 text-right text-xs uppercase text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white">
                            <tr v-for="user in users.data" :key="user.id">
                                <td
                                    v-if="showTenant"
                                    class="px-4 py-3 text-sm text-gray-700"
                                >
                                    {{ user.tenant?.name }}
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-900">
                                    {{ user.name }}
                                    <span
                                        v-if="user.emergency_access"
                                        class="mt-1 block text-xs text-amber-700"
                                        title="Creato in Growth prima del collegamento a FIANCA: si usa solo se Growth viene scollegato."
                                    >
                                        Accesso di emergenza
                                    </span>
                                    <span v-if="user.must_change_password" class="ml-1 text-xs text-amber-700">
                                        (deve cambiare password)
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ user.email }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    <span :class="user.role ? 'text-gray-700' : 'text-amber-700'">{{ user.role_label }}</span>
                                </td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    <span v-if="user.companies.length">{{ user.companies.join(', ') }}</span>
                                    <span v-else-if="user.assigned_clients.length">
                                        {{ user.assigned_clients.map((item) => item.company_name).join(', ') }}
                                    </span>
                                    <span v-else-if="user.sees_all_clients" class="text-gray-500">tutti</span>
                                    <span v-else-if="user.needs_assignments" class="text-amber-700">
                                        nessun cliente assegnato
                                    </span>
                                    <span v-else class="text-gray-500">-</span>
                                </td>
                                <!--
                                    Secondo fattore e canale Telegram in
                                    elenco: sono i due accessi di una persona,
                                    e dopo un telefono perso si deve poter
                                    guardare chi ha cosa invece di chiederlo.
                                -->
                                <td class="px-4 py-3 text-sm">
                                    <div class="space-y-1">
                                        <div>
                                            <span
                                                v-if="user.two_factor_pending"
                                                class="text-xs font-medium text-amber-700"
                                                >2FA da configurare</span
                                            >
                                            <span
                                                v-else-if="user.two_factor_enabled"
                                                class="text-xs text-emerald-700"
                                                >2FA attivo</span
                                            >
                                            <span v-else class="text-xs text-gray-500">2FA non richiesto</span>

                                            <button
                                                v-if="user.two_factor_enabled"
                                                type="button"
                                                class="ml-2 text-xs text-indigo-600 hover:underline"
                                                @click="unlockTwoFactor(user)"
                                            >
                                                sblocca
                                            </button>
                                        </div>

                                        <div v-if="user.telegram">
                                            <span
                                                class="text-xs"
                                                :class="user.telegram.active ? 'text-emerald-700' : 'text-amber-700'"
                                            >
                                                Telegram {{ user.telegram.chat || 'collegato' }}
                                                <span v-if="!user.telegram.active">(scaduto)</span>
                                            </span>
                                            <button
                                                type="button"
                                                class="ml-2 text-xs text-rose-700 hover:underline"
                                                @click="revokeTelegram(user)"
                                            >
                                                revoca
                                            </button>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-right text-sm">
                                    <Link :href="route('users.edit', user.id)" class="text-indigo-600 hover:underline">Modifica</Link>
                                    <!-- Con l'hub lo staff si toglie dal cruscotto FIANCA (il server rifiuta qui);
                                         il cliente locale invece vive solo in Growth e si elimina da qui. -->
                                    <DangerButton v-if="!$page.props.hubAccesso || user.local_client" class="ml-3" @click="removeUser(user.id)">Elimina</DangerButton>
                                </td>
                            </tr>
                            <tr v-if="users.data.length === 0">
                                <td colspan="6" class="px-4 py-6 text-center text-sm text-gray-500">Nessun utente disponibile.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Inviti</h3>
                    <div v-if="$page.props.hubAccesso" class="mt-1 space-y-2 text-sm text-gray-600">
                        <p>
                            Lo staff dello studio si aggiunge e si toglie sul cruscotto FIANCA: lì riceve
                            l'invito e sceglie la password, e al primo accesso compare in questo elenco.
                            I clienti finali, invece, li inviti qui sotto: restano dentro Growth.
                        </p>
                        <a :href="$page.props.hubAccesso.persone" target="_blank" rel="noopener" class="inline-block font-semibold text-growth-700 underline">
                            Apri le persone su FIANCA (staff)
                        </a>
                    </div>
                    <p v-else class="mt-1 text-sm text-gray-600">
                        La registrazione pubblica è disattivata. I clienti ricevono un
                        link firmato, valido una sola volta, con cui impostano la
                        password al primo accesso.
                    </p>

                    <form id="invito" class="mt-4 grid gap-3 sm:grid-cols-4 sm:items-end" @submit.prevent="sendInvite">
                        <div class="sm:col-span-2">
                            <InputLabel for="invite_email" value="Email" />
                            <TextInput id="invite_email" v-model="inviteForm.email" type="email" class="mt-1 block w-full" required />
                            <InputError class="mt-1" :message="inviteForm.errors.email" />
                        </div>
                        <!--
                            Con l'hub acceso da Growth si invitano solo i clienti: il
                            ruolo è fisso su Cliente (lo staff passa dal cruscotto). Con
                            l'hub spento si sceglie come prima.
                        -->
                        <div v-if="!$page.props.hubAccesso">
                            <InputLabel for="invite_role" value="Ruolo" />
                            <select id="invite_role" v-model="inviteForm.role" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                <option v-for="item in roles" :key="item.value" :value="item.value">{{ item.label }}</option>
                            </select>
                            <InputError class="mt-1" :message="inviteForm.errors.role" />
                        </div>
                        <div v-else>
                            <InputLabel value="Ruolo" />
                            <p class="mt-1 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700">Cliente</p>
                        </div>
                        <div v-if="inviteForm.role === 'client'">
                            <InputLabel for="invite_client" value="Azienda" />
                            <select id="invite_client" v-model="inviteForm.client_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm">
                                <option value="">Seleziona azienda</option>
                                <option v-for="client in clients" :key="client.id" :value="client.id">{{ client.company_name }}</option>
                            </select>
                            <InputError class="mt-1" :message="inviteForm.errors.client_id" />
                        </div>
                        <div class="sm:col-span-4">
                            <PrimaryButton :disabled="inviteForm.processing">Invia invito</PrimaryButton>
                        </div>
                    </form>

                    <table class="mt-6 min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs uppercase text-gray-500">Email</th>
                                <th class="px-4 py-2 text-left text-xs uppercase text-gray-500">Ruolo</th>
                                <th class="px-4 py-2 text-left text-xs uppercase text-gray-500">Azienda</th>
                                <th class="px-4 py-2 text-left text-xs uppercase text-gray-500">Stato</th>
                                <th class="px-4 py-2 text-left text-xs uppercase text-gray-500">Scade il</th>
                                <th class="px-4 py-2 text-right text-xs uppercase text-gray-500">Azioni</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr v-for="invitation in invitations" :key="invitation.id">
                                <td class="px-4 py-2 text-sm text-gray-900">{{ invitation.email }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ invitation.role_label }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ invitation.company_name || '-' }}</td>
                                <td class="px-4 py-2 text-sm" :class="statusClass(invitation.status)">{{ invitation.status }}</td>
                                <td class="px-4 py-2 text-sm text-gray-700">{{ invitation.expires_at }}</td>
                                <td class="px-4 py-2 text-right text-sm">
                                    <button
                                        v-if="invitation.can_resend"
                                        type="button"
                                        class="text-indigo-600 hover:underline"
                                        @click="resendInvite(invitation.id)"
                                    >
                                        Rinvia
                                    </button>
                                    <button
                                        v-if="invitation.can_resend"
                                        type="button"
                                        class="ml-3 text-red-600 hover:underline"
                                        @click="revokeInvite(invitation.id)"
                                    >
                                        Annulla
                                    </button>
                                    <span v-else class="text-gray-400">-</span>
                                </td>
                            </tr>
                            <tr v-if="invitations.length === 0">
                                <td colspan="6" class="px-4 py-6 text-center text-sm text-gray-500">Nessun invito inviato.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
