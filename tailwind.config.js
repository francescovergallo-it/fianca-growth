import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['Figtree', ...defaultTheme.fontFamily.sans],
            },

            colors: {
                /*
                 * Palette FIANCA — VALORI PROVVISORI, DA SOSTITUIRE CON IL
                 * BRAND KIT.
                 *
                 * Sono centralizzati qui proprio perché il giorno in cui
                 * arriva il brand kit si cambiano in un punto solo: le
                 * classi `text-fianca-600`, `bg-fianca-50` e simili usate
                 * nelle pagine non vanno toccate.
                 *
                 * Finché il kit non c'è, l'interfaccia continua a usare
                 * l'indaco di Tailwind: non sostituire i colori a mano nelle
                 * pagine, aspettare i valori definitivi.
                 */
                fianca: {
                    50: '#eef2ff',
                    100: '#e0e7ff',
                    200: '#c7d2fe',
                    300: '#a5b4fc',
                    400: '#818cf8',
                    500: '#6366f1',
                    600: '#4f46e5',
                    700: '#4338ca',
                    800: '#3730a3',
                    900: '#312e81',
                    950: '#1e1b4b',
                },
            },
        },
    },

    plugins: [forms],
};
