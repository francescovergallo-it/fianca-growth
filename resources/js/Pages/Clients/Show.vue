<script setup>
import ClientHub from '@/Components/ClientHub.vue';
import ProfileProposalReview from '@/Components/ProfileProposalReview.vue';
import SizeDoubt from '@/Components/SizeDoubt.vue';
import DangerButton from '@/Components/DangerButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    client: {
        type: Object,
        required: true,
    },
    structure: { type: Object, required: true },
    headcount: { type: Object, required: true },
    size_doubt: { type: Object, default: null },
    profile_proposal: {
        type: Object,
        default: null,
    },
    can_review_profile: {
        type: Boolean,
        default: false,
    },
    projects_count: {
        type: Number,
        required: true,
    },
    associated_projects: {
        type: Array,
        required: true,
    },
    internal_notes: {
        type: Array,
        default: () => [],
    },
    hub: {
        type: Object,
        required: true,
    },
    notion: {
        type: Object,
        default: () => ({ available: false, sync_enabled: false, can_toggle: false }),
    },
});

/*
 * L'interruttore della sincronizzazione Notion.
 *
 * Sta qui, sulla scheda dell'azienda, e non nella pagina Integrazioni:
 * mandare i dati di un'azienda verso un servizio esterno e' una decisione su
 * quell'azienda, e si prende guardando la sua scheda.
 *
 * Spegnendolo le pagine gia' create si archiviano, quindi si chiede conferma:
 * e' un'azione che si vede su Notion.
 */
const toggleNotion = () => {
    const spegnimento = props.notion.sync_enabled;

    if (
        spegnimento &&
        !confirm(
            'Disattivando la sincronizzazione, le pagine di questa azienda su Notion ' +
                'vengono archiviate. Confermi?'
        )
    ) {
        return;
    }

    router.post(
        route('clients.notion.toggle', props.client.id),
        { enabled: !spegnimento },
        { preserveScroll: true }
    );
};

const formatDate = (value) =>
    value ? new Date(`${value}T00:00:00`).toLocaleDateString('it-IT') : null;

const remove = () => {
    if (confirm('Confermi l\'eliminazione del cliente?')) {
        router.delete(route('clients.destroy', props.client.id));
    }
};

const formatCurrency = (value) => {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    const numeric = Number.parseFloat(String(value));
    if (!Number.isFinite(numeric)) {
        return '-';
    }

    return `€ ${new Intl.NumberFormat('it-IT', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(numeric)}`;
};
</script>

