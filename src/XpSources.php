<?php

namespace ErnestDefoe\Renown;

/**
 * XP sources other extensions registered with {@see Extend\XpSource}: their
 * label and whether they sit outside the daily cap.
 *
 * A name Renown uses itself (`reply`, `admin`, `syllabus_complete`…) or one
 * that isn't `extension_thing` in lower case and at most 24 characters (the
 * log column) is left out, so another extension can never pay or take back
 * XP under one of Renown's own sources.
 */
final class XpSources
{
    public const PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)+$/';

    /** @var array<string, array{label: string, outside: bool}> */
    private array $sources = [];

    /** @param array<string, array{label: string, outside: bool}> $registered */
    public function __construct(array $registered)
    {
        foreach ($registered as $source => $info) {
            if (self::valid($source)) {
                $this->sources[$source] = $info;
            }
        }
    }

    public static function valid(string $source): bool
    {
        return strlen($source) <= 24
            && preg_match(self::PATTERN, $source) === 1
            && ! array_key_exists($source, Settings::SOURCES)
            && ! in_array($source, Ledger::OUTSIDE_DAILY_CAP, true);
    }

    public function has(string $source): bool
    {
        return isset($this->sources[$source]);
    }

    /** @return list<string> */
    public function outsideDailyCap(): array
    {
        return array_keys(array_filter($this->sources, fn (array $info) => $info['outside']));
    }

    /** Translation key of the source's label, or null for one nobody registered. */
    public function label(string $source): ?string
    {
        return $this->sources[$source]['label'] ?? null;
    }
}
