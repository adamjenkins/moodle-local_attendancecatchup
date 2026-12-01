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
 * Set up catch-up for one Attendance session: statuses, required activities, deadline and notifications.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_attendancecatchup\form\mapping_form;
use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\mapping;
use local_attendancecatchup\local\requirements;
use local_attendancecatchup\output\ui_helper;

$sessionid = required_param('sessionid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

if (!attendance_adapter::is_available()) {
    require_login();
    ui_helper::require_attendance();
}
$session = attendance_adapter::get_session($sessionid);
if (!$session) {
    require_login();
    throw new moodle_exception('problem:nosession', 'local_attendancecatchup');
}
$cm = attendance_adapter::get_cm($session);
if (!$cm) {
    require_login();
    throw new moodle_exception('error:noattendance', 'local_attendancecatchup');
}
$course = get_course($cm->course);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/attendancecatchup:configure', $context);

$map = mapping::get_by_session((int) $session->id);
if ($map && (int) $map->courseid !== (int) $course->id) {
    // The stored setup belongs to another course: never act on it from here.
    throw new moodle_exception('invalidrecord', 'error', '', 'local_attendancecatchup_map');
}

$component = 'local_attendancecatchup';
$session->attendancename = $cm->get_formatted_name();
$pageurl = new moodle_url('/local/attendancecatchup/edit.php', ['sessionid' => $session->id]);
$indexurl = new moodle_url('/local/attendancecatchup/index.php', ['id' => $course->id]);
$sessionlabel = ui_helper::session_label($course, $session, $context);

$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('ui:edit:title', $component) . ': ' . format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add(get_string('pluginname', $component), $indexurl);
$PAGE->navbar->add(get_string('ui:edit:title', $component));

// Delete the setup (confirmation, then the change).
if ($action === 'delete' && $map) {
    if ($confirm) {
        require_sesskey();
        mapping::delete((int) $map->id);
        redirect($indexurl, get_string('ui:deleted', $component), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('ui:delete', $component));
    echo $OUTPUT->confirm(
        get_string('ui:delete_confirm', $component, $sessionlabel),
        new moodle_url($pageurl, ['action' => 'delete', 'confirm' => 1, 'sesskey' => sesskey()]),
        $pageurl
    );
    echo $OUTPUT->footer();
    die();
}

$statuses = attendance_adapter::get_statuses($session);
$catalogue = requirements::get_catalogue($course->id);
$reqs = $map ? mapping::get_requirements((int) $map->id) : [];

$form = new mapping_form($pageurl, [
    'statuses' => $statuses,
    'catalogue' => $catalogue,
    'suggested' => ui_helper::suggested_section($course, $session),
]);
$form->set_data(mapping_form::defaults('', $map, $reqs, $statuses, $catalogue));

if ($form->is_cancelled()) {
    redirect($indexurl);
}
if ($data = $form->get_data()) {
    [$mapdata, $newreqs] = mapping_form::extract_setup((array) $data, '', $catalogue);
    $oldversion = $map ? (int) $map->version : 0;
    $saved = mapping::save($session, (int) $course->id, $mapdata, $newreqs, (int) $USER->id);

    if ($map && (int) $saved->version > $oldversion && ui_helper::older_changes_count($saved) > 0) {
        \core\notification::add(get_string('ui:olderchanges', $component), \core\output\notification::NOTIFY_INFO);
    }
    if (!empty($saved->enabled) && empty($saved->confirmed) && !attendance_adapter::has_ended($session)) {
        // A session still to come is left unconfirmed only when the saver may not take attendance for it.
        redirect($indexurl, get_string('ui:savedneedstake', $component), null, \core\output\notification::NOTIFY_WARNING);
    }
    if (
        !empty($saved->enabled) && empty($saved->confirmed)
            && !has_capability('local/attendancecatchup:reconcile', $context)
    ) {
        // Someone with the reconcile capability (and the right to take attendance) has to review it.
        redirect($indexurl, get_string('ui:savedneedsreviewother', $component), null, \core\output\notification::NOTIFY_WARNING);
    }
    if (!empty($saved->enabled) && empty($saved->confirmed)) {
        // No silent backfill: the session has ended, so automation waits for a reviewed run.
        redirect(
            new moodle_url('/local/attendancecatchup/reconcile.php', ['mapid' => $saved->id]),
            get_string('ui:savedneedsreview', $component),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    redirect($indexurl, get_string('ui:saved', $component), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('ui:edit:heading', $component, $sessionlabel));

if ($map) {
    $problems = mapping::get_problems($map, $session);
    if ($problems) {
        $items = array_map(fn($problem) => ui_helper::problem_text($problem), $problems);
        echo $OUTPUT->notification(
            get_string('ui:problems', $component) . html_writer::alist($items),
            \core\output\notification::NOTIFY_WARNING
        );
    }
    if (ui_helper::older_changes_count($map) > 0) {
        echo $OUTPUT->notification(get_string('ui:olderchanges', $component), \core\output\notification::NOTIFY_INFO);
    }
    if (!empty($map->enabled) && empty($map->confirmed)) {
        echo $OUTPUT->notification(get_string('ui:state:waiting_help', $component), \core\output\notification::NOTIFY_INFO);
    }
} else {
    echo html_writer::tag('p', get_string('ui:edit:new', $component));
}

$form->display();

if ($map) {
    echo $OUTPUT->single_button(
        new moodle_url($pageurl, ['action' => 'delete']),
        get_string('ui:delete', $component),
        'get'
    );
}

echo $OUTPUT->footer();
