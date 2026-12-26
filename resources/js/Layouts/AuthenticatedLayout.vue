<script setup>
import { ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import FiancaFooter from '@/Components/FiancaFooter.vue';
import FiancaHeader from '@/Components/FiancaHeader.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import NavGroup from '@/Components/NavGroup.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const showingNavigationDropdown = ref(false);

/*
 * Il menu per aree di lavoro.
 *
 * Fino al 29/11/2026 erano più di venti voci su una riga: andavano a capo e
 * le ultime uscivano dallo schermo. Ora sette voci, tre delle quali aprono
 * un gruppo; utenti, registro e configurazioni stanno nel menu del nome, a
 * destra, perché si aprono di rado e solo da chi amministra. Le regole di
 * visibilità sono quelle di prima, voce per voce.
 */
const page = usePage();
const role = computed(() => page.props.auth.user.role);
const can = computed(() => page.props.auth.can ?? {});
// Gli avvisi assegnati a me e ancora aperti, per il numero accanto a «Avvisi».
const myOpenAlerts = computed(() => page.props.myOpenAlerts ?? 0);
const isStaff = computed(() => role.value !== 'client');
// Il superamministratore può tutto ciò che può l'amministratore di studio: il
// menu deve dirlo, o chi gestisce la piattaforma non trova Utenti.
const isAdmin = computed(() => ['admin', 'superadmin'].includes(role.value));

const grantsMenu = computed(() =>
    isStaff.value
        ? [
              { label: 'Cruscotto', route: 'grants.dashboard', active: 'grants.dashboard' },
              { label: 'Pratiche', route: 'grant-applications.index', active: 'grant-applications.*' },
              { label: 'Bandi', route: 'grant-programs.index', active: 'grant-programs.*' },
              can.value.manage && { label: 'Documenti da riconoscere', route: 'document-intakes.index', active: 'document-intakes.*' },
              { label: 'Radar bandi', route: 'radar.index', active: 'radar.*' },
              { label: 'Codici ATECO', route: 'ateco.index', active: 'ateco.*' },
              // Su cosa si sta spendendo: la domanda che le altre non coprono.
              { label: 'Spese di tutte le pratiche', route: 'grants.expense-chapters', active: 'grants.expense-chapters' },
          ].filter(Boolean)
        : [],
);

const workMenu = computed(() =>
    [
        // Il proprio lavoro lo vede chi lavora: un visualizzatore non ne ha.
        can.value.manage && { label: 'Il mio lavoro', route: 'work.mine', active: 'work.mine' },
        // Le conversazioni le vede tutto lo staff, non solo chi risponde.
        isStaff.value && { label: 'Conversazioni', route: 'threads.index', active: 'threads.*' },
        isStaff.value && { label: 'Assistente', route: 'assistant.index', active: 'assistant.*' },
    ].filter(Boolean),
);

// Chi vede l'intero portafoglio: performance ed estratti conto cambiano
// significato se aperti a tutti.
const managementMenu = computed(() =>
    can.value.supervise
        ? [
              { label: 'Supervisione', route: 'work.supervision', active: 'work.supervision' },
              { label: 'Contabilità', route: 'work.accounting', active: 'work.accounting' },
              { label: 'Performance', route: 'sales.performance', active: 'sales.performance' },
              { label: 'Estratti conto', route: 'statements.index', active: 'statements.*' },
          ]
        : [],
);

const adminMenu = computed(() =>
    isAdmin.value
        ? [
              { label: 'Utenti', route: 'users.index', active: 'users.*' },
              { label: 'Registro', route: 'audit.index', active: 'audit.*' },
              { label: 'Configurazioni', route: 'settings.index', active: 'settings.*' },
          ]
        : [],
);
</script>

<template>
    <div>
        <div class="min-h-screen bg-fianca-carta">
            <FiancaHeader compact />
            <nav
                class="border-b border-fianca-bordo bg-white"
            >
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="route('dashboard')">
                                    <ApplicationLogo
                                        variant="icon"
                                        class="block h-9 w-9 object-contain"
                                    />
                                </Link>
                            </div>

                            <!-- Navigazione per aree -->
                            <div class="hidden gap-6 sm:-my-px sm:ms-8 sm:flex lg:gap-8">
                                <NavLink :href="route('dashboard')" :active="route().current('dashboard')">
                                    Panoramica
                                </NavLink>
                                <NavLink v-if="isStaff" :href="route('clients.index')" :active="route().current('clients.*')">
                                    Clienti
                                </NavLink>
                                <NavLink v-if="isStaff" :href="route('projects.index')" :active="route().current('projects.*')">
                                    Progetti
                                </NavLink>
                                <NavGroup v-if="grantsMenu.length" label="Finanza agevolata" :items="grantsMenu" />
                                <NavGroup v-if="workMenu.length" label="Lavoro" :items="workMenu" />
                                <NavLink :href="route('alerts.index')" :active="route().current('alerts.*')">
                                    Avvisi
                                    <span
                                        v-if="myOpenAlerts > 0"
                                        class="ml-1 inline-flex items-center rounded-full bg-fianca-ottone px-2 py-0.5 text-xs font-semibold text-white"
                                        :title="myOpenAlerts + ' avvisi tuoi da seguire'"
                                    >
                                        {{ myOpenAlerts }}
                                    </span>
                                </NavLink>
                                <NavLink
                                    v-if="role === 'client'"
                                    :href="route('client-area.index')"
                                    :active="route().current('client-area.*')"
                                >
                                    Area Cliente
                                </NavLink>
                                <NavGroup v-if="managementMenu.length" label="Direzione" :items="managementMenu" />
                            </div>
                        </div>

                        <div class="hidden sm:ms-6 sm:flex sm:items-center">
                            <!-- Settings Dropdown -->
                            <div class="relative ms-3">
                                <Dropdown align="right" width="56">
                                    <template #trigger>
                                        <span class="inline-flex rounded-md">
                                            <button
                                                type="button"
                                                class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none"
                                            >
                                                {{ $page.props.auth.user.name }}

                                                <svg
                                                    class="-me-0.5 ms-2 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </span>
                                    </template>

                                    <template #content>
                                        <DropdownLink :href="route('profile.edit')">
                                            Il mio profilo
                                        </DropdownLink>
                                        <template v-if="adminMenu.length">
                                            <div
                                                class="mt-1 border-t border-fianca-bordo px-4 pb-1 pt-2 font-mono text-[10px] font-medium uppercase tracking-widest text-gray-400"
                                            >
                                                Amministrazione
                                            </div>
                                            <DropdownLink v-for="item in adminMenu" :key="item.route" :href="route(item.route)">
                                                {{ item.label }}
                                            </DropdownLink>
                                        </template>
                                        <div class="mt-1 border-t border-fianca-bordo" />
                                        <DropdownLink :href="route('logout')" method="post" as="button">
                                            Esci
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Hamburger -->
                        <div class="-me-2 flex items-center sm:hidden">
                            <button
                                @click="
                                    showingNavigationDropdown =
                                        !showingNavigationDropdown
                                "
                                class="inline-flex items-center justify-center rounded-md p-2 text-gray-400 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-500 focus:bg-gray-100 focus:text-gray-500 focus:outline-none"
                            >
                                <svg
                                    class="h-6 w-6"
                                    stroke="currentColor"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        :class="{
                                            hidden: showingNavigationDropdown,
                                            'inline-flex':
                                                !showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{
                                            hidden: !showingNavigationDropdown,
                                            'inline-flex':
                                                showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Responsive Navigation Menu -->
                <div
                    :class="{
                        block: showingNavigationDropdown,
                        hidden: !showingNavigationDropdown,
                    }"
                    class="sm:hidden"
                >
                    <div class="space-y-1 pb-3 pt-2">
                        <ResponsiveNavLink
                            :href="route('dashboard')"
                            :active="route().current('dashboard')"
                        >
                            Panoramica
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('clients.index')"
                            :active="route().current('clients.*')"
                        >
                            Clienti
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('projects.index')"
                            :active="route().current('projects.*')"
                        >
                            Progetti
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            :href="route('alerts.index')"
                            :active="route().current('alerts.*')"
                        >
                            Avvisi
                            <span
                                v-if="myOpenAlerts > 0"
                                class="ml-1 inline-flex items-center rounded-full bg-fianca-ottone px-2 py-0.5 text-xs font-semibold text-white"
                            >
                                {{ myOpenAlerts }}
                            </span>
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('grants.dashboard')"
                            :active="route().current('grants.dashboard')"
                        >
                            Cruscotto
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('assistant.index')"
                            :active="route().current('assistant.*')"
                        >
                            Assistente
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('grant-applications.index')"
                            :active="route().current('grant-applications.*')"
                        >
                            Pratiche
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('grant-programs.index')"
                            :active="route().current('grant-programs.*')"
                        >
                            Bandi
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('ateco.index')"
                            :active="route().current('ateco.*')"
                        >
                            Codici ATECO
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role !== 'client'"
                            :href="route('radar.index')"
                            :active="route().current('radar.*')"
                        >
                            Radar
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role === 'client'"
                            :href="route('client-area.index')"
                            :active="route().current('client-area.*')"
                        >
                            Area Cliente
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('users.index')"
                            :active="route().current('users.*')"
                        >
                            Utenti
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('audit.index')"
                            :active="route().current('audit.*')"
                        >
                            Registro
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('settings.index')"
                            :active="route().current('settings.*')"
                        >
                            Configurazioni
                        </ResponsiveNavLink>
                    </div>

                    <!-- Responsive Settings Options -->
                    <div
                        class="border-t border-gray-200 pb-1 pt-4"
                    >
                        <div class="px-4">
                            <div
                                class="text-base font-medium text-gray-800"
                            >
                                {{ $page.props.auth.user.name }}
                            </div>
                            <div class="text-sm font-medium text-gray-500">
                                {{ $page.props.auth.user.email }}
                            </div>
                        </div>

                        <div class="mt-3 space-y-1">
                            <ResponsiveNavLink :href="route('profile.edit')">
                                Il mio profilo
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Esci
                            </ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Page Heading -->
            <header
                class="bg-white shadow"
                v-if="$slots.header"
            >
                <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page Content -->
            <main>
                <slot />
            </main>
            <FiancaFooter />
        </div>
    </div>
</template>
