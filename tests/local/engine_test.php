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
 * Tests for the catch-up engine: the brief's update table (3c), rules, eligibility, timing, overrides and failures.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\local\engine
 */
#[\PHPUnit\Framework\Attributes\CoversClass(engine::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(attendance_adapter::class)]
final class engine_test extends \advanced_testcase {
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
    protected $pagea;
    /** @var \stdClass second page with automatic (view) completion */
    protected $pageb;

    /**
     * Create the course and Attendance fixtures every test starts from.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enablecompletion', 1);
        set_config('coursebinenable', 0, 'tool_recyclebin');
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
     * Mark a learner as the teacher would (takenby = the teacher), then act as cron's user again.
     *
     * @param int $statusid
     * @param \stdClass|null $session
     * @param int|null $userid
     * @param string $remarks
     * @return \stdClass attendance_log row
     */
    protected function mark(int $statusid, ?\stdClass $session = null, ?int $userid = null, string $remarks = ''): \stdClass {
        $this->setUser($this->teacher);
        $log = $this->gen->mark($session ?? $this->session, $userid ?? (int) $this->learner->id, $statusid, $remarks);
        $this->setAdminUser();
        return $log;
    }

    /**
     * Complete an activity for the learner.
     *
     * @param int $cmid
     * @param int $state
     * @param int|null $time
     * @param int|null $userid
     */
    protected function complete(int $cmid, int $state = COMPLETION_COMPLETE, ?int $time = null, ?int $userid = null): void {
        $this->gen->set_completion($cmid, $userid ?? (int) $this->learner->id, $state, $time);
    }

    /**
     * The learner's current attendance_log row.
     *
     * @param \stdClass|null $session
     * @param int|null $userid
     * @return \stdClass|false
     */
    protected function logrow(?\stdClass $session = null, ?int $userid = null) {
        global $DB;
        return $DB->get_record('attendance_log', [
            'sessionid' => ($session ?? $this->session)->id,
            'studentid' => $userid ?? $this->learner->id,
        ]);
    }

    /**
     * Audit rows of one action for the learner.
     *
     * @param string $action
     * @param int|null $userid
     * @return \stdClass[]
     */
    protected function audits(string $action, ?int $userid = null): array {
        global $DB;
        return array_values($DB->get_records('local_attendancecatchup_log', [
            'sessionid' => $this->session->id,
            'userid' => $userid ?? $this->learner->id,
            'action' => $action,
        ], 'id ASC'));
    }

    /**
     * A confirmed mapping requiring both pages.
     *
     * @param array $opts create_mapping() options
     * @param int[]|null $cmids
     * @return \stdClass
     */
    protected function map(array $opts = [], ?array $cmids = null): \stdClass {
        $cmids = $cmids ?? [(int) $this->pagea->cmid, (int) $this->pageb->cmid];
        return $this->gen->create_mapping($this->setup, $this->session, $cmids, $opts);
    }

    /**
     * Install a lock factory whose get_lock() first calls a hook; the hook returning false refuses the lock.
     *
     * The real factories cannot refuse a lock held by the same PHP process quickly (PostgreSQL and MySQL locks
     * are re-entrant per connection, db_record waits the full LOCK_TIMEOUT), so a held lock is simulated.
     *
     * @param callable $hook function(string $type, string $resource, int $timeout): bool|null
     */
    protected function install_lock_hook(callable $hook): void {
        global $CFG;
        $factory = new class ('local_attendancecatchup_test') extends \core\lock\db_record_lock_factory {
            /** @var callable|null called before a lock is handed out */
            public static $hook = null;

            /**
             * Get a lock, unless the hook refuses it.
             *
             * @param string $resource
             * @param int $timeout
             * @param int $maxlifetime
             * @return \core\lock\lock|bool
             */
            public function get_lock($resource, $timeout, $maxlifetime = 86400) {
                if (self::$hook !== null && (self::$hook)($this->type, $resource, $timeout) === false) {
                    return false;
                }
                return parent::get_lock($resource, $timeout, $maxlifetime);
            }
        };
        $factory::$hook = $hook;
        $CFG->lock_factory = get_class($factory);
    }

