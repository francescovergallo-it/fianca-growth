<script setup>
/*
 * Centro notifiche.
 *
 * Non lette e «serve qualcosa da voi» in cima, il resto sotto. Niente
 * pulsante per cancellare: una notifica eliminata porta via la traccia di
 * quando il cliente è stato avvisato, e «non me l'avete mai detto» è la
 * discussione che questa pagina deve poter chiudere.
 */
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import ClientLayout from '@/Layouts/ClientLayout.vue';

const props = defineProps({
    companyName: { type: String, default: null },
    notifications: { type: Array, default: () => [] },
    emailDigestEnabled: { type: Boolean, default: true },
    grantNoticesEnabled: { type: Boolean, default: true },
});

const formatDateTime = (value) =>
    value
        ? new Date(value.replace(' ', 'T')).toLocaleString('it-IT', {
              day: '2-digit',
              month: '2-digit',
              year: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';

const unreadCount = computed(
    () => props.notifications.filter((n) => n.is_unread).length
);

const markAllRead = () =>
    router.post(route('client-area.notifications.read-all'), {}, { preserveScroll: true });

const digestForm = useForm({ email_digest_enabled: props.emailDigestEnabled });

const toggleDigest = () => {
    digestForm.email_digest_enabled = !props.emailDigestEnabled;
    digestForm.post(route('client-area.notifications.digest'), { preserveScroll: true });
};

const grantsForm = useForm({ grant_notices_enabled: props.grantNoticesEnabled });

const toggleGrants = () => {
    grantsForm.grant_notices_enabled = !props.grantNoticesEnabled;
    grantsForm.post(route('client-area.notifications.grants'), { preserveScroll: true });
};
</script>

<template>
    <Head title="Notifiche" />

    <ClientLayout title="Notifiche" :company-name="companyName">
        <div class="space-y-6">
            <div v-if="unreadCount > 0" class="flex items-center justify-between gap-3">
                <p class="text-sm text-gray-600">
                    {{ unreadCount }} da leggere
                </p>
                <button
                    type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50"
                    @click="markAllRead"
                >
                    Segna tutte come lette
                </button>
            </div>

            <p
                v-if="notifications.length === 0"
                class="rounded-xl border border-gray-200 bg-white p-5 text-sm text-gray-600"
            >
                Non c'è ancora nessuna notifica. Quando ci serve qualcosa da voi, o quando una
                pratica si muove, lo trovate qui.
            </p>

            <ul v-else class="space-y-3">
                <li v-for="notification in notifications" :key="notification.id">
                    <!--
                        Il link passa dal server, che segna la notifica come
                        letta e decide dove portare: l'URL lo costruisce il
                        backend dal nome di rotta salvato, non il browser da
                        un campo del payload.
                    -->
                    <Link
                        :href="route('client-area.notifications.open', notification.id)"
                        class="block rounded-xl border p-4 transition"
                        :class="
                            notification.is_unread
                                ? notification.requires_action
                                    ? 'border-amber-300 bg-amber-50 hover:border-amber-400'
                                    : 'border-indigo-200 bg-white hover:border-indigo-300'
                                : 'border-gray-200 bg-white opacity-75 hover:opacity-100'
                        "
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-semibold text-gray-900">
                                    <span
                                        v-if="notification.is_unread"
                                        class="mr-1 inline-block h-2 w-2 rounded-full bg-indigo-600 align-middle"
                                        aria-label="Non letta"
                                    />
                                    {{ notification.title }}
                                </p>
                                <p class="mt-1 whitespace-pre-line text-sm text-gray-700">
                                    {{ notification.body }}
                                </p>
                            </div>
                            <span class="shrink-0 text-xs text-gray-500">
                                {{ formatDateTime(notification.created_at) }}
                            </span>
                        </div>
                    </Link>
                </li>
            </ul>

            <!-- La preferenza sul riepilogo email: una sola, perché il canale è uno. -->
            <section class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Riepilogo per email</h2>
                <p class="mt-1 text-sm text-gray-600">
                    Inviamo <strong>un'email al giorno</strong>, e solo quando c'è qualcosa da
                    dire. Non mandiamo un'email per ogni notifica.
                </p>

                <div class="mt-3 flex items-center justify-between gap-3">
                    <p class="text-sm text-gray-800">
                        {{
                            emailDigestEnabled
                                ? 'Il riepilogo è attivo.'
                                : 'Il riepilogo è disattivato: le notifiche restano qui.'
                        }}
                    </p>
                    <button
                        type="button"
                        :disabled="digestForm.processing"
                        class="shrink-0 rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-50"
                        @click="toggleDigest"
                    >
                        {{ emailDigestEnabled ? 'Disattiva' : 'Attiva' }}
                    </button>
                </div>
            </section>

            <section id="avvisi-bandi" class="scroll-mt-20 rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h2 class="text-base font-semibold text-gray-900">Avvisi sui nuovi bandi</h2>
                <p class="mt-1 text-sm text-gray-600">
                    Vi scriviamo quando troviamo un bando che potrebbe interessare la vostra azienda.
                    La scelta vale solo per voi, non per i colleghi. Non riguarda le pratiche già aperte.
                </p>
                <div class="mt-3 flex items-center justify-between gap-3">
                    <p class="text-sm text-gray-800">{{ grantNoticesEnabled ? 'Gli avvisi sono attivi.' : 'Non ricevete avvisi sui nuovi bandi.' }}</p>
                    <button
                        type="button"
                        :disabled="grantsForm.processing"
                        class="shrink-0 rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-50"
                        aria-label="Avvisi sui nuovi bandi: cambia"
                        @click="toggleGrants"
                    >
                        {{ grantNoticesEnabled ? 'Disattiva' : 'Attiva' }}
                    </button>
                </div>
            </section>
        </div>
    </ClientLayout>
</template>
