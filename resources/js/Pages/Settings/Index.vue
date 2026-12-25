<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    groups: { type: Array, required: true },
    settings: { type: Array, required: true },
    lastUpdate: { type: Object, default: null },
    environment: { type: Object, required: true },
    canEditPlatform: { type: Boolean, default: false },
    studio: { type: Object, default: () => ({}) },
    logo: { type: Object, default: () => ({ image: null, own: false }) },
});

const logoForm = useForm({ logo: null });
const uploadLogo = (event) => {
    logoForm.logo = event.target.files[0] ?? null;
    if (logoForm.logo) {
        logoForm.post(route('settings.logo.store'), { preserveScroll: true, onFinish: () => (event.target.value = '') });
    }
};

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success || '');
const flashError = computed(() => page.props.flash?.error || '');

// Il form parte dai valori attuali. I segreti partono vuoti: inviarli vuoti
// significa "non modificare", così la maschera non sovrascrive la chiave.
const visibleSettings = computed(() =>
    props.settings.filter((item) => item.tenant_scoped || props.canEditPlatform),
);

const initialValues = () => {
    const values = {};
    // Solo le voci visibili: rispedire una voce di piattaforma che non si puo'
    // modificare farebbe rispondere 403 al salvataggio di tutto il resto.
    visibleSettings.value.forEach((item) => {
        values[item.key] = item.secret ? '' : (item.value ?? '');
    });
    return values;
};

const form = useForm(initialValues());

const settingsByGroup = (groupKey) =>
    visibleSettings.value.filter((item) => item.group === groupKey);

// Un gruppo di sole voci di piattaforma non compare affatto a un
// amministratore di studio: una sezione vuota sembra un guasto.
const visibleGroups = computed(() =>
    props.groups.filter((group) => settingsByGroup(group.key).length > 0),
);

const errorFor = (key) => form.errors[key];

const sourceLabel = (item) => {
    if (item.source === 'studio') return 'impostato da questo studio';
    if (item.source === 'database') return item.tenant_scoped ? 'valore comune' : 'impostato qui';
    if (item.source === 'env') return 'da file .env';
    return 'non configurato';
};

const sourceClass = (item) => {
    if (item.source === 'studio') return 'text-indigo-700';
    if (item.source === 'database') return 'text-gray-500';
    if (item.source === 'env') return 'text-gray-500';
    return 'text-amber-700';
};

const DRIVE_CLIENTS = 'studio.drive_client_documents';

const submit = () => {
    const saved = props.settings.find((item) => item.key === DRIVE_CLIENTS)?.value;

    if (
        form[DRIVE_CLIENTS] &&
        !saved &&
        !confirm(
            'Da ora cartelle, documenti e fatture dei clienti andranno anche su Google Drive.\n\n'
            + "Continua solo se hai già pubblicato l'informativa privacy che cita Google.",
        )
    ) {
        return;
    }

    // Le chiavi contengono punti e `useForm` le spedirebbe annidate
    // ({ mail: { host } }): il server, che le legge piatte, non salverebbe niente.
    form.transform(() =>
        Object.fromEntries(visibleSettings.value.map((item) => [item.key, form[item.key]])),
    ).put(route('settings.update'), {
        preserveScroll: true,
        onSuccess: () => {
            // Ripulisce solo i campi segreti: i valori salvati restano a video.
            props.settings
                .filter((item) => item.secret)
                .forEach((item) => {
                    form[item.key] = '';
                });
        },
    });
};

const resetSetting = (item) => {
    if (!confirm(`Riportare "${item.label}" al valore del file .env?`)) {
        return;
    }
    router.post(
        route('settings.reset'),
        { key: item.key },
        { preserveScroll: true },
    );
};

const sendTestMail = () => {
    router.post(route('settings.test-mail'), {}, { preserveScroll: true });
};

const testAi = (provider) => {
    router.post(route('settings.test-ai'), { provider }, { preserveScroll: true });
};
</script>

