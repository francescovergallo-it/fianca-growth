<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import FiancaFooter from '@/Components/FiancaFooter.vue';
import FiancaHeader from '@/Components/FiancaHeader.vue';
import { Link } from '@inertiajs/vue3';
</script>

<template>
    <div class="flex min-h-screen flex-col bg-fianca-carta">
        <FiancaHeader />

        <div class="flex flex-1 flex-col items-center px-4 py-10">
            <div>
                <Link href="/">
                    <ApplicationLogo variant="horizontal" class="h-16 w-auto object-contain" />
                </Link>
            </div>

            <div
                class="mt-6 w-full overflow-hidden border border-fianca-bordo bg-white px-6 py-4 shadow-sm sm:max-w-md sm:rounded-lg"
            >
                <slot />
            </div>
        </div>

        <FiancaFooter />
    </div>
</template>
