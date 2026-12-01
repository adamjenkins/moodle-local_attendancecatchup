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
 * Tests for course reset and deletion.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\local\lifecycle
 */
#[\PHPUnit\Framework\Attributes\CoversClass(lifecycle::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_attendancecatchup\observer::class)]
final class lifecycle_test extends \advanced_testcase {
    /** @var \local_attendancecatchup_generator */
    protected $gen;

    /**
     * Create the course and Attendance fixtures every test starts from.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enablecompletion', 1);
        set_config('coursebinenable', 0, 'tool_recyclebin');
        set_config('categorybinenable', 0, 'tool_recyclebin');
        $this->setAdminUser();
        $this->gen = $this->getDataGenerator()->get_plugin_generator('local_attendancecatchup');
    }

    /**
     * A course with one caught-up learner, one excluded learner and their audit rows.
     *
     * @return \stdClass course, setup, session, map, learner
     */
    protected function populated_course(): \stdClass {
        $dg = $this->getDataGenerator();
        $course = $dg->create_course(['enablecompletion' => 1, 'summary' => '']);
        $setup = $this->gen->create_attendance_setup(['course' => $course]);
        $page = $dg->create_module('page', ['course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
        $session = $this->gen->create_session($setup);
        $learner = $dg->create_and_enrol($course, 'student');
        $other = $dg->create_and_enrol($course, 'student');
        $this->gen->mark($session, (int) $learner->id, $setup->absentid);
        $this->gen->mark($session, (int) $other->id, $setup->absentid);
        $this->gen->set_completion((int) $page->cmid, (int) $learner->id, COMPLETION_COMPLETE);
        $map = $this->gen->create_mapping($setup, $session, [(int) $page->cmid]);
        $this->assertSame(engine::CAUGHTUP, engine::process($map, (int) $learner->id)->outcome);
        engine::exclude($map, (int) $other->id, 'Medical', (int) get_admin()->id);
        return (object) ['course' => $course, 'setup' => $setup, 'session' => $session, 'map' => $map, 'learner' => $learner];
    }

    /**
     * Learner rows of a course, per table.
     *
     * @param int $courseid
     * @return int[] table => count
     */
    protected function user_rows(int $courseid): array {
        global $DB;
        $counts = [];
        foreach (lifecycle::USER_TABLES as $table) {
            $counts[$table] = $DB->count_records($table, ['courseid' => $courseid]);
        }
        return $counts;
    }

    public function test_reset_with_attendance_reset_clears_learner_data_keeps_valid_mapping(): void {
        global $DB;
        $a = $this->populated_course();
        $b = $this->populated_course();

        lifecycle::course_reset((int) $a->course->id, true);

        $this->assertSame(array_fill_keys(lifecycle::USER_TABLES, 0), $this->user_rows((int) $a->course->id));
        $this->assertTrue($DB->record_exists('local_attendancecatchup_map', ['id' => $a->map->id]));
        $this->assertTrue($DB->record_exists('local_attendancecatchup_req', ['mapid' => $a->map->id]));
        // Another course is untouched.
        $this->assertNotContains(0, $this->user_rows((int) $b->course->id));
    }

    public function test_reset_without_attendance_reset_keeps_learner_data(): void {
        $a = $this->populated_course();
        $before = $this->user_rows((int) $a->course->id);

        lifecycle::course_reset((int) $a->course->id, false);

        $this->assertSame($before, $this->user_rows((int) $a->course->id));
        $this->assertNotContains(0, $before);
    }

    public function test_reset_removes_mappings_of_deleted_sessions(): void {
        global $DB;
        $a = $this->populated_course();
        $DB->delete_records('attendance_sessions', ['id' => $a->session->id]);

        lifecycle::course_reset((int) $a->course->id, false);

        $this->assertFalse($DB->record_exists('local_attendancecatchup_map', ['id' => $a->map->id]));
        $this->assertFalse($DB->record_exists('local_attendancecatchup_req', ['mapid' => $a->map->id]));
    }

    /**
     * Data provider: Attendance reset options and whether learner data and the mapping survive.
     *
     * @return array
     */
    public static function core_reset_provider(): array {
        return [
            'attendance logs deleted' => [['reset_attendance_log' => 1], false, true],
            'attendance sessions deleted' => [['reset_attendance_log' => 1, 'reset_attendance_sessions' => 1], false, false],
            'attendance not reset' => [[], true, true],
        ];
    }

    /**
     * Core's course reset reaches the plugin through the course_reset_ended observer.
     *
     * @param array $options reset options
     * @param bool $userdatakept
     * @param bool $mappingkept
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('core_reset_provider')]
    public function test_core_course_reset(array $options, bool $userdatakept, bool $mappingkept): void {
        global $DB;
        $a = $this->populated_course();

        reset_course_userdata((object) (['id' => $a->course->id] + $options));

        $rows = $this->user_rows((int) $a->course->id);
        if ($userdatakept) {
            $this->assertNotContains(0, $rows);
        } else {
            $this->assertSame(array_fill_keys(lifecycle::USER_TABLES, 0), $rows);
        }
        $this->assertSame($mappingkept, $DB->record_exists('local_attendancecatchup_map', ['id' => $a->map->id]));
    }

    public function test_delete_course_removes_everything(): void {
        global $DB;
        $a = $this->populated_course();
        $b = $this->populated_course();

        lifecycle::delete_course((int) $a->course->id);

        $this->assertSame(array_fill_keys(lifecycle::USER_TABLES, 0), $this->user_rows((int) $a->course->id));
        $this->assertSame(0, $DB->count_records('local_attendancecatchup_map', ['courseid' => $a->course->id]));
        $this->assertFalse($DB->record_exists('local_attendancecatchup_req', ['mapid' => $a->map->id]));
        $this->assertSame(1, $DB->count_records('local_attendancecatchup_map', ['courseid' => $b->course->id]));
        $this->assertNotContains(0, $this->user_rows((int) $b->course->id));
    }

    public function test_course_deleted_observer(): void {
        global $DB;
        $a = $this->populated_course();
        $b = $this->populated_course();

        // Synchronous deletion: 5.3 can defer it to an ad-hoc task ($asyncpreferred, ignored by 5.2).
        delete_course($a->course, false, false);

        $this->assertSame(array_fill_keys(lifecycle::USER_TABLES, 0), $this->user_rows((int) $a->course->id));
        $this->assertSame(0, $DB->count_records('local_attendancecatchup_map', ['courseid' => $a->course->id]));
        $this->assertFalse($DB->record_exists('local_attendancecatchup_req', ['mapid' => $a->map->id]));
        $this->assertSame(1, $DB->count_records('local_attendancecatchup_map', ['courseid' => $b->course->id]));
    }
}
