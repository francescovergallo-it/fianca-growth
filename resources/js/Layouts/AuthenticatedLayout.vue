<script setup>
import { ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link } from '@inertiajs/vue3';

const showingNavigationDropdown = ref(false);
</script>

<template>
    <div>
        <div class="min-h-screen bg-gray-100">
            <nav
                class="border-b border-gray-100 bg-white"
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
                                        class="block h-12 w-24 object-contain"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links -->
                            <div
                                class="hidden space-x-8 sm:-my-px sm:ms-10 sm:flex"
                            >
                                <NavLink
                                    :href="route('dashboard')"
                                    :active="route().current('dashboard')"
                                >
                                    Dashboard
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('clients.index')"
                                    :active="route().current('clients.*')"
                                >
                                    Clienti
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('projects.index')"
                                    :active="route().current('projects.*')"
                                >
                                    Progetti
                                </NavLink>
                                <NavLink
                                    :href="route('alerts.index')"
                                    :active="route().current('alerts.*')"
                                >
                                    Avvisi
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('grants.dashboard')"
                                    :active="route().current('grants.dashboard')"
                                >
                                    Cruscotto
                                </NavLink>
                                <!--
                                    Capitoli di spesa: terza pagina d'insieme,
                                    e risponde a una domanda che le altre due
                                    non coprono - su cosa si sta spendendo.
                                -->
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('grants.expense-chapters')"
                                    :active="
                                        route().current('grants.expense-chapters')
                                    "
                                >
                                    Capitoli di spesa
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('assistant.index')"
                                    :active="route().current('assistant.*')"
                                >
                                    Assistente
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('grant-applications.index')"
                                    :active="route().current('grant-applications.*')"
                                >
                                    Pratiche
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('grant-programs.index')"
                                    :active="route().current('grant-programs.*')"
                                >
                                    Bandi
                                </NavLink>
                                <!--
                                    Il proprio lavoro: lo vede chi lavora.
                                    Un visualizzatore non ha attivita' da fare,
                                    e una voce di menu che porta a una pagina
                                    sempre vuota si impara a ignorare.
                                -->
                                <NavLink
                                    v-if="$page.props.auth.can.manage"
                                    :href="route('work.mine')"
                                    :active="route().current('work.mine')"
                                >
                                    Il mio lavoro
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role === 'client'"
                                    :href="route('client-area.index')"
                                    :active="route().current('client-area.*')"
                                >
                                    Area Cliente
                                </NavLink>
                                <!--
                                    Conversazioni: lo vede tutto lo staff, non
                                    solo chi risponde. Un visualizzatore che
                                    non sa cosa il cliente ha chiesto risponde
                                    al telefono cose diverse da quelle scritte.
                                -->
                                <NavLink
                                    v-if="$page.props.auth.user.role !== 'client'"
                                    :href="route('threads.index')"
                                    :active="route().current('threads.*')"
                                >
                                    Conversazioni
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.can.supervise"
                                    :href="route('work.supervision')"
                                    :active="route().current('work.supervision')"
                                >
                                    Supervisione
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.can.supervise"
                                    :href="route('work.accounting')"
                                    :active="route().current('work.accounting')"
                                >
                                    Contabilità
                                </NavLink>
                                <!--
                                    Performance ed estratti conto: chi vede
                                    l'intero portafoglio. La prima confronta le
                                    persone fra loro, e aperta a tutti cambia
                                    significato; il secondo decide che un
                                    cliente ha pagato.
                                -->
                                <NavLink
                                    v-if="$page.props.auth.can.supervise"
                                    :href="route('sales.performance')"
                                    :active="route().current('sales.performance')"
                                >
                                    Performance
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.can.supervise"
                                    :href="route('statements.index')"
                                    :active="route().current('statements.*')"
                                >
                                    Estratti conto
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role === 'admin'"
                                    :href="route('users.index')"
                                    :active="route().current('users.*')"
                                >
                                    Utenti
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role === 'admin'"
                                    :href="route('audit.index')"
                                    :active="route().current('audit.*')"
                                >
                                    Registro
                                </NavLink>
                                <NavLink
                                    v-if="$page.props.auth.user.role === 'admin'"
                                    :href="route('settings.index')"
                                    :active="route().current('settings.*')"
                                >
                                    Configurazioni
                                </NavLink>
                            </div>
                        </div>

                        <div class="hidden sm:ms-6 sm:flex sm:items-center">
                            <!-- Settings Dropdown -->
                            <div class="relative ms-3">
                                <Dropdown align="right" width="48">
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
                                        <DropdownLink
                                            :href="route('profile.edit')"
                                        >
                                            Profile
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('logout')"
                                            method="post"
                                            as="button"
                                        >
                                            Log Out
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
                            Dashboard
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
                            v-if="$page.props.auth.user.role === 'client'"
                            :href="route('client-area.index')"
                            :active="route().current('client-area.*')"
                        >
                            Area Cliente
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role === 'admin'"
                            :href="route('users.index')"
                            :active="route().current('users.*')"
                        >
                            Utenti
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role === 'admin'"
                            :href="route('audit.index')"
                            :active="route().current('audit.*')"
                        >
                            Registro
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="$page.props.auth.user.role === 'admin'"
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
                                Profile
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Log Out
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
            <!--
                Due soggetti distinti: a sinistra lo studio che eroga il
                servizio, a destra chi sviluppa il software. I link compaiono
                solo se configurati.
            -->
            <footer class="border-t border-gray-200 bg-white">
                <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs text-gray-600 sm:px-6 lg:px-8">
                    <div class="flex flex-wrap items-center gap-4">
                        <span v-if="$page.props.ownerCompany.display_name" class="font-medium">
                            {{ $page.props.ownerCompany.display_name }}
                        </span>
                        <a
                            v-if="$page.props.ownerCompany.website_url"
                            :href="$page.props.ownerCompany.website_url"
                            target="_blank"
                            rel="noopener"
                            class="text-indigo-600 hover:underline"
                        >
                            Sito aziendale
                        </a>
                        <a
                            v-if="$page.props.ownerCompany.personal_website_url"
                            :href="$page.props.ownerCompany.personal_website_url"
                            target="_blank"
                            rel="noopener"
                            class="text-indigo-600 hover:underline"
                        >
                            Sito personale
                        </a>
                    </div>
                    <span class="text-gray-400">
                        {{ $page.props.product.name }}
                        <template v-if="$page.props.softwareOwner.name">
                            —
                            <a
                                v-if="$page.props.softwareOwner.website_url"
                                :href="$page.props.softwareOwner.website_url"
                                target="_blank"
                                rel="noopener"
                                class="hover:underline"
                            >{{ $page.props.softwareOwner.name }}</a>
                            <span v-else>{{ $page.props.softwareOwner.name }}</span>
                        </template>
                    </span>
                </div>
            </footer>
        </div>
    </div>
</template>
