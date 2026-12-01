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

use backup;
use backup_controller;
use backup_setting;
use restore_controller;
use restore_dbops;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/local/attendancecatchup/backup/moodle2/backup_local_attendancecatchup_plugin.class.php');
require_once($CFG->dirroot . '/local/attendancecatchup/backup/moodle2/restore_local_attendancecatchup_plugin.class.php');
require_once($CFG->dirroot . '/mod/attendance/locallib.php');

/**
 * Tests for backing up, restoring and duplicating a course's catch-up configuration.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_local_attendancecatchup_plugin
 * @covers     \restore_local_attendancecatchup_plugin
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_local_attendancecatchup_plugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_local_attendancecatchup_plugin::class)]
final class backup_restore_test extends \advanced_testcase {
    /**
     * Build a course with an Attendance session configured for catch-up, and learner records for it.
     *
     * @param int $sessdate start of the session
     * @return stdClass course, attendance, sessionid, absentid, caughtupid, page, learner, teacher, mapid
     */
    private function create_fixture(int $sessdate): stdClass {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1, 'summary' => '']);
        $attendance = $generator->create_module('attendance', ['course' => $course->id]);

        // A distinct "Caught up" status in the default status set, next to the defaults P/L/E/A.
        $status = (object) [
            'attendanceid' => $attendance->id,
            'acronym' => 'C',
            'description' => 'Caught up',
            'grade' => 1,
            'setnumber' => 0,
            // Every column, or the status_added event's record snapshot raises a developer debugging notice.
            'studentavailability' => null,
        ];
        $this->assertTrue(attendance_add_status($status));
        $absent = ['attendanceid' => $attendance->id, 'acronym' => 'A', 'setnumber' => 0, 'deleted' => 0];
        $absentid = (int) $DB->get_field('attendance_statuses', 'id', $absent, MUST_EXIST);

        $sessionid = (int) $DB->insert_record('attendance_sessions', (object) [
            'attendanceid' => $attendance->id,
            'groupid' => 0,
            'sessdate' => $sessdate,
            'duration' => HOURSECS,
            'lasttaken' => 0,
            'lasttakenby' => 0,
            'timemodified' => time(),
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'statusset' => 0,
        ]);

        $page = $generator->create_module('page', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => 1,
        ]);
        $learner = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');

        $mapid = (int) $DB->insert_record('local_attendancecatchup_map', (object) [
            'courseid' => $course->id,
            'attendanceid' => $attendance->id,
            'sessionid' => $sessionid,
            'sourcestatusid' => $absentid,
            'targetstatusid' => (int) $status->id,
            'enabled' => 1,
            'confirmed' => 1,
            'relink' => 0,
            'deadline' => 0,
            'notify' => 1,
            'version' => 3,
            'usermodified' => $teacher->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $DB->insert_record('local_attendancecatchup_req', (object) [
            'mapid' => $mapid,
            'cmid' => $page->cmid,
            'rule' => 'completeorfail',
            'allowmanual' => 1,
        ]);

        // Learner records, which must never travel with the configuration.
        $DB->insert_record('local_attendancecatchup_state', (object) [
            'mapid' => $mapid, 'courseid' => $course->id, 'sessionid' => $sessionid, 'userid' => $learner->id,
            'outcome' => 'incomplete', 'lastchecked' => time(),
        ]);
        $DB->insert_record('local_attendancecatchup_log', (object) [
            'mapid' => $mapid, 'courseid' => $course->id, 'sessionid' => $sessionid, 'userid' => $learner->id,
            'action' => 'excluded', 'initiator' => 'manual', 'actorid' => $teacher->id, 'timecreated' => time(),
        ]);
        $DB->insert_record('local_attendancecatchup_excl', (object) [
            'courseid' => $course->id, 'sessionid' => $sessionid, 'userid' => $learner->id,
            'reason' => 'Agreed with the learner', 'actorid' => $teacher->id, 'timecreated' => time(),
        ]);

        return (object) [
            'course' => $course,
            'attendance' => $attendance,
            'sessionid' => $sessionid,
            'absentid' => $absentid,
            'caughtupid' => (int) $status->id,
            'page' => $page,
            'learner' => $learner,
            'teacher' => $teacher,
            'mapid' => $mapid,
        ];
    }

    /**
     * Back up a course and restore it into a new course, as a duplication does.
     *
     * @param stdClass $course
     * @param bool $userdata include user data
     * @param string[] $excluded names of activity "included" settings to turn off, e.g. page_12_included
     * @return int the new course id
     */
    private function backup_and_restore(stdClass $course, bool $userdata, array $excluded = []): int {
        global $CFG, $USER;
        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($userdata);
        foreach ($excluded as $setting) {
            $bc->get_plan()->get_setting($setting)->set_value(false);
        }
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = restore_dbops::create_new_course($course->fullname, $course->shortname . '_copy', $course->category);
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($userdata);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }

    /**
     * Every id of the mapping is relinked to the new course's session, statuses, Attendance and activity, and no
     * learner record is copied, even with user data.
     */
    public function test_restore_relinks_mapping_without_learner_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $fixture = $this->create_fixture(time() + WEEKSECS);

        $newcourseid = $this->backup_and_restore($fixture->course, true);

        $newattendance = $DB->get_record('attendance', ['course' => $newcourseid], '*', MUST_EXIST);
        $newsession = $DB->get_record('attendance_sessions', ['attendanceid' => $newattendance->id], '*', MUST_EXIST);
        $newpagecm = $DB->get_record_sql(
            "SELECT cm.*
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :courseid AND m.name = 'page'",
            ['courseid' => $newcourseid],
            MUST_EXIST
        );
        $absent = ['attendanceid' => $newattendance->id, 'acronym' => 'A', 'setnumber' => 0, 'deleted' => 0];
        $newabsentid = (int) $DB->get_field('attendance_statuses', 'id', $absent, MUST_EXIST);
        $caughtup = ['attendanceid' => $newattendance->id, 'acronym' => 'C', 'setnumber' => 0];
        $newcaughtupid = (int) $DB->get_field('attendance_statuses', 'id', $caughtup, MUST_EXIST);

        $map = $DB->get_record('local_attendancecatchup_map', ['courseid' => $newcourseid], '*', MUST_EXIST);
        $this->assertNotEquals($fixture->sessionid, $map->sessionid);
        $this->assertEquals($newsession->id, $map->sessionid);
        $this->assertEquals($newattendance->id, $map->attendanceid);
        $this->assertEquals($newabsentid, $map->sourcestatusid);
        $this->assertEquals($newcaughtupid, $map->targetstatusid);
        $this->assertEquals(0, $map->relink);
        $this->assertEquals(1, $map->enabled);
        $this->assertEquals(1, $map->notify);
        $this->assertEquals(3, $map->version);
        // The session is still to come, so automation may act on it without a reviewed run.
        $this->assertEquals(1, $map->confirmed);

        $reqs = $DB->get_records('local_attendancecatchup_req', ['mapid' => $map->id]);
        $this->assertCount(1, $reqs);
        $req = reset($reqs);
        $this->assertEquals($newpagecm->id, $req->cmid);
        $this->assertNotEquals($fixture->page->cmid, $req->cmid);
        $this->assertEquals('completeorfail', $req->rule);
        $this->assertEquals(1, $req->allowmanual);

        // Configuration only: no learner records in the new course.
        foreach (['local_attendancecatchup_state', 'local_attendancecatchup_log', 'local_attendancecatchup_excl'] as $table) {
            $this->assertEquals(0, $DB->count_records($table, ['courseid' => $newcourseid]), $table);
            $this->assertEquals(1, $DB->count_records($table, ['courseid' => $fixture->course->id]), $table);
        }
        // The source course keeps its own mapping untouched.
        $source = $DB->get_record('local_attendancecatchup_map', ['id' => $fixture->mapid], '*', MUST_EXIST);
        $this->assertEquals($fixture->sessionid, $source->sessionid);
    }

    /**
     * A mapping for a session that has already ended is restored relinked but unconfirmed (no silent backfill).
     */
    public function test_restore_of_ended_session_is_unconfirmed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $fixture = $this->create_fixture(time() - WEEKSECS);

        $newcourseid = $this->backup_and_restore($fixture->course, false);

        $map = $DB->get_record('local_attendancecatchup_map', ['courseid' => $newcourseid], '*', MUST_EXIST);
        $this->assertEquals(0, $map->relink);
        $this->assertEquals(0, $map->confirmed);
    }

    /**
     * A required activity left out of the backup is never guessed: the mapping is restored inactive for relinking.
     */
    public function test_restore_without_required_activity_needs_relink(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $fixture = $this->create_fixture(time() + WEEKSECS);

        $newcourseid = $this->backup_and_restore($fixture->course, false, ['page_' . $fixture->page->cmid . '_included']);

        $map = $DB->get_record('local_attendancecatchup_map', ['courseid' => $newcourseid], '*', MUST_EXIST);
        $this->assertEquals(1, $map->relink);
        $this->assertEquals(0, $map->confirmed);
        // The session and statuses still relink; the missing activity is not pointed at anything.
        $newattendance = $DB->get_record('attendance', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertEquals(
            $DB->get_field('attendance_sessions', 'id', ['attendanceid' => $newattendance->id], MUST_EXIST),
            $map->sessionid
        );
        $this->assertEquals(0, $DB->count_records('local_attendancecatchup_req', ['mapid' => $map->id]));
    }

    /**
     * Without its Attendance activity there is no session to attach a mapping to, so none is restored.
     */
    public function test_restore_without_attendance_skips_mapping(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $fixture = $this->create_fixture(time() + WEEKSECS);

        $excluded = ['attendance_' . $fixture->attendance->cmid . '_included'];
        $newcourseid = $this->backup_and_restore($fixture->course, false, $excluded);

        $this->assertEquals(0, $DB->count_records('local_attendancecatchup_map', ['courseid' => $newcourseid]));
        $this->assertTrue($DB->record_exists('local_attendancecatchup_map', ['id' => $fixture->mapid]));
    }
}
