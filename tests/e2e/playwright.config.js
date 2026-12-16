import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: '.',
    globalSetup: './support/global-setup.js',
    // One worker: steps share one database. CI runs only the folders in critical.json (README → In CI).
    workers: 1,
    retries: process.env.CI ? 1 : 0,
    // A PR or push run that fails 10 tests (after retries) is broken: stop, not wait out the 40-minute limit. 0 = no limit (nightly, by hand).
    maxFailures: ['push', 'pull_request'].includes(process.env.EVENT) ? 10 : 0,
    reporter: process.env.CI ? [['html', { open: 'never', outputFolder: '../../playwright-report' }], ['github'], ['list']] : 'list',
    outputDir: '../../test-results',
    expect: { timeout: 15_000 },
    use: {
        navigationTimeout: 30_000,
        actionTimeout: 15_000,
        baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8010',
        locale: 'id-ID',
        serviceWorkers: 'block',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
    },
    projects: [
        { name: 'setup', testMatch: /auth\.setup\.js/ },
        {
            name: 'chromium',
            testMatch: /features\/.*\.spec\.js/,
            use: { ...devices['Desktop Chrome'] },
            dependencies: ['setup'],
        },
    ],
});
