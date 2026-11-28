<?php

namespace ErnestDefoe\Renown\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Renown\Ledger;
use ErnestDefoe\Rosette\Contest;
use ErnestDefoe\Rosette\Entry;
use ErnestDefoe\Rosette\Event\ContestFinalized;
use ErnestDefoe\Rosette\Event\EntryApproved;
use ErnestDefoe\Rosette\Event\EntryDisqualified;
use ErnestDefoe\Rosette\Event\EntrySubmitted;
use Flarum\Discussion\Discussion;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

/**
 * Rosette's real events, through Flarum's event bus (the test queue runs the
 * finalize job on the spot): entry XP once per entry and member, taken back on
 * disqualification and brought back on restore; places and awards once per
 * contest, outside the daily cap; team mates paid at finalization.
 */
class RosetteTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const AVA = 3;   // owns entry 1, first place, two awards
    private const BO = 4;    // ava's team mate on entry 1
    private const CY = 5;    // owns entry 2, second place, one award
    private const MO = 6;    // owns entry 3, disqualified

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-28 12:00:00'));

        $this->extension('ernestdefoe-rosette', 'ernestdefoe-renown');

        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => "$name@machine.local", 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subDays(30)];
        $now = Carbon::now();
        $entry = fn (int $id, ?int $owner, array $extra = []) => $extra + [
            'id' => $id, 'contest_id' => 1, 'type' => 'link', 'title' => "Entry $id", 'user_id' => $owner, 'approved_at' => $now, 'created_at' => $now,
        ];

        $this->prepareDatabase([
            User::class => [$this->normalUser(), $user(self::AVA, 'ava'), $user(self::BO, 'bo'), $user(self::CY, 'cy'), $user(self::MO, 'mo')],
            Discussion::class => [['id' => 1, 'title' => 'Winter game jam', 'user_id' => 1, 'created_at' => $now, 'comment_count' => 1, 'is_private' => 0]],
            'rosette_contests' => [['id' => 1, 'discussion_id' => 1, 'opens_at' => $now->copy()->subDays(10), 'submissions_close_at' => $now->copy()->subDays(5), 'judging_close_at' => $now->copy()->subDay()]],
            'rosette_entries' => [
                $entry(1, self::AVA, ['placement' => 1]),
                $entry(2, self::CY, ['placement' => 2]),
                $entry(3, self::MO),
                $entry(4, self::CY, ['approved_at' => null]),
            ],
            'rosette_entry_members' => [['entry_id' => 1, 'user_id' => self::BO, 'seat' => 1, 'status' => 'accepted']],
            'rosette_awards' => [
                ['contest_id' => 1, 'entry_id' => 1, 'label' => 'Best art'],
                ['contest_id' => 1, 'entry_id' => 1, 'label' => 'Honorable mention'],
                ['contest_id' => 1, 'entry_id' => 2, 'label' => 'Best sound'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fire(object $event): void
    {
        $this->app()->getContainer()->make(Dispatcher::class)->dispatch($event);
    }

    private function earned(int $user, string $source): int
    {
        return (int) $this->database()->table(Ledger::TABLE)->where('user_id', $user)->where('source', $source)->whereNull('revoked_at')->sum('xp');
    }

    #[Test]
    public function a_live_entry_earns_once_a_disqualification_takes_it_back_and_a_restore_brings_back_exactly_that(): void
    {
        $this->app();
        $admin = User::query()->find(1);

        // Live on submission: 10, once.
        $this->fire(new EntrySubmitted(Entry::query()->find(1), User::query()->find(self::AVA)));
        $this->fire(new EntrySubmitted(Entry::query()->find(1), User::query()->find(self::AVA)));
        $this->assertSame(10, $this->earned(self::AVA, 'rosette_entry'));

        // Waiting for approval: nothing until it's approved.
        $this->fire(new EntrySubmitted(Entry::query()->find(4), User::query()->find(self::CY)));
        $this->assertSame(0, $this->earned(self::CY, 'rosette_entry'));
        $this->fire(new EntryApproved(Entry::query()->find(4), $admin));
        $this->assertSame(10, $this->earned(self::CY, 'rosette_entry'));

        // Disqualified, then restored: back to exactly one award.
        $this->fire(new EntrySubmitted(Entry::query()->find(3), User::query()->find(self::MO)));
        $this->fire(new EntryDisqualified(Entry::query()->find(3), $admin));
        $this->assertSame(0, $this->earned(self::MO, 'rosette_entry'));
        $this->fire(new EntryApproved(Entry::query()->find(3), $admin));
        $this->fire(new EntryApproved(Entry::query()->find(3), $admin));
        $this->assertSame(10, $this->earned(self::MO, 'rosette_entry'));
        $this->assertSame(1, $this->database()->table(Ledger::TABLE)->where('source', 'rosette_entry')->where('subject_id', 3)->count());
    }

    #[Test]
    public function finalizing_pays_team_mates_places_and_awards_once_and_outside_the_daily_cap(): void
    {
        $this->app();
        $ledger = $this->app()->getContainer()->make(Ledger::class);
        $ava = User::query()->find(self::AVA);
        $this->fire(new EntrySubmitted(Entry::query()->find(1), $ava));
        $this->database()->table('rosette_entries')->where('id', 3)->update(['disqualified_at' => Carbon::now()]);

        // Ava is already at the day's cap.
        for ($i = 1; $i <= 29; $i++) {
            $ledger->award($ava, 'reply', 1000 + $i, 0, 10, ['cooldown' => false]);
        }

        $this->fire(new ContestFinalized(Contest::query()->find(1)));
        $this->fire(new ContestFinalized(Contest::query()->find(1)));

        $this->assertSame([10, 100, 50], [$this->earned(self::AVA, 'rosette_entry'), $this->earned(self::AVA, 'rosette_place'), $this->earned(self::AVA, 'rosette_award')], 'first place and two awards, in full at the cap');
        $this->assertSame([10, 100, 50], [$this->earned(self::BO, 'rosette_entry'), $this->earned(self::BO, 'rosette_place'), $this->earned(self::BO, 'rosette_award')], 'the team mate shares the entry, its place and its awards');
        $this->assertSame([10, 60, 25], [$this->earned(self::CY, 'rosette_entry'), $this->earned(self::CY, 'rosette_place'), $this->earned(self::CY, 'rosette_award')]);
        $this->assertSame(0, $this->earned(self::MO, 'rosette_entry') + $this->earned(self::MO, 'rosette_place'), 'a disqualified entry earns nothing');
        $this->assertSame(1, $this->database()->table(Ledger::TABLE)->where('user_id', self::AVA)->where('source', 'rosette_place')->count());
    }

    #[Test]
    public function zero_turns_a_kind_off(): void
    {
        $settings = $this->app()->getContainer()->make(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->set('ernestdefoe-renown.xp_rosette_place_1', 0);
        $settings->set('ernestdefoe-renown.xp_rosette_award', 0);

        $this->fire(new ContestFinalized(Contest::query()->find(1)));

        $this->assertSame(0, $this->earned(self::AVA, 'rosette_place') + $this->earned(self::AVA, 'rosette_award'));
        $this->assertSame(60, $this->earned(self::CY, 'rosette_place'), 'second place is still on');
    }
}
