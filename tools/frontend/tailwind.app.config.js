// Mirrors the inline tailwind.config previously used with the Play CDN in index.php.
const safelist = require('./tailwind.safelist.json');

module.exports = {
  darkMode: 'class',
  content: [
    '../../index.php',
    '../../app.js',
    '../../assets/*.js',
    '../../includes/**/*.php',
    '../../api/**/*.php',
  ],
  safelist: safelist.app || [],
  theme: {
    extend: {
      colors: {
        'oxyfit-red': '#DA092D',
        'oxyfit-red-hover': '#b90322',
        'oxyfit-dark': '#0F172B',
        surface: '#f8fafc',
        'border-light': '#e2e8f0',
      },
      fontFamily: {
        sans: ['Plus Jakarta Sans', 'Inter', 'sans-serif'],
      },
    },
  },
  plugins: [require('@tailwindcss/forms'), require('@tailwindcss/container-queries')],
};
