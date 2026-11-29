<script setup>
/*
 * «Cosa fare qui»: la guida della prima pagina dell'Area Cliente.
 *
 * Fino al 29/11/2026 un cliente appena invitato entrava e trovava l'elenco
 * vuoto delle pratiche e un «non serve niente da voi»: non capiva a cosa
 * servisse l'area né cosa ci si aspettasse da lui. Qui sono i quattro modi
 * in cui la usa davvero, ognuno con il suo stato e il suo bottone.
 *
 * Al primo accesso è aperta. Chi l'ha letta la chiude con «Ho capito» e
 * resta un collegamento per riaprirla: la scelta vale su quel browser.
 */
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

const props = defineProps({
    isNew: { type: Boolean, default: false },
    documentsInArchive: { type: Number, default: 0 },
    hasSomethingToDo: { type: Boolean, default: false },
    awaitingOpportunities: { type: Number, default: 0 },
    applications: { type: Number, default: 0 },
});

const STORAGE_KEY = 'fianca_client_guide_hidden';
const hidden = ref(false);

onMounted(() => {
    try {
        hidden.value = !props.isNew && window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch {
        hidden.value = false;
    }
});

const hide = () => {
    hidden.value = true;
    try {
        window.localStorage.setItem(STORAGE_KEY, '1');
    } catch {
        // Senza localStorage la guida resta aperta: meglio che sparire.
    }
};

const show = () => {
    hidden.value = false;
    try {
        window.localStorage.removeItem(STORAGE_KEY);
    } catch {
        // niente
    }
};

// state: 'todo' = c'è da fare adesso, 'done' = fatto, 'info' = come funziona.
const steps = computed(() => [
    {
        key: 'documents',
        title: 'Mandateci i documenti che vi chiediamo',
        text: props.hasSomethingToDo
            ? 'Ci sono documenti da caricare: li trovate qui sotto, nel riquadro arancione.'
            : props.documentsInArchive > 0
              ? `Ne avete già caricati ${props.documentsInArchive}. Quando ne serve un altro ve lo chiediamo qui e per email.`
              : 'Ve li chiediamo noi, uno per uno, e li trovate in cima a questa pagina. Se avete già visura e ultimi bilanci potete caricarli subito.',
        state: props.hasSomethingToDo ? 'todo' : props.documentsInArchive > 0 ? 'done' : 'info',
        href: route('client-area.documents.index'),
        action: 'Vai a Documenti',
    },
    {
        key: 'opportunities',
        title: 'Diteci se un bando vi interessa',
        text: props.awaitingOpportunities > 0
            ? `Vi abbiamo proposto ${props.awaitingOpportunities === 1 ? 'un bando' : `${props.awaitingOpportunities} bandi`}: rispondete «Mi interessa» o «Non ora», qui sotto.`
            : 'Quando troviamo un bando adatto alla vostra azienda lo vedete qui: basta rispondere «Mi interessa» o «Non ora».',
        state: props.awaitingOpportunities > 0 ? 'todo' : 'info',
        href: props.awaitingOpportunities > 0 ? '#bandi' : null,
        action: 'Vedi le proposte',
    },
    {
        key: 'applications',
        title: 'Seguite le pratiche',
        text: props.applications > 0
            ? 'Ogni pratica dice a che punto è e cosa manca. Non serve telefonare per sapere come va.'
            : 'Quando apriamo una pratica la trovate qui, con lo stato e cosa manca.',
        state: 'info',
        href: null,
    },
    {
        key: 'write',
        title: 'Scriveteci quando avete un dubbio',
        text: 'Da «Scrivici» la domanda arriva allo studio e la risposta resta qui, visibile anche ai vostri colleghi.',
        state: 'info',
        href: route('client-area.threads.index'),
        action: 'Scrivici',
    },
]);

const todoCount = computed(() => steps.value.filter((step) => step.state === 'todo').length);
</script>

<template>
    <section
        v-if="!hidden"
        class="rounded-xl border border-fianca-bordo border-t-[3px] border-t-fianca-ottone bg-white p-4 sm:p-5"
        aria-labelledby="guida-titolo"
    >
        <div class="flex items-start justify-between gap-3">
            <div>
                <p class="font-mono text-[11px] font-medium uppercase tracking-widest text-fianca-ottone">
                    {{ isNew ? 'Benvenuti' : 'Cosa fare qui' }}
                </p>
                <h2 id="guida-titolo" class="mt-1 text-base font-semibold text-fianca-blu sm:text-lg">
                    {{
                        isNew
                            ? 'Questa è la vostra area: ecco come si usa'
                            : todoCount
                              ? `${todoCount === 1 ? 'C\'è una cosa' : `Ci sono ${todoCount} cose`} da fare`
                              : 'Per ora non dovete fare niente'
                    }}
                </h2>
                <p v-if="isNew" class="mt-1 text-sm text-gray-700">
                    Qui lavoriamo insieme sulle agevolazioni per la vostra azienda. Voi ci mandate i
                    documenti e ci dite cosa vi interessa; noi cerchiamo i bandi, prepariamo le
                    pratiche e vi teniamo aggiornati. Quando serve qualcosa vi arriva un'email.
                </p>
            </div>
        </div>

        <ol class="mt-4 space-y-3">
            <li v-for="(step, index) in steps" :key="step.key" class="flex gap-3">
                <span
                    class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                    :class="{
                        'bg-amber-600 text-white': step.state === 'todo',
                        'bg-green-700 text-white': step.state === 'done',
                        'bg-growth-100 text-growth-800': step.state === 'info',
                    }"
                    :aria-label="step.state === 'todo' ? 'Da fare' : step.state === 'done' ? 'Fatto' : undefined"
                >
                    {{ step.state === 'done' ? '✓' : index + 1 }}
                </span>
                <div class="min-w-0">
                    <p class="font-medium text-gray-900">
                        {{ step.title }}
                        <span v-if="step.state === 'todo'" class="ml-1 text-xs font-semibold text-amber-700">da fare</span>
                    </p>
                    <p class="text-sm text-gray-600">{{ step.text }}</p>
                    <template v-if="step.href && step.action">
                        <a
                            v-if="step.href.startsWith('#')"
                            :href="step.href"
                            class="mt-1 inline-block text-sm font-semibold text-growth-700 hover:underline"
                            >{{ step.action }} →</a
                        >
                        <Link
                            v-else
                            :href="step.href"
                            class="mt-1 inline-block text-sm font-semibold text-growth-700 hover:underline"
                            >{{ step.action }} →</Link
                        >
                    </template>
                </div>
            </li>
        </ol>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 pt-3 text-sm">
            <Link :href="route('client-area.guide.index')" class="text-growth-700 hover:underline">
                Come funziona, nel dettaglio
            </Link>
            <button
                type="button"
                class="rounded-lg border border-gray-300 px-4 py-2 font-medium text-gray-700 hover:bg-gray-50"
                @click="hide"
            >
                Ho capito
            </button>
        </div>
    </section>

    <p v-else class="text-right text-sm">
        <button type="button" class="text-growth-700 hover:underline" @click="show">
            Come si usa quest'area
        </button>
    </p>
</template>
