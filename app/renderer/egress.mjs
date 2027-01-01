// Seule sortie réseau du navigateur. Résout lui-même chaque nom, refuse toute adresse non publique,
// puis se connecte à l'adresse vérifiée : un second enregistrement DNS ne peut pas détourner la connexion.
import dns from 'node:dns/promises';
import http from 'node:http';
import net from 'node:net';
import { isPublic } from './guard.mjs';

export async function resolve(host, port, lookup = (h) => dns.lookup(h, { all: true, verbatim: true })) {
    if (![80, 443].includes(port)) throw new Error('port');
    const name = host.replace(/^\[|\]$/g, '');
    const addresses = net.isIP(name) ? [{ address: name }] : await lookup(name);
    // Une seule adresse interne suffit à refuser : pas de réponse DNS mixte.
    if (!addresses.length || addresses.some((a) => !isPublic(a.address))) throw new Error('adresse');
    return addresses[0].address;
}

export function createEgress(lookup) {
    const server = http.createServer(async (req, res) => {
        if (req.url === '/health') return res.end('ok');
        const deny = () => res.writeHead(403).end('Destination refusée');
        try {
            const url = new URL(req.url);
            if (url.protocol !== 'http:' || url.username) return deny();
            const port = Number(url.port || 80);
            const host = await resolve(url.hostname, port, lookup);
            const headers = { ...req.headers, host: url.host };
            delete headers['proxy-connection'];
            const up = http.request({ host, port, method: req.method, path: url.pathname + url.search, headers, timeout: 15000 }, (r) => {
                res.writeHead(r.statusCode, r.headers);
                r.pipe(res);
            });
            up.on('timeout', () => up.destroy());
            up.on('error', () => (res.headersSent ? res.destroy() : res.writeHead(502).end()));
            req.pipe(up);
        } catch {
            deny();
        }
    });
    server.on('connect', async (req, socket) => {
        socket.on('error', () => {});
        try {
            const { hostname, port } = new URL('http://' + req.url);
            const target = Number(port || 80);
            const up = net.connect({ host: await resolve(hostname, target, lookup), port: target, timeout: 30000 }, () => {
                socket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
                up.pipe(socket).pipe(up);
            });
            up.on('timeout', () => up.destroy());
            up.on('error', () => socket.destroy());
            socket.on('close', () => up.destroy());
        } catch {
            socket.end('HTTP/1.1 403 Forbidden\r\n\r\n');
        }
    });
    return server;
}

if (import.meta.main ?? process.argv[1]?.endsWith('egress.mjs')) createEgress().listen(3128, '0.0.0.0', () => console.log('egress prêt'));
