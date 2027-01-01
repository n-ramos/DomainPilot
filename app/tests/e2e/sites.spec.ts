import { expect, test } from './base';

test('suit et surveille les sites oubliés d’un domaine', async ({ page }) => {
    await page.goto('/domaines?q=maisonlebrun');
    await page
        .getByRole('link', { name: 'maisonlebrun.test', exact: true })
        .first()
        .click();
    const found = page.getByRole('list', { name: 'Sites à suivre' });
    await expect(
        found.getByLabel(/^boutique\.maisonlebrun\.test/),
    ).toBeChecked();
    await found.getByLabel(/^blog\.maisonlebrun\.test/).uncheck();
    await page
        .getByRole('button', { name: 'Suivre et surveiller 1 site' })
        .click();

    const watch = page.getByRole('switch', {
        name: 'Surveiller boutique.maisonlebrun.test',
    });
    await expect(watch).toBeChecked();
    await expect(found.getByText('boutique.maisonlebrun.test')).toHaveCount(0);
    await watch.click();
    await expect(watch).not.toBeChecked();
    await expect(page.getByText('Non surveillé')).toBeVisible();

    // Le sous-domaine suffit à retrouver son domaine.
    await page.goto('/domaines?q=boutique.maison');
    await expect(
        page
            .getByRole('link', { name: 'maisonlebrun.test', exact: true })
            .first(),
    ).toBeVisible();
});
