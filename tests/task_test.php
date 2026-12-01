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
use local_attendancecatchup\task\reconcile_all;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the scheduled sweep.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\task\reconcile_all
 */
#[\PHPUnit\Framework\Attributes\CoversClass(reconcile_all::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(engine::class)]
final class task_test extends \advanced_testcase {
    /** @var \local_attendancecatchup_generator */
    protected $gen;
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass */
    protected $setup;
    /** @var \stdClass */
    protected $page;

    /**
     * Create the course and Attendance fixtures every test starts from.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enablecompletion', 1);
        $this->setAdminUser();
        $dg = $this->getDataGenerator();
        $this->gen = $dg->get_plugin_generator('local_attendancecatchup');
        $this->course = $dg->create_course(['enablecompletion' => 1, 'summary' => '']);
        $this->setup = $this->gen->create_attendance_setup(['course' => $this->course]);
        $this->page = $dg->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
    }

    /**
     * Run the scheduled task once and return what it printed.
     *
     * @return string
     */
    protected function run_task(): string {
        ob_start();
        (new reconcile_all())->execute();
        return ob_get_clean();
    }

    /**
     * A learner's status id in a session.
     *
     * @param \stdClass $session
     * @param \stdClass $user
     * @return int
     */
    protected function attendance_status(\stdClass $session, \stdClass $user): int {
        global $DB;
        return (int) $DB->get_field('attendance_log', 'statusid', ['sessionid' => $session->id, 'studentid' => $user->id]);
    }

    public function test_task_has_a_name(): void {
        $this->assertSame(get_string('task:reconcileall', 'local_attendancecatchup'), (new reconcile_all())->get_name());
    }

    public function test_sweep_changes_confirmed_mappings_only(): void {
        global $DB;
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->gen->set_completion((int) $this->page->cmid, (int) $learner->id, COMPLETION_COMPLETE);
        $confirmed = $this->gen->create_session($this->setup, ['sessdate' => time() - 3 * DAYSECS]);
        $unconfirmed = $this->gen->create_session($this->setup, ['sessdate' => time() - 4 * DAYSECS]);
        $disabled = $this->gen->create_session($this->setup, ['sessdate' => time() - 5 * DAYSECS]);
        foreach ([$confirmed, $unconfirmed, $disabled] as $session) {
            $this->gen->mark($session, (int) $learner->id, $this->setup->absentid);
        }
        $this->gen->create_mapping($this->setup, $confirmed, [(int) $this->page->cmid]);
        $this->gen->create_mapping($this->setup, $unconfirmed, [(int) $this->page->cmid], ['confirmed' => 0]);
        $this->gen->create_mapping($this->setup, $disabled, [(int) $this->page->cmid], ['enabled' => 0]);

        $output = $this->run_task();

        $this->assertStringContainsString('Checked 1 learner(s).', $output);
        $this->assertSame((int) $this->setup->caughtupid, $this->attendance_status($confirmed, $learner));
        // No silent backfill: the unconfirmed and the disabled mappings are untouched.
        $this->assertSame((int) $this->setup->absentid, $this->attendance_status($unconfirmed, $learner));
        $this->assertSame((int) $this->setup->absentid, $this->attendance_status($disabled, $learner));
        $this->assertNull(engine::get_state((int) $unconfirmed->id, (int) $learner->id));
        $this->assertNull(engine::get_state((int) $disabled->id, (int) $learner->id));
        $this->assertSame(
            0,
            $DB->count_records_select('local_attendancecatchup_log', 'sessionid <> :sid', ['sid' => $confirmed->id])
        );
    }

    public function test_sweep_skips_sessions_not_ended_and_other_statuses(): void {
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $present = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->gen->set_completion((int) $this->page->cmid, (int) $learner->id, COMPLETION_COMPLETE);
        $this->gen->set_completion((int) $this->page->cmid, (int) $present->id, COMPLETION_COMPLETE);
        $running = $this->gen->create_session($this->setup, ['sessdate' => time() - 600, 'duration' => HOURSECS]);
        $ended = $this->gen->create_session($this->setup);
        $this->gen->mark($running, (int) $learner->id, $this->setup->absentid);
        $this->gen->mark($ended, (int) $present->id, $this->setup->presentid);
        $this->gen->create_mapping($this->setup, $running, [(int) $this->page->cmid]);
        $this->gen->create_mapping($this->setup, $ended, [(int) $this->page->cmid]);

        $output = $this->run_task();

        $this->assertStringContainsString('Checked 0 learner(s).', $output);
        $this->assertSame((int) $this->setup->absentid, $this->attendance_status($running, $learner));
        $this->assertSame((int) $this->setup->presentid, $this->attendance_status($ended, $present));
    }

    public function test_batch_size_and_least_recently_checked_first(): void {
        global $DB;
        set_config('batchsize', 1, 'local_attendancecatchup');
        $dg = $this->getDataGenerator();
        $first = $dg->create_and_enrol($this->course, 'student');
        $second = $dg->create_and_enrol($this->course, 'student');
        $session = $this->gen->create_session($this->setup);
        // The first learner is marked first (lower log id) but was checked recently.
        $this->gen->mark($session, (int) $first->id, $this->setup->absentid);
        $this->gen->mark($session, (int) $second->id, $this->setup->absentid);
        $map = $this->gen->create_mapping($this->setup, $session, [(int) $this->page->cmid]);
        engine::process($map, (int) $first->id);
        $this->assertSame(engine::INCOMPLETE, engine::get_state((int) $session->id, (int) $first->id)->outcome);
        $DB->set_field(
            'local_attendancecatchup_state',
            'lastchecked',
            time() - 60,
            ['sessionid' => $session->id, 'userid' => $first->id]
        );
        foreach ([$first, $second] as $user) {
            $this->gen->set_completion((int) $this->page->cmid, (int) $user->id, COMPLETION_COMPLETE);
        }

        $output = $this->run_task();

        $this->assertStringContainsString('Checked 1 learner(s).', $output);
        $this->assertSame((int) $this->setup->caughtupid, $this->attendance_status($session, $second), 'Never checked: first.');
        $this->assertSame((int) $this->setup->absentid, $this->attendance_status($session, $first));

        $this->run_task();

        $this->assertSame((int) $this->setup->caughtupid, $this->attendance_status($session, $first));
        $this->assertSame((int) $this->setup->caughtupid, $this->attendance_status($session, $second));
        $this->assertSame(2, $DB->count_records('local_attendancecatchup_log', ['action' => 'caughtup']));
    }
}
