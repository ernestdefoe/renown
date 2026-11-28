<?php

namespace ErnestDefoe\Renown\Job;

use ErnestDefoe\Renown\Integration\Rosette;
use ErnestDefoe\Rosette\Contest;
use ErnestDefoe\Rosette\Event\ContestFinalized;
use Flarum\Queue\AbstractJob;

/**
 * Pays a finalized Rosette contest's places and awards off the request:
 * Rosette can finalize a contest for whoever opens it after it is due.
 * Every award is keyed on the contest (or entry) and member, so a retried job
 * pays nothing twice.
 */
class RosetteFinalized extends AbstractJob
{
    public function __construct(public readonly int $contestId)
    {
    }

    public function handle(Rosette $rosette): void
    {
        $contest = Contest::query()->find($this->contestId);
        if (! $contest) {
            return;
        }

        // Rosette's own reading of places, team mates and awards.
        $event = new ContestFinalized($contest);
        $rosette->finalize($this->contestId, $event->placed(), $event->awards());
    }
}
