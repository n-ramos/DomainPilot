import assert from 'node:assert/strict';
import http from 'node:http';
import test from 'node:test';
import { createEgress, resolve } from './egress.mjs';
import { isPublic } from './guard.mjs';

test('adresses internes refusées, publiques acceptées', () => {
    for (const ip of ['127.0.0.1', '10.0.0.1', '172.17.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '::ffff:7f00:1', '64:ff9b::7f00:1', '2002:7f00:1::', 'x']) assert.equal(isPublic(ip), false, ip);
    for (const ip of ['1.1.1.1', '2606:4700:4700::1111']) assert.equal(isPublic(ip), true, ip);
});

test('réponse DNS mixte, port ou nom interne refusés', async () => {
    const mixed = async () => [{ address: '1.1.1.1' }, { address: '127.0.0.1' }];
    await assert.rejects(resolve('mixte.test', 443, mixed));
    await assert.rejects(resolve('ok.test', 6379, async () => [{ address: '1.1.1.1' }]));
    await assert.rejects(resolve('[::1]', 80));
    assert.equal(await resolve('ok.test', 443, async () => [{ address: '1.1.1.1' }]), '1.1.1.1');
});

test('le proxy ne joint pas un service local, en HTTP comme en tunnel', async () => {
    let reached = 0;
    const secret = http.createServer((q, r) => (reached++, r.end('interne'))).listen(0, '127.0.0.1');
    const proxy = createEgress().listen(0, '127.0.0.1');
    await new Promise((r) => setTimeout(r, 50));
    const port = proxy.address().port;
    const status = (path, method = 'GET') => new Promise((ok) => { const q = http.request({ port, host: '127.0.0.1', path, method }, (r) => { r.resume(); ok(r.statusCode); }); q.on('connect', (r, s) => { s.destroy(); ok(r.statusCode); }); q.end(); });
    assert.equal(await status(`http://127.0.0.1:${secret.address().port}/`), 403);
    assert.equal(await status('http://localhost/'), 403);
    assert.equal(await status('169.254.169.254:80', 'CONNECT'), 403);
    assert.equal(await status('localhost:443', 'CONNECT'), 403);
    assert.equal(reached, 0);
    secret.close();
    proxy.close();
});
