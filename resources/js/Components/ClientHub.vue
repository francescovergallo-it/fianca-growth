<script setup>
/*
 * Il centro di lavoro di un'azienda: tutte le sue sezioni da un posto solo,
 * con i numeri che dicono dove c'è qualcosa da fare.
 *
 * Prima la scheda del cliente portava solo ai progetti 4A; avvio, mandati,
 * scheda azienda e opportunità esistevano ma non erano raggiungibili, e per
 * invitare il cliente bisognava sapere che si fa dalla pagina Utenti.
 */
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    hub: { type: Object, required: true },
    projectsCount: { type: Number, required: true },
});

const plural = (n, one, many) => (n === 1 ? one : many);

const sections = computed(() => [
    {
        title: 'Avvio',
        text: props.hub.onboarding ? props.hub.onboarding.label : 'Non avviato: primo incontro e documenti base.',
        href: route('clients.onboarding.show', props.client.id),
        alert: !props.hub.onboarding,
    },
    {
        title: 'Scheda azienda',
        text: 'Bilanci, dimensione, de minimis, persone, collegate.',
        href: route('clients.profile.show', props.client.id),
    },
    {
        title: 'Bisogni e opportunità',
        text: props.hub.opportunities_to_review
            ? `${props.hub.opportunities_to_review} ${plural(props.hub.opportunities_to_review, 'bando proposto da valutare', 'bandi proposti da valutare')}`
            : props.hub.needs_open
              ? `${props.hub.needs_open} ${plural(props.hub.needs_open, 'bisogno aperto', 'bisogni aperti')}`
              : 'Registra cosa serve all\'azienda: il matcher cerca i bandi adatti.',
        href: route('clients.opportunities.index', props.client.id),
        alert: props.hub.opportunities_to_review > 0,
    },
    {
        title: 'Pratiche',
        text: props.hub.applications_total
            ? `${props.hub.applications_open} ${plural(props.hub.applications_open, 'aperta', 'aperte')} su ${props.hub.applications_total}`
            : 'Nessuna pratica di finanza agevolata.',
        href: props.hub.applications_total
            ? route('grant-applications.index', { client_id: props.client.id })
            : route('grant-applications.create', { client_id: props.client.id }),
        action: props.hub.applications_total ? null : 'Apri una pratica',
    },
    {
        title: 'Progetti 4A',
        text: props.projectsCount
            ? `${props.projectsCount} ${plural(props.projectsCount, 'progetto', 'progetti')}: elenco qui sotto`
            : 'Nessun progetto del Metodo 4A.',
        href: route('projects.create', { client_id: props.client.id }),
        action: 'Nuovo progetto',
    },
    {
        title: 'Documenti',
        text: props.hub.document_requests_pending
            ? `${props.hub.documents} in archivio, ${props.hub.document_requests_pending} ${plural(props.hub.document_requests_pending, 'richiesta in attesa', 'richieste in attesa')}`
            : `${props.hub.documents} in archivio`,
        href: route('clients.documents.index', props.client.id),
        alert: props.hub.document_requests_pending > 0,
    },
    {
        title: 'Mandati',
        text: props.hub.mandates ? `${props.hub.mandates} ${plural(props.hub.mandates, 'mandato', 'mandati')}` : 'Nessun mandato registrato.',
        href: route('clients.mandates.index', props.client.id),
    },
]);

const access = computed(() => {
    if (props.hub.client_users) {
        return `${props.hub.client_users} ${plural(props.hub.client_users, 'persona entra', 'persone entrano')} nell'area cliente.`;
    }
    if (props.hub.invitations_pending) {
        return 'Invito mandato, non ancora accettato.';
    }
    return 'Nessuno dell\'azienda entra ancora nell\'area cliente.';
});
</script>

<template>
    <section class="rounded-lg border border-fianca-bordo bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3">
            <h3 class="font-display text-sm font-extrabold uppercase tracking-wide text-fianca-blu">Lavoro su questa azienda</h3>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <span class="text-gray-600">{{ access }}</span>
                <!-- Con l'identità dall'hub l'invito parte dal cruscotto FIANCA. -->
                <a
                    v-if="hub.can_invite && !hub.client_users && $page.props.hubAccesso"
                    :href="$page.props.hubAccesso.persone"
                    target="_blank"
                    rel="noopener"
                    class="rounded-md bg-fianca-blu px-3 py-1.5 font-semibold text-white hover:bg-[#0E1C30]"
                >
                    Invita dal cruscotto FIANCA
                </a>
                <Link
                    v-else-if="hub.can_invite && !hub.client_users"
                    :href="`${route('users.index')}?invita=${client.id}#invito`"
                    class="rounded-md bg-fianca-blu px-3 py-1.5 font-semibold text-white hover:bg-[#0E1C30]"
                >
                    {{ hub.invitations_pending ? 'Manda un altro invito' : 'Invita nell\'area cliente' }}
                </Link>
            </div>
        </div>

        <div class="grid gap-px bg-gray-100 sm:grid-cols-2 lg:grid-cols-4">
            <Link
                v-for="section in sections"
                :key="section.title"
                :href="section.href"
                class="group bg-white p-4 hover:bg-growth-50"
            >
                <div class="flex items-center gap-2">
                    <span class="text-sm font-semibold text-fianca-blu group-hover:underline">{{ section.title }}</span>
                    <span v-if="section.alert" class="h-2 w-2 rounded-full bg-amber-600" aria-label="C'è qualcosa da fare" />
                </div>
                <p class="mt-1 text-xs text-gray-600">{{ section.text }}</p>
                <p v-if="section.action" class="mt-2 text-xs font-semibold text-growth-700">{{ section.action }} →</p>
            </Link>
        </div>
    </section>
</template>
