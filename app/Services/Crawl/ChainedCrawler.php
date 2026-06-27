<?php

namespace App\Services\Crawl;

use App\Services\Crawl\Contracts\Crawler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Crawler that fans out across a configured chain — typically:
 *   Cloudflare Browser Rendering → Browserless → plain HTTP
 *
 * Each call to `content()` tries the chain in order. The FIRST client
 * that returns a non-empty HTML response wins; failures (network, 4xx,
 * 5xx, timeout, empty body) move to the next link.
 *
 * The chain is constructed in `AppServiceProvider`. Tests can bind a
 * shorter chain (e.g. just FakeCrawler) by re-binding `Crawler::class`.
 *
 * Empty-body threshold: HTTP 200 with `< 200` chars of body is treated
 * as failure (handles CF Browser Rendering returning "JS executed but
 * no content" responses).
 */
class ChainedCrawler implements Crawler
{
    /**
     * Empty-body threshold (chars). Below this we treat the response
     * as failure and try the next tier. Aligned with the
     * `Page returned too little content` guard in CrawlPageJob so the
     * chain doesn't waste a downstream failure on a successful-but-
     * empty fetch.
     */
    private const EMPTY_BODY_THRESHOLD = 200;

    /**
     * @param  array<int, array{name: string, client: Crawler}>  $tiers
     *                                                                   ordered fallback chain. tier[0] is primary.
     */
    public function __construct(private readonly array $tiers) {}

    public function content(string $url, array $opts = []): string
    {
        if ($this->tiers === []) {
            throw new \RuntimeException('Crawler chain is empty — no client configured.');
        }

        // Short-lived response cache — same URL fetched twice in the
        // same crawl batch (e.g. sitemap + linked nav re-discovering)
        // returns the cached body instead of re-hitting CF Browser.
        // Disabled when `crawl.response_cache_ttl_seconds <= 0`.
        $cacheTtl = (int) config('services.crawl.response_cache_ttl_seconds', 300);
        $cacheKey = $cacheTtl > 0 ? 'crawler:resp:'.sha1($url) : null;
        if ($cacheKey !== null) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && mb_strlen($cached) >= self::EMPTY_BODY_THRESHOLD) {
                return $cached;
            }
        }

        $errors = [];

        foreach ($this->tiers as $tier) {
            $name = (string) $tier['name'];
            $client = $tier['client'];

            try {
                $html = $client->content($url, $opts);
                if (mb_strlen($html) >= self::EMPTY_BODY_THRESHOLD) {
                    if ($errors !== []) {
                        Log::info('crawler.chain.recovered', [
                            'url' => $url,
                            'winner' => $name,
                            'failed_tiers' => array_keys($errors),
                        ]);
                    }
                    if ($cacheKey !== null) {
                        Cache::put($cacheKey, $html, $cacheTtl);
                    }

                    return $html;
                }
                $errors[$name] = sprintf('returned %d chars (under threshold)', mb_strlen($html));
            } catch (Throwable $e) {
                $errors[$name] = $e->getMessage();
            }
        }

        // Exhausted every tier — bubble up with a composite message so
        // CrawlPageJob's failed() handler surfaces the actual cause to
        // the operator via sources.error.
        throw new \RuntimeException(
            'Every crawler tier failed for '.$url.': '.json_encode($errors),
        );
    }
}