    // Brief 3c: the update table.

    public function test_absent_and_all_complete_becomes_caught_up(): void {
        global $DB;
        $before = $this->mark($this->setup->absentid, null, null, 'Phoned in sick');
        $this->complete((int) $this->pagea->cmid, COMPLETION_COMPLETE, time() - 3 * HOURSECS);
        $this->complete((int) $this->pageb->cmid, COMPLETION_COMPLETE, time() - 2 * HOURSECS);
        $map = $this->map();

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $this->assertTrue($result->changed);
        $after = $this->logrow();
        $this->assertEquals($this->setup->caughtupid, $after->statusid);
        $this->assertSame('Phoned in sick', $after->remarks);
        $this->assertEquals(get_admin()->id, $after->takenby);
        $this->assertEquals($before->id, $after->id, 'The existing row is updated, never a new one created.');
        $this->assertSame(1, $DB->count_records('attendance_log', ['sessionid' => $this->session->id]));
        $this->assertEquals(get_admin()->id, $DB->get_field('attendance_sessions', 'lasttakenby', ['id' => $this->session->id]));

        $audits = $this->audits('caughtup');
        $this->assertCount(1, $audits);
        $audit = $audits[0];
        $this->assertEquals($this->setup->absentid, $audit->prevstatusid);
        $this->assertEquals($this->setup->caughtupid, $audit->newstatusid);
        $this->assertSame(engine::INITIATOR_AUTO, $audit->initiator);
        $this->assertEquals(0, $audit->actorid, 'An automatic change has no person as actor.');
        $this->assertEquals($map->version, $audit->mapversion);
        $this->assertEquals($map->id, $audit->mapid);
        $this->assertEquals($this->course->id, $audit->courseid);

        $evidence = json_decode($audit->evidence);
        $this->assertCount(2, $evidence->requirements);
        $this->assertEqualsCanonicalizing(
            [(int) $this->pagea->cmid, (int) $this->pageb->cmid],
            array_map(fn($r) => (int) $r->cmid, $evidence->requirements)
        );
        foreach ($evidence->requirements as $item) {
            $this->assertSame(COMPLETION_COMPLETE, (int) $item->state);
            $this->assertGreaterThan(0, (int) $item->timemodified);
            $this->assertTrue((bool) $item->met);
            $this->assertSame(requirements::RULE_COMPLETE, $item->rule);
        }
        $this->assertEquals(
            $DB->get_field(
                'course_modules_completion',
                'timemodified',
                ['coursemoduleid' => $this->pageb->cmid, 'userid' => $this->learner->id]
            ),
            $evidence->satisfiedtime
        );

        $state = engine::get_state((int) $this->session->id, (int) $this->learner->id);
        $this->assertSame(engine::CAUGHTUP, $state->outcome);
        $this->assertEquals($audit->id, $state->appliedlogid);
        $this->assertNull($state->flag);
    }

    /**
     * Data provider: which one of two requirements is incomplete.
     *
     * @return array
     */
    public static function incomplete_provider(): array {
        return [
            'A complete, B incomplete' => ['pagea'],
            'A incomplete, B complete' => ['pageb'],
        ];
    }

    /**
     * Absent with one requirement outstanding stays Absent.
     *
     * @param string $done the page that is completed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('incomplete_provider')]
    public function test_absent_with_one_incomplete_stays_absent(string $done): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->{$done}->cmid);
        $map = $this->map();

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::INCOMPLETE, $result->outcome);
        $this->assertFalse($result->changed);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertCount(0, $this->audits('caughtup'));
        $this->assertSame(engine::INCOMPLETE, engine::get_state((int) $this->session->id, (int) $this->learner->id)->outcome);
    }

    /**
     * Data provider: statuses that are never changed.
     *
     * @return array
     */
    public static function notabsent_provider(): array {
        return [
            'Present' => ['presentid'],
            'Late' => ['lateid'],
            'Excused' => ['excusedid'],
            'Caught up already' => ['caughtupid'],
        ];
    }

