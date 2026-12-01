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
 * Attendance catch-up: every session of every Attendance activity in a course, with its catch-up setup.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\mapping;
use local_attendancecatchup\output\ui_helper;

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
// Core has no require_any_capability(): any one of the staff capabilities opens this page.
$staffcaps = [
    'local/attendancecatchup:configure',
    'local/attendancecatchup:viewreports',
    'local/attendancecatchup:reconcile',
    'local/attendancecatchup:manageoverrides',
];
if (!has_any_capability($staffcaps, $context)) {
    throw new required_capability_exception($context, 'local/attendancecatchup:viewreports', 'nopermissions', '');
}

$component = 'local_attendancecatchup';
$PAGE->set_url(new moodle_url('/local/attendancecatchup/index.php', ['id' => $course->id]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('pluginname', $component) . ': ' . format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$canconfigure = has_capability('local/attendancecatchup:configure', $context);
$canreport = has_capability('local/attendancecatchup:viewreports', $context);
$canreconcile = has_capability('local/attendancecatchup:reconcile', $context);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', $component));

if (!attendance_adapter::is_available()) {
    echo $OUTPUT->notification(get_string('problem:noattendance', $component), \core\output\notification::NOTIFY_WARNING);
    echo $OUTPUT->footer();
    die();
}

$sessions = attendance_adapter::get_course_sessions($course->id);
$maps = mapping::get_course_mappings($course->id);

// Page actions.
$buttons = [];
if ($canconfigure && count($sessions) > 1) {
    $buttons[] = $OUTPUT->single_button(
        new moodle_url('/local/attendancecatchup/bulk.php', ['id' => $course->id]),
        get_string('ui:bulk:title', $component),
        'get'
    );
}
if ($canreport) {
    $buttons[] = $OUTPUT->single_button(
        new moodle_url('/local/attendancecatchup/report.php', ['id' => $course->id]),
        get_string('ui:report', $component),
        'get'
    );
}
if ($canreconcile && $maps) {
    $buttons[] = $OUTPUT->single_button(
        new moodle_url('/local/attendancecatchup/reconcile.php', ['id' => $course->id]),
        get_string('ui:reconcileall', $component),
        'get'
    );
}
if ($buttons) {
    echo html_writer::div(implode(' ', $buttons), 'd-flex flex-wrap gap-2 mb-3');
}

if (!$sessions) {
    echo $OUTPUT->notification(get_string('ui:nosessions', $component), \core\output\notification::NOTIFY_INFO);
    echo $OUTPUT->footer();
    die();
}

echo html_writer::tag('p', get_string('ui:index_intro', $component));

// Number of required activities per mapping.
$reqcounts = [];
if ($maps) {
    $mapids = array_map(fn($m) => (int) $m->id, $maps);
    [$insql, $params] = $DB->get_in_or_equal($mapids, SQL_PARAMS_NAMED);
    $reqcounts = $DB->get_records_sql_menu(
        "SELECT mapid, COUNT(1) FROM {local_attendancecatchup_req} WHERE mapid $insql GROUP BY mapid",
        $params
    );
}

// Group by Attendance activity, keeping each activity's sessions in date order.
$byactivity = [];
foreach ($sessions as $session) {
    $byactivity[(int) $session->cmid][] = $session;
}

foreach ($byactivity as $cmid => $activitysessions) {
    $activityname = $activitysessions[0]->attendancename;
    echo $OUTPUT->heading($activityname, 3);

    $table = new html_table();
    $table->caption = get_string('ui:sessionsof', $component, $activityname);
    $table->captionhide = true;
    $table->attributes['class'] = 'generaltable';
    $table->head = [
        get_string('ui:col:date', $component),
        get_string('ui:col:week', $component),
        get_string('ui:col:group', $component),
        get_string('ui:col:state', $component),
        get_string('ui:col:required', $component),
        get_string('ui:col:actions', $component),
    ];
    foreach ($activitysessions as $session) {
        $map = $maps[(int) $session->id] ?? null;
        $date = ui_helper::date_label($session);
        [$state, $problem] = ui_helper::mapping_state($map, $session);
        $statecell = $state;
        if ($problem !== null) {
            $statecell .= html_writer::div($problem, 'text-danger small');
        }

        $actions = [];
        if ($canconfigure) {
            $actions[] = html_writer::link(
                new moodle_url('/local/attendancecatchup/edit.php', ['sessionid' => $session->id]),
                get_string('ui:configure', $component)
                    . html_writer::span(' ' . get_string('ui:forsession', $component, $date), 'visually-hidden')
            );
        }
        if ($canreconcile && $map) {
            $actions[] = html_writer::link(
                new moodle_url('/local/attendancecatchup/reconcile.php', ['mapid' => $map->id]),
                get_string('ui:reconcilenow', $component)
                    . html_writer::span(' ' . get_string('ui:forsession', $component, $date), 'visually-hidden')
            );
        }

        $table->data[] = [
            $date,
            ui_helper::week_label($course, $session),
            ui_helper::group_label($session, $context),
            $statecell,
            $map ? (int) ($reqcounts[(int) $map->id] ?? 0) : '-',
            $actions ? implode(html_writer::empty_tag('br'), $actions) : '',
        ];
    }
    echo html_writer::table($table);
}

echo $OUTPUT->footer();
