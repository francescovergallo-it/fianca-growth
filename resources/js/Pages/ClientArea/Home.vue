<script setup>
/*
 * Home dell'Area Cliente.
 *
 * L'ordine della pagina non è decorativo: risponde a «cosa serve da me
 * adesso» prima di tutto il resto. Un cliente che apre l'area e trova per
 * prima cosa l'elenco delle pratiche non capisce se deve fare qualcosa, e
 * chiude.
 */
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { Head } from '@inertiajs/vue3';
import ClientLayout from '@/Layouts/ClientLayout.vue';
import RequestForm from '@/Components/ClientArea/RequestForm.vue';
import ClientGuide from '@/Components/ClientArea/ClientGuide.vue';

const props = defineProps({
    companyName: { type: String, default: null },
    // Vero quando lo studio non ha ancora collegato la persona a un'azienda:
    // l'Area Cliente mostra solo un messaggio, non una pagina vuota.
    notLinked: { type: Boolean, default: false },
    todo: { type: Object, default: () => ({}) },
    alerts: { type: Array, default: () => [] },
    applications: { type: Array, default: () => [] },
    opportunities: { type: Array, default: () => [] },
    projects: { type: Array, default: () => [] },
    onboarding: { type: Object, default: null },
    archive: { type: Object, default: () => ({ documents: 0, is_new: false }) },
});

const formatMoney = (value) =>
    value === null || value === undefined
        ? '—'
        : new Intl.NumberFormat('it-IT', {
              style: 'currency',
              currency: 'EUR',
              maximumFractionDigits: 0,
          }).format(value);

const formatDate = (value) =>
    value ? new Date(value).toLocaleDateString('it-IT') : '—';

const pendingDocuments = computed(() => props.todo.documents ?? []);
const expiringDocuments = computed(() => props.todo.expiring_documents ?? []);
const requestedDocuments = computed(() => props.todo.requests ?? []);

const hasSomethingToDo = computed(
    () =>
        pendingDocuments.value.length > 0 ||
        expiringDocuments.value.length > 0 ||
        requestedDocuments.value.length > 0
);

const formatDateTime = (value) =>
    value
        ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT', {
              weekday: 'long',
              day: 'numeric',
              month: 'long',
              hour: '2-digit',
              minute: '2-digit',
          })
        : null;

const awaitingOpportunities = computed(() =>
    props.opportunities.filter((opportunity) => opportunity.awaiting_decision)
);

const decidedOpportunities = computed(() =>
    props.opportunities.filter((opportunity) => !opportunity.awaiting_decision)
);

const openApplications = computed(() =>
    props.applications.filter((application) => application.is_open)
);

const closedApplications = computed(() =>
    props.applications.filter((application) => !application.is_open)
);

// La decisione sull'opportunità: una nota facoltativa, perché «mi interessa
// ma non prima di marzo» è un'informazione che serve e che altrimenti
// arriverebbe per telefono.
const decision = ref({ id: null, value: null });

const decisionForm = useForm({ decision: null, note: '' });

const openDecision = (opportunity, value) => {
    decision.value = { id: opportunity.id, value };
    decisionForm.decision = value;
    decisionForm.note = '';
};

const submitDecision = () => {
    decisionForm.post(
        route('client-area.opportunities.decide', decision.value.id),
        {
            preserveScroll: true,
            onSuccess: () => {
                decision.value = { id: null, value: null };
                decisionForm.reset();
            },
        }
    );
};

const goToDocuments = () => router.visit(route('client-area.documents.index'));
</script>