    /**
     * Present, Late, Excused and Caught up are left alone, even with every requirement complete.
     *
     * @param string $property the setup property holding the status id
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notabsent_provider')]
    public function test_other_statuses_are_not_changed(string $property): void {
        $statusid = (int) $this->setup->{$property};
        $this->assertNotEmpty($statusid);
        $this->mark($statusid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::NOTABSENT, $result->outcome);
        $this->assertFalse($result->changed);
        $this->assertEquals($statusid, $this->logrow()->statusid);
        $this->assertCount(0, $this->audits('caughtup'));
    }

    public function test_unmarked_learner_gets_no_record(): void {
        global $DB;
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::UNMARKED, $result->outcome);
        $this->assertFalse($DB->record_exists('attendance_log', ['sessionid' => $this->session->id]));
        $this->assertCount(0, $this->audits('caughtup'));
    }

    // Per-activity rules: complete, completeorfail, pass.

    /**
     * Data provider: rule, observed state, expected outcome.
     *
     * @return array
     */
    public static function rule_provider(): array {
        return [
            'complete: complete' => ['complete', COMPLETION_COMPLETE, engine::CAUGHTUP],
            'complete: pass' => ['complete', COMPLETION_COMPLETE_PASS, engine::CAUGHTUP],
            'complete: fail' => ['complete', COMPLETION_COMPLETE_FAIL, engine::INCOMPLETE],
            'complete: fail hidden' => ['complete', COMPLETION_COMPLETE_FAIL_HIDDEN, engine::INCOMPLETE],
            'completeorfail: fail' => ['completeorfail', COMPLETION_COMPLETE_FAIL, engine::CAUGHTUP],
            'completeorfail: fail hidden' => ['completeorfail', COMPLETION_COMPLETE_FAIL_HIDDEN, engine::CAUGHTUP],
            'completeorfail: pass' => ['completeorfail', COMPLETION_COMPLETE_PASS, engine::CAUGHTUP],
            'pass: pass' => ['pass', COMPLETION_COMPLETE_PASS, engine::CAUGHTUP],
            'pass: complete' => ['pass', COMPLETION_COMPLETE, engine::INCOMPLETE],
            'pass: fail' => ['pass', COMPLETION_COMPLETE_FAIL, engine::INCOMPLETE],
            'pass: fail hidden' => ['pass', COMPLETION_COMPLETE_FAIL_HIDDEN, engine::INCOMPLETE],
        ];
    }

    /**
     * Pass, fail and complete-or-fail against an assignment whose completion requires a passing grade.
     *
     * @param string $rule
     * @param int $state
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rule_provider')]
    public function test_rules_on_graded_activity(string $rule, int $state, string $expected): void {
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionusegrade' => 1,
            'completionpassgrade' => 1,
            'gradepass' => 50,
            'grade' => 100,
        ]);
        $this->mark($this->setup->absentid);
        $this->complete((int) $assign->cmid, $state);
        $map = $this->map(['rules' => [(int) $assign->cmid => $rule]], [(int) $assign->cmid]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame($expected, $result->outcome);
        $expectedstatus = $expected === engine::CAUGHTUP ? $this->setup->caughtupid : $this->setup->absentid;
        $this->assertEquals($expectedstatus, $this->logrow()->statusid);
    }

    // Manual completion.

    public function test_manual_completion_without_opt_in_is_invalid(): void {
        $manual = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->mark($this->setup->absentid);
        $this->complete((int) $manual->cmid);
        $map = $this->map([], [(int) $manual->cmid]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::INVALID, $result->outcome);
        $this->assertSame([['manualnotallowed', format_string($manual->name)]], $result->reason);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $state = engine::get_state((int) $this->session->id, (int) $this->learner->id);
        $this->assertSame(engine::INVALID, $state->outcome);
        $this->assertSame('manualnotallowed', json_decode($state->reason)[0][0]);
    }

    public function test_manual_completion_with_opt_in_counts(): void {
        $manual = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $this->mark($this->setup->absentid);
        $this->complete((int) $manual->cmid);
        $map = $this->map(['allowmanual' => [(int) $manual->cmid => 1]], [(int) $manual->cmid]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
    }

    // Eligibility.

    public function test_group_session_learner_outside_group_is_ineligible(): void {
        $dg = $this->getDataGenerator();
        $group = $dg->create_group(['courseid' => $this->course->id]);
        $member = $dg->create_and_enrol($this->course, 'student');
        $dg->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        $this->session = $this->gen->create_session($this->setup, ['groupid' => $group->id]);
        foreach ([$this->learner, $member] as $user) {
            $this->mark($this->setup->absentid, null, (int) $user->id);
            $this->complete((int) $this->pagea->cmid, COMPLETION_COMPLETE, null, (int) $user->id);
            $this->complete((int) $this->pageb->cmid, COMPLETION_COMPLETE, null, (int) $user->id);
        }
        $map = $this->map();

        $this->assertSame(engine::INELIGIBLE, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);

        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $member->id)->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow(null, (int) $member->id)->statusid);
    }

    public function test_user_who_cannot_be_listed_is_ineligible(): void {
        $this->mark($this->setup->absentid, null, (int) $this->teacher->id);
        $this->complete((int) $this->pagea->cmid, COMPLETION_COMPLETE, null, (int) $this->teacher->id);
        $this->complete((int) $this->pageb->cmid, COMPLETION_COMPLETE, null, (int) $this->teacher->id);
        $map = $this->map();

        $result = engine::process($map, (int) $this->teacher->id);

        $this->assertSame(engine::INELIGIBLE, $result->outcome);
        $this->assertEquals($this->setup->absentid, $this->logrow(null, (int) $this->teacher->id)->statusid);
    }

    /**
     * Data provider: sessions that have not ended.
     *
     * @return array
     */
    public static function notended_provider(): array {
        return [
            'in progress' => [-600],
            'future' => [DAYSECS],
        ];
    }

