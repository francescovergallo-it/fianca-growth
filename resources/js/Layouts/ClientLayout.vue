<script setup>
/*
 * Layout dell'Area Cliente.
 *
 * Mobile-first per una ragione concreta: il cliente apre l'area quando riceve
 * una mail che gli chiede un documento, e quasi sempre la riceve sul telefono.
 * Quindi la navigazione sta in basso (dove arriva il pollice) sotto i 640px e
 * passa in alto da tablet in su, non il contrario.
 *
 * Non riusa AuthenticatedLayout di proposito: quel layout ha nel menu le voci
 * interne (clienti, pratiche, audit, impostazioni). Il cliente non deve
 * nemmeno vederle nominate.
 */
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import FiancaFooter from '@/Components/FiancaFooter.vue';

defineProps({
    // Il titolo della schermata. Sempre visibile: su telefono, senza, non si
    // capisce dove si è.
    title: { type: String, default: null },
    companyName: { type: String, default: null },
});

const page = usePage();

// «Visualizza come cliente»: un operatore guarda, e non può toccare niente.
const preview = computed(() => page.props.clientPreview ?? null);

const product = computed(() => page.props.product ?? {});
const flash = computed(() => page.props.flash ?? {});
const user = computed(() => page.props.auth?.user ?? null);
const unread = computed(() => page.props.unreadNotifications ?? 0);

// Chi segue piu' aziende ne vede una alla volta, e sceglie qui quale.
const companies = computed(() => page.props.companies ?? []);
const otherUnread = computed(() =>
    companies.value.some((item) => item.id !== user.value?.client_id && item.unread > 0),
);
const switchCompany = (event) =>
    router.post(
        route('client-area.company.switch'),
        { client_id: Number(event.target.value) },
        // Rifiutato: la tendina torna a dire l'azienda vera.
        { onError: () => (event.target.value = user.value.client_id) },
    );

const dismissed = ref({ success: false, error: false });

// La voce «Assistente» compare solo se l'assistente e' attivo: una voce che
// porta a una pagina «non disponibile» si prova una volta e poi resta li' a
// ricordare che qualcosa manca.
const assistantEnabled = computed(
    () => page.props.clientAssistantEnabled === true,
);

const navigation = computed(() => {
    const voci = [
        { label: 'Home', icon: 'home', route: 'client-area.index', pattern: 'client-area.index' },
        { label: 'Documenti', icon: 'documents', route: 'client-area.documents.index', pattern: 'client-area.documents.*' },
    ];

    voci.push({ label: 'La mia azienda', short: 'Azienda', icon: 'building', route: 'client-area.profile.show', pattern: 'client-area.profile.*' });

    // «Scrivici» sta prima dell'assistente: e' la via per parlare con una
    // persona, e deve essere quella piu' facile da trovare.
    voci.push({
        label: 'Scrivici',
        icon: 'chat',
        route: 'client-area.threads.index',
        pattern: 'client-area.threads.*',
    });

    if (assistantEnabled.value) {
        voci.push({
            label: 'Assistente',
            icon: 'sparkles',
            route: 'client-area.assistant.index',
            pattern: 'client-area.assistant.*',
        });
    }

    voci.push({
        label: 'Notifiche',
        icon: 'bell',
        route: 'client-area.notifications.index',
        pattern: 'client-area.notifications.*',
        badge: true,
    });

    return voci;
});

const isCurrent = (pattern) => route().current(pattern);
</script>

