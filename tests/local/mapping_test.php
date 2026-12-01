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
 * Tests for catch-up mappings: saving, versions, confirmation and validation.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\local\mapping
 */
#[\PHPUnit\Framework\Attributes\CoversClass(mapping::class)]
final class mapping_test extends \advanced_testcase {
    /** @var \local_attendancecatchup_generator */
    protected $gen;
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass */
    protected $setup;
    /** @var \stdClass ended session */
    protected $session;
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
        set_config('enablecompletion', 1);
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->setAdminUser();
        $dg = $this->getDataGenerator();
        $this->gen = $dg->get_plugin_generator('local_attendancecatchup');
        $this->course = $dg->create_course(['enablecompletion' => 1, 'summary' => '']);
        $this->setup = $this->gen->create_attendance_setup(['course' => $this->course]);
        $auto = ['course' => $this->course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1];
        $this->pagea = $dg->create_module('page', $auto);
        $this->pageb = $dg->create_module('page', $auto);
        $this->session = $this->gen->create_session($this->setup);
    }

    /**
     * Mapping data as the edit form would pass it.
     *
     * @param array $overrides
     * @return \stdClass
     */
    protected function data(array $overrides = []): \stdClass {
        return (object) array_merge([
            'sourcestatusid' => $this->setup->absentid,
            'targetstatusid' => $this->setup->caughtupid,
            'enabled' => 1,
            'deadline' => 0,
            'notify' => 0,
        ], $overrides);
    }

    /**
     * Requirements in save() format.
     *
     * @param array $rules cmid => rule
     * @return array
     */
    protected function reqs(array $rules): array {
        $reqs = [];
        foreach ($rules as $cmid => $rule) {
            $reqs[$cmid] = ['rule' => $rule, 'allowmanual' => 0];
        }
        return $reqs;
    }

    public function test_save_creates_mapping_and_requirements(): void {
        $adminid = (int) get_admin()->id;
        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(),
            $this->reqs([(int) $this->pagea->cmid => 'complete', (int) $this->pageb->cmid => 'completeorfail']),
            $adminid
        );

        $this->assertEquals($this->course->id, $map->courseid);
        $this->assertEquals($this->setup->attendance->id, $map->attendanceid);
        $this->assertEquals($this->session->id, $map->sessionid);
        $this->assertEquals($this->setup->absentid, $map->sourcestatusid);
        $this->assertEquals($this->setup->caughtupid, $map->targetstatusid);
        $this->assertEquals(1, $map->enabled);
        $this->assertEquals(1, $map->version);
        $this->assertEquals(0, $map->relink);
        $this->assertEquals($adminid, $map->usermodified);
        $this->assertEquals($map->id, mapping::get_by_session((int) $this->session->id)->id);
        $this->assertArrayHasKey((int) $this->session->id, mapping::get_course_mappings((int) $this->course->id));

        $reqs = mapping::get_requirements((int) $map->id);
        $this->assertEqualsCanonicalizing([(int) $this->pagea->cmid, (int) $this->pageb->cmid], array_keys($reqs));
        $this->assertSame('complete', $reqs[(int) $this->pagea->cmid]->rule);
        $this->assertSame('completeorfail', $reqs[(int) $this->pageb->cmid]->rule);
    }

    public function test_version_changes_only_on_real_changes(): void {
        $adminid = (int) get_admin()->id;
        $reqs = $this->reqs([(int) $this->pagea->cmid => 'complete']);
        $map = mapping::save($this->session, (int) $this->course->id, $this->data(), $reqs, $adminid);
        $this->assertEquals(1, $map->version);

        // Same data again, and a notify change: not a change to what counts.
        $map = mapping::save($this->session, (int) $this->course->id, $this->data(), $reqs, $adminid);
        $this->assertEquals(1, $map->version);
        $map = mapping::save($this->session, (int) $this->course->id, $this->data(['notify' => 1]), $reqs, $adminid);
        $this->assertEquals(1, $map->version);
        $this->assertEquals(1, $map->notify);

        // A rule change.
        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(),
            $this->reqs([(int) $this->pagea->cmid => 'completeorfail']),
            $adminid
        );
        $this->assertEquals(2, $map->version);

        // The manual opt-in.
        $manualreqs = [(int) $this->pagea->cmid => ['rule' => 'completeorfail', 'allowmanual' => 1]];
        $map = mapping::save($this->session, (int) $this->course->id, $this->data(), $manualreqs, $adminid);
        $this->assertEquals(3, $map->version);

        // A deadline.
        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(['deadline' => time() + DAYSECS]),
            $manualreqs,
            $adminid
        );
        $this->assertEquals(4, $map->version);

        // A status.
        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(['deadline' => $map->deadline, 'targetstatusid' => $this->setup->excusedid]),
            $manualreqs,
            $adminid
        );
        $this->assertEquals(5, $map->version);
    }

    public function test_requirements_are_replaced(): void {
        global $DB;
        $adminid = (int) get_admin()->id;
        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(),
            $this->reqs([(int) $this->pagea->cmid => 'complete']),
            $adminid
        );

        $map = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(),
            $this->reqs([(int) $this->pageb->cmid => 'complete']),
            $adminid
        );

        $reqs = mapping::get_requirements((int) $map->id);
        $this->assertSame([(int) $this->pageb->cmid], array_keys($reqs));
        $this->assertSame(1, $DB->count_records('local_attendancecatchup_req', ['mapid' => $map->id]));
        $this->assertSame(1, $DB->count_records('local_attendancecatchup_map'));
        $this->assertEquals(2, $map->version);
    }

    public function test_confirmation_no_silent_backfill(): void {
        $adminid = (int) get_admin()->id;
        $reqs = $this->reqs([(int) $this->pagea->cmid => 'complete']);

        // A session that has ended waits for a reviewed run.
        $past = mapping::save($this->session, (int) $this->course->id, $this->data(), $reqs, $adminid);
        $this->assertEquals(0, $past->confirmed);
        $this->assertFalse(mapping::is_automatic($past));

        mapping::confirm((int) $past->id);
        $past = mapping::get((int) $past->id);
        $this->assertEquals(1, $past->confirmed);
        $this->assertTrue(mapping::is_automatic($past));

        // Saving unchanged keeps the confirmation; changing what counts withdraws it.
        $past = mapping::save($this->session, (int) $this->course->id, $this->data(), $reqs, $adminid);
        $this->assertEquals(1, $past->confirmed);
        $past = mapping::save(
            $this->session,
            (int) $this->course->id,
            $this->data(),
            $this->reqs([(int) $this->pagea->cmid => 'completeorfail']),
            $adminid
        );
        $this->assertEquals(0, $past->confirmed);

        // A session still to come acts automatically.
        $future = $this->gen->create_session($this->setup, ['sessdate' => time() + DAYSECS]);
        $map = mapping::save($future, (int) $this->course->id, $this->data(), $reqs, $adminid);
        $this->assertEquals(1, $map->confirmed);
        $this->assertTrue(mapping::is_automatic($map));

        // Disabled is never automatic.
        $map = mapping::save($future, (int) $this->course->id, $this->data(['enabled' => 0]), $reqs, $adminid);
        $this->assertEquals(0, $map->enabled);
        $this->assertFalse(mapping::is_automatic($map));
    }

    public function test_switching_on_without_take_attendance_waits_for_a_reviewed_run(): void {
        global $DB;
        $dg = $this->getDataGenerator();
        $teacher = $dg->create_user();
        $dg->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/attendance:takeattendances', CAP_PROHIBIT, $roleid, $this->setup->context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $coursecontext = \context_course::instance($this->course->id);
        $this->assertTrue(has_capability('local/attendancecatchup:configure', $coursecontext, $teacher));
        $this->assertFalse(has_capability('mod/attendance:takeattendances', $this->setup->context, $teacher));

        $future = $this->gen->create_session($this->setup, ['sessdate' => time() + DAYSECS]);
        $reqs = $this->reqs([(int) $this->pagea->cmid => 'complete']);

        // Configure alone may set it up, but cron must not write attendance on that person's behalf.
        $map = mapping::save($future, (int) $this->course->id, $this->data(), $reqs, (int) $teacher->id);
        $this->assertEquals(1, $map->enabled);
        $this->assertEquals(0, $map->confirmed);
        $this->assertFalse(mapping::is_automatic($map));

        // Someone who may take attendance switching the same setup on again confirms it.
        mapping::save($future, (int) $this->course->id, $this->data(['enabled' => 0]), $reqs, (int) get_admin()->id);
        $map = mapping::save($future, (int) $this->course->id, $this->data(), $reqs, (int) get_admin()->id);
        $this->assertEquals(1, $map->confirmed);
    }

    public function test_delete_removes_requirements(): void {
        global $DB;
        $map = $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid]);
        mapping::delete((int) $map->id);
        $this->assertNull(mapping::get((int) $map->id));
        $this->assertSame(0, $DB->count_records('local_attendancecatchup_req', ['mapid' => $map->id]));
    }

    public function test_valid_mapping_has_no_problems(): void {
        $map = $this->gen->create_mapping($this->setup, $this->session, [(int) $this->pagea->cmid, (int) $this->pageb->cmid]);
        $this->assertSame([], mapping::get_problems($map, $this->session));
    }

    /**
     * Data provider: every problem identifier.
     *
     * @return array
     */
    public static function problem_provider(): array {
        return [
            'noattendance' => ['noattendance'],
            'nosession' => ['nosession'],
            'relink' => ['relink'],
            'nosourcestatus' => ['nosourcestatus'],
            'notargetstatus' => ['notargetstatus'],
            'targethidden' => ['targethidden'],
            'samestatus' => ['samestatus'],
            'norequirements' => ['norequirements'],
            'cmmissing' => ['cmmissing'],
            'coursecompletion' => ['coursecompletion'],
            'nocompletion' => ['nocompletion'],
            'manualnotallowed' => ['manualnotallowed'],
            'badrule' => ['badrule'],
            'passunsupported' => ['passunsupported'],
        ];
    }

    /**
     * Each way a mapping can break is reported by its own identifier.
     *
     * @param string $problem
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('problem_provider')]
    public function test_get_problems(string $problem): void {
        global $DB;
        $dg = $this->getDataGenerator();
        $cmids = [(int) $this->pagea->cmid];
        $opts = [];
        $session = $this->session;
        $expectedparam = null;

        switch ($problem) {
            case 'nocompletion':
                $none = $dg->create_module('page', ['course' => $this->course->id]);
                $cmids = [(int) $none->cmid];
                $expectedparam = format_string($none->name);
                break;
            case 'manualnotallowed':
                $manual = $dg->create_module('page', ['course' => $this->course->id,
                    'completion' => COMPLETION_TRACKING_MANUAL]);
                $cmids = [(int) $manual->cmid];
                $expectedparam = format_string($manual->name);
                break;
            case 'passunsupported':
                $opts['rules'] = [(int) $this->pagea->cmid => 'pass'];
                $expectedparam = format_string($this->pagea->name);
                break;
            case 'samestatus':
                $opts['targetstatusid'] = $this->setup->absentid;
                break;
            case 'norequirements':
                $cmids = [];
                break;
        }
        $map = $this->gen->create_mapping($this->setup, $session, $cmids, $opts);

        switch ($problem) {
            case 'noattendance':
                unset_config('version', 'mod_attendance');
                break;
            case 'nosession':
                $DB->delete_records('attendance_sessions', ['id' => $session->id]);
                $session = null;
                break;
            case 'relink':
                $DB->set_field('local_attendancecatchup_map', 'relink', 1, ['id' => $map->id]);
                $map = mapping::get((int) $map->id);
                break;
            case 'nosourcestatus':
                $DB->set_field('attendance_statuses', 'deleted', 1, ['id' => $this->setup->absentid]);
                break;
            case 'notargetstatus':
                $DB->set_field('attendance_statuses', 'deleted', 1, ['id' => $this->setup->caughtupid]);
                break;
            case 'targethidden':
                $DB->set_field('attendance_statuses', 'visible', 0, ['id' => $this->setup->caughtupid]);
                break;
            case 'cmmissing':
                \core_courseformat\formatactions::cm($this->course->id)->delete((int) $this->pagea->cmid);
                $expectedparam = (string) $this->pagea->cmid;
                break;
            case 'coursecompletion':
                $DB->set_field('course', 'enablecompletion', 0, ['id' => $this->course->id]);
                rebuild_course_cache((int) $this->course->id, true);
                $expectedparam = format_string($this->pagea->name);
                break;
            case 'badrule':
                $DB->set_field('local_attendancecatchup_req', 'rule', 'bogus', ['mapid' => $map->id]);
                $expectedparam = format_string($this->pagea->name);
                break;
        }

        $problems = mapping::get_problems($map, $session);

        $this->assertContains([$problem, $expectedparam], $problems);
        if (in_array($problem, ['noattendance', 'nosession'], true)) {
            $this->assertCount(1, $problems, 'These stop validation at once.');
        }
    }
}
