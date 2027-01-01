import { defineConfig, devices } from '@playwright/test';

/** Application réelle sur une base jetable, fournisseurs simulés (.test). Prérequis : docker compose up -d et npm run build. */
export default defineConfig({
    testDir: 'tests/e2e',
    timeout: 45_000,
    expect: { timeout: 10_000 },
    fullyParallel: false,
    workers: 3,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        baseURL: 'http://localhost:8010',
        locale: 'fr-FR',
        timezoneId: 'Europe/Paris',
        viewport: { width: 1440, height: 900 },
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
    webServer: {
        command: 'sh tests/e2e/serveur.sh',
        url: 'http://127.0.0.1:8010/up',
        timeout: 60_000,
        gracefulShutdown: { signal: 'SIGTERM', timeout: 5_000 },
    },
});
