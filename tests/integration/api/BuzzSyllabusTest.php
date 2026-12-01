<?php

namespace ErnestDefoe\Renown\Tests\integration\api;

use Carbon\Carbon;
use Ernestdefoe\Buzz\Types;
use ErnestDefoe\Renown\Integration\Syllabus;
use ErnestDefoe\Renown\Ledger;
use Ernestdefoe\Syllabus\Course;
use Ernestdefoe\Syllabus\Event\CourseCompleted;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

/**
 * Buzz and Syllabus declare their namespaces as `Ernestdefoe\...` (lower-case
 * d), unlike Renown's `ErnestDefoe\...`. This boots the forum with both
 * enabled, so a wrong spelling in extend.php or Integration\Buzz would fail
 * here: Buzz's extender is constructed at boot, and Syllabus's real event has
 * to reach Renown's listener to pay XP.
 */
class BuzzSyllabusTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));

        $this->extension('ernestdefoe-buzz', 'ernestdefoe-syllabus', 'ernestdefoe-renown');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function buzz_registers_renowns_event_types(): void
    {
        $types = $this->app()->getContainer()->make(Types::class);

        $this->assertNotNull($types->get('renown.rank'));
        $this->assertNotNull($types->get('renown.prestige'));
    }

    #[Test]
    public function a_completed_syllabus_course_pays_xp(): void
    {
        $this->app();
        $course = new Course();
        $course->id = 7;

        $this->app()->getContainer()->make(Dispatcher::class)
            ->dispatch(new CourseCompleted(User::findOrFail(2), $course));

        $earned = (int) $this->database()->table(Ledger::TABLE)
            ->where('user_id', 2)->where('source', Syllabus::COMPLETE)->sum('xp');

        $this->assertGreaterThan(0, $earned);
    }
}
