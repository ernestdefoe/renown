<?php

namespace ErnestDefoe\Renown;

use Flarum\User\User;

/**
 * The supported way for another extension to pay XP: through the same
 * Ledger as Renown's own sources (the member's row lock, their level, the
 * rank-up toast, badges), never by writing Renown's tables.
 *
 *     resolve(\ErnestDefoe\Renown\Grants::class)->award($user, 'myext_thing', $thingId, 20);
 *
 * The source must be registered first with {@see Extend\XpSource}. An award
 * is idempotent per (member, source, subject): asking again for the same
 * subject pays nothing, however often the member repeats what earned it.
 * Awards are live activity: a running Double XP event multiplies them, and
 * unless the source was registered outside it, the daily cap applies.
 *
 * Stable from Renown 1.6: new parameters only ever arrive optional.
 */
final class Grants
{
    public function __construct(private readonly Ledger $ledger, private readonly XpSources $sources)
    {
    }

    /** Whether the source was registered, so it can pay. */
    public function accepts(string $source): bool
    {
        return $this->sources->has($source);
    }

    /**
     * @return int the XP actually given: 0 when the subject was already paid,
     *             the source isn't registered, or the day's cap is reached
     */
    public function award(User $user, string $source, int $subject, int $xp): int
    {
        if ($xp <= 0 || $subject < 0 || ! $this->sources->has($source)) {
            return 0;
        }

        return $this->ledger->award($user, $source, $subject, 0, $xp);
    }
}
