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

/**
 * Course reset and deletion.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lifecycle {
    /** Tables holding learner data, all with a courseid column. */
    public const USER_TABLES = ['local_attendancecatchup_state', 'local_attendancecatchup_log', 'local_attendancecatchup_excl'];

    /**
     * After a course reset.
     *
     * Learner records (state, audit, exclusions) are deleted when the reset deleted Attendance's own records;
     * otherwise they stay, because the attendance they explain stays too. Mappings whose session no longer
     * exists are deleted; the others keep their configuration.
     *
     * @param int $courseid
     * @param bool $attendancereset whether Attendance logs or sessions were deleted
     */
    public static function course_reset(int $courseid, bool $attendancereset): void {
        global $DB;
        if ($attendancereset) {
            self::delete_user_data($courseid);
        }
        foreach ($DB->get_records('local_attendancecatchup_map', ['courseid' => $courseid]) as $map) {
            if (!$DB->record_exists('attendance_sessions', ['id' => $map->sessionid])) {
                mapping::delete((int) $map->id);
            }
        }
    }

    /**
     * Delete every learner record of a course.
     *
     * @param int $courseid
     */
    public static function delete_user_data(int $courseid): void {
        global $DB;
        foreach (self::USER_TABLES as $table) {
            $DB->delete_records($table, ['courseid' => $courseid]);
        }
    }

    /**
     * Delete everything stored for a course.
     *
     * @param int $courseid
     */
    public static function delete_course(int $courseid): void {
        global $DB;
        self::delete_user_data($courseid);
        $mapids = $DB->get_fieldset_select('local_attendancecatchup_map', 'id', 'courseid = :courseid', ['courseid' => $courseid]);
        foreach ($mapids as $mapid) {
            mapping::delete((int) $mapid);
        }
    }
}
