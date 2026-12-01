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

use local_attendancecatchup\task\reconcile_completion;
use local_attendancecatchup\task\reconcile_session;

/**
 * Event observers. They only queue ad-hoc tasks; the checks run later under cron's service identity.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * A learner's completion of an activity changed: check the sessions that require it.
     *
     * Uses the affected learner (relateduserid), never the actor: a teacher may change a learner's completion.
     *
     * @param \core\event\course_module_completion_updated $event
     */
    public static function completion_updated(\core\event\course_module_completion_updated $event): void {
        global $DB;
        $userid = (int) $event->relateduserid;
        $cmid = (int) $event->contextinstanceid;
        if (!$userid || !$cmid) {
            return;
        }
        $sql = "SELECT 1
                  FROM {local_attendancecatchup_req} r
                  JOIN {local_attendancecatchup_map} m ON m.id = r.mapid
                 WHERE r.cmid = :cmid AND m.enabled = 1 AND m.confirmed = 1 AND m.relink = 0";
        if (!$DB->record_exists_sql($sql, ['cmid' => $cmid])) {
            return;
        }
        $task = new reconcile_completion();
        $task->set_custom_data(['cmid' => $cmid, 'userid' => $userid]);
        $task->set_component('local_attendancecatchup');
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Attendance was saved for a session (a teacher, an import, or this plugin): check the session again.
     *
     * Catches absences marked after the work was done, and human changes to this plugin's earlier changes.
     *
     * @param \mod_attendance\event\attendance_taken $event
     */
    public static function attendance_taken(\mod_attendance\event\attendance_taken $event): void {
        global $DB;
        $sessionid = (int) ($event->other['sessionid'] ?? 0);
        if (!$sessionid || !$DB->record_exists('local_attendancecatchup_map', ['sessionid' => $sessionid, 'enabled' => 1])) {
            return;
        }
        $task = new reconcile_session();
        $task->set_custom_data(['sessionid' => $sessionid]);
        $task->set_component('local_attendancecatchup');
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Course reset: learner records go when Attendance's own logs or sessions were deleted; mappings whose
     * session is gone are switched off.
     *
     * @param \core\event\course_reset_ended $event
     */
    public static function course_reset_ended(\core\event\course_reset_ended $event): void {
        $options = $event->other['reset_options'] ?? [];
        $courseid = (int) $event->courseid;
        local\lifecycle::course_reset($courseid, !empty($options['reset_attendance_log'])
            || !empty($options['reset_attendance_sessions']));
    }

    /**
     * Course deleted: remove everything this plugin stored for it.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        local\lifecycle::delete_course((int) $event->courseid);
    }
}
