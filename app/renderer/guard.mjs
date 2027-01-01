// Même règle que App\Infrastructure\Net\AddressGuard : seules les adresses publiques passent.
import { BlockList, isIP } from 'node:net';

// Deux listes : dans une liste commune, Node rapproche toute IPv4 de ::ffff:0:0/96.
const blocked4 = new BlockList();
const blocked6 = new BlockList();
for (const [net, bits] of [
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24],
    ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
]) blocked4.addSubnet(net, bits, 'ipv4');
for (const [net, bits] of [
    ['::', 96], ['::ffff:0:0', 96], ['64:ff9b::', 96], ['64:ff9b:1::', 48], ['100::', 64], ['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20], ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8],
]) blocked6.addSubnet(net, bits, 'ipv6');

export function isPublic(ip) {
    const v = isIP(ip);
    return v === 6 ? !blocked6.check(ip, 'ipv6') : v === 4 && !blocked4.check(ip, 'ipv4');
}
