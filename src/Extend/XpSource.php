<?php

namespace ErnestDefoe\Renown\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;

/**
 * Register an XP source of another extension, so it may pay XP through
 * {@see \ErnestDefoe\Renown\Grants}.
 *
 *     // extend.php, only while Renown is enabled:
 *     (new Extend\Conditional())->whenExtensionEnabled('ernestdefoe-renown', fn () => [
 *         (new \ErnestDefoe\Renown\Extend\XpSource('myext_thing', 'myext.lib.renown_source'))->outsideDailyCap(),
 *     ]),
 *
 * - The name is lower case, `extension_thing`, at most 24 characters, and
 *   never one Renown uses itself; any other name is ignored.
 * - The label is a translation key of your own under `lib` (the server
 *   translates it), shown on the member's Renown tab where it lists where
 *   their XP came from.
 * - Outside the daily cap is for one-time awards (a course completed, a
 *   milestone): a cap that clipped one would lose that XP for good.
 */
class XpSource implements ExtenderInterface
{
    private bool $outside = false;

    public function __construct(private string $source, private string $label)
    {
    }

    public function outsideDailyCap(bool $outside = true): self
    {
        $this->outside = $outside;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('renown.xp-sources', fn (array $sources) => [
            ...$sources,
            $this->source => ['label' => $this->label, 'outside' => $this->outside],
        ]);
    }
}
