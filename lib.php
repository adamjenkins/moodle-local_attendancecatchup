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
 * Library callbacks for local_attendancecatchup.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Add the catch-up pages to the course's "More" menu.
 *
 * Staff get "Attendance catch-up"; learners get "My catch-up". mod_attendance offers no hook or callback
 * to add a link to its own pages, so the course menu is the entry point.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 */
function local_attendancecatchup_extend_navigation_course($navigation, $course, $context) {
    if ((int) $course->id === SITEID) {
        return;
    }
    $staff = has_any_capability([
        'local/attendancecatchup:configure',
        'local/attendancecatchup:viewreports',
        'local/attendancecatchup:reconcile',
        'local/attendancecatchup:manageoverrides',
    ], $context);
    if ($staff) {
        $navigation->add(
            get_string('pluginname', 'local_attendancecatchup'),
            new moodle_url('/local/attendancecatchup/index.php', ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'local_attendancecatchup',
            new pix_icon('i/calendar', '')
        );
    } else if (has_capability('local/attendancecatchup:viewownprogress', $context)) {
        $navigation->add(
            get_string('myprogress', 'local_attendancecatchup'),
            new moodle_url('/local/attendancecatchup/my.php', ['id' => $course->id]),
            navigation_node::TYPE_SETTING,
            null,
            'local_attendancecatchup_my',
            new pix_icon('i/calendar', '')
        );
    }
}
