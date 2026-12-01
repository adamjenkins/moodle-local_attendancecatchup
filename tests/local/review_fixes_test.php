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

namespace local_attendancecatchup\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the findings of the independent review of 2026-12-01 (dev-docs 2026-12-01-overseer-review.md).
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\local\engine
 */
#[\PHPUnit\Framework\Attributes\CoversClass(engine::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(attendance_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report_data::class)]
final class review_fixes_test extends \advanced_testcase {
    /** @var \local_attendancecatchup_generator */
    protected $gen;
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass from create_attendance_setup() */
    protected $setup;
    /** @var \stdClass attendance_sessions row, ended two days ago */
    protected $session;
    /** @var \stdClass */
    protected $learner;
    /** @var \stdClass */
    protected $teacher;
    /** @var \stdClass page with automatic (view) completion */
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
        $this->learner = $dg->create_and_enrol($this->course, 'student');
        $this->teacher = $dg->create_and_enrol($this->course, 'editingteacher');
        $this->page = $dg->create_module('page', [
            'course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => 1,
        ]);
        $this->session = $this->gen->create_session($this->setup);
    }

    /**
     * A confirmed mapping requiring the page.
     *
     * @return \stdClass
     */
    protected function map(): \stdClass {
        return $this->gen->create_mapping($this->setup, $this->session, [(int) $this->page->cmid]);
    }

    /**
     * Mark a learner Absent and complete the page for them.
     *
     * @param int $userid
     * @return \stdClass the attendance_log row
     */
    protected function absent_and_done(int $userid): \stdClass {
        $log = $this->gen->mark($this->session, $userid, (int) $this->setup->absentid);
        $this->gen->set_completion((int) $this->page->cmid, $userid, COMPLETION_COMPLETE);
        return $log;
    }

    /**
     * Audit rows of one action for a learner.
     *
     * @param string $action
     * @param int $userid
     * @return \stdClass[]
     */
    protected function audits(string $action, int $userid): array {
        global $DB;
        return array_values($DB->get_records('local_attendancecatchup_log', [
            'sessionid' => $this->session->id,
            'userid' => $userid,
            'action' => $action,
        ], 'id ASC'));
    }

    /**
     * Rebuild modinfo after changing a course module field directly.
     */
    protected function refresh_course(): void {
        rebuild_course_cache((int) $this->course->id, true);
    }

    public function test_duplicate_attendance_rows_fail_closed(): void {
        global $DB;
        // Two rows for one learner (attendance_log has no unique index): Present first, Absent second.
        $present = $this->gen->mark($this->session, (int) $this->learner->id, (int) $this->setup->presentid);
        $absent = $this->absent_and_done((int) $this->learner->id);
        $this->assertGreaterThan((int) $present->id, (int) $absent->id);
        $map = $this->map();

        $result = engine::process($map, (int) $this->learner->id);
        $this->assertSame(engine::INVALID, $result->outcome);
        $this->assertSame([['duplicatelog', null]], $result->reason);
        $this->assertEquals($this->setup->presentid, $DB->get_field('attendance_log', 'statusid', ['id' => $present->id]));
        $this->assertEquals($this->setup->absentid, $DB->get_field('attendance_log', 'statusid', ['id' => $absent->id]));
        $this->assertCount(0, $this->audits('caughtup', (int) $this->learner->id));

        // Once the duplicate is resolved in Attendance, the learner is caught up.
        $DB->delete_records('attendance_log', ['id' => $present->id]);
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
    }

    public function test_editing_the_target_status_does_not_supersede_earlier_changes(): void {
        global $DB;
        $log = $this->absent_and_done((int) $this->learner->id);
        $map = $this->map();
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);

        // A second "caught up" status, then the teacher points the mapping at it.
        $newstatus = (int) $DB->insert_record('attendance_statuses', (object) [
            'attendanceid' => $this->setup->attendance->id, 'acronym' => 'K', 'description' => 'Caught up late',
            'grade' => 1, 'visible' => 1, 'deleted' => 0, 'setnumber' => 0,
        ]);
        $data = (object) ['sourcestatusid' => $map->sourcestatusid, 'targetstatusid' => $newstatus, 'enabled' => 1,
            'deadline' => 0, 'notify' => 0];
        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $data,
            [(int) $this->page->cmid => ['rule' => 'complete', 'allowmanual' => 0]],
            (int) $this->teacher->id
        );
        $this->assertGreaterThan(1, (int) $map->version);

        // The learner still has the status this plugin set: not a human reversal.
        $result = engine::process($map, (int) $this->learner->id);
        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $this->assertCount(0, $this->audits('superseded', (int) $this->learner->id));
        $this->assertEquals($this->setup->caughtupid, $DB->get_field('attendance_log', 'statusid', ['id' => $log->id]));
    }

    public function test_lifting_an_exclusion_keeps_the_memory_of_a_reversal(): void {
        global $DB;
        $log = $this->absent_and_done((int) $this->learner->id);
        $map = $this->map();
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);

        // The teacher reverses it on the Take page and also excludes the learner.
        $DB->set_field('attendance_log', 'statusid', $this->setup->absentid, ['id' => $log->id]);
        $this->assertSame(engine::SUPERSEDED, engine::process($map, (int) $this->learner->id)->outcome);
        engine::exclude($map, (int) $this->learner->id, 'Agreed', (int) $this->teacher->id);

        // Someone lifts the exclusion: the reversal still stands.
        engine::resume($map, (int) $this->learner->id, (int) $this->teacher->id);
        $this->assertCount(1, $this->audits('included', (int) $this->learner->id));
        $this->assertCount(0, $this->audits('resumed', (int) $this->learner->id));
        $this->assertSame(engine::SUPERSEDED, engine::process($map, (int) $this->learner->id)->outcome);
        engine::process_batch(100);
        $this->assertEquals($this->setup->absentid, $DB->get_field('attendance_log', 'statusid', ['id' => $log->id]));
        $this->assertCount(1, $this->audits('caughtup', (int) $this->learner->id));

        // Only an explicit "Resume automation" forgets the earlier change.
        engine::resume($map, (int) $this->learner->id, (int) $this->teacher->id);
        $this->assertCount(1, $this->audits('resumed', (int) $this->learner->id));
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertCount(2, $this->audits('caughtup', (int) $this->learner->id));
    }

    public function test_group_limited_viewer_does_not_see_every_learner(): void {
        global $DB;
        $dg = $this->getDataGenerator();
        $other = $dg->create_and_enrol($this->course, 'student');
        $groupa = $dg->create_group(['courseid' => $this->course->id]);
        $groupb = $dg->create_group(['courseid' => $this->course->id]);
        $dg->create_group_member(['groupid' => $groupa->id, 'userid' => $this->learner->id]);
        $dg->create_group_member(['groupid' => $groupb->id, 'userid' => $other->id]);
        $nonediting = $dg->create_and_enrol($this->course, 'teacher');
        $dg->create_group_member(['groupid' => $groupa->id, 'userid' => $nonediting->id]);
        $DB->set_field('course_modules', 'groupmode', SEPARATEGROUPS, ['id' => $this->setup->cm->id]);
        $this->refresh_course();
        $context = \context_course::instance($this->course->id);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context, $nonediting));

        $limited = new report_data($this->course, $context, (int) $nonediting->id);
        $this->assertTrue($limited->can_see_all([(int) $this->learner->id]));
        $this->assertFalse($limited->can_see_all([(int) $this->learner->id, (int) $other->id]));

        // Page reconcile.php confirms a setup only through can_see_all() over every marked learner.
        $everyone = new report_data($this->course, $context, (int) $this->teacher->id);
        $this->assertTrue($everyone->can_see_all([(int) $this->learner->id, (int) $other->id]));
    }

    public function test_a_failing_check_is_recorded_and_the_sweep_moves_on(): void {
        global $CFG, $DB;
        // On PostgreSQL every test otherwise runs inside a transaction (advanced_testcase), so
        // is_transaction_started() below would be true whatever the code does. Cron has no outer transaction.
        $this->preventResetByRollback();
        $second = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->absent_and_done((int) $this->learner->id);
        $this->absent_and_done((int) $second->id);
        $map = $this->map();

        // The first lock request throws; later ones work.
        $factory = new class ('local_attendancecatchup_test') extends \core\lock\db_record_lock_factory {
            /** @var int lock requests so far */
            public static $calls = 0;

            /**
             * Throw on the first request, then behave normally.
             *
             * @param string $resource
             * @param int $timeout
             * @param int $maxlifetime
             * @return \core\lock\lock|bool
             */
            public function get_lock($resource, $timeout, $maxlifetime = 86400) {
                if (self::$calls++ === 0) {
                    throw new \moodle_exception('error:noattendance', 'local_attendancecatchup');
                }
                return parent::get_lock($resource, $timeout, $maxlifetime);
            }
        };
        $CFG->lock_factory = get_class($factory);

        $this->assertSame(2, engine::process_batch(10));
        // The failure is reported to developers, not swallowed silently.
        $this->assertDebuggingCalled('local_attendancecatchup: ' . get_string('error:noattendance', 'local_attendancecatchup'));
        $this->assertFalse($DB->is_transaction_started());
        $outcomes = [
            engine::get_state((int) $this->session->id, (int) $this->learner->id)->outcome,
            engine::get_state((int) $this->session->id, (int) $second->id)->outcome,
        ];
        sort($outcomes);
        $this->assertSame([engine::CAUGHTUP, engine::ERROR], $outcomes);
        foreach ([$this->learner, $second] as $user) {
            $this->assertGreaterThan(0, (int) engine::get_state((int) $this->session->id, (int) $user->id)->lastchecked);
        }

        // The failed learner is retried by the next sweep.
        engine::process_batch(10);
        $this->assertSame(engine::CAUGHTUP, engine::get_state((int) $this->session->id, (int) $this->learner->id)->outcome);
        $this->assertSame(engine::CAUGHTUP, engine::get_state((int) $this->session->id, (int) $second->id)->outcome);
    }

    public function test_a_mapping_switched_off_during_a_run_is_not_applied(): void {
        global $CFG, $DB;
        $log = $this->absent_and_done((int) $this->learner->id);
        $map = $this->map();
        // The sweep loaded $map; a teacher switches automation off before the write.
        $DB->set_field('local_attendancecatchup_map', 'enabled', 0, ['id' => $map->id]);
        $this->assertSame(engine::PENDING, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertEquals($this->setup->absentid, $DB->get_field('attendance_log', 'statusid', ['id' => $log->id]));

        // An exclusion added while the run was waiting for the lock is honoured: the hook adds it at lock time.
        $DB->set_field('local_attendancecatchup_map', 'enabled', 1, ['id' => $map->id]);
        $factory = new class ('local_attendancecatchup_test') extends \core\lock\db_record_lock_factory {
            /** @var array|null the exclusion row to insert when the lock is handed out */
            public static $exclusion = null;

            /**
             * Insert the exclusion, then hand out the lock.
             *
             * @param string $resource
             * @param int $timeout
             * @param int $maxlifetime
             * @return \core\lock\lock|bool
             */
            public function get_lock($resource, $timeout, $maxlifetime = 86400) {
                global $DB;
                if (self::$exclusion !== null) {
                    $DB->insert_record('local_attendancecatchup_excl', (object) self::$exclusion);
                    self::$exclusion = null;
                }
                return parent::get_lock($resource, $timeout, $maxlifetime);
            }
        };
        $factory::$exclusion = ['courseid' => $this->course->id, 'sessionid' => $this->session->id,
            'userid' => $this->learner->id, 'reason' => '', 'actorid' => 0, 'timecreated' => time()];
        $CFG->lock_factory = get_class($factory);
        $this->assertSame(engine::EXCLUDED, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertEquals($this->setup->absentid, $DB->get_field('attendance_log', 'statusid', ['id' => $log->id]));
    }

    public function test_can_take_follows_take_php_for_group_sessions_in_any_group_mode(): void {
        $dg = $this->getDataGenerator();
        $group = $dg->create_group(['courseid' => $this->course->id]);
        $nonediting = $dg->create_and_enrol($this->course, 'teacher');
        $context = \context_module::instance($this->setup->cm->id);
        $this->assertTrue(has_capability('mod/attendance:takeattendances', $context, $nonediting));
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $context, $nonediting));

        // The activity is in "No groups" mode; the session is still a group session.
        $groupsession = $this->gen->create_session($this->setup, ['groupid' => $group->id]);
        $this->assertFalse(attendance_adapter::can_take($groupsession, (int) $nonediting->id));
        $dg->create_group_member(['groupid' => $group->id, 'userid' => $nonediting->id]);
        $this->assertTrue(attendance_adapter::can_take($groupsession, (int) $nonediting->id));
        $this->assertTrue(attendance_adapter::can_take($this->session, (int) $nonediting->id));
    }

    public function test_suspended_learner_is_eligible_as_on_the_take_page(): void {
        $dg = $this->getDataGenerator();
        $suspended = $dg->create_user();
        $dg->enrol_user($suspended->id, $this->course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->absent_and_done((int) $suspended->id);
        $map = $this->map();
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $suspended->id)->outcome);
    }

    public function test_grouping_limits_eligibility_to_its_groups(): void {
        global $DB;
        $dg = $this->getDataGenerator();
        $outside = $dg->create_and_enrol($this->course, 'student');
        $group = $dg->create_group(['courseid' => $this->course->id]);
        $grouping = $dg->create_grouping(['courseid' => $this->course->id]);
        $dg->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $group->id]);
        $dg->create_group_member(['groupid' => $group->id, 'userid' => $this->learner->id]);
        $DB->set_field('course_modules', 'groupingid', $grouping->id, ['id' => $this->setup->cm->id]);
        $this->refresh_course();
        $this->absent_and_done((int) $this->learner->id);
        $this->absent_and_done((int) $outside->id);
        $map = $this->map();

        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertSame(engine::INELIGIBLE, engine::process($map, (int) $outside->id)->outcome);
    }
}
