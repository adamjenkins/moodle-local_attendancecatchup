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

/**
 * Test data generator for local_attendancecatchup.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_attendancecatchup\local\mapping;

/**
 * Builds Attendance fixtures (activity, Caught up status, sessions, marks) and catch-up mappings.
 *
 * Attendance rows are written directly here: they are test fixtures, not plugin code.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_attendancecatchup_generator extends component_generator_base {
    /**
     * An Attendance activity with the default statuses plus a "Caught up" status in set 0.
     *
     * @param array $opts 'course' (object or id, required), 'attendance' (extra activity record fields)
     * @return stdClass attendance, cm, course, context, statuses (id => row, set 0), absentid, presentid, lateid,
     *                  excusedid, caughtupid
     */
    public function create_attendance_setup(array $opts = []): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/attendance/locallib.php');

        if (empty($opts['course'])) {
            throw new coding_exception('create_attendance_setup() requires a course');
        }
        $courseid = is_object($opts['course']) ? (int) $opts['course']->id : (int) $opts['course'];
        $course = get_course($courseid);

        $record = ['course' => $courseid] + ($opts['attendance'] ?? []);
        $attendance = $this->datagenerator->create_module('attendance', $record);
        $cm = get_coursemodule_from_instance('attendance', $attendance->id, $courseid, false, MUST_EXIST);
        $context = context_module::instance($cm->id);

        $status = (object) [
            'attendanceid' => (int) $attendance->id,
            'acronym' => 'C',
            'description' => 'Caught up',
            'grade' => 1,
            'setnumber' => 0,
            // Every column, or the status_added event's record snapshot raises a developer debugging notice.
            'studentavailability' => null,
            'context' => $context,
            'cm' => $cm,
        ];
        attendance_add_status($status);

        $setup = (object) [
            'course' => $course,
            'attendance' => $DB->get_record('attendance', ['id' => $attendance->id], '*', MUST_EXIST),
            'cm' => $cm,
            'context' => $context,
        ];
        $this->refresh_statuses($setup);
        return $setup;
    }

    /**
     * Reload the statuses of set 0 into a setup object (after a test changed one).
     *
     * @param stdClass $setup from create_attendance_setup()
     * @return stdClass the same setup
     */
    public function refresh_statuses(stdClass $setup): stdClass {
        global $DB;
        $setup->statuses = $DB->get_records(
            'attendance_statuses',
            ['attendanceid' => $setup->attendance->id, 'setnumber' => 0, 'deleted' => 0],
            'id ASC'
        );
        $setup->absentid = $this->find_status($setup->statuses, 'A', 'min');
        $setup->presentid = $this->find_status($setup->statuses, 'P', 'max');
        $setup->lateid = $this->find_status($setup->statuses, 'L', null);
        $setup->excusedid = $this->find_status($setup->statuses, 'E', null);
        $setup->caughtupid = $this->find_status($setup->statuses, 'C', null);
        return $setup;
    }

    /**
     * Find a status by acronym, falling back to the lowest or highest grade (Absent and Present).
     *
     * @param stdClass[] $statuses
     * @param string $acronym
     * @param string|null $fallback 'min', 'max' or null for none
     * @return int status id, 0 when not found
     */
    protected function find_status(array $statuses, string $acronym, ?string $fallback): int {
        foreach ($statuses as $status) {
            if ($status->acronym === $acronym) {
                return (int) $status->id;
            }
        }
        if ($fallback === null) {
            return 0;
        }
        $best = null;
        foreach ($statuses as $status) {
            if ($status->acronym === 'C') {
                continue;
            }
            if (
                $best === null
                    || ($fallback === 'min' && (float) $status->grade < (float) $best->grade)
                    || ($fallback === 'max' && (float) $status->grade > (float) $best->grade)
            ) {
                $best = $status;
            }
        }
        return $best ? (int) $best->id : 0;
    }

    /**
     * An Attendance session (ended two days ago by default).
     *
     * @param stdClass $setup from create_attendance_setup()
     * @param array $opts any attendance_sessions field (sessdate, duration, groupid, statusset, lasttaken, lasttakenby,
     *                    description, descriptionformat)
     * @return stdClass the attendance_sessions row
     */
    public function create_session(stdClass $setup, array $opts = []): stdClass {
        global $DB;
        $now = time();
        $record = (object) array_merge([
            'attendanceid' => (int) $setup->attendance->id,
            'groupid' => 0,
            'sessdate' => $now - 2 * DAYSECS,
            'duration' => HOURSECS,
            'lasttaken' => 0,
            'lasttakenby' => 0,
            'timemodified' => $now,
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'statusset' => 0,
        ], $opts);
        $id = $DB->insert_record('attendance_sessions', $record);
        return $DB->get_record('attendance_sessions', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Mark a learner in a session (an attendance_log fixture row, as the Take page stores it).
     *
     * takenby is the current user, or the main administrator when nobody is logged in.
     *
     * @param stdClass $session attendance_sessions row
     * @param int $userid
     * @param int $statusid
     * @param string $remarks
     * @return stdClass the attendance_log row
     */
    public function mark(stdClass $session, int $userid, int $statusid, string $remarks = ''): stdClass {
        global $DB, $USER;
        $ids = $DB->get_fieldset_select(
            'attendance_statuses',
            'id',
            'attendanceid = :attid AND setnumber = :set AND deleted = 0 AND visible = 1',
            ['attid' => $session->attendanceid, 'set' => $session->statusset]
        );
        sort($ids);
        $record = (object) [
            'sessionid' => (int) $session->id,
            'studentid' => $userid,
            'statusid' => $statusid,
            'statusset' => implode(',', $ids),
            'timetaken' => time(),
            'takenby' => !empty($USER->id) ? (int) $USER->id : (int) get_admin()->id,
            'remarks' => $remarks,
        ];
        $id = $DB->insert_record('attendance_log', $record);
        return $DB->get_record('attendance_log', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * A catch-up mapping for a session through mapping::save(), confirmed unless asked otherwise.
     *
     * @param stdClass $setup from create_attendance_setup()
     * @param stdClass $session attendance_sessions row
     * @param int[] $cmids required course modules
     * @param array $opts rules (cmid => rule), allowmanual (cmid => 0/1), deadline, enabled, notify,
     *                    sourcestatusid, targetstatusid, confirmed (0 keeps what save() decided)
     * @return stdClass the local_attendancecatchup_map row
     */
    public function create_mapping(stdClass $setup, stdClass $session, array $cmids, array $opts = []): stdClass {
        global $USER;
        $data = (object) [
            'sourcestatusid' => $opts['sourcestatusid'] ?? $setup->absentid,
            'targetstatusid' => $opts['targetstatusid'] ?? $setup->caughtupid,
            'enabled' => $opts['enabled'] ?? 1,
            'deadline' => $opts['deadline'] ?? 0,
            'notify' => $opts['notify'] ?? 0,
        ];
        $reqs = [];
        foreach ($cmids as $cmid) {
            $reqs[(int) $cmid] = [
                'rule' => $opts['rules'][$cmid] ?? 'complete',
                'allowmanual' => $opts['allowmanual'][$cmid] ?? 0,
            ];
        }
        $userid = !empty($USER->id) ? (int) $USER->id : (int) get_admin()->id;
        $map = mapping::save($session, (int) $setup->course->id, $data, $reqs, $userid);
        if (!array_key_exists('confirmed', $opts) || (int) $opts['confirmed'] !== 0) {
            mapping::confirm((int) $map->id);
        }
        return mapping::get((int) $map->id);
    }

    /**
     * Set a learner's completion state of an activity through the Completion API (fires
     * \core\event\course_module_completion_updated, as a real change does).
     *
     * @param int $cmid
     * @param int $userid
     * @param int $state COMPLETION_* state
     * @param int|null $timemodified completion time, now when null
     */
    public function set_completion(int $cmid, int $userid, int $state, ?int $timemodified = null): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $courseid = (int) $DB->get_field('course_modules', 'course', ['id' => $cmid], MUST_EXIST);
        $modinfo = get_fast_modinfo($courseid);
        $cm = $modinfo->get_cm($cmid);
        $completion = new completion_info($modinfo->get_course());
        $existing = $DB->get_record('course_modules_completion', ['coursemoduleid' => $cmid, 'userid' => $userid]);
        $viewed = $DB->record_exists('course_modules_viewed', ['coursemoduleid' => $cmid, 'userid' => $userid]);
        $data = (object) [
            'id' => $existing ? (int) $existing->id : 0,
            'coursemoduleid' => $cmid,
            'userid' => $userid,
            'completionstate' => $state,
            'viewed' => $viewed ? 1 : 0,
            'overrideby' => null,
            'timemodified' => $timemodified ?? time(),
        ];
        $completion->internal_set_data($cm, $data);
    }
}
