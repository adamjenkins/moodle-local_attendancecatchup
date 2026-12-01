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
 * Exclude one learner from catch-up automation for one session, or resume automation for them.
 *
 * Neither action changes anyone's attendance: an exclusion only stops automation, and resuming
 * only lets the next check judge the learner on their current status.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_attendancecatchup\form\exclude_form;
use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\engine;
use local_attendancecatchup\local\mapping;
use local_attendancecatchup\local\report_data;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$action = required_param('action', PARAM_ALPHA);
$sessionid = required_param('sessionid', PARAM_INT);
$userid = required_param('userid', PARAM_INT);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/attendancecatchup:manageoverrides', $context);

$reporturl = new moodle_url('/local/attendancecatchup/report.php', ['id' => $course->id]);

$url = new moodle_url('/local/attendancecatchup/override.php', [
    'id' => $course->id,
    'action' => $action,
    'sessionid' => $sessionid,
    'userid' => $userid,
]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('excludetitle', 'local_attendancecatchup') . moodle_page::TITLE_SEPARATOR .
    format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add(get_string('reporttitle', 'local_attendancecatchup'), $reporturl);

// The session must be mapped in this course, and the learner must be listed (marked) in it.
$map = mapping::get_by_session($sessionid);
if (!$map || (int) $map->courseid !== (int) $course->id) {
    throw new moodle_exception('error:nomapping', 'local_attendancecatchup', $reporturl);
}
if (!attendance_adapter::is_available() || !attendance_adapter::get_log($sessionid, $userid)) {
    throw new moodle_exception('error:notlisted', 'local_attendancecatchup', $reporturl);
}
// A teacher limited to their own groups may act only on learners they can see in the report.
$data = new report_data($course, $context, (int) $USER->id);
if (!$data->can_see_user($userid)) {
    throw new moodle_exception('error:notlisted', 'local_attendancecatchup', $reporturl);
}
$learner = core_user::get_user($userid, '*', MUST_EXIST);
$learnername = fullname($learner, has_capability('moodle/site:viewfullnames', $context));
$sessionlabel = $data->get_session_options()[$sessionid] ?? '';

if ($action === 'resume') {
    // A state change: POST with a valid sesskey only.
    if (!data_submitted()) {
        throw new moodle_exception('error:postonly', 'local_attendancecatchup', $reporturl);
    }
    require_sesskey();
    $session = \local_attendancecatchup\local\attendance_adapter::get_session((int) $map->sessionid);
    if (!$session || !\local_attendancecatchup\local\attendance_adapter::can_take($session, (int) $USER->id)) {
        throw new moodle_exception('error:cannottake', 'local_attendancecatchup', $reporturl);
    }
    $wasexcluded = engine::is_excluded((int) $map->sessionid, $userid);
    engine::resume($map, $userid, (int) $USER->id);
    redirect(
        $reporturl,
        get_string($wasexcluded ? 'exclusionremoved' : 'resumedone', 'local_attendancecatchup', s($learnername)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action !== 'exclude') {
    throw new moodle_exception('error:badaction', 'local_attendancecatchup', $reporturl);
}

if (engine::is_excluded($sessionid, $userid)) {
    redirect(
        $reporturl,
        get_string('alreadyexcluded', 'local_attendancecatchup', s($learnername)),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}

$form = new exclude_form($url);
$form->set_data(['id' => $course->id, 'sessionid' => $sessionid, 'userid' => $userid, 'action' => 'exclude']);

if ($form->is_cancelled()) {
    redirect($reporturl);
}
if ($formdata = $form->get_data()) {
    engine::exclude($map, $userid, trim($formdata->reason), (int) $USER->id);
    redirect(
        $reporturl,
        get_string('excludedone', 'local_attendancecatchup', s($learnername)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('excludetitle', 'local_attendancecatchup'), 2);
echo html_writer::tag('p', s(get_string('excludeintro', 'local_attendancecatchup', (object) [
    'name' => $learnername,
    'session' => $sessionlabel,
])));
echo html_writer::tag('p', s(get_string('excludenochange', 'local_attendancecatchup')));
$form->display();
echo $OUTPUT->footer();
