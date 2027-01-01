import AxeBuilder from '@axe-core/playwright';
import { test as anonymous } from '@playwright/test';
import { connexion, expect, test } from './base';

const PAGES = [
    '/',
    '/domaines',
    '/domaines/nouveau',
    '/domaines/1',
    '/domaines/1/configurer',
    '/domaines/2',
    ...[
        'routes',
        'messagerie',
        'protection',
        'seo',
        'monitoring',
        'zone',
        'apercu',
    ].map((t) => `/domaines/1?onglet=${t}`),
    '/zones-dns',
    '/serveurs',
    '/stockage',
    '/messagerie',
    '/securite',
    '/search-console',
    '/monitoring',
    '/journal',
    '/notifications',
    '/connexions',
    '/parametres/profil',
    '/parametres/securite',
    '/parametres/espace',
    '/parametres/apparence',
    '/parametres/mise-a-jour',
    '/confidentialite',
];

for (const width of [390, 768, 1440, 1920]) {
    test.describe(`${width} px`, () => {
        test.use({
            viewport: { width, height: 900 },
            isMobile: width === 390,
            hasTouch: width === 390,
        });
        test('aucun débordement horizontal', async ({ page }) => {
            for (const url of PAGES) {
                await page.goto(url);
                await expect(page.locator('h1')).toHaveCount(1);
                expect(
                    await page.evaluate(
                        () =>
                            document.documentElement.scrollWidth -
                            document.documentElement.clientWidth,
                    ),
                    url,
                ).toBeLessThanOrEqual(0);
            }
        });
    });
}

for (const scheme of ['light', 'dark'] as const) {
    test(`WCAG 2.2 AA, thème ${scheme}`, async ({ page, context }) => {
        // Une analyse complète par page : environ 50 s sur les machines de la CI.
        test.setTimeout(120_000);
        await context.addInitScript(
            (s) => localStorage.setItem('appearance', s),
            scheme,
        );
        const found: string[] = [];
        for (const url of PAGES) {
            await page.goto(url);
            await page.waitForLoadState('networkidle');
            expect(
                await page
                    .locator('html')
                    .evaluate((e) => e.classList.contains('dark')),
            ).toBe(scheme === 'dark');
            const { violations } = await new AxeBuilder({ page })
                .withTags([
                    'wcag2a',
                    'wcag2aa',
                    'wcag21a',
                    'wcag21aa',
                    'wcag22aa',
                ])
                .analyze();
            found.push(
                ...violations.map(
                    (v) =>
                        `${url} ${v.id} ×${v.nodes.length} ${v.nodes[0].target.join(' ')} ${v.nodes[0].any[0]?.message ?? ''}`,
                ),
            );
        }
        expect(found).toEqual([]);
    });
}

test('reste accessible quand les captures manquent', async ({ page }) => {
    await page.route('**/apercus/**', (route) =>
        route.fulfill({ contentType: 'image/webp', body: '' }),
    );
    for (const url of ['/domaines', '/domaines/1']) {
        await page.goto(url);
        await expect(page.getByText('Image illisible').first()).toBeVisible();
        const { violations } = await new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
            .analyze();
        expect(violations.map((v) => `${url} ${v.id}`)).toEqual([]);
    }
});

test('se pilote au clavier', async ({ page }) => {
    await page.goto('/');
    await page.keyboard.press('Tab');
    await expect(page.getByRole('link', { name: /contenu/i })).toBeFocused();
    await page.goto('/domaines/1?onglet=zone');
    const add = page.getByRole('button', { name: 'Ajouter une entrée' });
    await add.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(add).toBeFocused();
});

