import { createHmac } from 'node:crypto';
import { test as anonymous } from '@playwright/test';
import { connexion, expect } from './base';

const [EMAIL, PASSWORD] = ['membre@domainpilot.test', 'mot-de-passe-e2e'];

function totp(secret: string) {
    const bits = secret
        .replace(/=+$/, '')
        .split('')
        .map((c) =>
            'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
                .indexOf(c)
                .toString(2)
                .padStart(5, '0'),
        )
        .join('');
    const key = Buffer.from(
        (bits.match(/.{8}/g) ?? []).map((b) => parseInt(b, 2)),
    );
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
    const h = createHmac('sha1', key).update(counter).digest();

    return String((h.readUInt32BE(h[19] & 15) & 0x7fffffff) % 1e6).padStart(
        6,
        '0',
    );
}

anonymous(
    'cloisonne le membre à son projet, active la 2FA et une clé d’accès, puis se reconnecte avec',
    async ({ page, context }) => {
        const cdp = await context.newCDPSession(page);
        await cdp.send('WebAuthn.enable');
        await cdp.send('WebAuthn.addVirtualAuthenticator', {
            options: {
                protocol: 'ctap2',
                transport: 'internal',
                hasResidentKey: true,
                hasUserVerification: true,
                isUserVerified: true,
                automaticPresenceSimulation: true,
            },
        });
        const identity = page.getByRole('dialog', {
            name: 'Confirme ton identité',
        });
        await page.addLocatorHandler(identity, async () => {
            await identity.locator('input[type=password]').fill(PASSWORD);
            await identity
                .getByRole('button', { name: 'Confirmer', exact: true })
                .click();
            await expect(identity).toBeHidden();
        });

        await page.goto('/register');
        await expect(
            page.getByRole('heading', { name: 'Page introuvable' }),
        ).toBeVisible();
        await page.goto('/domaines');
        await expect(page).toHaveURL(/login/);
        await connexion(page, EMAIL, PASSWORD);
        await page.waitForURL(/domaines/);
        await expect(
            page
                .getByRole('link', { name: 'planiko.test', exact: true })
                .first(),
        ).toBeVisible();
        await expect(page.getByText('maisonlebrun.test')).toHaveCount(0);
        expect((await page.goto('/domaines/2'))?.status()).toBe(404);

        await page.goto('/parametres/securite');
        await page.locator('input[type=password]').fill(PASSWORD);
        await page
            .getByRole('button', { name: 'Confirmer', exact: true })
            .click();
        await page.locator('[data-test=activer-2fa]').click();
        const key = page.locator('[data-test=cle-2fa]');
        await expect(key).toBeVisible();
        const secret = (await key.innerText()).trim();
        await page
            .getByRole('dialog')
            .locator('input:not([type=hidden])')
            .first()
            .fill(totp(secret));
        await page.getByRole('button', { name: 'Vérifier et activer' }).click();
        await expect(
            page.getByRole('button', { name: 'Masquer les codes' }),
        ).toBeVisible();

        const codes = page.locator('pre');
        await expect(codes).toContainText('-');
        const before = await codes.innerText();
        const ask = page.getByRole('dialog', { name: /Régénérer/ });
        await page.getByRole('button', { name: 'Régénérer' }).click();
        await ask.getByRole('button', { name: 'Annuler' }).click();
        await expect(codes).toHaveText(before, { useInnerText: true });
        await page.getByRole('button', { name: 'Régénérer' }).click();
        await ask.getByRole('button', { name: 'Régénérer' }).click();
        await expect(codes).not.toHaveText(before, { useInnerText: true });

        await page.getByRole('button', { name: 'Masquer les codes' }).click();
        const status = '**/user/confirmed-password-status*';
        await page.route(status, (route) =>
            route.fulfill({ status: 429, json: {} }),
        );
        await page.getByRole('button', { name: 'Codes de secours' }).click();
        await expect(page.getByText(/Trop de demandes/)).toBeVisible();
        await expect(codes).toHaveCount(0);
        await page.unroute(status);

        await page.getByRole('button', { name: /^Ajouter/ }).click();
        await page.getByLabel('Nom de la clé').fill('Clé de test');
        await page.getByRole('button', { name: 'Enregistrer la clé' }).click();
        await expect(page.getByText('Clé de test')).toBeVisible();

        await context.clearCookies();
        await connexion(page, EMAIL, PASSWORD);
        await expect(page).toHaveURL(/two-factor|double/);
        const otp = page.getByLabel('Code à six chiffres');
        await otp.fill('000000');
        await page.getByRole('button', { name: 'Continuer' }).click();
        await expect(page.getByText(/Ce code n’est pas valide/)).toBeVisible();
        await expect(otp).toBeFocused();
        await expect(otp).toHaveAccessibleDescription(/pas valide/);
        await context.clearCookies();
        await page.goto('/login');
        await page.getByRole('button', { name: /clé d’accès/ }).click();
        await expect(
            page.getByRole('heading', { name: 'Vue d’ensemble' }),
        ).toBeVisible();
    },
);
