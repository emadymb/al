<?php

namespace App\Services\I18n;

class TranslationLoader
{
    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /**
     * Read `lang/{locale}.json` and return its key→value map. Cached
     * per Octane process — the files don't change between requests.
     *
     * @return array<string, string>
     */
    public function jsonFor(string $locale): array
    {
        if (isset(self::$cache[$locale])) {
            return self::$cache[$locale];
        }

        $path = base_path("lang/{$locale}.json");
        if (! is_file($path)) {
            return self::$cache[$locale] = [];
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return self::$cache[$locale] = [];
        }

        $decoded = json_decode($raw, true);

        return self::$cache[$locale] = is_array($decoded) ? $decoded : [];
    }

    /**
     * Drop the in-process cache. Used by tests that mutate lang files.
     */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