<template>
    <Head title="Configurazioni" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Configurazioni</h2>
                <p v-if="lastUpdate" class="text-sm text-gray-500">
                    Ultima modifica: {{ lastUpdate.at }} ({{ lastUpdate.by }})
                </p>
            </div>
        </template>

        <div class="py-8">
            <form class="mx-auto max-w-4xl space-y-6 sm:px-6 lg:px-8" @submit.prevent="submit">
                <div v-if="flashSuccess" class="rounded border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                    {{ flashSuccess }}
                </div>
                <div v-if="flashError" class="rounded border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ flashError }}
                </div>

                <!--
                    I testi dell'Area Cliente stanno in una pagina a parte: non
                    sono chiavi di configurazione, sono documenti con versioni e
                    accettazioni, e mischiarli con SMTP e API key renderebbe
                    illeggibili entrambe le cose.
                -->
                <Link
                    :href="route('settings.integrations.index')"
                    class="block rounded border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900 shadow-sm transition hover:border-indigo-300"
                >
                    <strong>Integrazioni</strong> — stato della sincronizzazione con Notion,
                    prove di connessione, errori &rarr;
                </Link>

                <Link
                    :href="route('settings.document-validity.index')"
                    class="block rounded border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900 shadow-sm transition hover:border-indigo-300"
                >
                    <strong>Validità dei documenti</strong>: per quanti giorni vale una visura, un
                    DURC e gli altri documenti &rarr;
                </Link>

                <Link
                    :href="route('settings.client-area-texts.index')"
                    class="block rounded border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900 shadow-sm transition hover:border-indigo-300"
                >
                    <strong>Testi dell'Area Cliente</strong> — guida «Come funziona»,
                    informativa privacy e consenso al trattamento tramite AI &rarr;
                </Link>

                <div class="rounded border border-gray-200 bg-white px-4 py-3 text-sm text-gray-600 shadow-sm">
                    <p>
                        Ambiente: <strong>{{ environment.name }}</strong>
                        <span v-if="environment.debug" class="ml-2 text-amber-700">
                            — debug attivo (da disattivare in produzione)
                        </span>
                    </p>
                    <p class="mt-1">
                        Le chiavi sono salvate cifrate e non vengono mai mostrate per intero.
                        Una voce vuota eredita il valore del file <code>.env</code>.
                    </p>
                </div>

                <section class="rounded bg-white p-6 shadow">
                    <h3 class="text-base font-semibold text-gray-900">Logo sui documenti</h3>
                    <p class="mt-1 text-sm text-gray-600">
                        Compare in testa ai PDF, come il piano di investimenti. Nome, indirizzo e partita IVA si cambiano qui sotto.
                    </p>
                    <div class="mt-4 flex flex-wrap items-center gap-6">
                        <img v-if="logo.image" :src="logo.image" alt="Logo in uso" class="max-h-20 max-w-[16rem] rounded border border-gray-200 p-2" />
                        <p v-else class="text-sm text-gray-600">Nessun logo.</p>
                        <div>
                            <label for="studio_logo" class="block text-sm font-medium text-gray-700">
                                {{ logo.own ? 'Cambia il logo' : 'Carica il logo del tuo studio' }} (PNG o JPG, fino a 2 MB)
                            </label>
                            <input id="studio_logo" type="file" accept=".png,.jpg,.jpeg" :disabled="logoForm.processing" class="mt-1 block text-sm" @change="uploadLogo" />
                            <InputError class="mt-1" :message="logoForm.errors.logo" />
                        </div>
                        <SecondaryButton v-if="logo.own" type="button" @click="router.delete(route('settings.logo.destroy'), { preserveScroll: true })">
                            Togli il logo
                        </SecondaryButton>
                    </div>
                </section>

                <section
                    v-for="group in visibleGroups"
                    :key="group.key"
                    class="rounded bg-white p-6 shadow"
                >
                    <h3 class="text-base font-semibold text-gray-900">{{ group.label }}</h3>
                    <p class="mt-1 text-sm text-gray-600">{{ group.description }}</p>

                    <div class="mt-5 space-y-5">
                        <div v-for="item in settingsByGroup(group.key)" :key="item.key">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <InputLabel :for="item.key" :value="item.label" />
                                <span class="text-xs" :class="sourceClass(item)">
                                    {{ sourceLabel(item) }}
                                    <button
                                        v-if="item.overridden"
                                        type="button"
                                        class="ml-2 underline hover:text-gray-900"
                                        @click="resetSetting(item)"
                                    >
                                        {{ item.tenant_scoped ? 'ripristina' : 'ripristina .env' }}
                                    </button>
                                </span>
                            </div>

                            <!-- Booleano -->
                            <label v-if="item.type === 'boolean'" class="mt-2 flex items-center gap-2 text-sm text-gray-700">
                                <input
                                    :id="item.key"
                                    v-model="form[item.key]"
                                    type="checkbox"
                                    class="rounded border-gray-300"
                                />
                                Attiva
                            </label>

                            <!-- Elenco -->
                            <select
                                v-else-if="item.type === 'select'"
                                :id="item.key"
                                v-model="form[item.key]"
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm"
                            >
                                <option value="">Non impostato</option>
                                <option v-for="(label, value) in item.options" :key="value" :value="value">
                                    {{ label }}
                                </option>
                            </select>

                            <!-- Segreto -->
                            <div v-else-if="item.secret">
                                <TextInput
                                    :id="item.key"
                                    v-model="form[item.key]"
                                    type="password"
                                    class="mt-1 block w-full"
                                    autocomplete="new-password"
                                    :placeholder="item.masked || item.placeholder || ''"
                                />
                                <p v-if="item.configured" class="mt-1 text-xs text-gray-500">
                                    Attualmente impostata: {{ item.masked }}
                                </p>
                                <p v-else class="mt-1 text-xs text-amber-700">
                                    Nessuna chiave configurata.
                                </p>
                            </div>

                            <!-- Numero e testo -->
                            <TextInput
                                v-else
                                :id="item.key"
                                v-model="form[item.key]"
                                :type="item.type === 'number' ? 'number' : item.type === 'email' ? 'email' : 'text'"
                                class="mt-1 block w-full"
                                :placeholder="item.placeholder || ''"
                            />

                            <p v-if="item.help" class="mt-1 text-xs text-gray-500">{{ item.help }}</p>
                            <InputError class="mt-1" :message="errorFor(item.key)" />
                        </div>
                    </div>

                    <div v-if="group.key === 'mail'" class="mt-5 border-t border-gray-100 pt-4">
                        <SecondaryButton type="button" @click="sendTestMail">
                            Invia email di prova
                        </SecondaryButton>
                        <p class="mt-1 text-xs text-gray-500">
                            Salva prima le modifiche: la prova usa la configurazione in vigore e
                            scrive all'indirizzo del tuo utente.
                        </p>
                    </div>

                    <div v-if="group.key === 'ai_claude'" class="mt-5 border-t border-gray-100 pt-4">
                        <SecondaryButton type="button" @click="testAi('claude')">
                            Verifica chiave Claude
                        </SecondaryButton>
                        <p class="mt-1 text-xs text-gray-500">
                            Interroga l'elenco dei modelli: nessun contenuto generato, nessun costo.
                        </p>
                    </div>

                    <div v-if="group.key === 'ai_gemini'" class="mt-5 border-t border-gray-100 pt-4">
                        <SecondaryButton type="button" @click="testAi('gemini')">
                            Verifica chiave Gemini
                        </SecondaryButton>
                        <p class="mt-1 text-xs text-gray-500">
                            Interroga l'elenco dei modelli: nessun contenuto generato, nessun costo.
                        </p>
                    </div>
                </section>

                <div class="flex items-center gap-3">
                    <PrimaryButton :disabled="form.processing">Salva configurazione</PrimaryButton>
                    <span v-if="form.recentlySuccessful" class="text-sm text-gray-600">Salvato.</span>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
