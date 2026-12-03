import eslint from '@eslint/js';
import globals from 'globals';
import prettierConfig from 'eslint-config-prettier';
import { defineConfig } from 'eslint/config';

// La superficie JS è solo configurazione (vite.config.mjs, stylelint.config.js
// ed eventuali resources/**/*.js): niente stack TypeScript (#173) — la
// validazione reale di vite.config avviene al primo build/dev, sempre e
// rumorosamente, senza il costo di typescript + typescript-eslint.
export default defineConfig([
  { ignores: ['**/vendor/'] },
  {
    files: ['resources/**/*.js', '*.config.js', '*.config.mjs'],
    extends: [
      eslint.configs.recommended,
      prettierConfig,
      {
        languageOptions: {
          globals: { ...globals.node },
        },
      },
    ],
  },
]);
