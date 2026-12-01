<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_attendancecatchup;

use local_attendancecatchup\local\engine;
use local_attendancecatchup\task\reconcile_completion;
use local_attendancecatchup\task\reconcile_session;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the event observers and the ad-hoc tasks they queue.
 *
 * The completion and attendance observers are 'internal' => false, so on PostgreSQL they only fire after
 * the outermost transaction commits: every test here calls preventResetByRollback().
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\observer
 */
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(reconcile_completion::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(reconcile_session::class)]
final class observer_test extends \advanced_testcase {
    /** @var \local_attendancecatchup_generator */
    protected $gen;
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass */
    protected $setup;
    /** @var \stdClass */
    protected $session;
    /** @var \stdClass */
    protected $learner;
    /** @var \stdClass */
    protected $teacher;
    /** @var \stdClass */
    protected $pagea;
    /** @var \stdClass */
    protected $pageb;

    /**
     * Create the course and Attendance fixtures every test starts from.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enablecompletion', 1);
        $this->setAdminUser();
        $dg = $this->getDataGenerator();
        $this->gen = $dg->get_plugin_generator('local_attendancecatchup');
        $this->course = $dg->create_course(['enablecompletion' => 1, 'summary' => '']);
        $this->setup = $this->gen->create_attendance_setup(['course' => $this->course]);
        $this->learner = $dg->create_and_enrol($this->course, 'student');
        $this->teacher = $dg->create_and_enrol($this->course, 'editingteacher');
        $auto = ['course' => $this->course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1];
        $this->pagea = $dg->create_module('page', $auto);
        $this->pageb = $dg->create_module('page', $auto);
        $this->session = $this->gen->create_session($this->setup);
    }

    /**
     * The custom data of the queued tasks of a class.
     *
     * @param string $classname
     * @return \stdClass[]
     */
    protected function queued(string $classname): array {
        return array_values(array_map(
            fn($task) => $task->get_custom_data(),
            \core\task\manager::get_adhoc_tasks($classname)
        ));
    }

    /**
     * The learner's current status id in the session.
     *
     * @return int
     */
    protected function attendance_status(): int {
        global $DB;
        return (int) $DB->get_field(
            'attendance_log',
            'statusid',
            ['sessionid' => $this->session->id, 'studentid' => $this->learner->id]
        );
    }

    public function test_completion_by_teacher_queues_the_learner(): void {
        $this->gen->mark($this->session, (int) $this->learner->id, $this->setup->absentid);
        $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid, (int) $this->pageb->cmid]);
        $this->gen->set_completion((int) $this->pagea->cmid, (int) $this->learner->id, COMPLETION_COMPLETE);

        // A teacher marks the second activity complete for the learner.
        $this->setUser($this->teacher);
        $this->gen->set_completion((int) $this->pageb->cmid, (int) $this->learner->id, COMPLETION_COMPLETE);
        $this->setAdminUser();

        $queued = $this->queued(reconcile_completion::class);
        $this->assertCount(2, $queued);
        foreach ($queued as $data) {
            $this->assertEquals($this->learner->id, $data->userid, 'The learner, never the actor.');
        }
        $this->assertEqualsCanonicalizing(
            [(int) $this->pagea->cmid, (int) $this->pageb->cmid],
            array_map(fn($d) => (int) $d->cmid, $queued)
        );

        $this->runAdhocTasks(reconcile_completion::class);

        $this->assertSame((int) $this->setup->caughtupid, $this->attendance_status());
        $this->assertSame(engine::CAUGHTUP, engine::get_state((int) $this->session->id, (int) $this->learner->id)->outcome);
    }

    public function test_unrelated_activity_queues_nothing(): void {
        $other = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
        $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid]);

        $this->gen->set_completion((int) $other->cmid, (int) $this->learner->id, COMPLETION_COMPLETE);

        $this->assertSame([], $this->queued(reconcile_completion::class));
    }

    /**
     * Data provider: mappings that automation must not act on.
     *
     * @return array
     */
    public static function inactive_provider(): array {
        return [
            'unconfirmed (ended session, no reviewed run yet)' => [['confirmed' => 0]],
            'disabled' => [['enabled' => 0]],
        ];
    }

    /**
     * A completion in an unconfirmed or disabled mapping queues nothing.
     *
     * @param array $opts create_mapping() options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('inactive_provider')]
    public function test_inactive_mapping_queues_nothing(array $opts): void {
        $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid], $opts);

        $this->gen->set_completion((int) $this->pagea->cmid, (int) $this->learner->id, COMPLETION_COMPLETE);

        $this->assertSame([], $this->queued(reconcile_completion::class));
    }

    public function test_attendance_taken_queues_session_check(): void {
        // The work was done before the teacher took attendance.
        $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid]);
        $this->gen->set_completion((int) $this->pagea->cmid, (int) $this->learner->id, COMPLETION_COMPLETE);
        $this->runAdhocTasks(reconcile_completion::class);
        $this->assertSame(engine::UNMARKED, engine::get_state((int) $this->session->id, (int) $this->learner->id)->outcome);

        $this->setUser($this->teacher);
        $this->gen->mark($this->session, (int) $this->learner->id, $this->setup->absentid);
        $event = \mod_attendance\event\attendance_taken::create([
            'objectid' => $this->setup->attendance->id,
            'context' => $this->setup->context,
            'other' => ['sessionid' => $this->session->id, 'grouptype' => 0],
        ]);
        $event->trigger();
        $this->setAdminUser();

        $queued = $this->queued(reconcile_session::class);
        $this->assertCount(1, $queued);
        $this->assertEquals($this->session->id, $queued[0]->sessionid);

        $this->runAdhocTasks(reconcile_session::class);

        $this->assertSame((int) $this->setup->caughtupid, $this->attendance_status());
    }

    public function test_attendance_taken_for_unmapped_session_queues_nothing(): void {
        $event = \mod_attendance\event\attendance_taken::create([
            'objectid' => $this->setup->attendance->id,
            'context' => $this->setup->context,
            'other' => ['sessionid' => $this->session->id, 'grouptype' => 0],
        ]);
        $event->trigger();

        $this->assertSame([], $this->queued(reconcile_session::class));
    }

    public function test_session_task_ignores_unconfirmed_mapping(): void {
        $this->gen->mark($this->session, (int) $this->learner->id, $this->setup->absentid);
        $this->gen->set_completion((int) $this->pagea->cmid, (int) $this->learner->id, COMPLETION_COMPLETE);
        $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid], ['confirmed' => 0]);
        $event = \mod_attendance\event\attendance_taken::create([
            'objectid' => $this->setup->attendance->id,
            'context' => $this->setup->context,
            'other' => ['sessionid' => $this->session->id, 'grouptype' => 0],
        ]);
        $event->trigger();

        $this->runAdhocTasks(reconcile_session::class);

        $this->assertSame((int) $this->setup->absentid, $this->attendance_status());
        $this->assertNull(engine::get_state((int) $this->session->id, (int) $this->learner->id));
    }
}
