import { expect, test } from './base';

test('la cloche ouvre une alerte, puis tout se marque lu', async ({ page }) => {
    await page.goto('/');
    const bell = page.getByRole('button', { name: /^Notifications, \d+ non/ });
    await bell.click();
    const panel = page.getByRole('dialog', { name: 'Notifications' });
    await panel.getByRole('listitem').first().getByRole('link').click();
    await expect(page).toHaveURL(/\/(domaines|operations)\//);
    await page.goto('/notifications');
    await page
        .getByRole('main')
        .getByRole('button', { name: 'Tout marquer lu' })
        .click();
    await expect(
        page.getByRole('button', { name: 'Notifications', exact: true }),
    ).toBeVisible();
    await page.getByRole('radio', { name: 'Non lues' }).click();
    await expect(page.getByText('Tout est lu')).toBeVisible();
});

test('active, teste puis coupe les notifications d’un appareil', async ({
    page,
}) => {
    // Le service push d'Apple est remplacé : seule l'inscription côté DomainPilot est réelle.
    await page.addInitScript(() => {
        const endpoint = 'https://web.push.apple.com/essai-e2e';
        let on = localStorage.getItem('push') === '1';
        const set = (v: boolean) => {
            on = v;
            localStorage.setItem('push', v ? '1' : '0');
        };
        const subscription = {
            endpoint,
            toJSON: () => ({
                endpoint,
                keys: { p256dh: 'B'.repeat(87), auth: 'A'.repeat(22) },
            }),
            unsubscribe: async () => {
                set(false);

                return true;
            },
        };
        Object.defineProperty(Notification, 'permission', {
            get: () => (on ? 'granted' : 'default'),
        });
        Notification.requestPermission = async () => {
            on = true;

            return 'granted';
        };
        PushManager.prototype.getSubscription = async () =>
            (localStorage.getItem('push') === '1'
                ? subscription
                : null) as unknown as PushSubscription;
        PushManager.prototype.subscribe = async () => {
            set(true);

            return subscription as unknown as PushSubscription;
        };
    });
    await page.goto('/notifications');
    const main = page.getByRole('main');
    await main.getByRole('button', { name: 'Activer' }).click();
    await expect(
        main.getByText('Notifications actives sur cet appareil.'),
    ).toBeVisible();
    await page.reload();
    await expect(main.getByRole('button', { name: /^Retirer/ })).toBeVisible();
    await main.getByRole('button', { name: 'Couper' }).click();
    await expect(main.getByRole('button', { name: 'Activer' })).toBeVisible();
    await page.reload();
    await expect(main.getByRole('button', { name: /^Retirer/ })).toHaveCount(0);
});

test('explique l’installation dans Safari sur iPhone', async ({
    browser,
    session,
}) => {
    const context = await browser.newContext({
        storageState: session,
        viewport: { width: 390, height: 844 },
        userAgent:
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1',
    });
    const page = await context.newPage();
    await page.addInitScript(() => {
        Reflect.deleteProperty(window, 'PushManager');
    });
    await page.goto('/');
    await page.getByRole('button', { name: /^Notifications/ }).click();
    await expect(
        page.getByRole('dialog').getByText('Sur l’écran d’accueil'),
    ).toBeVisible();
    await context.close();
});

test('règle par type ce qui part par email', async ({ page }) => {
    await page.goto('/parametres/profil');
    const mail = page.getByRole('switch', {
        name: 'Changements visuels, Email',
    });
    await expect(mail).toBeChecked();
    await Promise.all([
        page.waitForResponse((r) => r.url().endsWith('/preferences')),
        mail.click(),
    ]);
    await page.reload();
    await expect(mail).not.toBeChecked();
    await expect(
        page.getByRole('switch', { name: 'Pannes, Email' }),
    ).toBeChecked();
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        if (process.env.VUES) {
            await page.screenshot({
                path: `${process.env.VUES}/profil-${width}.png`,
                fullPage: true,
            });
        }
    }
});
