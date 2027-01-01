// Vraie capture Chromium à travers un proxy de test qui sert une page locale. Nécessite CHROMIUM_PATH.
import assert from 'node:assert/strict';
import http from 'node:http';
import test from 'node:test';
import sharp from 'sharp';
import { capture, compare } from './server.mjs';

const executablePath = process.env.CHROMIUM_PATH;

test('capture, vignette et comparaison', { skip: !executablePath }, async () => {
    let color = 'green';
    const seen = [];
    const proxy = http.createServer((q, r) => {
        seen.push(q.url);
        const u = new URL(q.url);
        if (u.pathname === '/refus') return r.writeHead(403, { 'cf-mitigated': 'challenge' }).end('x');
        if (u.pathname === '/erreur') return r.writeHead(500).end('x');
        r.writeHead(200, { 'content-type': 'text/html' }).end(`<body style="margin:0;background:${color}"><h1>Bonjour</h1><script>fetch('http://127.0.0.1:8123/').catch(()=>{})</script>`);
    }).listen(0, '127.0.0.1');
    await new Promise((r) => proxy.once('listening', r));
    const o = { proxy: `http://127.0.0.1:${proxy.address().port}`, executablePath };
    try {
        const a = await capture({ url: 'http://site.test/', format: 'desktop' }, o);
        const size = await sharp(Buffer.from(a.image, 'base64')).metadata();
        assert.deepEqual([size.format, size.width, size.height], ['webp', 1440, 900]);
        assert.equal((await sharp(Buffer.from(a.thumb, 'base64')).metadata()).width, 640);
        // Même une requête de la page vers la boucle locale passe par le proxy, donc par le filtre.
        assert.ok(seen.some((u) => u.startsWith('http://127.0.0.1:8123')));
        color = 'red';
        const b = await capture({ url: 'http://site.test/', format: 'desktop' }, o);
        assert.equal((await compare({ before: a.image, after: a.image })).percent, 0);
        assert.ok((await compare({ before: a.image, after: b.image })).percent > 80);
        const m = await capture({ url: 'http://site.test/', format: 'mobile', masks: ['h1'] }, o);
        assert.equal((await sharp(Buffer.from(m.image, 'base64')).metadata()).width, 390);
        assert.deepEqual(await compare({ before: a.image, after: m.image }), {});
        await assert.rejects(capture({ url: 'http://site.test/refus', format: 'desktop' }, o), /challenge/);
        await assert.rejects(capture({ url: 'http://site.test/erreur', format: 'desktop' }, o), /500/);
        await assert.rejects(capture({ url: 'file:///etc/passwd', format: 'desktop' }, o), /invalide/);
        await assert.rejects(capture({ url: 'http://site.test/', format: 'desktop' }, { executablePath, proxy: '' }), /EGRESS_URL/);
    } finally {
        proxy.close();
        proxy.closeAllConnections();
    }
});
