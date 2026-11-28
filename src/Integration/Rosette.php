<?php

namespace ErnestDefoe\Renown\Integration;

use ErnestDefoe\Renown\Job\RosetteFinalized;
use ErnestDefoe\Renown\Ledger;
use ErnestDefoe\Renown\Settings;
use ErnestDefoe\Rosette\Entry;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Queue;

/**
 * ernestdefoe/rosette: XP for contests and game jams. Three sources, each its
 * own line in a member's XP history and each 0 to switch it off:
 *
 * - a live entry (10 by default), once per entry and member: the owner when it
 *   goes live, team mates when the contest is finalized. A disqualified entry
 *   gives it back softly, and restoring it brings back exactly that.
 * - a place (1st 100, 2nd 60, 3rd 30 by default), once per contest and member;
 * - category awards and honorable mentions (25 each by default), once per
 *   contest and member.
 *
 * Places and awards are paid when the contest is finalized (Rosette fires that
 * exactly once; provisional results are ignored), on the queue: it can fire
 * inside a web request. They sit outside the daily cap, like other one-time
 * awards (Ledger::OUTSIDE_DAILY_CAP). Past contests aren't replayed.
 */
class Rosette
{
    public const ENTRY = 'rosette_entry';
    public const PLACE = 'rosette_place';
    public const AWARD = 'rosette_award';

    public function __construct(
        private readonly Ledger $ledger,
        private readonly Settings $settings,
        private readonly Queue $queue,
    ) {
    }

    /** EntrySubmitted: live straight away unless the contest approves entries first. */
    public function submitted(object $event): void
    {
        if ($event->entry->approved_at !== null) {
            $this->live($event->entry);
        }
    }

    /** EntryApproved: approved, or restored after a disqualification. */
    public function approved(object $event): void
    {
        $this->live($event->entry);
    }

    public function disqualified(object $event): void
    {
        $id = (int) $event->entry->id;
        $this->ledger->revoke(fn ($q) => $q->where('source', self::ENTRY)->where('subject_id', $id), true);
    }

    public function finalized(object $event): void
    {
        $this->queue->push(new RosetteFinalized((int) $event->contest->id));
    }

    /**
     * The queued half of ContestFinalized: entry XP for every team mate on a
     * live entry, then places and awards.
     *
     * @param array<int, int> $placed userId => place
     * @param array<int, list<int>> $awards userId => award ids
     */
    public function finalize(int $contestId, array $placed, array $awards): void
    {
        $xp = $this->settings->xp(self::ENTRY);
        $entries = Entry::query()->where('contest_id', $contestId)->whereNotNull('approved_at')->whereNull('disqualified_at')
            ->with('acceptedMembers')->get();
        $users = User::query()->whereIn('id', array_unique([...array_keys($placed), ...array_keys($awards), ...$entries->flatMap(fn (Entry $e) => $e->teamIds())->all()]))
            ->get()->keyBy('id');

        foreach ($entries as $entry) {
            foreach ($entry->teamIds() as $userId) {
                if ($xp > 0 && ($user = $users->get($userId))) {
                    $this->ledger->award($user, self::ENTRY, (int) $entry->id, 0, $xp);
                }
            }
        }

        foreach ($placed as $userId => $place) {
            $placeXp = $place <= 3 ? $this->settings->xp(self::PLACE.'_'.$place) : 0;
            if ($placeXp > 0 && ($user = $users->get($userId))) {
                $this->ledger->award($user, self::PLACE, $contestId, 0, $placeXp);
            }
        }

        $each = $this->settings->xp(self::AWARD);
        foreach ($awards as $userId => $ids) {
            if ($each > 0 && ($user = $users->get($userId))) {
                $this->ledger->award($user, self::AWARD, $contestId, 0, $each * count($ids));
            }
        }
    }

    /** The owner's entry XP: reinstated if it was taken back, otherwise earned once. */
    private function live(Entry $entry): void
    {
        $id = (int) $entry->id;
        $scope = fn ($q) => $q->where('source', self::ENTRY)->where('subject_id', $id);

        $this->ledger->reinstate($scope);

        $xp = $this->settings->xp(self::ENTRY);
        $owner = $entry->user_id ? User::query()->find($entry->user_id) : null;
        if ($xp > 0 && $owner) {
            $this->ledger->award($owner, self::ENTRY, $id, 0, $xp);
        }
    }
}
