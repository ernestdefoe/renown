<?php

namespace ErnestDefoe\Renown\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Renown\Extend\XpSource;
use ErnestDefoe\Renown\Grants;
use ErnestDefoe\Renown\Ledger;
use ErnestDefoe\Renown\Replay;
use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * The public grant API other extensions use (Onramp first): registered
 * sources only, never one of Renown's own, once per member and subject, the
 * daily cap honoured or skipped as registered, and the source's own label on
 * the member's Renown tab.
 */
class GrantsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const AVA = 3;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $this->extension('ernestdefoe-renown');
        $this->extend(
            (new XpSource('acme_milestone', 'acme.lib.renown_milestone'))->outsideDailyCap(),
            new XpSource('acme_chore', 'acme.lib.renown_chore'),
            // Renown's own and malformed names are ignored.
            (new XpSource('reply', 'x'))->outsideDailyCap(),
            new XpSource('Bad-Name', 'x'),
        );

        $this->prepareDatabase([
            User::class => [$this->normalUser(), ['id' => self::AVA, 'username' => 'ava', 'email' => 'ava@machine.local', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subDays(30)]],
            'group_user' => [['user_id' => self::AVA, 'group_id' => Group::MEMBER_ID]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grants(): Grants
    {
        return $this->app()->getContainer()->make(Grants::class);
    }

    private function ava(): User
    {
        return User::query()->findOrFail(self::AVA);
    }

    private function xp(): int
    {
        return (int) User::query()->whereKey(self::AVA)->value('renown_xp');
    }

    #[Test]
    public function a_registered_source_pays_once_per_subject(): void
    {
        $grants = $this->grants();

        $this->assertSame(40, $grants->award($this->ava(), 'acme_milestone', 7, 40));
        $this->assertSame(0, $grants->award($this->ava(), 'acme_milestone', 7, 40), 'the same subject never pays twice');
        $this->assertSame(15, $grants->award($this->ava(), 'acme_milestone', 8, 15), 'another subject pays');

        $this->assertSame(55, $this->xp());
        $this->assertSame(2, $this->database()->table(Ledger::TABLE)->where('user_id', self::AVA)->where('source', 'acme_milestone')->count());
        $this->assertGreaterThan(1, (int) User::query()->whereKey(self::AVA)->value('renown_level'), 'the level follows');
    }

    #[Test]
    public function unregistered_reserved_and_malformed_sources_pay_nothing(): void
    {
        $grants = $this->grants();

        $this->assertFalse($grants->accepts('acme_unknown'));
        $this->assertFalse($grants->accepts('reply'));
        $this->assertFalse($grants->accepts('Bad-Name'));
        $this->assertTrue($grants->accepts('acme_chore'));

        $this->assertSame(0, $grants->award($this->ava(), 'acme_unknown', 1, 50));
        $this->assertSame(0, $grants->award($this->ava(), 'reply', 1, 50));
        $this->assertSame(0, $grants->award($this->ava(), 'acme_chore', 1, 0));
        $this->assertSame(0, $this->xp());
    }

    #[Test]
    public function the_daily_cap_applies_unless_the_source_is_registered_outside_it(): void
    {
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set('ernestdefoe-renown.cap_daily', 30);
        $grants = $this->grants();

        $this->assertSame(100, $grants->award($this->ava(), 'acme_milestone', 1, 100), 'outside the cap pays in full');
        // ...and doesn't use up the day: capped sources still have all 30.
        $this->assertSame(25, $grants->award($this->ava(), 'acme_chore', 1, 25));
        $this->assertSame(5, $grants->award($this->ava(), 'acme_chore', 2, 25), 'a capped source is clipped at the cap');
        $this->assertSame(0, $grants->award($this->ava(), 'acme_chore', 3, 25));
        $this->assertSame(50, $grants->award($this->ava(), 'acme_milestone', 2, 50), 'still in full once the cap is reached');
        $this->assertSame(180, $this->xp());
    }

    #[Test]
    public function replaying_history_again_keeps_granted_xp(): void
    {
        $this->grants()->award($this->ava(), 'acme_milestone', 1, 40);

        $replay = $this->app()->getContainer()->make(Replay::class);
        $replay->request(true);
        $replay->run(30);

        $this->assertSame(40, $this->xp(), 'a grant is live activity, not history: a rebuild keeps it');
        $this->assertSame(0, $this->grants()->award($this->ava(), 'acme_milestone', 1, 40), 'and it still never pays twice');
    }

    #[Test]
    public function the_renown_tab_labels_other_extensions_sources(): void
    {
        $this->grants()->award($this->ava(), 'acme_milestone', 1, 40);
        // A source whose extension is gone: its XP stays, labelled "Other".
        $this->database()->table(Ledger::TABLE)->insert([
            'user_id' => self::AVA, 'source' => 'gone_thing', 'subject_id' => 1, 'actor_id' => 0, 'xp' => 5, 'prestige' => 0,
            'day' => 0, 'backfilled' => false, 'created_at' => Carbon::now(),
        ]);

        $response = $this->send($this->request('GET', '/api/renown/users/'.self::AVA, ['authenticatedAs' => self::AVA]));
        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertSame(40, $data['sources']['acme_milestone']);
        // Translated by the server (the test forum has no language pack, so the key comes back).
        $this->assertSame('acme.lib.renown_milestone', $data['labels']['acme_milestone']);
        $this->assertArrayNotHasKey('admin', $data['labels'], "Renown's own sources keep their forum labels");
        $this->assertSame('ernestdefoe-renown.lib.source_other', $data['labels']['gone_thing']);
    }
}
