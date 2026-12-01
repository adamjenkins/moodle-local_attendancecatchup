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
 * Copy one session's catch-up setup to other sessions, with an explicit review of each resulting setup.
 *
 * Step 1 picks the source and the targets; step 2 shows each target's full setup as a proposal and saves
 * only the targets whose "Save this session's setup" box is ticked. Nothing is copied silently.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_attendancecatchup\form\bulk_review_form;
use local_attendancecatchup\form\bulk_select_form;
use local_attendancecatchup\form\mapping_form;
use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\mapping;
use local_attendancecatchup\local\requirements;
use local_attendancecatchup\output\ui_helper;

$courseid = required_param('id', PARAM_INT);
$sourceid = optional_param('source', 0, PARAM_INT);
// Not "targets": step 1 posts targets[<sessionid>] as an array, which optional_param() refuses to clean.
$targetlist = optional_param('targetids', '', PARAM_SEQUENCE);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/attendancecatchup:configure', $context);
ui_helper::require_attendance();

$component = 'local_attendancecatchup';
$indexurl = new moodle_url('/local/attendancecatchup/index.php', ['id' => $course->id]);
$baseurl = new moodle_url('/local/attendancecatchup/bulk.php', ['id' => $course->id]);

$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('ui:bulk:title', $component) . ': ' . format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add(get_string('pluginname', $component), $indexurl);
$PAGE->navbar->add(get_string('ui:bulk:title', $component));

// Every id below is checked against this course's own sessions and setups.
$sessions = attendance_adapter::get_course_sessions($course->id);
$maps = mapping::get_course_mappings($course->id);
$labels = [];
$mapped = [];
foreach ($sessions as $sid => $session) {
    $labels[(int) $sid] = ui_helper::session_label($course, $session, $context);
    if (isset($maps[(int) $sid])) {
        $mapped[(int) $sid] = true;
    }
}

$targets = [];
foreach (explode(',', $targetlist) as $tid) {
    $tid = (int) $tid;
    if ($tid && isset($sessions[$tid]) && $tid !== $sourceid) {
        $targets[$tid] = $tid;
    }
}

if (!$sourceid || !isset($mapped[$sourceid]) || !$targets) {
    // Step 1: choose the source and the targets.
    $form = new bulk_select_form($baseurl, ['labels' => $labels, 'mapped' => $mapped]);
    if ($sourceid && isset($mapped[$sourceid])) {
        $form->set_data(['source' => $sourceid]);
    }
    if ($form->is_cancelled()) {
        redirect($indexurl);
    }
    if ($data = $form->get_data()) {
        $selected = bulk_select_form::selected_targets((array) $data, $labels, (int) $data->source);
        redirect(new moodle_url($baseurl, ['source' => (int) $data->source, 'targetids' => implode(',', $selected)]));
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('ui:bulk:title', $component));
    if (!$mapped) {
        echo $OUTPUT->notification(get_string('ui:bulk:nosource', $component), \core\output\notification::NOTIFY_INFO);
        echo $OUTPUT->continue_button($indexurl);
        echo $OUTPUT->footer();
        die();
    }
    echo html_writer::tag('p', get_string('ui:bulk:intro', $component));
    $form->display();
    echo $OUTPUT->footer();
    die();
}

// Step 2: review each target's proposed setup.
$sourcemap = $maps[$sourceid];
$sourcereqs = mapping::get_requirements((int) $sourcemap->id);
$catalogue = requirements::get_catalogue($course->id);

$targetdata = [];
foreach ($targets as $tid) {
    $tsession = $sessions[$tid];
    $targetdata[$tid] = (object) [
        'session' => $tsession,
        'label' => $labels[$tid],
        'statuses' => attendance_adapter::get_statuses($tsession),
        'existing' => isset($maps[$tid]),
        'suggested' => ui_helper::suggested_section($course, $tsession),
    ];
}

$reviewurl = new moodle_url($baseurl, ['source' => $sourceid, 'targetids' => implode(',', $targets)]);
$form = new bulk_review_form($reviewurl, ['catalogue' => $catalogue, 'targets' => $targetdata]);

$defaults = [];
foreach ($targetdata as $tid => $target) {
    // The source's setup as a proposal: its statuses only where they exist in this session's status set,
    // automation off, no deadline, not saved unless confirmed.
    $defaults += mapping_form::defaults(
        bulk_review_form::prefix($tid),
        $sourcemap,
        $sourcereqs,
        $target->statuses,
        $catalogue,
        true
    );
    $defaults[bulk_review_form::prefix($tid) . 'save'] = 0;
}
$form->set_data($defaults);

if ($form->is_cancelled()) {
    redirect($indexurl);
}
if ($data = $form->get_data()) {
    $data = (array) $data;
    $saved = 0;
    $skipped = 0;
    $waiting = 0;
    foreach ($targetdata as $tid => $target) {
        $p = bulk_review_form::prefix($tid);
        if (empty($data[$p . 'save'])) {
            $skipped++;
            continue;
        }
        [$mapdata, $reqs] = mapping_form::extract_setup($data, $p, $catalogue);
        $result = mapping::save($target->session, (int) $course->id, $mapdata, $reqs, (int) $USER->id);
        $saved++;
        if (!empty($result->enabled) && empty($result->confirmed)) {
            $waiting++;
        }
    }
    $message = get_string('ui:bulk:result', $component, (object) ['saved' => $saved, 'skipped' => $skipped]);
    if ($waiting) {
        $message .= ' ' . get_string('ui:bulk:waiting', $component, $waiting);
    }
    redirect($indexurl, $message, null, $saved ? \core\output\notification::NOTIFY_SUCCESS
        : \core\output\notification::NOTIFY_INFO);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('ui:bulk:title', $component));
echo html_writer::tag('p', get_string('ui:bulk:review_intro', $component, $labels[$sourceid]));
$form->display();
echo $OUTPUT->footer();
