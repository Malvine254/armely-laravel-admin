<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DisposableDomainFeedUpdater
{
    private const SOURCE_HOST = 'raw.githubusercontent.com';
    private const SOURCE_PATH_PREFIX = '/disposable-email-domains/disposable-email-domains/';
    private const SOURCE_PATH_SUFFIX = '/disposable_email_blocklist.conf';

    public function refresh(): int
    {
        $url = (string) config('security.disposable_domain_feed.url');
        $parts = parse_url($url);
        if (
            !\is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== self::SOURCE_HOST
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port']) && $parts['port'] !== 443
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !str_starts_with((string) ($parts['path'] ?? ''), self::SOURCE_PATH_PREFIX)
            || !str_ends_with((string) ($parts['path'] ?? ''), self::SOURCE_PATH_SUFFIX)
        ) {
            throw new RuntimeException('Disposable domain feed URL is not an approved HTTPS source.');
        }

        $maxBytes = max(1, (int) config('security.disposable_domain_feed.max_bytes'));
        $response = Http::timeout(30)->withoutRedirecting()->withOptions(['stream' => true])->get($url);
        if (!$response->successful()) {
            throw new RuntimeException('Disposable domain feed request failed with HTTP '.$response->status().'.');
        }

        $contentLength = $response->header('Content-Length');
        if (\is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
            throw new RuntimeException('Disposable domain feed exceeded the configured size limit.');
        }
        $stream = $response->toPsrResponse()->getBody();
        $contents = '';
        while (!$stream->eof()) {
            $chunk = $stream->read(8192);
            if ($chunk === '') {
                throw new RuntimeException('Disposable domain feed ended unexpectedly.');
            }
            $contents .= $chunk;
            if (\strlen($contents) > $maxBytes) {
                throw new RuntimeException('Disposable domain feed exceeded the configured size limit.');
            }
        }

        $domains = $this->parseDomains($contents);
        if ($domains === []) {
            throw new RuntimeException('Disposable domain feed contained no usable domains.');
        }

        $now = now();
        DB::transaction(function () use ($domains, $contents, $now): void {
            $existingFeedDomains = DB::table('security_domain_policies')
                ->where('source', 'feed')
                ->pluck('domain')
                ->all();
            $removedDomains = array_diff($existingFeedDomains, $domains);
            foreach (array_chunk($removedDomains, 500) as $chunk) {
                DB::table('security_domain_policies')->where('source', 'feed')->whereIn('domain', $chunk)->delete();
            }

            $manualDomains = DB::table('security_domain_policies')
                ->where('source', 'manual')
                ->pluck('domain')
                ->all();
            $feedDomains = array_values(array_diff($domains, $manualDomains));
            foreach (array_chunk($feedDomains, 500) as $chunk) {
                $rows = array_map(static fn (string $domain): array => [
                    'domain' => $domain,
                    'action' => 'block',
                    'source' => 'feed',
                    'updated_by' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk);
                DB::table('security_domain_policies')->upsert(
                    $rows,
                    ['domain'],
                    ['action', 'source', 'updated_by', 'updated_at']
                );
            }

            DB::table('security_domain_feed_status')->updateOrInsert(
                ['id' => 1],
                [
                    'content_hash' => hash('sha256', $contents),
                    'domain_count' => \count($feedDomains),
                    'refreshed_at' => $now,
                ]
            );
        });

        return \count($domains);
    }

    /**
     * @return list<string>
     */
    private function parseDomains(string $contents): array
    {
        $maxDomains = max(1, (int) config('security.disposable_domain_feed.max_domains'));
        $exemptDomains = array_map(
            static fn ($domain): string => strtolower(trim((string) $domain, ". \t\n\r\0\x0B")),
            (array) config('security.disposable_domain_feed.exempt_domains', [])
        );
        $domains = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $domain = strtolower(trim($line));
            if ($domain === '' || str_starts_with($domain, '#')) {
                continue;
            }

            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $domain)) {
                throw new RuntimeException('Disposable domain feed contained an invalid domain entry.');
            }

            if ($this->isExempt($domain, $exemptDomains)) {
                continue;
            }
            $domains[$domain] = true;
            if (\count($domains) > $maxDomains) {
                throw new RuntimeException('Disposable domain feed exceeded the configured domain limit.');
            }
        }

        $result = array_keys($domains);
        sort($result, SORT_STRING);
        return $result;
    }

    /**
     * @param list<string> $exemptDomains
     */
    private function isExempt(string $domain, array $exemptDomains): bool
    {
        foreach ($exemptDomains as $exempt) {
            if ($exempt !== '' && ($domain === $exempt || str_ends_with($domain, '.'.$exempt))) {
                return true;
            }
        }

        return false;
    }
}
