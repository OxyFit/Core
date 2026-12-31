// Standalone pages (admission, belt exam, ID verification, setup, database-unavailable) used the
// Play CDN without plugins; keep that so their form controls are not restyled.
const safelist = require('./tailwind.safelist.json');

module.exports = {
  content: [
    '../../admission.php',
    '../../belt_exam.php',
    '../../verify.php',
    '../../setup.php',
    '../../includes/db.php',
    '../../assets/public-branding.js',
  ],
  safelist: safelist.public || [],
  theme: {
    extend: {
      fontFamily: {
        sans: ['Plus Jakarta Sans', 'sans-serif'],
      },
    },
  },
  plugins: [],
};
