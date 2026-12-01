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

namespace local_attendancecatchup\output;

use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\mapping;
use stdClass;

/**
 * Display helpers shared by the staff pages: session labels, weeks, groups, statuses and mapping states.
 *
 * Every string returned here is safe to print as HTML: user data passes through format_string() or s().
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ui_helper {
    /**
     * The week of the course a session falls in. Display only: never used to match anything.
     *
     * @param stdClass $course
     * @param stdClass $session
     * @return int 0 when the session is before the course start
     */
    public static function week_number(stdClass $course, stdClass $session): int {
        $start = (int) $course->startdate;
        $date = (int) $session->sessdate;
        if ($date < $start) {
            return 0;
        }
        return (int) floor(($date - $start) / WEEKSECS) + 1;
    }

    /**
     * "Week N", or a note that the session is before the course start.
     *
     * @param stdClass $course
     * @param stdClass $session
     * @return string
     */
    public static function week_label(stdClass $course, stdClass $session): string {
        $week = self::week_number($course, $session);
        if ($week < 1) {
            return get_string('ui:beforestart', 'local_attendancecatchup');
        }
        return get_string('ui:weekn', 'local_attendancecatchup', $week);
    }

    /**
     * The session's date and time.
     *
     * @param stdClass $session
     * @return string escaped
     */
    public static function date_label(stdClass $session): string {
        return s(userdate((int) $session->sessdate, get_string('strftimedatetime', 'langconfig')));
    }

    /**
     * The session's group name, or "All learners".
     *
     * @param stdClass $session
     * @param \context $context
     * @return string escaped
     */
    public static function group_label(stdClass $session, \context $context): string {
        if (empty($session->groupid)) {
            return get_string('ui:alllearners', 'local_attendancecatchup');
        }
        $name = groups_get_group_name((int) $session->groupid);
        if ($name === false) {
            return get_string('ui:groupmissing', 'local_attendancecatchup');
        }
        return format_string($name, true, ['context' => $context]);
    }

    /**
     * One line naming a session: activity, date, week and group.
     *
     * @param stdClass $course
     * @param stdClass $session with attendancename (from attendance_adapter::get_course_sessions())
     * @param \context $context
     * @return string escaped
     */
    public static function session_label(stdClass $course, stdClass $session, \context $context): string {
        return get_string('ui:sessionlabel', 'local_attendancecatchup', (object) [
            'activity' => $session->attendancename ?? '',
            'date' => self::date_label($session),
            'week' => self::week_label($course, $session),
            'group' => self::group_label($session, $context),
        ]);
    }

    /**
     * A status as "<acronym> - <description>", marked when hidden in Attendance.
     *
     * @param stdClass $status attendance_statuses row
     * @return string escaped
     */
    public static function status_label(stdClass $status): string {
        $label = format_string($status->acronym) . ' - ' . format_string($status->description);
        if (empty($status->visible)) {
            $label = get_string('ui:statushidden', 'local_attendancecatchup', $label);
        }
        return $label;
    }

    /**
     * Options for a status select: a "Choose..." entry, then every status of the set.
     *
     * @param stdClass[] $statuses keyed by id
     * @return array
     */
    public static function status_options(array $statuses): array {
        $options = [0 => get_string('choosedots')];
        foreach ($statuses as $id => $status) {
            $options[(int) $id] = self::status_label($status);
        }
        return $options;
    }

    /**
     * The status whose description is one of the given names (case-insensitive), or 0.
     *
     * Used only to propose a value on a new setup; the teacher confirms the actual status id.
     *
     * @param stdClass[] $statuses keyed by id
     * @param string[] $names lower-case names
     * @return int
     */
    public static function guess_status(array $statuses, array $names): int {
        foreach ($statuses as $id => $status) {
            $description = \core_text::strtolower(trim((string) $status->description));
            if (in_array($description, $names, true)) {
                return (int) $id;
            }
        }
        return 0;
    }

    /**
     * A proposed Absent status for a new setup.
     *
     * @param stdClass[] $statuses
     * @return int
     */
    public static function guess_source(array $statuses): int {
        return self::guess_status($statuses, ['absent']);
    }

    /**
     * A proposed Caught Up status for a new setup.
     *
     * @param stdClass[] $statuses
     * @return int
     */
    public static function guess_target(array $statuses): int {
        return self::guess_status($statuses, ['caught up', 'catch up', 'caughtup']);
    }

    /**
     * The course section suggested for a session (the same week), only in the "weeks" course format.
     *
     * @param stdClass $course
     * @param stdClass $session
     * @return int|null section number, or null when no suggestion applies
     */
    public static function suggested_section(stdClass $course, stdClass $session): ?int {
        if (course_get_format($course)->get_format() !== 'weeks') {
            return null;
        }
        $week = self::week_number($course, $session);
        return $week >= 1 ? $week : null;
    }

    /**
     * The text of one problem returned by mapping::get_problems().
     *
     * @param array $problem [identifier, parameter]
     * @return string
     */
    public static function problem_text(array $problem): string {
        return get_string('problem:' . $problem[0], 'local_attendancecatchup', $problem[1]);
    }

    /**
     * The state of a session's setup as text, plus the first problem if any.
     *
     * @param stdClass|null $map
     * @param stdClass $session
     * @return array [string state, string|null problem]
     */
    public static function mapping_state(?stdClass $map, stdClass $session): array {
        if (!$map) {
            return [get_string('ui:state:none', 'local_attendancecatchup'), null];
        }
        if (!empty($map->relink)) {
            return [get_string('ui:state:relink', 'local_attendancecatchup'), null];
        }
        if (empty($map->enabled)) {
            $state = get_string('ui:state:off', 'local_attendancecatchup');
        } else if (empty($map->confirmed)) {
            $state = get_string('ui:state:waiting', 'local_attendancecatchup');
        } else {
            $state = get_string('ui:state:on', 'local_attendancecatchup');
        }
        $problems = mapping::get_problems($map, $session);
        $problem = $problems
            ? get_string('ui:state:problem', 'local_attendancecatchup', self::problem_text(reset($problems)))
            : null;
        return [$state, $problem];
    }

    /**
     * How many changes to Caught Up were made under an older version of a mapping.
     *
     * @param stdClass $map
     * @return int
     */
    public static function older_changes_count(stdClass $map): int {
        global $DB;
        return $DB->count_records_select(
            'local_attendancecatchup_log',
            'mapid = :mapid AND action = :action AND mapversion < :version',
            ['mapid' => (int) $map->id, 'action' => 'caughtup', 'version' => (int) $map->version]
        );
    }

    /**
     * Throw unless mod_attendance is installed.
     */
    public static function require_attendance(): void {
        if (!attendance_adapter::is_available()) {
            throw new \moodle_exception('error:noattendance', 'local_attendancecatchup');
        }
    }
}
