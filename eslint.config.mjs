// ESLint für die App und ihre E2E-Tests (npm run lint). Formatierung prüft Prettier, unbenutzte Namen prüft TypeScript;
// hier zählen Regeln, die Fehler finden: vergessene Promises, falsche Abhängigkeiten von Hooks, Bedingungen auf Promises.
import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

const rules = {
  '@typescript-eslint/await-thenable': 'error',
  '@typescript-eslint/no-array-delete': 'error',
  '@typescript-eslint/no-duplicate-type-constituents': 'error',
  '@typescript-eslint/no-floating-promises': 'error',
  '@typescript-eslint/no-for-in-array': 'error',
  '@typescript-eslint/no-implied-eval': 'error',
  // async-Funktionen als onClick usw. sind gewollt; geprüft werden Bedingungen und Spreads
  '@typescript-eslint/no-misused-promises': ['error', { checksVoidReturn: false }],
  '@typescript-eslint/only-throw-error': 'error',
  '@typescript-eslint/prefer-promise-reject-errors': 'error',
  '@typescript-eslint/restrict-plus-operands': 'error',
  '@typescript-eslint/unbound-method': 'error',
  'no-constant-condition': ['error', { checkLoops: false }],
  'no-dupe-else-if': 'error',
  'no-self-assign': 'error',
  'no-unsafe-finally': 'error',
  'no-unsafe-optional-chaining': 'error',
  'use-isnan': 'error',
  'valid-typeof': 'error',
};
const forProject = (project) => ({ parser: tseslint.parser, parserOptions: { project, tsconfigRootDir: import.meta.dirname } });

export default [
  { ignores: ['**/dist/', '**/generated/', '**/node_modules/', 'adapters/', '**/test-results/', '**/playwright-report/'] },
  { linterOptions: { reportUnusedDisableDirectives: 'error' } },
  {
    files: ['packages/frontend/src/**/*.{ts,tsx}'],
    plugins: { '@typescript-eslint': tseslint.plugin, 'react-hooks': reactHooks },
    languageOptions: forProject('./packages/frontend/tsconfig.json'),
    rules: { ...rules, 'react-hooks/rules-of-hooks': 'error', 'react-hooks/exhaustive-deps': 'error' },
  },
  {
    files: ['packages/frontend/e2e/**/*.ts'],
    plugins: { '@typescript-eslint': tseslint.plugin },
    languageOptions: forProject('./packages/frontend/e2e/tsconfig.json'),
    rules,
  },
];
