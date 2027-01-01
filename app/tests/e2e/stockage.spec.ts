import { expect, test } from './base';

test('parcourt un bucket, charge la suite et télécharge', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('link', { name: 'Stockage', exact: true }).click();
    await page.getByRole('link', { name: /^planiko-fichiers/ }).click();
    await expect(
        page.getByRole('heading', { name: 'planiko-fichiers' }),
    ).toBeVisible();

    await page.getByRole('link', { name: /photos/ }).click();
    await expect(page.getByText('photo-001.jpg')).toBeVisible();
    await expect(page.getByText('photo-130.jpg')).toHaveCount(0);
    await page.getByRole('button', { name: 'Afficher la suite' }).click();
    await expect(page.getByText('photo-130.jpg')).toBeVisible();
    await expect(page.getByText('130 éléments')).toBeVisible();

    await page.getByRole('link', { name: 'Racine', exact: true }).click();
    await page.getByRole('link', { name: /exports/ }).click();
    await page.getByRole('link', { name: /été/ }).click();
    const link = page.getByRole('link', {
        name: 'Télécharger relevé+annexes.pdf',
    });
    // L'hôte simulé n'existe pas pour le navigateur : on lit la redirection sans la suivre.
    const response = await page.request.get(
        (await link.getAttribute('href'))!,
        { maxRedirects: 0 },
    );
    expect(response.status()).toBe(302);
    expect(response.headers().location).toContain(
        '/planiko-fichiers/exports/%C3%A9t%C3%A9/relev%C3%A9%2Bannexes.pdf?',
    );

    await page.goBack();
    await expect(page.getByText('clients 2026.csv')).toBeVisible();
});

test('distingue un bucket vide, un fichier archivé et une panne', async ({
    page,
}) => {
    await page.goto('/stockage');
    await page.getByRole('link', { name: /^maison-lebrun-medias/ }).click();
    await expect(page.getByText('Bucket vide')).toBeVisible();

    await page.goto('/stockage');
    await page.getByRole('link', { name: /^planiko-fichiers/ }).click();
    await page.getByRole('link', { name: /archives/ }).click();
    await expect(page.getByText('Archivé', { exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: /^Télécharger/ })).toHaveCount(
        0,
    );

    await page.route('**/objets*', (route) =>
        route.fulfill({
            status: 422,
            json: { message: 'S3 ne répond pas.' },
        }),
    );
    await page.reload();
    await expect(page.getByText('S3 ne répond pas.')).toBeVisible();
    await page.unroute('**/objets*');
    await page.getByRole('button', { name: 'Réessayer' }).click();
    await expect(page.getByText('2024.tar.gz')).toBeVisible();
});

test('crée un bucket privé après un refus expliqué', async ({ page }) => {
    await page.goto('/stockage');
    const open = page.getByRole('button', { name: /^Créer un bucket sur/ });
    await open.click();
    const dialog = page.getByRole('dialog', { name: 'Créer un bucket privé' });
    const name = dialog.getByLabel('Nom du bucket');
    const submit = dialog.getByRole('button', { name: 'Créer le bucket' });
    await name.fill('deja-pris');
    await submit.click();
    await expect(name).toHaveAccessibleDescription(/déjà pris/);

    // Un nom par essai : un bucket ne se supprime pas d'ici.
    const bucket = `e2e-${Date.now()}`;
    await name.fill(bucket);
    await submit.click();
    await expect(dialog).toBeHidden();
    await expect(
        page.getByRole('link', { name: new RegExp(`^${bucket}`) }),
    ).toBeVisible();

    await open.click();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(open).toBeFocused();
});
