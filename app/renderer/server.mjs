// Service de capture : reçoit une adresse, un format et des masques. Ne connaît aucun secret de DomainPilot.
import { createHash, timingSafeEqual } from 'node:crypto';
import http from 'node:http';
import { chromium } from 'playwright-core';
import pixelmatch from 'pixelmatch';
import sharp from 'sharp';

const FORMATS = {
    desktop: { viewport: { width: 1440, height: 900 }, thumb: 640 },
    mobile: { viewport: { width: 390, height: 844 }, thumb: 240, isMobile: true, hasTouch: true, deviceScaleFactor: 2, userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36' },
};
const MAX = Math.min(2, Number(process.env.CONCURRENCY || 1));
const MAX_BODY = 12 * 1024 * 1024;
const TIMEOUT = 45000;
let active = 0;
const queue = [];

class Refused extends Error {}

async function slot(work) {
    if (active >= MAX) {
        if (queue.length >= 10) throw new Refused('Service de capture occupé.');
        await new Promise((r) => queue.push(r));
    }
    active++;
    try {
        return await work();
    } finally {
        active--;
        queue.shift()?.();
    }
}

export async function capture({ url, format, masks = [] }, { proxy = process.env.EGRESS_URL, executablePath } = {}) {
    const f = FORMATS[format];
    const target = new URL(url);
    if (!f || !['http:', 'https:'].includes(target.protocol) || target.username) throw new Refused('Demande invalide.');
    if (!proxy) throw new Refused('EGRESS_URL absent : aucune sortie sans filtre.');
    const started = Date.now();
    // Bac à sable de Chromium toujours actif : si l'hôte ne le permet pas, la capture échoue.
    const browser = await chromium.launch({ executablePath, chromiumSandbox: true, proxy: { server: proxy, bypass: '<-loopback>' }, args: ['--force-webrtc-ip-handling-policy=disable_non_proxied_udp', '--disable-quic', '--disable-features=WebRtcHideLocalIpsWithMdns'] });
    const kill = setTimeout(() => browser.close().catch(() => {}), TIMEOUT);
    try {
        const context = await browser.newContext({ viewport: f.viewport, isMobile: f.isMobile, hasTouch: f.hasTouch, deviceScaleFactor: f.deviceScaleFactor ?? 1, userAgent: f.userAgent, locale: 'fr-FR', timezoneId: 'Europe/Paris', reducedMotion: 'reduce', acceptDownloads: false, serviceWorkers: 'block', permissions: [] });
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        page.on('dialog', (d) => d.dismiss().catch(() => {}));
        context.on('page', (p) => p !== page && p.close().catch(() => {}));
        let response;
        try {
            response = await page.goto(target.href, { waitUntil: 'domcontentloaded', timeout: 25000 });
        } catch (e) {
            const m = String(e.message);
            throw new Refused(/TUNNEL|PROXY/.test(m) ? 'Destination refusée ou injoignable.' : /CERT|SSL/.test(m) ? 'Certificat TLS refusé.' : /Timeout/.test(m) ? 'La page n’a pas répondu à temps.' : 'Page inaccessible.');
        }
        if (response?.headers()['cf-mitigated']) throw new Refused('Un challenge Cloudflare bloque la capture. Il n’est pas contourné.');
        if (!response || response.status() >= 400) throw new Refused(`La page a répondu ${response?.status() ?? 'rien'}.`);
        // Attente bornée du calme réseau et des polices : une page bavarde ne bloque pas.
        await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
        await page.evaluate(() => Promise.race([document.fonts.ready, new Promise((r) => setTimeout(r, 2000))]).then(() => true)).catch(() => {});
        const mask = masks.slice(0, 10).map((m) => page.locator(m));
        const png = await page.screenshot({ type: 'png', animations: 'disabled', caret: 'hide', scale: 'css', mask, maskColor: '#9aa3ab' });
        const image = await sharp(png).webp({ quality: 82 }).toBuffer();
        const thumb = await sharp(png).resize({ width: f.thumb }).webp({ quality: 76 }).toBuffer();
        return { image: image.toString('base64'), thumb: thumb.toString('base64'), ms: Date.now() - started };
    } finally {
        clearTimeout(kill);
        await browser.close().catch(() => {});
    }
}

export async function compare({ before, after }) {
    const read = (b64) => sharp(Buffer.from(b64, 'base64'), { limitInputPixels: 20_000_000 }).ensureAlpha().raw().toBuffer({ resolveWithObject: true });
    const [a, b] = await Promise.all([read(before), read(after)]);
    const { width, height } = a.info;
    if (width !== b.info.width || height !== b.info.height) return {};
    const out = Buffer.alloc(a.data.length);
    const changed = pixelmatch(a.data, b.data, out, width, height, { threshold: 0.15 });
    const diff = await sharp(out, { raw: { width, height, channels: 4 } }).webp({ quality: 75 }).toBuffer();
    return { percent: Math.round((changed / (width * height)) * 10000) / 100, diff: diff.toString('base64') };
}

function authorized(req) {
    const digest = (v) => createHash('sha256').update(v).digest();
    const token = process.env.RENDERER_TOKEN || '';
    return token.length >= 16 && timingSafeEqual(digest(req.headers.authorization || ''), digest(`Bearer ${token}`));
}

export const server = http.createServer(async (req, res) => {
    const send = (code, body) => res.writeHead(code, { 'Content-Type': 'application/json' }).end(JSON.stringify(body));
    if (req.url === '/health') return send(200, { ok: true });
    const work = { '/capture': capture, '/compare': compare }[req.url];
    if (req.method !== 'POST' || !work) return send(404, { error: 'Introuvable.' });
    if (!authorized(req)) return send(401, { error: 'Jeton refusé.' });
    try {
        const chunks = [];
        let size = 0;
        for await (const c of req) {
            if ((size += c.length) > MAX_BODY) return send(413, { error: 'Trop volumineux.' });
            chunks.push(c);
        }
        const body = JSON.parse(Buffer.concat(chunks).toString());
        send(200, await slot(() => work(body)));
    } catch (e) {
        if (!(e instanceof Refused)) console.error(e.name, String(e.message).split('\n')[0]);
        send(422, { error: e instanceof Refused ? e.message : 'Capture impossible.' });
    }
});

if (import.meta.main ?? process.argv[1]?.endsWith('server.mjs')) server.listen(Number(process.env.PORT || 3300), '0.0.0.0', () => console.log('rendu prêt'));
