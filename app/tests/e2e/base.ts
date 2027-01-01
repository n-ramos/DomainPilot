import { existsSync } from 'node:fs';
import { test as base, expect, type Page } from '@playwright/test';

export { expect };

export async function connexion(page: Page, email: string, password: string) {
    await page.goto('/login');
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill(password);
    await page
        .getByRole('button', { name: 'Se connecter', exact: true })
        .click();
}

/** Répond à la demande d'identité, quel que soit le moment où elle s'ouvre. */
export async function identite(page: Page, password: string) {
    const dialog = page.getByRole('dialog', { name: 'Confirme ton identité' });
    await page.addLocatorHandler(dialog, async () => {
        await dialog.locator('input[type=password]').fill(password);
        await dialog
            .getByRole('button', { name: 'Confirmer', exact: true })
            .click();
        await expect(dialog).toBeHidden();
    });
}

/**
 * Une session par processus de test : dans une session partagée, une page ouverte en parallèle consomme
 * les messages destinés à une autre. Réutilisée après un échec, car les connexions sont limitées par minute.
 */
export const test = base.extend<object, { session: string }>({
    session: [
        async ({ browser }, use, info) => {
            const path = `test-results/session-${info.parallelIndex}.json`;

            if (!existsSync(path)) {
                const page = await browser.newPage({
                    baseURL: 'http://localhost:8010',
                    storageState: undefined,
                });
                await connexion(
                    page,
                    'demo@domainpilot.test',
                    'demo-domainpilot',
                );
                await expect(
                    page.getByRole('heading', { name: 'Vue d’ensemble' }),
                ).toBeVisible();
                await page.goto('/parametres/securite');
                await page
                    .locator('input[type=password]')
                    .fill('demo-domainpilot');
                await page
                    .getByRole('button', { name: 'Confirmer', exact: true })
                    .click();
                await expect(
                    page.getByRole('heading', { name: 'Paramètres' }),
                ).toBeVisible();
                await page.context().storageState({ path });
                await page.close();
            }

            await use(path);
        },
        { scope: 'worker' },
    ],
    storageState: ({ session }, use) => use(session),
    page: async ({ page }, use) => {
        const errors: string[] = [];
        page.on('pageerror', (e) => errors.push(e.message));
        page.on(
            'console',
            (m) =>
                m.type() === 'error' &&
                !m.text().includes('status of 4') &&
                errors.push(m.text()),
        );
        await identite(page, 'demo-domainpilot');
        await use(page);
        expect(errors, 'erreurs JavaScript').toEqual([]);
    },
});
