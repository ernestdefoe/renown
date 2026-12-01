<?php

namespace ErnestDefoe\Renown\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Buzz\Types;
use ErnestDefoe\Renown\Integration\Syllabus;
use ErnestDefoe\Renown\Ledger;
use ErnestDefoe\Syllabus\Course;
use ErnestDefoe\Syllabus\Event\CourseCompleted;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

/**
 * Buzz and Syllabus declared their namespaces as `Ernestdefoe\...` (lower-case d) until Buzz 1.1.8 and
 * Syllabus 1.6.2; now all three are `ErnestDefoe\...`. Listener names and container keys match letter
 * for letter, so this boots the forum with both enabled: Buzz's extender is constructed at boot, and
 * Syllabus's real event has to reach Renown's listener to pay XP, once (Syllabus also re-dispatches it
 * under the old name for listeners written before the rename).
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

        $rows = $this->database()->table(Ledger::TABLE)->where('user_id', 2)->where('source', Syllabus::COMPLETE);

        $this->assertGreaterThan(0, (int) $rows->sum('xp'));
        // Syllabus also dispatches the event under its pre-1.6.2 name for older listeners: still paid once.
        $this->assertSame(1, $rows->count(), 'paid once, not once per spelling');
    }

    #[Test]
    public function buzz_resolves_the_same_types_under_the_old_spelling(): void
    {
        $container = $this->app()->getContainer();

        $this->assertSame($container->make(Types::class), $container->make('Ernestdefoe\\Buzz\\Types'));
    }
}