<template>
    <div class="flex min-h-screen flex-col bg-fianca-carta">
        <!-- Intestazione: la linguetta di Growth in alto, come in tutta la collana FIANCA -->
        <header class="sticky top-0 z-20 border-b border-fianca-bordo border-t-[3px] border-t-growth-700 bg-white">
            <div v-if="preview" role="status" class="bg-amber-100 text-amber-950">
                <div class="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-2 text-sm sm:px-6">
                    <p>
                        <strong>Stai guardando come il cliente</strong>
                        <span class="block sm:ml-2 sm:inline">{{ preview.company_name }}, sola lettura</span>
                    </p>
                    <Link
                        :href="route('clients.preview.stop')"
                        method="post"
                        as="button"
                        class="shrink-0 rounded-md bg-amber-900 px-3 py-2 font-semibold text-white hover:bg-amber-950"
                    >
                        Esci dalla vista
                    </Link>
                </div>
            </div>
            <div class="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-3 sm:px-6">
                <Link :href="route('client-area.index')" class="flex items-center gap-3">
                    <ApplicationLogo variant="icon" class="h-8 w-auto object-contain" />
                    <span class="sr-only">{{ product.name }}</span>
                </Link>

                <div class="min-w-0 flex-1 text-right">
                    <template v-if="companies.length">
                        <label for="azienda" class="sr-only">Azienda su cui state lavorando</label>
                        <select
                            id="azienda"
                            :value="user?.client_id"
                            class="max-w-full truncate rounded-md border-gray-300 py-2 pl-3 pr-9 text-sm font-semibold text-gray-900 focus:border-indigo-600 focus:ring-indigo-600"
                            @change="switchCompany"
                        >
                            <option v-for="item in companies" :key="item.id" :value="item.id">
                                {{ item.name }}{{ item.id !== user?.client_id && item.unread ? ` (${item.unread} da leggere)` : '' }}
                            </option>
                        </select>
                        <p v-if="otherUnread" class="text-xs font-medium text-amber-700">
                            Novità in un'altra azienda
                        </p>
                    </template>
                    <p v-else-if="companyName" class="truncate text-sm font-semibold text-gray-900">
                        {{ companyName }}
                    </p>
                    <p class="truncate text-xs text-gray-500">{{ user?.name }}</p>
                </div>
            </div>

            <!-- Navigazione da tablet in su: in alto, come su qualsiasi sito. -->
            <nav class="hidden border-t border-gray-100 sm:block">
                <div class="mx-auto flex max-w-4xl gap-1 px-4 sm:px-6">
                    <Link
                        v-for="item in navigation"
                        :key="item.route"
                        :href="route(item.route)"
                        class="border-b-2 px-3 py-3 text-sm font-medium transition"
                        :class="
                            isCurrent(item.pattern)
                                ? 'border-indigo-600 text-indigo-700'
                                : 'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900'
                        "
                    >
                        {{ item.label }}
                        <span
                            v-if="item.badge && unread > 0"
                            class="ml-1 inline-flex min-w-5 justify-center rounded-full bg-indigo-600 px-1.5 py-0.5 text-xs font-semibold text-white"
                        >
                            {{ unread }}
                        </span>
                    </Link>

                    <Link
                        :href="route('client-area.guide.index')"
                        class="border-b-2 px-3 py-3 text-sm font-medium transition"
                        :class="
                            isCurrent('client-area.guide.*')
                                ? 'border-indigo-600 text-indigo-700'
                                : 'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900'
                        "
                    >
                        Come funziona
                    </Link>

                    <Link
                        v-if="!preview"
                        :href="route('profile.edit')"
                        class="ml-auto border-b-2 border-transparent px-3 py-3 text-sm font-medium text-gray-600 transition hover:text-gray-900"
                    >
                        Il mio profilo
                    </Link>

                    <Link
                        v-if="!preview"
                        :href="route('logout')"
                        method="post"
                        as="button"
                        class="border-b-2 border-transparent px-3 py-3 text-sm font-medium text-gray-600 transition hover:text-gray-900"
                    >
                        Esci
                    </Link>
                </div>
            </nav>
        </header>

        <!--
            Messaggi di esito.

            In cima al contenuto e non in un toast che scompare: su telefono un
            avviso che svanisce dopo tre secondi, mentre l'utente sta ancora
            guardando la tastiera che si chiude, non lo legge nessuno.
        -->
        <div
            v-if="flash.success && !dismissed.success"
            class="mx-auto mt-4 w-full max-w-4xl px-4 sm:px-6"
        >
            <div class="flex items-start gap-3 rounded-lg border border-green-200 bg-green-50 p-4">
                <p class="flex-1 text-sm text-green-900">{{ flash.success }}</p>
                <button
                    type="button"
                    class="text-green-700 hover:text-green-900"
                    aria-label="Chiudi"
                    @click="dismissed.success = true"
                >
                    &times;
                </button>
            </div>
        </div>

        <div
            v-if="flash.error && !dismissed.error"
            class="mx-auto mt-4 w-full max-w-4xl px-4 sm:px-6"
        >
            <div class="flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 p-4">
                <p class="flex-1 text-sm text-red-900">{{ flash.error }}</p>
                <button
                    type="button"
                    class="text-red-700 hover:text-red-900"
                    aria-label="Chiudi"
                    @click="dismissed.error = true"
                >
                    &times;
                </button>
            </div>
        </div>

        <main class="mx-auto w-full max-w-4xl flex-1 px-4 py-6 sm:px-6">
            <h1 v-if="title" class="mb-5 text-xl font-semibold text-gray-900 sm:text-2xl">
                {{ title }}
            </h1>

            <!-- Nella vista di controllo i comandi sono spenti; il server li rifiuta comunque. -->
            <fieldset :disabled="preview !== null" class="contents">
                <slot />
            </fieldset>
        </main>

        <!--
            Guida e privacy stanno qui e non nella barra in basso: la barra ha
            tre voci perche' con cinque i bersagli diventano troppo stretti per
            un pollice, e queste due si cercano, non si usano ogni giorno.
        -->
        <div class="mx-auto w-full max-w-4xl px-4 pb-28 text-sm sm:px-6 sm:pb-6">
            <div class="flex flex-wrap gap-4 border-t border-gray-200 pt-4">
                <Link
                    :href="route('client-area.guide.index')"
                    class="text-indigo-600 hover:underline sm:hidden"
                >
                    Come funziona
                </Link>
                <Link
                    :href="route('client-area.privacy.show')"
                    class="text-indigo-600 hover:underline"
                >
                    Privacy e trattamento dei dati
                </Link>
                <Link
                    v-if="!preview"
                    :href="route('logout')"
                    method="post"
                    as="button"
                    class="text-gray-600 hover:underline sm:hidden"
                >
                    Esci
                </Link>
            </div>
        </div>

        <div class="hidden sm:block">
            <FiancaFooter />
        </div>

        <!--
            Navigazione sotto i 640px: barra in basso, bersagli da 44px.
            `pb-28` sul main lascia lo spazio perché l'ultima riga di contenuto
            non finisca sotto la barra.
        -->
        <nav
            class="fixed inset-x-0 bottom-0 z-20 border-t border-gray-200 bg-white pb-[env(safe-area-inset-bottom)] sm:hidden"
        >
            <div class="flex">
                <Link
                    v-for="item in navigation"
                    :key="item.route"
                    :href="route(item.route)"
                    class="flex min-w-0 flex-1 flex-col items-center gap-1 px-1 py-3 text-[11px] font-medium"
                    :class="isCurrent(item.pattern) ? 'text-indigo-700' : 'text-gray-500'"
                >
                    <svg
                        class="h-6 w-6"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke-width="1.8"
                        stroke="currentColor"
                        aria-hidden="true"
                    >
                        <path
                            v-if="item.icon === 'home'"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M2.25 12l8.954-8.955a1.126 1.126 0 011.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75"
                        />
                        <path
                            v-else-if="item.icon === 'documents'"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5A3.375 3.375 0 0010.125 2.25H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"
                        />
                        <path
                            v-else-if="item.icon === 'building'"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M3.75 21h16.5M5.25 21V4.5A1.5 1.5 0 016.75 3h10.5a1.5 1.5 0 011.5 1.5V21M9 7.5h1.5m3 0H15M9 11.25h1.5m3 0H15M10.5 21v-4.5h3V21"
                        />
                        <path
                            v-else-if="item.icon === 'sparkles'"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09zM18.259 8.715L18 9.75l-.259-1.035a3.375 3.375 0 00-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 002.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 002.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 00-2.456 2.456z"
                        />
                        <path
                            v-else-if="item.icon === 'chat'"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm3.75 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm3.75 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zM21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z"
                        />
                        <path
                            v-else
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0"
                        />
                    </svg>
                    <span class="relative">
                        {{ item.short ?? item.label }}
                        <span
                            v-if="item.badge && unread > 0"
                            class="absolute -right-4 -top-7 inline-flex min-w-5 justify-center rounded-full bg-indigo-600 px-1.5 py-0.5 text-xs font-semibold text-white"
                        >
                            {{ unread }}
                        </span>
                    </span>
                </Link>

                <Link
                    v-if="!preview"
                    :href="route('profile.edit')"
                    class="flex min-w-0 flex-1 flex-col items-center gap-1 px-1 py-3 text-[11px] font-medium"
                    :class="isCurrent('profile.*') ? 'text-indigo-700' : 'text-gray-500'"
                >
                    <svg
                        class="h-6 w-6"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke-width="1.8"
                        stroke="currentColor"
                        aria-hidden="true"
                    >
                        <path
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"
                        />
                    </svg>
                    Profilo
                </Link>
            </div>
        </nav>
    </div>
</template>