<template>
    <Head :title="`Cliente ${client.company_name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ client.company_name }}</h2>
                <div class="flex items-center gap-3">
                    <Link
                        :href="route('projects.create', { client_id: client.id })"
                        class="rounded bg-blue-600 px-3 py-2 text-sm font-medium text-white hover:bg-blue-700"
                    >
                        Associa Progetto
                    </Link>
                    <Link
                        :href="route('clients.preview.start', client.id)"
                        method="post"
                        as="button"
                        class="text-sm text-blue-600 hover:underline"
                    >Visualizza come cliente</Link>
                    <Link :href="route('clients.edit', client.id)" class="text-sm text-blue-600 hover:underline">Modifica</Link>
                    <Link
                        v-if="$page.props.auth?.can?.signatures_module"
                        :href="route('clients.signatures.index', client.id)"
                        class="text-sm text-blue-600 hover:underline"
                    >Deleghe, timbri e firme</Link>
                    <DangerButton @click="remove">Elimina</DangerButton>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-4 sm:px-6 lg:px-8">
                <p v-if="$page.props.flash?.success" role="status" class="rounded bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ $page.props.flash.success }}</p>
                <p v-if="$page.props.flash?.error" role="alert" class="rounded bg-red-50 px-4 py-3 text-sm text-red-800">{{ $page.props.flash.error }}</p>

                <SizeDoubt v-if="size_doubt" :doubt="size_doubt" :can-fix="can_review_profile" />

                <ProfileProposalReview
                    v-if="profile_proposal"
                    :key="`${profile_proposal.id}-${profile_proposal.revision}`"
                    :client-id="client.id"
                    :proposal="profile_proposal"
                    :can-review="can_review_profile"
                />

                <ClientHub :client="client" :hub="hub" :projects-count="projects_count" />

                <div class="rounded bg-white p-6 shadow">
                    <dl class="grid grid-cols-1 gap-3 md:grid-cols-2">
                        <div><dt class="text-sm text-gray-500">Ragione sociale</dt><dd class="text-sm text-gray-900">{{ client.company_name }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Dimensione</dt><dd class="text-sm text-gray-900">{{ client.company_size }}</dd></div>
                        <div>
                            <dt class="text-sm text-gray-500">Addetti</dt>
                            <dd class="text-sm text-gray-900">
                                <template v-if="headcount.count === null">-</template>
                                <template v-else>{{ headcount.count.toLocaleString('it-IT') }}<template v-if="headcount.on"> al {{ formatDate(headcount.on) }}</template> ({{ headcount.source === 'visura' ? 'dalla visura' : 'scritti a mano' }})</template>
                            </dd>
                        </div>
                        <div><dt class="text-sm text-gray-500">Forma giuridica</dt><dd class="text-sm text-gray-900">{{ client.legal_form || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Settore</dt><dd class="text-sm text-gray-900">{{ structure.sector || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">P.IVA</dt><dd class="text-sm text-gray-900">{{ client.vat_number || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Codice fiscale</dt><dd class="text-sm text-gray-900">{{ client.fiscal_code || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">REA</dt><dd class="text-sm text-gray-900">{{ client.rea_number || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">PEC</dt><dd class="text-sm text-gray-900">{{ client.pec || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">ATECO</dt><dd class="text-sm text-gray-900">{{ client.ateco_code || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Descrizione ATECO</dt><dd class="text-sm text-gray-900">{{ client.ateco_description || structure.ateco[0]?.title || '-' }}</dd></div>
                        <div class="md:col-span-2">
                            <dt class="text-sm text-gray-500">Altri codici ATECO</dt>
                            <dd class="text-sm text-gray-900">
                                <template v-if="!structure.secondary_ateco.length">-</template>
                                <ul v-else class="space-y-0.5">
                                    <li v-for="c in structure.secondary_ateco" :key="c.code"><span class="font-medium">{{ c.code }}</span> {{ c.title ?? '' }}</li>
                                </ul>
                            </dd>
                        </div>
                        <div class="md:col-span-2"><dt class="text-sm text-gray-500">Di che cosa si occupa</dt><dd class="whitespace-pre-line text-sm text-gray-900">{{ client.activity_summary || '-' }}</dd></div>
                        <div class="md:col-span-2">
                            <dt class="text-sm text-gray-500">Amministratori e soci</dt>
                            <dd class="text-sm text-gray-900">
                                <template v-if="!structure.people.length">-</template>
                                <ul v-else class="space-y-0.5">
                                    <li v-for="(p, i) in structure.people" :key="i">
                                        <span class="font-medium">{{ p.name }}</span>, {{ p.roles }}<template v-if="p.shareholder">, {{ p.percent === null ? 'quota da indicare' : `${Number(p.percent).toLocaleString('it-IT', { maximumFractionDigits: 2 })}%` }}</template>
                                    </li>
                                </ul>
                                <p v-for="text in structure.ownership" :key="text" class="mt-1">{{ text }}</p>
                                <Link :href="route('clients.profile.show', client.id)" class="mt-1 inline-block text-blue-600 hover:underline">Correggi nel profilo aziendale</Link>
                            </dd>
                        </div>
                        <div><dt class="text-sm text-gray-500">Capitale sociale</dt><dd class="text-sm text-gray-900">{{ formatCurrency(client.share_capital) }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Indirizzo</dt><dd class="text-sm text-gray-900">{{ client.address || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Citta</dt><dd class="text-sm text-gray-900">{{ client.city || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Provincia</dt><dd class="text-sm text-gray-900">{{ client.province || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Sede legale</dt><dd class="text-sm text-gray-900">{{ client.registered_office_address || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Sede legale citta</dt><dd class="text-sm text-gray-900">{{ client.registered_office_city || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Sede legale provincia</dt><dd class="text-sm text-gray-900">{{ client.registered_office_province || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Referente</dt><dd class="text-sm text-gray-900">{{ client.contact_name || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Email</dt><dd class="text-sm text-gray-900">{{ client.contact_email || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Email notifiche/report</dt><dd class="text-sm text-gray-900">{{ client.notification_email || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Codice univoco SDI</dt><dd class="text-sm text-gray-900">{{ client.sdi_code || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Telefono</dt><dd class="text-sm text-gray-900">{{ client.contact_phone || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Multi-sede</dt><dd class="text-sm text-gray-900">{{ client.is_multi_site ? 'Si' : 'No' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Numero sedi</dt><dd class="text-sm text-gray-900">{{ client.sites_count ?? '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">ID cartella Google Drive</dt><dd class="text-sm text-gray-900">{{ client.google_drive_folder_id || '-' }}</dd></div>
                        <div class="md:col-span-2"><dt class="text-sm text-gray-500">Note</dt><dd class="text-sm text-gray-900 whitespace-pre-line">{{ client.notes || '-' }}</dd></div>
                        <div><dt class="text-sm text-gray-500">Progetti associati</dt><dd class="text-sm text-gray-900">{{ projects_count }}</dd></div>
                    </dl>
                </div>

                <div class="rounded bg-white p-6 shadow">
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="text-base font-semibold text-gray-900">Progetti associati</h3>
                        <span class="text-sm text-gray-500">{{ projects_count }} totali</span>
                    </div>

                    <div v-if="associated_projects.length === 0" class="rounded border border-dashed border-gray-300 p-4 text-sm text-gray-600">
                        Nessun progetto associato.
                    </div>

                    <div v-else class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Nome progetto</th>
                                    <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Fase</th>
                                    <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider text-gray-500">Stato</th>
                                    <th class="px-4 py-2 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Azioni</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-white">
                                <tr v-for="project in associated_projects" :key="project.id">
                                    <td class="px-4 py-3 text-sm font-medium text-gray-900">{{ project.name || `Progetto #${project.id}` }}</td>
                                    <td class="px-4 py-3 text-sm text-gray-700">{{ project.current_phase || '-' }}</td>
                                    <td class="px-4 py-3 text-sm text-gray-700">{{ project.status || '-' }}</td>
                                    <td class="px-4 py-3 text-right text-sm">
                                        <Link :href="route('projects.show', project.id)" class="text-blue-600 hover:underline">
                                            Apri progetto
                                        </Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Note interne -->
                <div class="rounded bg-white p-6 shadow">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-base font-semibold text-gray-900">Note interne</h3>
                        <span class="text-sm text-gray-500">{{ internal_notes.length }} recenti</span>
                    </div>

                    <p
                        v-if="internal_notes.length === 0"
                        class="rounded border border-dashed border-gray-300 p-4 text-sm text-gray-600"
                    >
                        Nessuna nota. I verbali scritti in Notion arrivano qui con l&rsquo;import
                        notturno.
                    </p>

                    <ul v-else class="divide-y divide-gray-100">
                        <li v-for="note in internal_notes" :key="note.id" class="py-3">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <span class="text-sm font-medium text-gray-900">{{ note.title }}</span>
                                <span class="text-xs text-gray-500">
                                    <span v-if="formatDate(note.occurred_on)">
                                        {{ formatDate(note.occurred_on) }} ·
                                    </span>
                                    {{ note.source_label }}
                                    <span v-if="note.author_name"> · {{ note.author_name }}</span>
                                </span>
                            </div>

                            <p
                                v-if="note.body"
                                class="mt-1 whitespace-pre-line text-sm text-gray-700"
                            >{{ note.body }}</p>

                            <!--
                                Il collegamento alla pagina d'origine.

                                Una nota importata non si modifica qui: il
                                prossimo import la sovrascriverebbe, e un
                                testo che scompare senza spiegazione fa
                                smettere di fidarsi dello strumento. Si
                                modifica dove e' nata.
                            -->
                            <a
                                v-if="note.external_url"
                                :href="note.external_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="mt-1 inline-block text-xs text-blue-600 hover:underline"
                            >
                                Apri in Notion per modificarla &rarr;
                            </a>
                        </li>
                    </ul>
                </div>

                <!-- Sincronizzazione Notion -->
                <div v-if="notion.available" class="rounded bg-white p-6 shadow">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-900">
                                Sincronizzazione con Notion
                            </h3>
                            <p class="mt-1 max-w-2xl text-sm text-gray-600">
                                Se attiva, su Notion vanno <strong>metadati operativi e un
                                link</strong>: pratiche, scadenze, azioni, anagrafica essenziale.
                                Mai documenti, fatture, bilanci, dati personali o analisi AI.
                            </p>
                        </div>
                        <span
                            class="rounded-full px-3 py-1 text-xs font-medium"
                            :class="
                                notion.sync_enabled
                                    ? 'bg-emerald-50 text-emerald-700'
                                    : 'bg-gray-100 text-gray-600'
                            "
                        >
                            {{ notion.sync_enabled ? 'Attiva' : 'Spenta' }}
                        </span>
                    </div>

                    <button
                        v-if="notion.can_toggle"
                        type="button"
                        class="mt-4 rounded border px-4 py-2 text-sm font-medium"
                        :class="
                            notion.sync_enabled
                                ? 'border-gray-300 text-gray-700 hover:bg-gray-50'
                                : 'border-transparent bg-indigo-600 text-white hover:bg-indigo-700'
                        "
                        @click="toggleNotion"
                    >
                        {{ notion.sync_enabled ? 'Disattiva' : 'Attiva' }}
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
