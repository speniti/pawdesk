import eslint from '@eslint/js';
import globals from 'globals';
import prettierConfig from 'eslint-config-prettier';
import { defineConfig } from 'eslint/config';

// La superficie JS è solo configurazione ed eventuali script client-side:
// niente stack TypeScript (#173) — la validazione reale di vite.config avviene
// al primo build/dev, sempre e rumorosamente, senza il costo di typescript +
// typescript-eslint.
//
// Globali separati per ambiente (review code-reviewer 03/12/2026, #175 M1):
// i config girano in Node, gli script in resources/ girano nel browser —
// con un blocco unico globals.node, no-undef (riattivato da recommended
// dopo l'addio a typescript-eslint) avrebbe respinto window/document.
export default defineConfig([
  { ignores: ['**/vendor/'] },
  {
    files: ['*.config.js', '*.config.mjs'],
    extends: [eslint.configs.recommended, prettierConfig],
    languageOptions: {
      globals: { ...globals.node },
    },
  },
  {
    files: ['resources/**/*.js'],
    extends: [eslint.configs.recommended, prettierConfig],
    languageOptions: {
      globals: { ...globals.browser },
    },
  },
]);
