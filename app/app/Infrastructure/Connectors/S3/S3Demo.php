<?php

namespace App\Infrastructure\Connectors\S3;

use App\Infrastructure\Demo\DemoApi;
use App\Infrastructure\Demo\Simulator;
use Psr\Http\Message\RequestInterface;

/** État : s3/buckets/{nom} = [created, objects => [clé => [size, at, class]]] ; s3/taken = noms pris par d'autres clients. */
final class S3Demo extends DemoApi
{
    public function authorized(RequestInterface $r): bool
    {
        return str_starts_with($r->getHeaderLine('Authorization'), 'AWS4-HMAC-SHA256 Credential='.Simulator::TOKEN.'/');
    }

    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $buckets = $this->s['s3']['buckets'] ?? [];
        [$bucket, $key] = explode('/', substr($p, 1), 2) + ['', ''];
        if ($bucket === '') {
            return $this->xml(200, 'ListAllMyBucketsResult', '<Buckets>'.implode('', array_map(fn ($n, $x) => "<Bucket><Name>{$n}</Name><CreationDate>{$x['created']}</CreationDate></Bucket>", array_keys($buckets), $buckets)).'</Buckets>');
        }
        if ($m === 'PUT') {
            if (isset($buckets[$bucket]) || in_array($bucket, $this->s['s3']['taken'] ?? [], true)) {
                return $this->xml(409, 'Error', '<Code>BucketAlreadyExists</Code><Message>The requested bucket name is not available.</Message>');
            }
            $this->s['s3']['buckets'][$bucket] = ['created' => now()->toIso8601ZuluString(), 'objects' => []];

            return [200, '', ['Content-Type' => 'application/xml']];
        }
        if (! isset($buckets[$bucket])) {
            return $this->xml(404, 'Error', '<Code>NoSuchBucket</Code><Message>The specified bucket does not exist.</Message>');
        }
        if ($m === 'HEAD') {
            return [isset($buckets[$bucket]['objects'][$key]) ? 200 : 404, '', ['Content-Type' => 'application/xml']];
        }

        return $this->list($buckets[$bucket]['objects'], $q);
    }

    /** @param array<string, array<string, mixed>> $objects @param array<array-key, mixed> $q @return array{0: int, 1: mixed, 2: array<string, string>} */
    private function list(array $objects, array $q): array
    {
        $prefix = $q['prefix'] ?? '';
        $rows = [];
        ksort($objects, SORT_STRING);
        foreach ($objects as $key => $o) {
            if (! str_starts_with($key, $prefix)) {
                continue;
            }
            $slash = strpos($key, '/', strlen($prefix));
            $rows[$slash === false ? $key : substr($key, 0, $slash + 1)] = $slash === false
                ? '<Contents><Key>'.urlencode($key)."</Key><LastModified>{$o['at']}</LastModified><Size>{$o['size']}</Size><StorageClass>".($o['class'] ?? 'STANDARD').'</StorageClass></Contents>'
                : '<CommonPrefixes><Prefix>'.urlencode(substr($key, 0, $slash + 1)).'</Prefix></CommonPrefixes>';
        }
        $from = (int) ($q['continuation-token'] ?? 0);
        $to = $from + (int) $q['max-keys'];
        $more = $to < count($rows);

        return $this->xml(200, 'ListBucketResult', '<EncodingType>url</EncodingType><IsTruncated>'.($more ? 'true' : 'false').'</IsTruncated>'.($more ? "<NextContinuationToken>{$to}</NextContinuationToken>" : '').implode('', array_slice($rows, $from, $to - $from)));
    }

    /** @return array{0: int, 1: string, 2: array<string, string>} */
    private function xml(int $status, string $root, string $content): array
    {
        return [$status, "<?xml version=\"1.0\" encoding=\"UTF-8\"?><{$root} xmlns=\"http://s3.amazonaws.com/doc/2006-03-01/\">{$content}</{$root}>", ['Content-Type' => 'application/xml']];
    }
}
