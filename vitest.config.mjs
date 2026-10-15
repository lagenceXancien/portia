import { defineConfig } from 'vitest/config';

export default defineConfig({
  test: {
    include: ['tests/js/**/*.test.js'],
    exclude: ['tmp/**', 'vendor/**', 'node_modules/**', 'public/**'],
  },
});