test('la demande d’identité passe devant un formulaire ouvert après navigation', async ({
    page,
}) => {
    const identity = page.getByRole('dialog', {
        name: 'Confirme ton identité',
    });
    await page.removeLocatorHandler(identity);
    await page.route('**/user/confirmed-password-status*', (route) =>
        route.fulfill({ json: { confirmed: false } }),
    );
    // Par le menu : un chargement direct de la page empile les fenêtres dans l'autre ordre.
    await page.goto('/');
    await page.getByRole('link', { name: 'Connexions', exact: true }).click();
    await page.getByRole('button', { name: 'Connecter Gandi' }).click();
    const token = page.getByLabel('Jeton d’API', { exact: true });
    await token.fill('jeton-de-test');
    await page.getByRole('button', { name: 'Enregistrer et tester' }).click();
    // Un clic échoue si une autre fenêtre recouvre le champ.
    await identity.locator('input[type=password]').click({ timeout: 5_000 });
    await page.keyboard.press('Escape');
    await expect(identity).toBeHidden();
    await expect(token).toHaveValue('jeton-de-test');
});

test('l’écran Connexions protège la saisie et nomme ses actions', async ({
    page,
}) => {
    await page.goto('/connexions');
    await expect(
        page.getByRole('button', { name: 'Tester Gandi', exact: true }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Connecter Gandi' }).click();
    const form = page.getByRole('dialog').filter({ hasText: 'Jeton d’API' });
    await expect(
        form.getByRole('link', { name: /Documentation/ }),
    ).toHaveAttribute('href', 'https://api.gandi.net/docs/domains/');
    const token = form.getByLabel('Jeton d’API', { exact: true });
    await token.fill('jeton-de-test');
    await page.keyboard.press('Escape');
    const warning = page
        .getByRole('dialog', { name: /^Installer/ })
        .or(page.getByRole('dialog').filter({ hasNotText: 'Jeton d’API' }));
    await expect(warning).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(token).toHaveValue('jeton-de-test');
});

test('l’assistant relie ses erreurs au champ et suit chaque étape au clavier', async ({
    page,
}) => {
    await page.goto('/domaines/nouveau');
    const name = page.getByLabel('Nom de domaine');
    const next = page.getByRole('button', { name: 'Continuer' });
    await name.fill('pas un domaine');
    await next.click();
    await expect(
        page.getByRole('alert').filter({ hasText: 'type de projet' }),
    ).toBeVisible();
    await expect(page.getByRole('radio', { name: /vitrine/ })).toHaveAttribute(
        'aria-describedby',
        'profil-erreur',
    );
    await page.getByRole('radio', { name: /Site vitrine/ }).check();
    await next.click();
    // L'attribut réel : axe ne signale pas une description absente.
    await expect(name).toHaveAttribute('aria-describedby', /-aide$/);
    await expect(name).toHaveAccessibleDescription(/.+/);
    await expect(name).toBeFocused();
    await expect(name).toBeInViewport();

    await name.fill('planiko.test');
    await next.click();
    await expect(
        page.getByRole('alert').filter({ hasText: 'déjà suivi' }),
    ).toBeVisible();
    await expect(next).toBeFocused();

    await name.fill('focus-e2e.test');
    await next.click();
    await expect(
        page.getByRole('heading', { name: 'Routes de focus-e2e.test' }),
    ).toBeFocused();
    for (const host of await page
        .getByRole('radio', { name: 'Plus tard' })
        .all()) {
        await host.check();
    }
    await page
        .getByRole('button', { name: 'Retirer www.focus-e2e.test' })
        .click();
    await expect(
        page.getByRole('button', { name: 'Ajouter une route' }),
    ).toBeFocused();
    await next.click();
    await expect(
        page.getByRole('heading', { name: 'Services de focus-e2e.test' }),
    ).toBeFocused();
    await page.getByRole('button', { name: 'Voir le récapitulatif' }).click();
    await expect(
        page.getByRole('heading', { name: /ce qui va changer/ }),
    ).toBeFocused();
    await expect(page.getByText('Récapitulatif prêt.')).toBeAttached();

    await page.getByRole('link', { name: 'Journal', exact: true }).click();
    const leave = page.getByRole('dialog', { name: 'Quitter l’assistant ?' });
    await leave.getByRole('button', { name: 'Annuler' }).click();
    await expect(page).toHaveURL(/nouveau/);
    await page.getByRole('link', { name: 'Journal', exact: true }).click();
    await leave
        .getByRole('button', { name: 'Quitter sans enregistrer' })
        .click();
    await expect(page).toHaveURL(/journal/);
});

test('l’assistant renvoie vers la fiche pour détacher une route en place', async ({
    page,
}) => {
    await page.goto('/domaines/1/configurer');
    await expect(
        page
            .getByRole('link', { name: /^Détacher .* depuis sa fiche/ })
            .first(),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: /^Retirer/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Ajouter une route' }).click();
    await expect(page.getByRole('button', { name: /^Retirer/ })).toHaveCount(1);
});

test('une action sensible refusée par le serveur le dit', async ({ page }) => {
    await page.route('**/user/confirmed-password-status*', (route) =>
        route.fulfill({ status: 429, json: {} }),
    );
    await page.goto('/parametres/espace');
    await page.getByLabel('Nom de la sonde').fill('Sonde e2e');
    await page.getByRole('button', { name: 'Créer un jeton' }).click();
    await expect(page.getByText(/Trop de demandes/)).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Fermer le message' }),
    ).toBeVisible();
});

test('rend le focus après un menu, une navigation et un refus', async ({
    page,
}) => {
    await page.goto('/domaines');
    await page
        .getByRole('link', { name: 'planiko.test', exact: true })
        .first()
        .click();
    await expect(page).toHaveURL(/domaines\/\d+/);
    await expect(page.locator('#contenu')).toBeFocused();

    for (const [url, menu, item] of [
        ['/domaines/1', 'Autres actions', 'Retirer la fiche'],
        ['/domaines/1?onglet=zone', 'Zone', 'Historique'],
    ]) {
        await page.goto(url);
        const trigger = page.getByRole('button', { name: menu, exact: true });
        await trigger.click();
        await page.getByRole('menuitem', { name: item }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toBeHidden();
        await expect(trigger).toBeFocused();
    }

    await page.goto('/parametres/espace');
    await page
        .getByRole('button', { name: /^Modifier / })
        .first()
        .click();
    await expect(page.getByLabel('Renommer le projet')).toBeFocused();
    await expect(page.getByLabel('Renommer le projet')).toBeInViewport();
});

anonymous('un refus de connexion ramène au champ', async ({ page }) => {
    await connexion(page, 'inconnu@domainpilot.test', 'mauvais-mot-de-passe');
    const email = page.getByLabel('Adresse email');
    await expect(email).toBeFocused();
    await expect(email).toHaveAccessibleDescription(/.+/);
});

test('mise à jour proposée dans la barre latérale, après confirmation', async ({
    page,
}) => {
    await page.route('**/journal', async (route) => {
        const response = await route.fetch();
        await route.fulfill({
            response,
            body: (await response.text()).replace(
                '"update":null',
                '"update":{"version":"99.0.0","ready":true}',
            ),
        });
    });
    await page.goto('/journal');
    const posts: string[] = [];
    page.on(
        'request',
        (r) =>
            r.method() === 'POST' &&
            r.url().endsWith('/mise-a-jour') &&
            posts.push(r.postData() ?? ''),
    );
    const button = page.getByRole('button', { name: /Mettre à jour/ });
    const dialog = page.getByRole('dialog', { name: /^Installer/ });
    await button.click();
    await expect(dialog).toContainText('Installer la version 99.0.0');
    await dialog.getByRole('button', { name: 'Annuler' }).click();
    await expect(dialog).toBeHidden();
    expect(posts).toEqual([]);
    await button.click();
    await dialog.getByRole('button', { name: 'Mettre à jour' }).click();
    // Le serveur de test n'a rien vérifié : il refuse, rien n'est installé.
    await expect(
        page.getByText('Vérifie les mises à jour avant'),
    ).toBeVisible();
    expect(posts).toEqual(['{"version":"99.0.0"}']);
});

test('télécharger un fichier stocké redemande l’identité', async ({ page }) => {
    await page.goto('/stockage');
    await page.locator('main a[href*="/stockage/"]').first().click();
    const file = page.getByRole('link', { name: /^Télécharger / }).first();
    await expect(file).toBeVisible();
    await page.route('**/user/confirmed-password-status**', (r) =>
        r.fulfill({ json: { confirmed: false } }),
    );
    await page.route('**/telecharger?*', (r) =>
        r.fulfill({ status: 200, body: 'ok' }),
    );
    const confirmed = page.waitForRequest(
        (r) => r.method() === 'POST' && r.url().includes('confirm-password'),
    );
    await file.click();
    // Cette attente laisse aussi « identite » répondre à la demande.
    await expect(page.getByText('ok', { exact: true })).toBeVisible();
    await confirmed;
});

test.describe('téléphone', () => {
    test.use({ viewport: { width: 390, height: 700 }, isMobile: true });

    test('les filtres s’ouvrent sans activer un champ', async ({ page }) => {
        await page.goto('/domaines');
        await page.getByRole('button', { name: /^Filtres/ }).click();
        const panel = page.getByRole('dialog', { name: 'Filtres' });
        await expect(panel).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(panel.locator(':focus')).toHaveCount(1);
        await page.keyboard.press('Escape');
        await expect(
            page.getByRole('button', { name: /^Filtres/ }),
        ).toBeFocused();
    });

    test('les alertes passent avant les domaines', async ({ page }) => {
        await page.goto('/');
        await page.getByRole('link', { name: 'À surveiller' }).click();
        const top = (name: string) =>
            page
                .getByRole('heading', { name })
                .evaluate((el) => el.getBoundingClientRect().top);
        expect(await top('À surveiller')).toBeLessThan(
            await top('Mes domaines'),
        );
        await expect(
            page.getByRole('heading', { name: 'À surveiller' }),
        ).toBeInViewport();
    });

    test('remonte en haut d’une longue page', async ({ page }) => {
        await page.goto('/journal');
        const button = page.getByRole('button', { name: /^Remonter/ });
        await expect(button).toBeHidden();
        await page.evaluate(() => scrollTo(0, document.body.scrollHeight));
        await button.click();
        await expect.poll(() => page.evaluate(() => scrollY)).toBe(0);
        await expect(button).toBeHidden();
        await expect(page.locator('#contenu')).toBeFocused();
    });
});

test('une comparaison DNS refusée garde le clavier dans le champ fautif, et la saisie', async ({
    page,
}) => {
    await page.goto('/domaines/1?onglet=zone');
    await page.getByRole('button', { name: 'Ajouter une entrée' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Nom').fill('clavier');
    await dialog.getByLabel('Adresse IPv4').fill('pas-une-adresse');
    await dialog.getByRole('button', { name: 'Voir les changements' }).focus();
    await page.keyboard.press('Enter');
    await expect(dialog.locator('[aria-invalid=true]')).toBeFocused();
    await page.keyboard.press('Escape');
    await page
        .getByRole('dialog', { name: 'Abandonner cette saisie ?' })
        .getByRole('button', { name: 'Annuler' })
        .click();
    await expect(dialog.getByLabel('Nom')).toHaveValue('clavier');
});

test('les messages flottants ont un fond opaque', async ({ page }) => {
    await page.goto('/parametres/profil');
    await page.getByRole('button', { name: 'Enregistrer' }).first().click();
    const toast = page.locator('[data-sonner-toast]').first();
    await expect(toast).toBeVisible();
    expect(
        await toast.evaluate((el) => getComputedStyle(el).backgroundColor),
    ).not.toMatch(/rgba\(.*, 0\)|transparent/);
});

test('sur téléphone, l’onglet courant des paramètres est visible', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto('/parametres/mise-a-jour');
    await expect(
        page
            .getByRole('navigation', { name: 'Paramètres' })
            .getByRole('link', { name: 'Mise à jour' }),
    ).toBeInViewport({ ratio: 0.9 });
});
