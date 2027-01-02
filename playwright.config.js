import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests/browser',
  testMatch: '**/*.spec.js',
  timeout: 240000,
  expect: { timeout: 30000 },
  fullyParallel: false,
  workers: 1,
  reporter: [['list'], ['junit', { outputFile: 'artifacts/browser-ocr-junit.xml' }]],
  use: { browserName: 'chromium', headless: true },
  webServer: {
    // Laravel's Vite plugin blocks its HMR server in CI unless this explicit
    // test-only bypass is set. The production build remains a separate step.
    command: 'LARAVEL_BYPASS_ENV_CHECK=1 npm run dev -- --host 127.0.0.1 --port 4173 --strictPort',
    url: 'http://127.0.0.1:4173/tests/browser/fixtures/harness.html',
    reuseExistingServer: !process.env.CI,
    timeout: 60000,
  },
});
