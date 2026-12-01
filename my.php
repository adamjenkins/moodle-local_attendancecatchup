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
 * A learner's own catch-up summary: the missed sessions and what remains to do for each.
 *
 * Shows only the current user's data; it takes no user id.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_attendancecatchup\local\report_data;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/attendancecatchup:viewownprogress', $context);

$title = get_string('myprogress', 'local_attendancecatchup');
$PAGE->set_url(new moodle_url('/local/attendancecatchup/my.php', ['id' => $course->id]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title . moodle_page::TITLE_SEPARATOR . format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$sessions = report_data::get_learner_sessions($course, (int) $USER->id);

echo $OUTPUT->header();
echo $OUTPUT->heading($title, 2);
echo html_writer::tag('p', s(get_string('myintro', 'local_attendancecatchup')));

if (!$sessions) {
    echo $OUTPUT->notification(get_string('mynothing', 'local_attendancecatchup'), 'info', false);
    echo $OUTPUT->footer();
    die();
}

foreach ($sessions as $session) {
    $headingid = 'local_attendancecatchup_s' . $session->sessionid;
    echo html_writer::start_tag('section', ['class' => 'mb-4', 'aria-labelledby' => $headingid]);
    echo $OUTPUT->heading(s($session->label), 3, '', $headingid);

    $facts = html_writer::tag('dt', s(get_string('mystatus', 'local_attendancecatchup'))) .
        html_writer::tag('dd', s($session->status));
    $facts .= html_writer::tag('dt', s(get_string('myoutcome', 'local_attendancecatchup'))) .
        html_writer::tag('dd', s($session->outcome), ['class' => 'fw-bold']);
    if ($session->deadlinetext !== '') {
        $facts .= html_writer::tag('dt', s(get_string('mydeadline', 'local_attendancecatchup'))) .
            html_writer::tag('dd', s($session->deadlinetext));
    }
    echo html_writer::tag('dl', $facts);

    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->caption = s(get_string('mytablecaption', 'local_attendancecatchup', $session->label));
    $table->captionhide = false;
    $table->head = [
        get_string('myactivity', 'local_attendancecatchup'),
        get_string('myrule', 'local_attendancecatchup'),
        get_string('myprogresscol', 'local_attendancecatchup'),
    ];
    $table->data = [];
    foreach ($session->items as $item) {
        $name = $item->url ? html_writer::link($item->url, s($item->name)) : s($item->name);
        $cell = new html_table_cell($name);
        $cell->header = true;
        $table->data[] = new html_table_row([$cell, s($item->ruletext), s($item->statetext)]);
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo html_writer::end_tag('section');
}

echo $OUTPUT->footer();
