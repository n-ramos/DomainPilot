import { expect, test } from './base';

test.describe.configure({ mode: 'serial' });
const ZONE = '/domaines/1?onglet=zone';

test('ajoute une entrée après lecture du diff, puis la retire', async ({
    page,
}) => {
    await page.goto(ZONE);
    await page.getByRole('button', { name: 'Ajouter une entrée' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Type').selectOption('TXT');
    await dialog.getByLabel('Nom').fill('preuve-e2e');
    await dialog.getByLabel('Texte').fill('valeur=1');
    await dialog.getByRole('button', { name: 'Voir les changements' }).click();
    await expect(dialog).toContainText('Ajout');
    await dialog
        .getByRole('button', { name: 'Appliquer 1 changement' })
        .click();
    const row = page.getByRole('row').filter({ hasText: 'preuve-e2e' });
    await expect(row).toBeVisible({ timeout: 20_000 });

    await row.getByRole('button', { name: /^Supprimer/ }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: /^Appliquer 1 changement|^Supprimer/ })
        .click();
    await expect(row).toHaveCount(0, { timeout: 20_000 });
    await page.goto('/journal?q=Zone');
    await expect(page.getByText(/Zone modifiée/).first()).toBeVisible();
});

test('bloque un conflit CNAME et un second SPF', async ({ page }) => {
    for (const [type, name, label, value] of [
        ['CNAME', 'api', 'Nom cible', 'ailleurs.test'],
        ['TXT', '@', 'Texte', 'v=spf1 include:autre.test ~all'],
    ]) {
        await page.goto(ZONE);
        await page.getByRole('button', { name: 'Ajouter une entrée' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Type').selectOption(type);
        await dialog.getByLabel('Nom', { exact: true }).fill(name);
        await dialog.getByLabel(label, { exact: true }).fill(value);
        await dialog
            .getByRole('button', { name: 'Voir les changements' })
            .click();
        await expect(
            dialog.getByRole('button', { name: 'Conflit à corriger' }),
        ).toBeDisabled();
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: 'Abandonner' }).click();
        await expect(dialog).toBeHidden();
    }
});

test('exporte la zone en BIND et en JSON', async ({ page }) => {
    await page.goto(ZONE);
    for (const format of ['BIND', 'JSON']) {
        await page.getByRole('button', { name: 'Zone', exact: true }).click();
        const download = page.waitForEvent('download');
        await page.getByRole('menuitem', { name: new RegExp(format) }).click();
        expect((await download).suggestedFilename()).toContain('planiko.test');
    }
});

test('supprime sans passer par le formulaire de modification', async ({
    page,
}) => {
    await page.route('**/zone/previsualiser*', async (route) => {
        await new Promise((r) => setTimeout(r, 800));
        await route.continue();
    });
    await page.goto(ZONE);
    await page
        .getByRole('button', { name: /^Supprimer / })
        .first()
        .click();
    const dialog = page.getByRole('dialog', { name: 'Supprimer une entrée' });
    await expect(dialog.getByRole('status')).toContainText('Comparaison');
    await expect(
        dialog.getByRole('button', { name: 'Voir les changements' }),
    ).toHaveCount(0);
    await expect(
        dialog.getByRole('button', { name: 'Supprimer l’entrée' }),
    ).toBeVisible();
    await dialog.getByRole('button', { name: 'Annuler' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('la recherche de zones interroge le serveur et garde son adresse', async ({
    page,
}) => {
    await page.goto('/zones-dns');
    await page.getByPlaceholder('Rechercher une zone…').fill('verger');
    await expect(page).toHaveURL(/q=verger/);
    const zones = page.locator('main a[href*="onglet=zone"]');
    await expect(zones).toHaveCount(1);
    await expect(zones).toContainText('cote-verger.test');
    await page.reload();
    await expect(zones).toHaveCount(1);
    await page.getByPlaceholder('Rechercher une zone…').fill('introuvable');
    await expect(zones).toHaveCount(0);
});
