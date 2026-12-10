import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';
import plugin from 'tailwindcss/plugin';

/*
 * Tema claro y oscuro.
 * Las pantallas usan los colores trekk-* y los grises, índigos y colores de estado de Breeze.
 * Cada color es una variable CSS (--color-<grupo>-<tono>) con dos juegos de valores: el claro en
 * :root y el oscuro en :root.dark. Así las clases no cambian (bg-gray-50, text-trekk-texto, …) y
 * el tema se elige con la clase "dark" en <html> (ver resources/views/app.blade.php).
 */

// Paleta oscura del prototipo (web-page-creation/app/globals.css, bloque .dark), pasada a hex.
// Los grises, índigos y colores de estado tienen las escalas invertidas (50 = oscuro, 900 = claro),
// así las pantallas pensadas para fondo claro toman el tema oscuro sin tocarlas.
const paletaOscura = {
    trekk: {
        fondo: '#09120e',
        texto: '#f1eee7',
        tarjeta: '#111c18',
        primario: '#89d0aa',
        'primario-hover': '#a3e2bf',
        'primario-texto': '#081410',
        secundario: '#1a2a25',
        suave: '#192520',
        'texto-suave': '#9aa9a0',
        acento: '#ee8545',
        error: '#f75d59',
        borde: '#27302d',
    },
    gray: {
        50: '#0f1815',
        100: '#17201d',
        200: '#242e2a',
        300: '#36403c',
        400: '#5b6662',
        500: '#94928a',
        600: '#acaba3',
        700: '#c6c4bc',
        800: '#dcdbd2',
        900: '#f0efe6',
    },
    indigo: {
        50: '#11271c',
        100: '#153223',
        200: '#1c4732',
        300: '#2f6b4e',
        400: '#519773',
        500: '#70b691',
        600: '#89d0aa',
        700: '#a3e2bf',
        800: '#bcebd1',
        900: '#d5f4e2',
    },
    red: {
        50: '#301715',
        100: '#401d1b',
        200: '#572825',
        300: '#773733',
        400: '#bb5752',
        500: '#e3645e',
        600: '#f97770',
        700: '#ff9b93',
        800: '#ffb8b0',
        900: '#ffd6d1',
    },
    green: {
        50: '#102515',
        100: '#12301a',
        200: '#194224',
        300: '#225a31',
        400: '#348f4f',
        500: '#33ac5a',
        600: '#4ac06c',
        700: '#7cd591',
        800: '#a1e4ae',
        900: '#c9f1d0',
    },
    amber: {
        50: '#2a1c07',
        100: '#382404',
        200: '#4d3202',
        300: '#694500',
        400: '#a66d00',
        500: '#ca8000',
        600: '#de9300',
        700: '#eeb154',
        800: '#f8c885',
        900: '#fde0b9',
    },
    emerald: {
        50: '#09251a',
        100: '#053122',
        200: '#03432f',
        300: '#005c41',
        400: '#009267',
        500: '#00b079',
        600: '#00c38b',
        700: '#5ed8a9',
        800: '#8fe6c1',
        900: '#c0f2db',
    },
};

// Paleta clara: la misma marca sobre fondo claro. Las escalas van en el sentido normal
// (50 = claro, 900 = oscuro) y los textos sobre blanco cumplen contraste AA.
const paletaClara = {
    trekk: {
        fondo: '#f6f4ee',
        texto: '#16211c',
        tarjeta: '#ffffff',
        primario: '#2a7350',
        'primario-hover': '#1f5d40',
        'primario-texto': '#ffffff',
        secundario: '#e1eee6',
        suave: '#eceee8',
        'texto-suave': '#56645c',
        acento: '#a94a14',
        error: '#c0362f',
        borde: '#d9ddd6',
    },
    gray: {
        50: '#fafaf8',
        100: '#f3f3f0',
        200: '#e5e5e0',
        300: '#d2d2cb',
        400: '#8f8f87',
        500: '#696961',
        600: '#56564f',
        700: '#44443e',
        800: '#2c2c27',
        900: '#1c1c18',
    },
    indigo: {
        50: '#ecf7f1',
        100: '#d4eee0',
        200: '#aadcc1',
        300: '#77c29d',
        400: '#4aa57a',
        500: '#2f8a5f',
        600: '#267550',
        700: '#1e5f41',
        800: '#174a33',
        900: '#113726',
    },
    red: {
        50: '#fef2f2',
        100: '#fee2e2',
        200: '#fecaca',
        300: '#fca5a5',
        400: '#f87171',
        500: '#ef4444',
        600: '#c62828',
        700: '#a61b1b',
        800: '#991b1b',
        900: '#7f1d1d',
    },
    green: {
        50: '#f0fdf4',
        100: '#dcfce7',
        200: '#bbf7d0',
        300: '#86efac',
        400: '#4ade80',
        500: '#22c55e',
        600: '#15803d',
        700: '#166534',
        800: '#14532d',
        900: '#0f3d23',
    },
    amber: {
        50: '#fffbeb',
        100: '#fef3c7',
        200: '#fde68a',
        300: '#fcd34d',
        400: '#fbbf24',
        500: '#f59e0b',
        600: '#d97706',
        700: '#b45309',
        800: '#92400e',
        900: '#78350f',
    },
    emerald: {
        50: '#ecfdf5',
        100: '#d1fae5',
        200: '#a7f3d0',
        300: '#6ee7b7',
        400: '#34d399',
        500: '#10b981',
        600: '#059669',
        700: '#047857',
        800: '#065f46',
        900: '#064e3b',
    },
};

// '#89d0aa' -> '137 208 170' (canales, para que funcionen las opacidades: bg-trekk-primario/10)
const canales = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(' ');

const variables = (paleta) =>
    Object.fromEntries(
        Object.entries(paleta).flatMap(([grupo, tonos]) =>
            Object.entries(tonos).map(([tono, hex]) => [`--color-${grupo}-${tono}`, canales(hex)]),
        ),
    );

// bg-gray-50 -> rgb(var(--color-gray-50) / <opacidad>)
const colores = Object.fromEntries(
    Object.entries(paletaOscura).map(([grupo, tonos]) => [
        grupo,
        Object.fromEntries(
            Object.keys(tonos).map((tono) => [tono, `rgb(var(--color-${grupo}-${tono}) / <alpha-value>)`]),
        ),
    ]),
);

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.jsx',
    ],

    // El tema oscuro se activa con la clase "dark" en <html>
    darkMode: 'class',

    theme: {
        extend: {
            fontFamily: {
                sans: ['Figtree', ...defaultTheme.fontFamily.sans],
                // Títulos con el estilo del prototipo
                display: ['Fraunces', ...defaultTheme.fontFamily.serif],
            },
            colors: colores,
        },
    },

    plugins: [
        forms,
        plugin(({ addBase }) =>
            addBase({
                // color-scheme: calendarios, barras de scroll y autocompletado del navegador
                ':root': { ...variables(paletaClara), colorScheme: 'light' },
                ':root.dark': { ...variables(paletaOscura), colorScheme: 'dark' },
            }),
        ),
    ],
};
