import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/*
 * FIANCA Growth — il brand FIANCA (Direzione Civica) sull'intera piattaforma.
 *
 * Fonte: public/brand/BRAND.md, copiato dall'hub (C:\FIANCA\fianca-hub). Le
 * scale sono calcolate con lo strumento dell'hub (documenti/strumenti/
 * gamma.py) a partire da colori del brand: non vanno ritoccate a occhio.
 *
 * Le pagine usano da sempre le classi standard di Tailwind (indigo, gray,
 * emerald, rose, amber...). Invece di riscrivere migliaia di classi, qui le
 * stesse palette vengono RIDEFINITE con i colori FIANCA, così ogni pagina
 * prende il brand senza essere toccata:
 *
 *   indigo, blue, sky, violet, purple  →  colore fascicolo di Growth, blu acciaio #2D5674
 *   gray, slate, zinc, neutral, stone  →  neutri di marca: carta, bordo, ardesia, inchiostro
 *   emerald, green, teal               →  stato «attivo / pagato»   #2E6B4F
 *   rose, red                          →  stato «errore / scartato» #A03328
 *   amber, yellow, orange              →  stato «in attesa»         #8A6D2F
 *
 * Regola della collana: il colore fascicolo identifica il PRODOTTO, non uno
 * stato. Gli stati restano gli stessi in tutti i programmi FIANCA.
 */

// Colore fascicolo di FIANCA Growth: blu acciaio, tinta 205°.
// 700 è la base: bianco sopra 7,79:1, sopra la carta 7,09:1 (AAA).
const growth = {
    50: '#F3F7F9',
    100: '#E5ECF1',
    200: '#C6D5E0',
    300: '#98B6CC',
    400: '#6B97B7',
    500: '#5180A2',
    600: '#37698E',
    700: '#2D5674',
    800: '#24455D',
    900: '#1B3345',
    950: '#12212D',
};

// Neutri di marca. 50 = carta protocollo, 200 = bordo, 600 = ardesia,
// 900 = inchiostro d'atto.
const neutri = {
    50: '#F6F4EF',
    100: '#EFECE5',
    200: '#DDD9CF',
    300: '#C9C4B8',
    400: '#9A9FA6',
    500: '#6B7480',
    600: '#55606E',
    700: '#3A4451',
    800: '#222C38',
    900: '#111820',
    950: '#0B1016',
};

// Stati FIANCA: 700 è il colore del testo, 50/100 il fondo tenue.
const ok = {
    50: '#F3F9F6',
    100: '#E5F1EB',
    200: '#C6DED3',
    300: '#98C8B2',
    400: '#6BB291',
    500: '#529C7A',
    600: '#398562',
    700: '#2E6B4F',
    800: '#25563F',
    900: '#1B402F',
    950: '#122A1F',
};

const errore = {
    50: '#FBF4F4',
    100: '#F5E8E6',
    200: '#E8CBC8',
    300: '#DAA19C',
    400: '#CC776F',
    500: '#C3594E',
    600: '#BA3B2E',
    700: '#A03328',
    800: '#812920',
    900: '#5F1E18',
    950: '#3E1410',
};

const attesa = {
    50: '#FAF8F4',
    100: '#F3EFE7',
    200: '#E4DBC8',
    300: '#D2C19C',
    400: '#C0A771',
    500: '#B29454',
    600: '#A38138',
    700: '#8A6D2F',
    800: '#6F5826',
    900: '#52411C',
    950: '#352A12',
};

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
                // Interfaccia: IBM Plex Sans. Titoli: Archivo 800 maiuscolo.
                // Dati (importi, date, codici): IBM Plex Mono.
                sans: ['"IBM Plex Sans"', ...defaultTheme.fontFamily.sans],
                display: ['Archivo', 'Arial', 'sans-serif'],
                mono: ['"IBM Plex Mono"', ...defaultTheme.fontFamily.mono],
            },

            colors: {
                // I colori di marca, per nome.
                fianca: {
                    blu: '#14263F',
                    carta: '#F6F4EF',
                    ottone: '#A9803C',
                    ardesia: '#55606E',
                    inchiostro: '#111820',
                    bordo: '#DDD9CF',
                    ...growth,
                },
                growth,

                indigo: growth,
                blue: growth,
                sky: growth,
                violet: growth,
                purple: growth,

                gray: neutri,
                slate: neutri,
                zinc: neutri,
                neutral: neutri,
                stone: neutri,

                emerald: ok,
                green: ok,
                teal: ok,

                rose: errore,
                red: errore,

                amber: attesa,
                yellow: attesa,
                orange: attesa,
            },

            // Angoli d'atto: 4px, card 6px. Mai angoli morbidi.
            borderRadius: {
                sm: '2px',
                DEFAULT: '4px',
                md: '4px',
                lg: '6px',
                xl: '6px',
                '2xl': '6px',
                '3xl': '6px',
            },

            // Un'ombra sola.
            boxShadow: {
                sm: '0 1px 2px rgba(17, 24, 32, .07)',
                DEFAULT: '0 1px 2px rgba(17, 24, 32, .07)',
                md: '0 1px 2px rgba(17, 24, 32, .07)',
                lg: '0 1px 2px rgba(17, 24, 32, .07)',
                xl: '0 1px 2px rgba(17, 24, 32, .07)',
            },

            ringColor: {
                DEFAULT: '#A9803C',
            },
        },
    },

    plugins: [forms],
};
