<script setup>
/*
 * Il piede della collana FIANCA (kit brand §4).
 *
 * Chi produce il software (Growth Solution Technology) e a chi è concesso su
 * licenza (lo studio, oggi P.A.N.) sono due soggetti distinti, e
 * arrivano entrambi dalla configurazione: lo stesso programma si concede a
 * studi diversi, e il giorno che arriva il secondo non si tocca una vista
 * per cambiare una partita IVA (config/fianca.php -> software_owner,
 * config/owner_company.php).
 */
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage();
const producer = computed(() => page.props.softwareOwner ?? {});
const licensee = computed(() => page.props.ownerCompany ?? {});
const product = computed(() => page.props.product ?? {});
const partner = computed(() => page.props.partner ?? {});

const licenseeCity = computed(() =>
    [licensee.value.city, licensee.value.province ? `(${licensee.value.province})` : '']
        .filter(Boolean)
        .join(' '),
);
const bare = (url) => (url || '').replace(/^https?:\/\//, '').replace(/\/$/, '');
</script>

<template>
    <footer class="border-t border-fianca-bordo bg-growth-50 text-[13px] text-fianca-ardesia">
        <div class="mx-auto max-w-5xl px-4 py-8 sm:px-6 lg:px-8">
            <div class="text-center">
                <div class="font-display text-xl font-extrabold">
                    <span class="uppercase text-fianca-blu" style="letter-spacing: 0.04em">FIANCA</span>
                    <span class="text-growth-700"> Growth</span>
                </div>
                <div class="mt-1 font-mono text-[10.5px] font-medium uppercase text-growth-600" style="letter-spacing: 0.16em">
                    Clienti · Progetti · Bandi · Pratiche · Rendicontazione · AI
                </div>
            </div>

            <div class="mt-6 grid gap-6 border-t border-fianca-bordo pt-6 sm:grid-cols-2">
                <div>
                    <div class="font-mono text-[10.5px] font-medium uppercase text-growth-600" style="letter-spacing: 0.12em">
                        Software prodotto da:
                    </div>
                    <div class="mt-1 font-semibold uppercase text-fianca-blu">{{ producer.name }}</div>
                    <div v-if="producer.holder">{{ producer.holder }}</div>
                    <div v-if="producer.address">{{ producer.address }}</div>
                    <div v-if="producer.city">{{ producer.city }}</div>
                    <div v-if="producer.vat_number">P.IVA {{ producer.vat_number }}</div>
                    <a v-if="producer.website_url" :href="producer.website_url" target="_blank" rel="noopener" class="block text-growth-700 hover:underline">
                        {{ bare(producer.website_url) }}
                    </a>
                    <a v-if="producer.email" :href="`mailto:${producer.email}`" class="block text-growth-700 hover:underline">
                        {{ producer.email }}
                    </a>
                </div>

                <div v-if="licensee.display_name">
                    <div class="font-mono text-[10.5px] font-medium uppercase text-growth-600" style="letter-spacing: 0.12em">
                        Concesso su licenza a:
                    </div>
                    <div class="mt-1 font-semibold text-fianca-blu">{{ licensee.display_name }}</div>
                    <div v-if="licensee.address">{{ licensee.address }}</div>
                    <div v-if="licenseeCity">{{ licenseeCity }}</div>
                    <div v-if="licensee.vat_number">P.IVA {{ licensee.vat_number }}</div>
                    <div v-if="licensee.pec">PEC {{ licensee.pec }}</div>
                    <a v-if="licensee.website_url" :href="licensee.website_url" target="_blank" rel="noopener" class="block text-growth-700 hover:underline">
                        {{ bare(licensee.website_url) }}
                    </a>

                    <div class="mt-4 font-mono text-[10.5px] font-medium uppercase text-growth-600" style="letter-spacing: 0.12em">
                        Responsabile del trattamento dei dati:
                    </div>
                    <div class="mt-1 font-semibold text-fianca-blu">
                        {{ licensee.data_controller || licensee.display_name }}
                    </div>
                </div>
            </div>

            <div v-if="partner.name" class="mt-6 flex items-center justify-center gap-2 text-xs">
                <span>in collaborazione con</span>
                <img v-if="partner.logo" :src="partner.logo" alt="" class="h-[26px] w-auto object-contain">
                <span class="font-semibold text-fianca-blu">{{ partner.name }}</span>
            </div>

            <div v-if="product.version" class="mt-4 text-center font-mono text-[11px]">
                ver. {{ product.version }}
            </div>
        </div>
    </footer>
</template>