    /**
     * A session that has not ended is never changed.
     *
     * @param int $offset sessdate relative to now
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notended_provider')]
    public function test_session_not_ended(int $offset): void {
        $this->session = $this->gen->create_session($this->setup, ['sessdate' => time() + $offset, 'duration' => HOURSECS]);
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::NOTENDED, $result->outcome);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
    }

    // Deadline.

    public function test_completion_after_deadline_is_past_deadline(): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid, COMPLETION_COMPLETE, time() - 2 * DAYSECS);
        $this->complete((int) $this->pageb->cmid, COMPLETION_COMPLETE, time() - HOURSECS);
        $map = $this->map(['deadline' => time() - DAYSECS]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::PASTDEADLINE, $result->outcome);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertCount(0, $this->audits('caughtup'));
    }

    public function test_completion_before_deadline_processed_late_is_caught_up(): void {
        // The deadline passed a day ago, the work was done before it; cron only gets to it now.
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid, COMPLETION_COMPLETE, time() - 40 * HOURSECS);
        $this->complete((int) $this->pageb->cmid, COMPLETION_COMPLETE, time() - 30 * HOURSECS);
        $map = $this->map(['deadline' => time() - DAYSECS]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
    }

    public function test_completion_before_future_deadline_is_caught_up(): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map(['deadline' => time() + DAYSECS]);

        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
    }

    public function test_unknown_completion_time_with_deadline_needs_timing_review(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $DB->set_field(
            'course_modules_completion',
            'timemodified',
            0,
            ['coursemoduleid' => $this->pageb->cmid, 'userid' => $this->learner->id]
        );
        $map = $this->map(['deadline' => time() + DAYSECS]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::TIMINGREVIEW, $result->outcome);
        $this->assertSame(engine::FLAG_TIMINGREVIEW, $result->flag);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertSame(
            engine::FLAG_TIMINGREVIEW,
            engine::get_state((int) $this->session->id, (int) $this->learner->id)->flag
        );
    }

    public function test_unknown_completion_time_without_deadline_is_caught_up(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $DB->set_field(
            'course_modules_completion',
            'timemodified',
            0,
            ['coursemoduleid' => $this->pageb->cmid, 'userid' => $this->learner->id]
        );
        $map = $this->map();

        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
    }

    // Late absence, duplicates, retries.

    public function test_absence_marked_after_the_work_is_caught_up_by_session_check(): void {
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        $this->assertSame(engine::UNMARKED, engine::process($map, (int) $this->learner->id)->outcome);

        $this->mark($this->setup->absentid);
        $results = engine::process_session($map);

        $this->assertArrayHasKey((int) $this->learner->id, $results);
        $this->assertSame(engine::CAUGHTUP, $results[(int) $this->learner->id]->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
    }

    public function test_duplicate_events_and_repeated_runs_change_once(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();

        $sink = $this->redirectEvents();
        $first = engine::process($map, (int) $this->learner->id);
        $timetaken = $this->logrow()->timetaken;
        $second = engine::process($map, (int) $this->learner->id);
        engine::process_completion((int) $this->pagea->cmid, (int) $this->learner->id);
        engine::process_completion((int) $this->pageb->cmid, (int) $this->learner->id);
        engine::process_session($map);
        engine::process_batch(100);
        $events = array_filter($sink->get_events(), fn($e) => $e instanceof \mod_attendance\event\attendance_taken);
        $sink->close();

        $this->assertSame(engine::CAUGHTUP, $first->outcome);
        $this->assertTrue($first->changed);
        $this->assertSame(engine::CAUGHTUP, $second->outcome);
        $this->assertFalse($second->changed);
        $this->assertCount(1, $events, 'Exactly one save through Attendance.');
        $this->assertCount(1, $this->audits('caughtup'));
        $this->assertSame(1, $DB->count_records('attendance_log', ['sessionid' => $this->session->id]));
        $this->assertEquals($timetaken, $this->logrow()->timetaken);
    }

    public function test_retry_after_success_writes_nothing(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        engine::process($map, (int) $this->learner->id);
        $state = engine::get_state((int) $this->session->id, (int) $this->learner->id);
        $logcount = $DB->count_records('local_attendancecatchup_log');

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $this->assertFalse($result->changed);
        $this->assertSame($logcount, $DB->count_records('local_attendancecatchup_log'));
        $this->assertEquals(
            $state->appliedlogid,
            engine::get_state((int) $this->session->id, (int) $this->learner->id)->appliedlogid
        );
    }

    // Concurrency.

    public function test_busy_session_lock_is_a_transient_outcome(): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        $asked = [];
        $this->install_lock_hook(function (string $type, string $resource, int $timeout) use (&$asked) {
            $asked[] = [$type, $resource, $timeout];
            return false;
        });

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::LOCKED, $result->outcome);
        $this->assertFalse($result->changed);
        $this->assertSame(
            [[attendance_adapter::LOCK_TYPE, 'session_' . $this->session->id, attendance_adapter::LOCK_TIMEOUT]],
            $asked
        );
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertCount(0, $this->audits('caughtup'));
        $this->assertSame(engine::LOCKED, engine::get_state((int) $this->session->id, (int) $this->learner->id)->outcome);

        // The next run, with the lock free, makes the change.
        $this->install_lock_hook(fn() => null);
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
    }

    public function test_status_changed_while_waiting_for_the_lock_wins(): void {
        global $DB;
        $log = $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        $presentid = (int) $this->setup->presentid;
        // A teacher (or an import) saves Present just before this plugin gets the lock.
        $this->install_lock_hook(function () use ($log, $presentid) {
            global $DB;
            $DB->set_field('attendance_log', 'statusid', $presentid, ['id' => $log->id]);
            return null;
        });

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::NOTABSENT, $result->outcome);
        $this->assertFalse($result->changed);
        $this->assertEquals($presentid, $this->logrow()->statusid);
        $this->assertCount(0, $this->audits('caughtup'));
        $this->assertSame(0, $DB->count_records('local_attendancecatchup_log'));
    }

    // Overrides.

    public function test_excluded_learner_is_left_alone_until_included(): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();

        engine::exclude($map, (int) $this->learner->id, 'Agreed with the learner', (int) $this->teacher->id);
        $this->assertTrue(engine::is_excluded((int) $this->session->id, (int) $this->learner->id));
        $excluded = $this->audits('excluded');
        $this->assertCount(1, $excluded);
        $this->assertSame('Agreed with the learner', $excluded[0]->reason);
        $this->assertEquals($this->teacher->id, $excluded[0]->actorid);
        $this->assertSame(engine::INITIATOR_MANUAL, $excluded[0]->initiator);

        $this->assertSame(engine::EXCLUDED, engine::process($map, (int) $this->learner->id)->outcome);
        engine::process_batch(100);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);

        engine::resume($map, (int) $this->learner->id, (int) $this->teacher->id, 'Reviewed');
        $this->assertFalse(engine::is_excluded((int) $this->session->id, (int) $this->learner->id));
        $this->assertCount(1, $this->audits('included'));
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
    }

    public function test_teacher_change_after_catch_up_is_never_reverted(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
        $logid = $this->logrow()->id;

        // The teacher changes Caught up to Present.
        $DB->set_field('attendance_log', 'statusid', $this->setup->presentid, ['id' => $logid]);
        $result = engine::process($map, (int) $this->learner->id);
        $this->assertSame(engine::SUPERSEDED, $result->outcome);
        $superseded = $this->audits('superseded');
        $this->assertCount(1, $superseded);
        $this->assertEquals($this->setup->caughtupid, $superseded[0]->prevstatusid);
        $this->assertEquals($this->setup->presentid, $superseded[0]->newstatusid);
        $this->assertNull(engine::get_state((int) $this->session->id, (int) $this->learner->id)->flag);

        // Again: no second audit row, still Present.
        $this->assertSame(engine::SUPERSEDED, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertCount(1, $this->audits('superseded'));
        $this->assertEquals($this->setup->presentid, $this->logrow()->statusid);

        // The teacher sets Absent again: still the teacher's decision, evidence or not.
        $DB->set_field('attendance_log', 'statusid', $this->setup->absentid, ['id' => $logid]);
        $this->assertSame(engine::SUPERSEDED, engine::process($map, (int) $this->learner->id)->outcome);
        engine::process_session($map);
        engine::process_batch(100);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertCount(1, $this->audits('caughtup'));
        $this->assertCount(1, $this->audits('superseded'));

        // Staff resume automation: the learner is judged again on the current (Absent) status.
        engine::resume($map, (int) $this->learner->id, (int) $this->teacher->id, 'Teacher asked');
        $resumed = $this->audits('resumed');
        $this->assertCount(1, $resumed);
        $this->assertEquals($this->teacher->id, $resumed[0]->actorid);
        $state = engine::get_state((int) $this->session->id, (int) $this->learner->id);
        $this->assertSame(engine::PENDING, $state->outcome);
        $this->assertEquals(0, $state->appliedlogid);

        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
        $this->assertCount(2, $this->audits('caughtup'));
    }

    public function test_evidence_reset_after_change_is_flagged_not_downgraded(): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        engine::process($map, (int) $this->learner->id);

        $this->complete((int) $this->pageb->cmid, COMPLETION_INCOMPLETE);
        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $this->assertSame(engine::FLAG_EVIDENCERESET, $result->flag);
        $this->assertFalse($result->changed);
        $this->assertEquals($this->setup->caughtupid, $this->logrow()->statusid);
        $state = engine::get_state((int) $this->session->id, (int) $this->learner->id);
        $this->assertSame(engine::CAUGHTUP, $state->outcome);
        $this->assertSame(engine::FLAG_EVIDENCERESET, $state->flag);
        $resets = $this->audits('evidencereset');
        $this->assertCount(1, $resets);
        $this->assertEquals($this->setup->caughtupid, $resets[0]->prevstatusid);
        $this->assertEquals($this->setup->caughtupid, $resets[0]->newstatusid);

        // Checked again: one flag row only.
        engine::process($map, (int) $this->learner->id);
        $this->assertCount(1, $this->audits('evidencereset'));
    }

    // Invalid and deleted references: fail closed.

    public function test_deleted_activity_fails_closed(): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        \core_courseformat\formatactions::cm($this->course->id)->delete((int) $this->pageb->cmid);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::INVALID, $result->outcome);
        $this->assertSame([['cmmissing', (string) $this->pageb->cmid]], $result->reason);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
    }

    /**
     * Data provider: which status is deleted, and the problem it causes.
     *
     * @return array
     */
    public static function deleted_status_provider(): array {
        return [
            'Caught up deleted' => ['caughtupid', 'notargetstatus'],
            'Absent deleted' => ['absentid', 'nosourcestatus'],
        ];
    }