<template>
    <Head title="Area Cliente" />

    <ClientLayout :company-name="companyName">
        <div class="space-y-6">
            <!--
                Persona collegata all'accesso ma non ancora a un'azienda: con
                l'identità dall'hub entra prima che lo studio le spunti
                l'azienda. Un messaggio chiaro, non una pagina vuota.
            -->
            <section
                v-if="notLinked"
                class="rounded-xl border border-fianca-bordo border-t-[3px] border-t-growth-700 bg-white p-5 sm:p-6"
            >
                <p class="font-mono text-[11px] font-medium uppercase tracking-widest text-growth-700">Area Cliente</p>
                <h1 class="mt-2 text-lg font-semibold text-fianca-blu">Il tuo studio deve ancora collegarti alla tua azienda</h1>
                <p class="mt-2 text-sm text-gray-600">
                    L'accesso è andato a buon fine. Appena lo studio FIANCA ti collega alla tua
                    azienda, qui troverai pratiche, documenti, scadenze e avvisi. Di solito è
                    questione di poco; se dopo un po' vedi ancora questo messaggio, scrivi al tuo referente.
                </p>
            </section>

            <template v-else>
            <!-- Cosa fare qui: aperta al primo accesso, poi si chiude. -->
            <ClientGuide
                :is-new="archive.is_new"
                :documents-in-archive="archive.documents"
                :has-something-to-do="hasSomethingToDo"
                :awaiting-opportunities="awaitingOpportunities.length"
                :applications="applications.length"
            />

            <!--
                0. A che punto siamo: il percorso di avvio, in parole semplici.
                Senza, un cliente appena invitato trova una pagina che dice
                «non serve niente» e non sa se qualcuno lo sta seguendo.
            -->
            <section
                v-if="onboarding"
                class="rounded-xl border border-fianca-bordo border-t-[3px] border-t-growth-700 bg-white p-4 sm:p-5"
            >
                <p class="font-mono text-[11px] font-medium uppercase tracking-widest text-growth-700">A che punto siamo</p>
                <h2 class="mt-1 text-base font-semibold text-fianca-blu sm:text-lg">{{ onboarding.label }}</h2>
                <p class="mt-1 text-sm text-gray-700">{{ onboarding.description }}</p>
                <div v-if="onboarding.total_steps" class="mt-3">
                    <div class="h-1.5 overflow-hidden rounded-full bg-growth-100" role="progressbar" :aria-valuenow="onboarding.step" aria-valuemin="0" :aria-valuemax="onboarding.total_steps">
                        <div class="h-full rounded-full bg-growth-700" :style="{ width: `${(onboarding.step / onboarding.total_steps) * 100}%` }" />
                    </div>
                    <p class="mt-1 text-xs text-gray-500">Passo {{ onboarding.step }} di {{ onboarding.total_steps }}</p>
                </div>
                <p v-if="onboarding.appointment_at" class="mt-2 text-sm font-medium text-fianca-blu">
                    Appuntamento: {{ formatDateTime(onboarding.appointment_at) }}
                </p>
            </section>

            <!--
                1. Cosa serve da me.
                Prima di tutto, con un bottone che porta dove si carica.
            -->
            <section
                v-if="hasSomethingToDo"
                class="rounded-xl border-2 border-amber-300 bg-amber-50 p-4 sm:p-5"
            >
                <h2 class="text-base font-semibold text-amber-900 sm:text-lg">
                    Serve qualcosa da voi
                </h2>

                <ul v-if="pendingDocuments.length" class="mt-3 space-y-3">
                    <li
                        v-for="document in pendingDocuments"
                        :key="`req-${document.id}`"
                        class="rounded-lg bg-white p-3"
                    >
                        <p class="font-medium text-gray-900">{{ document.title }}</p>
                        <p v-if="document.instructions" class="mt-1 text-sm text-gray-600">
                            {{ document.instructions }}
                        </p>
                        <p v-if="document.rejection_reason" class="mt-1 text-sm text-red-800">
                            <strong>Perché va sostituito:</strong> {{ document.rejection_reason }}
                        </p>
                        <p v-if="document.due_date" class="mt-1 text-sm text-gray-700">
                            Serve entro il {{ formatDate(document.due_date) }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ document.status_label }}
                            <span v-if="document.application_code">
                                · pratica {{ document.application_code }}</span
                            >
                        </p>
                    </li>
                </ul>

                <!-- Le richieste fatte dallo studio fuori da una pratica. -->
                <ul v-if="requestedDocuments.length" class="mt-3 space-y-3">
                    <li
                        v-for="request in requestedDocuments"
                        :key="`dr-${request.id}`"
                        class="rounded-lg bg-white p-3"
                    >
                        <p class="font-medium text-gray-900">{{ request.title }}</p>
                        <p v-if="request.instructions" class="mt-1 text-sm text-gray-600">
                            {{ request.instructions }}
                        </p>
                        <p v-if="request.due_at" class="mt-1 text-xs text-gray-500">
                            Entro il {{ formatDate(request.due_at) }}
                        </p>
                    </li>
                </ul>

                <ul v-if="expiringDocuments.length" class="mt-3 space-y-2">
                    <li
                        v-for="document in expiringDocuments"
                        :key="`exp-${document.id}`"
                        class="rounded-lg bg-white p-3 text-sm"
                    >
                        <span class="font-medium text-gray-900">{{ document.title }}</span>
                        <span class="text-gray-600">
                            scade il {{ formatDate(document.expires_at) }}
                            <template v-if="document.days_to_expiry !== null">
                                (fra {{ document.days_to_expiry }} giorni)
                            </template>
                        </span>
                    </li>
                </ul>

                <button
                    type="button"
                    class="mt-4 w-full rounded-lg bg-amber-700 px-4 py-3 text-center font-semibold text-white transition hover:bg-amber-800 sm:w-auto"
                    @click="goToDocuments"
                >
                    Carica i documenti
                </button>
            </section>

            <section
                v-else
                class="rounded-xl border border-green-200 bg-green-50 p-4 sm:p-5"
            >
                <h2 class="text-base font-semibold text-green-900 sm:text-lg">
                    Non serve niente da voi
                </h2>
                <!--
                    Si dice esplicitamente. Una pagina muta il cliente la
                    legge come «qualcosa non va» e telefona.
                -->
                <p class="mt-1 text-sm text-green-800">
                    Al momento non ci sono documenti da mandare. Se serve qualcosa vi avvisiamo
                    per email e lo trovate qui.
                </p>
            </section>

            <!-- 2. Avvisi con un messaggio scritto per il cliente. -->
            <section v-if="alerts.length" class="space-y-2">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">Avvisi</h2>
                <div
                    v-for="alert in alerts"
                    :key="alert.id"
                    class="rounded-lg border p-3 text-sm"
                    :class="
                        alert.is_overdue || alert.is_urgent
                            ? 'border-red-200 bg-red-50 text-red-900'
                            : 'border-gray-200 bg-white text-gray-800'
                    "
                >
                    <p>{{ alert.message }}</p>
                    <p v-if="alert.due_date" class="mt-1 text-xs opacity-80">
                        Entro il {{ formatDate(alert.due_date) }}
                    </p>
                </div>
            </section>

            <!-- 3. Opportunità in attesa di una risposta. -->
            <section v-if="awaitingOpportunities.length" id="bandi" class="scroll-mt-20 space-y-3">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Bandi che potrebbero interessarvi
                </h2>

                <article
                    v-for="opportunity in awaitingOpportunities"
                    :key="opportunity.id"
                    class="rounded-xl border border-indigo-200 bg-white p-4"
                >
                    <h3 class="font-semibold text-gray-900">{{ opportunity.program_name }}</h3>
                    <p v-if="opportunity.funding_entity" class="text-xs text-gray-500">
                        {{ opportunity.funding_entity }}
                    </p>

                    <p class="mt-2 whitespace-pre-line text-sm text-gray-700">
                        {{ opportunity.message }}
                    </p>

                    <p v-if="opportunity.window_closes_at" class="mt-2 text-sm text-gray-600">
                        Le domande si chiudono il {{ formatDate(opportunity.window_closes_at) }}.
                    </p>

                    <p class="mt-2 text-sm text-gray-600">Questa segnalazione non garantisce il contributo: decide l'ente.</p>

                    <a
                        v-if="opportunity.official_url"
                        :href="opportunity.official_url"
                        target="_blank"
                        rel="noopener"
                        class="mt-2 inline-block text-sm text-indigo-600 hover:underline"
                    >
                        Il bando sul sito dell'ente
                    </a>

                    <!-- La risposta del cliente. Due bottoni, nessun punteggio. -->
                    <div v-if="decision.id !== opportunity.id" class="mt-4 flex flex-col gap-2 sm:flex-row">
                        <button
                            type="button"
                            class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700"
                            @click="openDecision(opportunity, 'accettata')"
                        >
                            Mi interessa
                        </button>
                        <button
                            type="button"
                            class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700 transition hover:bg-gray-50"
                            @click="openDecision(opportunity, 'rifiutata')"
                        >
                            Non ora
                        </button>
                    </div>

                    <form v-else class="mt-4 space-y-3" @submit.prevent="submitDecision">
                        <p class="text-sm font-medium text-gray-900">
                            {{
                                decision.value === 'accettata'
                                    ? 'Bene: volete aggiungere qualcosa?'
                                    : 'Volete dirci perché? Ci aiuta a proporvi cose più utili.'
                            }}
                        </p>
                        <textarea
                            v-model="decisionForm.note"
                            rows="3"
                            class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                            placeholder="Facoltativo"
                        />
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <button
                                type="submit"
                                :disabled="decisionForm.processing"
                                class="rounded-lg bg-indigo-600 px-4 py-3 font-semibold text-white transition hover:bg-indigo-700 disabled:opacity-50"
                            >
                                Invia la risposta
                            </button>
                            <button
                                type="button"
                                class="rounded-lg border border-gray-300 px-4 py-3 font-medium text-gray-700"
                                @click="decision = { id: null, value: null }"
                            >
                                Annulla
                            </button>
                        </div>
                    </form>
                </article>
            </section>

            <!-- 4. Le pratiche. -->
            <section class="space-y-3">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Le vostre pratiche
                </h2>

                <p v-if="applications.length === 0" class="rounded-lg bg-white p-4 text-sm text-gray-600">
                    Non ci sono ancora pratiche aperte. Quando ne apriamo una la trovate qui.
                </p>

                <Link
                    v-for="application in openApplications"
                    :key="application.id"
                    :href="route('client-area.applications.show', application.id)"
                    class="block rounded-xl border border-gray-200 bg-white p-4 transition hover:border-indigo-300"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="truncate font-semibold text-gray-900">
                                {{ application.program_name || application.code }}
                            </h3>
                            <p class="text-xs text-gray-500">{{ application.funding_entity }}</p>
                        </div>
                        <span
                            class="shrink-0 rounded-full bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-700"
                        >
                            {{ application.status_label }}
                        </span>
                    </div>

                    <p class="mt-2 text-sm text-gray-600">{{ application.status_description }}</p>

                    <div
                        class="mt-3 space-y-1 rounded-lg p-3 text-sm"
                        :class="application.needs_client ? 'bg-amber-50 text-amber-900' : 'bg-gray-50 text-gray-800'"
                    >
                        <p><strong>Prossimo passo:</strong> {{ application.next_step }}</p>
                        <p v-if="application.deadline">
                            <strong>{{ application.deadline.label }}:</strong> {{ formatDate(application.deadline.date) }}
                            <span v-if="application.deadline.is_late" class="text-red-700">(già passata)</span>
                        </p>
                    </div>

                    <div v-if="application.documents" class="mt-3 text-sm text-gray-700">
                        <p>
                            Documenti accettati: {{ application.documents.accepted }} di {{ application.documents.total
                            }}<template v-if="application.documents.in_review">, {{ application.documents.in_review }} in verifica</template>
                        </p>
                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-gray-100">
                            <div
                                class="h-full rounded-full bg-indigo-600"
                                :style="{ width: `${(application.documents.accepted / application.documents.total) * 100}%` }"
                            />
                        </div>
                    </div>

                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <dt class="text-xs text-gray-500">Investimento previsto</dt>
                            <dd class="font-medium text-gray-900">
                                {{ formatMoney(application.planned_investment_amount) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-gray-500">Contributo concesso</dt>
                            <dd class="font-medium text-gray-900">
                                {{ formatMoney(application.granted_aid_amount) }}
                            </dd>
                        </div>
                    </dl>
                </Link>

                <details v-if="closedApplications.length" class="rounded-xl border border-gray-200 bg-white">
                    <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-700">
                        Pratiche concluse ({{ closedApplications.length }})
                    </summary>
                    <div class="divide-y divide-gray-100 border-t border-gray-100">
                        <Link
                            v-for="application in closedApplications"
                            :key="application.id"
                            :href="route('client-area.applications.show', application.id)"
                            class="block px-4 py-3 text-sm hover:bg-gray-50"
                        >
                            <span class="font-medium text-gray-900">{{
                                application.program_name || application.code
                            }}</span>
                            <span class="text-gray-500"> — {{ application.status_label }}</span>
                        </Link>
                    </div>
                </details>
            </section>

            <!-- 5. Le commesse del Metodo 4A, se ce ne sono. -->
            <section v-if="projects.length" class="space-y-3">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">
                    Le vostre commesse
                </h2>
                <div class="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 bg-white">
                    <div v-for="project in projects" :key="project.id" class="px-4 py-3">
                        <p class="font-medium text-gray-900">{{ project.name }}</p>
                        <p class="text-sm text-gray-600">
                            {{ project.current_phase }} · {{ project.status }}
                            <span v-if="project.grant_reference_name">
                                · {{ project.grant_reference_name }}</span
                            >
                        </p>
                    </div>
                </div>
            </section>

            <!-- 6. Chiedete a noi. -->
            <RequestForm />

            <!-- 7. Le opportunità già decise, chiuse in un dettaglio. -->
            <details v-if="decidedOpportunities.length" class="rounded-xl border border-gray-200 bg-white">
                <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-700">
                    Bandi su cui avete già risposto ({{ decidedOpportunities.length }})
                </summary>
                <div class="divide-y divide-gray-100 border-t border-gray-100">
                    <div
                        v-for="opportunity in decidedOpportunities"
                        :key="opportunity.id"
                        class="px-4 py-3 text-sm"
                    >
                        <p class="font-medium text-gray-900">{{ opportunity.program_name }}</p>
                        <p class="text-gray-500">
                            Risposta del {{ formatDate(opportunity.decided_at) }}
                        </p>
                    </div>
                </div>
            </details>
            </template>
        </div>
    </ClientLayout>
</template>
