import { expect, test } from './base';

test('réserve un domaine seul : prix confirmé, aucun service, une seule fiche', async ({
    page,
}) => {
    await page.goto('/domaines/nouveau');
    await page.getByRole('radio', { name: 'Acheter' }).check();
    await page.getByLabel('Nom de domaine').fill('atelier-e2e.test');
    await page
        .getByRole('button', { name: /Vérifier|Comparer|Rechercher/ })
        .click();
    const offers = page.getByRole('list', { name: 'Offres des registrars' });
    await expect(offers.getByRole('listitem')).toHaveCount(2);
    await expect(offers).toContainText('Sur 5 ans');
    await offers
        .getByRole('listitem')
        .filter({ hasText: 'Infomaniak' })
        .getByRole('button', { name: 'Choisir' })
        .click();
    await page.getByRole('radio', { name: /Domaine réservé/ }).check();
    await page.getByRole('button', { name: 'Continuer' }).click();
    const order = page.getByRole('button', { name: /^Commander pour/ });
    await expect(order).toBeDisabled();
    await page
        .getByLabel(/Saisis « atelier-e2e.test »/)
        .fill('atelier-e2e.test');
    await page
        .getByRole('checkbox', { name: /conditions de renouvellement/ })
        .check();
    await order.click();
    await expect(page).toHaveURL(/\/operations\//);
    await expect(page.getByText('Terminé').first()).toBeVisible({
        timeout: 20_000,
    });
    await page.getByRole('link', { name: 'Ouvrir la fiche' }).click();
    await expect(
        page.getByRole('heading', { name: 'atelier-e2e.test' }),
    ).toBeVisible();
    await expect(page.getByText('Réservé').first()).toBeVisible();
    await page.goto('/domaines?q=atelier-e2e');
    await expect(
        page.getByRole('link', { name: 'atelier-e2e.test', exact: true }),
    ).toHaveCount(1);
});

test('connecte un domaine existant avec une destination externe', async ({
    page,
}) => {
    await page.goto('/domaines/nouveau');
    await page.getByLabel('Nom de domaine').fill('externe-e2e.test');
    await page.getByRole('radio', { name: /Personnalisée/ }).check();
    await page.getByRole('button', { name: 'Continuer' }).click();
    await page.getByRole('radio', { name: 'Ailleurs' }).first().check();
    await page.getByLabel('Adresse IP ou nom cible').first().fill('9.9.9.20');
    await page.getByRole('button', { name: 'Continuer' }).click();
    await page.getByRole('button', { name: 'Voir le récapitulatif' }).click();
    await expect(
        page.getByText('Route externe-e2e.test vers 9.9.9.20'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Lancer la mise en place' }).click();
    await expect(page).toHaveURL(/\/operations\//);
    // DNS chez un tiers : la reprise manuelle est annoncée, aucun succès fictif.
    await expect(
        page.getByText('Une action de ta part est attendue'),
    ).toBeVisible({ timeout: 20_000 });
});

test('fait suivre à www l’application choisie pour le domaine', async ({
    page,
}) => {
    await page.goto('/domaines/nouveau');
    await page.getByLabel('Nom de domaine').fill('vitrine-e2e.test');
    await page.getByRole('radio', { name: /Site vitrine/ }).check();
    await page.getByRole('button', { name: 'Continuer' }).click();
    await page
        .getByLabel('Serveur', { exact: true })
        .selectOption({ label: 'Serveur principal' });
    await page
        .getByLabel('Application', { exact: true })
        .selectOption({ index: 1 });
    await page.getByRole('button', { name: 'Continuer' }).click();
    await page.getByRole('button', { name: 'Voir le récapitulatif' }).click();
    await expect(
        page.getByText('Route www.vitrine-e2e.test vers planiko-site'),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Lancer la mise en place' }),
    ).toBeEnabled();
});

test('approuve le diff mail puis laisse l’opération se terminer', async ({
    page,
}) => {
    await page.goto('/domaines?q=vallier');
    await page
        .getByRole('link', { name: 'café-vallier.test', exact: true })
        .first()
        .click();
    await page.locator('a[href*="/operations/"]').first().click();
    await expect(page.getByText('Entrées SPF et DKIM')).toBeVisible();
    await page
        .getByRole('button', { name: 'Approuver ces changements' })
        .click();
    await expect(page.getByText('Passage par Cloudflare')).toBeVisible();
    await expect(page.getByText('14 étapes sur 14')).toBeVisible({
        timeout: 40_000,
    });
});

test('retient la vue tableau et le thème', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('radio', { name: 'Tableau' }).check();
    await expect(page.getByRole('table')).toBeVisible();
    await page.getByRole('button', { name: 'Passer en thème sombre' }).click();
    await page.reload();
    await expect(page.getByRole('table')).toBeVisible();
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.getByRole('radio', { name: 'Grille' }).check();
    await page.getByRole('button', { name: 'Passer en thème clair' }).click();
    await expect(page.locator('html')).not.toHaveClass(/dark/);
});

test('compare un aperçu avant et après', async ({ page }) => {
    await page.goto('/domaines/1?onglet=apercu');
    await page.getByRole('radio', { name: 'Avant / après' }).check();
    const slider = page.getByRole('slider');
    await slider.focus();
    await page.keyboard.press('ArrowLeft');
    await expect(slider).toBeFocused();
    await page.getByRole('radio', { name: 'Différences' }).check();
    await page.getByRole('radio', { name: 'Mobile' }).check();
    for (const img of await page.locator('main img').all()) {
        await expect
            .poll(() => img.evaluate((i: HTMLImageElement) => i.naturalWidth))
            .toBeGreaterThan(0);
    }
});

test('ouvre l’import et bascule la synchronisation automatique', async ({
    page,
}) => {
    await page.goto('/domaines?q=belgarde');
    await page.getByRole('button', { name: 'Importer' }).click();
    const dialog = page.getByRole('dialog', {
        name: 'Relier mes domaines existants',
    });
    await expect(dialog).toBeVisible();
    await expect(
        dialog
            .getByText('Garder synchronisé')
            .or(dialog.getByText('Aucun nouveau domaine')),
    ).toBeVisible();
    await page.keyboard.press('Escape');
    await page.goto('/connexions');
    const auto = page.getByRole('switch', {
        name: 'Synchronisation automatique',
    });
    await auto.click();
    await expect(auto).toBeChecked();
    await auto.click();
    await expect(auto).not.toBeChecked();
});

test('filtre les domaines dans un panneau et retire un filtre d’un clic', async ({
    page,
}) => {
    await page.goto('/domaines');
    await page.getByRole('button', { name: 'Filtres' }).click();
    const panneau = page.getByRole('dialog', { name: 'Filtres' });
    await panneau.getByLabel('Statut').selectOption({ label: 'À vérifier' });
    await panneau.getByLabel('Messagerie').selectOption('non');
    await expect(page).toHaveURL(/mail=non.*statut=incident/);
    await panneau.getByRole('button', { name: /^Voir \d+ domaine/ }).click();
    await expect(panneau).toBeHidden();
    await page
        .getByRole('button', { name: 'Retirer le filtre Messagerie' })
        .click();
    await expect(page).not.toHaveURL(/mail=/);
    await expect(page).toHaveURL(/statut=incident/);
});

test('active les alertes par email depuis un seul écran', async ({ page }) => {
    await page.goto('/parametres/espace');
    await page.getByLabel('Envoyer depuis').selectOption({ index: 1 });
    await page.getByLabel('Attendre avant l’envoi').selectOption('15');
    await page.getByRole('button', { name: 'Activer les alertes' }).click();
    await expect(page.getByText('Actives', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'M’envoyer un test' }).click();
    await expect(page.getByText(/Accepté par Resend/)).toBeVisible();
    await page.getByRole('button', { name: 'Couper' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Couper' })
        .click();
    await expect(page.getByText('Coupées', { exact: true })).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Activer les alertes' }),
    ).toBeDisabled();
});
