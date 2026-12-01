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

use context_module;
use stdClass;

/**
 * Every call into mod_attendance goes through this class.
 *
 * Reads use mod_attendance's tables and functions; the one write uses
 * mod_attendance_structure::save_log(), the method the Take page itself ends in
 * (classes/structure.php:825 on MOODLE_501_STABLE and MOODLE_503_STABLE, identical on both).
 * It writes attendance_log, stamps the session as taken, recalculates the learner's
 * attendance grade and fires \mod_attendance\event\attendance_taken. This plugin never
 * writes to an Attendance table itself.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attendance_adapter {
    /** Lock factory shared with every plugin that writes Attendance logs (agreed with local_attendancezoomimport). */
    public const LOCK_TYPE = 'mod_attendance_sessionwrite';

    /** Seconds to wait for the shared session lock before treating the write as a transient failure. */
    public const LOCK_TIMEOUT = 10;

    /**
     * Whether mod_attendance is installed and its classes can be loaded.
     *
     * @return bool
     */
    public static function is_available(): bool {
        global $CFG;
        if (!file_exists($CFG->dirroot . '/mod/attendance/classes/structure.php')) {
            return false;
        }
        return (bool) get_config('mod_attendance', 'version');
    }

    /**
     * Load mod_attendance's non-autoloaded code.
     */
    protected static function require_attendance(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/attendance/locallib.php');
        require_once($CFG->dirroot . '/mod/attendance/classes/structure.php');
    }

    /**
     * One session record, or null when it no longer exists.
     *
     * @param int $sessionid
     * @return stdClass|null
     */
    public static function get_session(int $sessionid): ?stdClass {
        global $DB;
        return $DB->get_record('attendance_sessions', ['id' => $sessionid]) ?: null;
    }

    /**
     * All sessions of the Attendance activities in a course, oldest first.
     *
     * @param int $courseid
     * @return stdClass[] keyed by session id, with attendanceid, cmid and attendancename added
     */
    public static function get_course_sessions(int $courseid): array {
        global $DB;
        $modinfo = get_fast_modinfo($courseid);
        $instances = $modinfo->get_instances_of('attendance');
        if (!$instances) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($instances), SQL_PARAMS_NAMED);
        $sessions = $DB->get_records_select('attendance_sessions', "attendanceid $insql", $params, 'sessdate ASC, id ASC');
        foreach ($sessions as $session) {
            $cm = $instances[$session->attendanceid];
            $session->cmid = (int) $cm->id;
            $session->attendancename = $cm->get_formatted_name();
        }
        return $sessions;
    }

    /**
     * The course module of the Attendance activity a session belongs to.
     *
     * @param stdClass $session
     * @return \cm_info|null
     */
    public static function get_cm(stdClass $session): ?\cm_info {
        global $DB;
        $courseid = $DB->get_field('attendance', 'course', ['id' => $session->attendanceid]);
        if (!$courseid) {
            return null;
        }
        $instances = get_fast_modinfo($courseid)->get_instances_of('attendance');
        return $instances[$session->attendanceid] ?? null;
    }

    /**
     * The statuses of a session's status set, including hidden ones (a hidden status keeps its meaning).
     *
     * @param stdClass $session
     * @return stdClass[] keyed by status id
     */
    public static function get_statuses(stdClass $session): array {
        self::require_attendance();
        return attendance_get_statuses($session->attendanceid, false, (int) $session->statusset);
    }

    /**
     * Whether a session has ended.
     *
     * @param stdClass $session
     * @param int|null $now
     * @return bool
     */
    public static function has_ended(stdClass $session, ?int $now = null): bool {
        $now = $now ?? time();
        return ((int) $session->sessdate + (int) $session->duration) <= $now;
    }

    /**
     * The learner's attendance_log row for a session, or null when unmarked.
     *
     * attendance_log has no unique index on (sessionid, studentid). With duplicates, which row the Take page
     * shows and save_log() updates is undefined (get_session_log() has no ORDER BY), so the engine checks
     * count_logs() first and never writes when there is more than one row.
     *
     * @param int $sessionid
     * @param int $userid
     * @return stdClass|null
     */
    public static function get_log(int $sessionid, int $userid): ?stdClass {
        global $DB;
        $rows = $DB->get_records('attendance_log', ['sessionid' => $sessionid, 'studentid' => $userid], 'id DESC', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    /**
     * How many attendance_log rows a learner has for a session (more than one is a duplicate upstream allows).
     *
     * @param int $sessionid
     * @param int $userid
     * @return int
     */
    public static function count_logs(int $sessionid, int $userid): int {
        global $DB;
        return $DB->count_records('attendance_log', ['sessionid' => $sessionid, 'studentid' => $userid]);
    }

    /**
     * Every marked learner of a session.
     *
     * @param int $sessionid
     * @return int[] user ids
     */
    public static function get_marked_userids(int $sessionid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select(
            'attendance_log',
            'DISTINCT studentid',
            'sessionid = :sessionid',
            ['sessionid' => $sessionid]
        ));
    }

    /**
     * Whether Attendance itself lists the learner for this session.
     *
     * Mirrors mod_attendance_structure::get_users() (classes/structure.php:879-1000, both branches), checked at the
     * time of processing:
     * - Activity without a grouping: get_enrolled_users() with mod/attendance:canbelisted and the session's group.
     *   Every enrolment status counts, as on the Take page, which lists suspended, expired and not-yet-started
     *   enrolments and only flags them. A learner enrolled after the session who has an Absent row is eligible.
     * - Activity with a grouping: get_users_by_capability() (role-based, no enrolment needed, no admin bypass)
     *   restricted to the session's group, or to the grouping's groups; a grouping without groups restricts nothing.
     * - Temporary users (attendance_tempusers) are never eligible: they cannot complete activities.
     *
     * @param stdClass $session
     * @param \cm_info $cm
     * @param int $userid
     * @return bool
     */
    public static function is_eligible(stdClass $session, \cm_info $cm, int $userid): bool {
        $context = context_module::instance($cm->id);
        if (!empty($cm->groupingid)) {
            if (!has_capability('mod/attendance:canbelisted', $context, $userid, false)) {
                return false;
            }
            $groupids = !empty($session->groupid) ? [(int) $session->groupid]
                : array_keys(groups_get_all_groups($cm->course, 0, $cm->groupingid, 'g.id'));
            if (!$groupids) {
                return true;
            }
            foreach ($groupids as $groupid) {
                if (groups_is_member((int) $groupid, $userid)) {
                    return true;
                }
            }
            return false;
        }
        if (!is_enrolled($context, $userid, 'mod/attendance:canbelisted', false)) {
            return false;
        }
        if (!empty($session->groupid) && !groups_is_member((int) $session->groupid, $userid)) {
            return false;
        }
        return true;
    }

    /**
     * Whether the user may take attendance for this session (for writes a person starts or switches on).
     *
     * @param stdClass $session
     * @param int $userid
     * @return bool
     */
    public static function can_take(stdClass $session, int $userid): bool {
        $cm = self::get_cm($session);
        if (!$cm) {
            return false;
        }
        $context = context_module::instance($cm->id);
        // As mod_attendance's take.php:51-65 (both branches): the activity must be available to the user
        // (require_login($course, true, $cm)), the take capability, and for a group session a group from
        // groups_get_activity_allowed_groups() unless the user has accessallgroups, whatever the group mode.
        if (!\core_availability\info_module::is_user_visible($cm, $userid)) {
            return false;
        }
        if (!has_capability('mod/attendance:takeattendances', $context, $userid)) {
            return false;
        }
        if (!empty($session->groupid) && !has_capability('moodle/site:accessallgroups', $context, $userid)) {
            $allowed = groups_get_activity_allowed_groups($cm, $userid);
            if (!isset($allowed[(int) $session->groupid])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Take the lock every Attendance writer shares for one session.
     *
     * @param int $sessionid
     * @return \core\lock\lock|false
     */
    public static function get_session_lock(int $sessionid) {
        $factory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        return $factory->get_lock('session_' . $sessionid, self::LOCK_TIMEOUT);
    }

    /**
     * Change one learner's status through mod_attendance's own save path.
     *
     * The caller holds the session lock and has re-read the row. Remarks are passed back unchanged,
     * since save_log() would otherwise overwrite them. Note that save_log() stamps the session's
     * lasttaken and lasttakenby (from $USER), as every save from the Take page does.
     *
     * @param stdClass $session
     * @param stdClass $log the current attendance_log row (must exist: this plugin never creates one)
     * @param int $statusid
     * @param int $takenby the user recorded as having taken this attendance
     */
    public static function set_status(stdClass $session, stdClass $log, int $statusid, int $takenby): void {
        global $DB;
        self::require_attendance();

        $cm = self::get_cm($session);
        if (!$cm) {
            throw new \moodle_exception('error:noattendance', 'local_attendancecatchup');
        }
        $attendance = $DB->get_record('attendance', ['id' => $session->attendanceid], '*', MUST_EXIST);
        $course = get_course($cm->course);
        $context = context_module::instance($cm->id);
        $pageparams = new stdClass();
        $pageparams->sessionid = (int) $session->id;
        $pageparams->grouptype = (int) $session->groupid;
        $structure = new \mod_attendance_structure($attendance, $cm->get_course_module_record(), $course, $context, $pageparams);

        // The same statusset string the Take page stores (structure.php take_from_form_data()).
        $statusset = implode(',', array_keys($structure->get_statuses()));

        $record = new stdClass();
        $record->studentid = (int) $log->studentid;
        $record->statusid = $statusid;
        $record->statusset = $statusset;
        $record->remarks = $log->remarks ?? '';
        $record->sessionid = (int) $session->id;
        $record->timetaken = time();
        $record->takenby = $takenby;

        $structure->save_log([$record->studentid => $record]);
    }
}