    /**
     * A deleted status makes the mapping invalid.
     *
     * @param string $property setup property of the deleted status
     * @param string $problem expected problem identifier
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deleted_status_provider')]
    public function test_deleted_status_fails_closed(string $property, string $problem): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        $DB->set_field('attendance_statuses', 'deleted', 1, ['id' => $this->setup->{$property}]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::INVALID, $result->outcome);
        $this->assertContains([$problem, null], $result->reason);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
    }

    public function test_deleted_session_fails_closed(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map();
        $DB->delete_records('attendance_sessions', ['id' => $this->session->id]);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::INVALID, $result->outcome);
        $this->assertSame([['nosession', null]], $result->reason);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
    }

    public function test_empty_requirement_list_never_awards_caught_up(): void {
        $this->mark($this->setup->absentid);
        $map = $this->map([], []);

        $result = engine::process($map, (int) $this->learner->id);

        $this->assertSame(engine::INVALID, $result->outcome);
        $this->assertSame([['norequirements', null]], $result->reason);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertCount(0, $this->audits('caughtup'));
    }

    // Dry run and manual runs.

    public function test_dry_run_writes_nothing(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map(['confirmed' => 0]);
        $sink = $this->redirectEvents();

        $result = engine::process($map, (int) $this->learner->id, true, engine::INITIATOR_MANUAL, (int) $this->teacher->id);
        $session = engine::process_session($map, true, engine::INITIATOR_MANUAL, (int) $this->teacher->id);
        $events = array_filter($sink->get_events(), fn($e) => $e instanceof \mod_attendance\event\attendance_taken);
        $sink->close();

        $this->assertSame(engine::WOULDCHANGE, $result->outcome);
        $this->assertFalse($result->changed);
        $this->assertSame(engine::WOULDCHANGE, $session[(int) $this->learner->id]->outcome);
        $this->assertCount(0, $events);
        $this->assertEquals($this->setup->absentid, $this->logrow()->statusid);
        $this->assertSame(0, $DB->count_records('local_attendancecatchup_state'));
        $this->assertSame(0, $DB->count_records('local_attendancecatchup_log'));
    }

    public function test_manual_run_records_the_staff_member(): void {
        global $DB;
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map(['confirmed' => 0]);
        $this->setUser($this->teacher);

        $result = engine::process($map, (int) $this->learner->id, false, engine::INITIATOR_MANUAL, (int) $this->teacher->id);

        $this->assertSame(engine::CAUGHTUP, $result->outcome);
        $log = $this->logrow();
        $this->assertEquals($this->setup->caughtupid, $log->statusid);
        $this->assertEquals($this->teacher->id, $log->takenby);
        $this->assertEquals($this->teacher->id, $DB->get_field('attendance_sessions', 'lasttakenby', ['id' => $this->session->id]));
        $audit = $this->audits('caughtup')[0];
        $this->assertSame(engine::INITIATOR_MANUAL, $audit->initiator);
        $this->assertEquals($this->teacher->id, $audit->actorid);
    }

    // Notifications (per-mapping opt-in).

    /**
     * Data provider: notify setting and expected message count.
     *
     * @return array
     */
    public static function notify_provider(): array {
        return [
            'off (default)' => [0, 0],
            'on' => [1, 1],
        ];
    }

    /**
     * The learner is told only when the mapping asks for it.
     *
     * @param int $notify
     * @param int $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notify_provider')]
    public function test_notification_only_when_enabled(int $notify, int $expected): void {
        $this->mark($this->setup->absentid);
        $this->complete((int) $this->pagea->cmid);
        $this->complete((int) $this->pageb->cmid);
        $map = $this->map(['notify' => $notify]);
        $sink = $this->redirectMessages();

        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $this->learner->id)->outcome);

        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount($expected, $messages);
        foreach ($messages as $message) {
            $this->assertEquals($this->learner->id, $message->useridto);
            $this->assertSame('local_attendancecatchup', $message->component);
            $this->assertSame('caughtup', $message->eventtype);
        }
    }
}
