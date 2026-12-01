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
 * Course report of attendance catch-up: every learner of every mapped session, and the audit trail.
 *
 * Both views download in any enabled dataformat with the same filters and group restriction.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_attendancecatchup\local\report_data;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$view = optional_param('view', 'report', PARAM_ALPHA);
$page = optional_param('page', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
if (!in_array($view, ['report', 'audit'], true)) {
    $view = 'report';
}

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/attendancecatchup:viewreports', $context);

$data = new report_data($course, $context, (int) $USER->id, [
    'sessionid' => optional_param('sessionid', 0, PARAM_INT),
    'groupid' => optional_param('groupid', 0, PARAM_INT),
    'userid' => optional_param('userid', 0, PARAM_INT),
    'outcome' => optional_param('outcome', '', PARAM_ALPHA),
    'action' => optional_param('action', '', PARAM_ALPHA),
]);
$filters = $data->get_filters();

// The filters in force, as URL parameters (only the ones this view uses, and only when set).
$params = ['id' => $course->id, 'view' => $view];
foreach (['sessionid', 'groupid', 'userid'] as $key) {
    if ($filters[$key]) {
        $params[$key] = $filters[$key];
    }
}
$fourth = $view === 'audit' ? 'action' : 'outcome';
if ($filters[$fourth] !== '') {
    $params[$fourth] = $filters[$fourth];
}

if ($download !== '') {
    $filename = clean_filename(format_string($course->shortname, true, ['context' => $context]) . '-' .
        get_string($view === 'audit' ? 'filenameaudit' : 'filenamereport', 'local_attendancecatchup') . '-' .
        userdate(time(), '%Y%m%d-%H%M'));
    if ($view === 'audit') {
        \core\dataformat::download_data(
            $filename,
            $download,
            report_data::get_audit_export_columns(),
            $data->iterate_audit_rows(),
            function ($row) {
                return report_data::export_audit_row($row);
            }
        );
    } else {
        \core\dataformat::download_data(
            $filename,
            $download,
            report_data::get_export_columns(),
            $data->iterate_rows(),
            function ($row) {
                return report_data::export_row($row);
            }
        );
    }
    die();
}

$url = new moodle_url('/local/attendancecatchup/report.php', $params + ($page ? ['page' => $page] : []));
$title = get_string($view === 'audit' ? 'audittitle' : 'reporttitle', 'local_attendancecatchup');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title . moodle_page::TITLE_SEPARATOR . format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$canoverride = has_capability('local/attendancecatchup:manageoverrides', $context);
$cantake = [];

echo $OUTPUT->header();
echo $OUTPUT->heading($title, 2);

// The two views.
$tabs = [
    new tabobject(
        'report',
        new moodle_url('/local/attendancecatchup/report.php', ['id' => $course->id]),
        get_string('reporttitle', 'local_attendancecatchup')
    ),
    new tabobject(
        'audit',
        new moodle_url('/local/attendancecatchup/report.php', ['id' => $course->id, 'view' => 'audit']),
        get_string('audittitle', 'local_attendancecatchup')
    ),
];
echo $OUTPUT->tabtree($tabs, $view);

$sessionoptions = $data->get_session_options();
if (!$sessionoptions && $view === 'report') {
    echo $OUTPUT->notification(get_string('nomappedsessions', 'local_attendancecatchup'), 'info', false);
    echo $OUTPUT->footer();
    die();
}

/**
 * One labelled select of the filter form.
 *
 * @param string $name
 * @param string $label plain text
 * @param string[] $options value => plain text
 * @param string|int $selected
 * @param string $alllabel plain text of the "no filter" option
 * @return string HTML
 */
function local_attendancecatchup_report_filter_select(
    string $name,
    string $label,
    array $options,
    $selected,
    string $alllabel
): string {
    $id = 'local_attendancecatchup_filter_' . $name;
    $escaped = [];
    foreach ($options as $value => $text) {
        $escaped[$value] = s($text);
    }
    return html_writer::div(
        html_writer::label(s($label), $id, true, ['class' => 'form-label d-block']) .
        html_writer::select($escaped, $name, $selected, ['' => s($alllabel)], ['id' => $id, 'class' => 'form-select']),
        'me-3 mb-2'
    );
}

// Filter form (GET).
$form = html_writer::start_tag('form', [
    'method' => 'get',
    'action' => (new moodle_url('/local/attendancecatchup/report.php'))->out(false),
    'class' => 'd-flex flex-wrap align-items-end mb-3',
    'aria-label' => get_string('filters', 'local_attendancecatchup'),
]);
$form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $course->id]);
$form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'view', 'value' => $view]);
$form .= local_attendancecatchup_report_filter_select(
    'sessionid',
    get_string('filtersession', 'local_attendancecatchup'),
    $sessionoptions,
    $filters['sessionid'] ?: '',
    get_string('allsessions', 'local_attendancecatchup')
);
$groupoptions = $data->get_group_options();
if ($groupoptions) {
    $form .= local_attendancecatchup_report_filter_select(
        'groupid',
        get_string('filtergroup', 'local_attendancecatchup'),
        $groupoptions,
        $filters['groupid'] ?: '',
        get_string('allgroups', 'local_attendancecatchup')
    );
}
$form .= local_attendancecatchup_report_filter_select(
    'userid',
    get_string('filterlearner', 'local_attendancecatchup'),
    $data->get_learner_options(),
    $filters['userid'] ?: '',
    get_string('alllearners', 'local_attendancecatchup')
);
if ($view === 'audit') {
    $form .= local_attendancecatchup_report_filter_select(
        'action',
        get_string('filteraction', 'local_attendancecatchup'),
        report_data::get_action_options(),
        $filters['action'],
        get_string('allactions', 'local_attendancecatchup')
    );
} else {
    $form .= local_attendancecatchup_report_filter_select(
        'outcome',
        get_string('filteroutcome', 'local_attendancecatchup'),
        report_data::get_outcome_options(),
        $filters['outcome'],
        get_string('alloutcomes', 'local_attendancecatchup')
    );
}
$form .= html_writer::div(
    html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
        'id' => 'local_attendancecatchup_filter_submit',
        'value' => get_string('applyfilters', 'local_attendancecatchup')]),
    'mb-2'
);
$form .= html_writer::end_tag('form');
echo $form;

$pageurl = new moodle_url('/local/attendancecatchup/report.php', $params);
$total = $view === 'audit' ? $data->count_audit() : $data->count_rows();
$lastpage = max(0, (int) ceil($total / report_data::PAGESIZE) - 1);
$page = min(max(0, $page), $lastpage);

echo html_writer::tag('p', s(get_string('rowcount', 'local_attendancecatchup', $total)), [
    'role' => 'status',
    'aria-live' => 'polite',
]);

if (!$total) {
    echo $OUTPUT->notification(get_string('nothingtodisplay'), 'info', false);
    echo $OUTPUT->footer();
    die();
}

$table = new html_table();
$table->attributes['class'] = 'generaltable table-sm';
$table->caption = get_string($view === 'audit' ? 'auditcaption' : 'reportcaption', 'local_attendancecatchup', (object) [
    'page' => $page + 1,
    'pages' => $lastpage + 1,
]);
$table->captionhide = false;
$table->data = [];

if ($view === 'audit') {
    $table->head = [
        get_string('col:fullname', 'local_attendancecatchup'),
        get_string('col:session', 'local_attendancecatchup'),
        get_string('col:action', 'local_attendancecatchup'),
        get_string('col:prevstatus', 'local_attendancecatchup'),
        get_string('col:newstatus', 'local_attendancecatchup'),
        get_string('col:mapversion', 'local_attendancecatchup'),
        get_string('col:evidence', 'local_attendancecatchup'),
        get_string('col:initiator', 'local_attendancecatchup'),
        get_string('col:actor', 'local_attendancecatchup'),
        get_string('col:reason', 'local_attendancecatchup'),
        get_string('col:time', 'local_attendancecatchup'),
    ];
    foreach ($data->get_audit_rows($page, report_data::PAGESIZE) as $row) {
        $learner = new html_table_cell(s($row->fullname));
        $learner->header = true;
        $session = s($row->sessiondate) . ($row->weektext !== '' ? html_writer::div(s($row->weektext), 'small') : '');
        $table->data[] = new html_table_row([
            $learner,
            $session,
            s($row->actiontext),
            s($row->prevstatus),
            s($row->newstatus),
            s((string) $row->mapversion),
            s($row->evidencetext),
            s($row->initiatortext),
            s($row->actorname),
            s($row->reason),
            s($row->timetext),
        ]);
    }
} else {
    $table->head = [
        get_string('col:fullname', 'local_attendancecatchup'),
        get_string('col:session', 'local_attendancecatchup'),
        get_string('col:status', 'local_attendancecatchup'),
        get_string('col:requirements', 'local_attendancecatchup'),
        get_string('col:outstanding', 'local_attendancecatchup'),
        get_string('col:lastchecked', 'local_attendancecatchup'),
        get_string('col:outcome', 'local_attendancecatchup'),
        get_string('col:override', 'local_attendancecatchup'),
    ];
    if ($canoverride) {
        $table->head[] = get_string('col:actions', 'local_attendancecatchup');
    }
    foreach ($data->get_rows($page, report_data::PAGESIZE) as $row) {
        $learner = new html_table_cell(s($row->fullname));
        $learner->header = true;

        $requirements = $row->requirements
            ? html_writer::alist(array_map('s', $row->requirements), ['class' => 'list-unstyled mb-0'])
            : '';
        $outstanding = s(get_string('outstandingcount', 'local_attendancecatchup', $row->outstandingcount));
        if ($row->outstanding) {
            $outstanding .= html_writer::alist(array_map('s', $row->outstanding), ['class' => 'mb-0']);
        }

        $outcome = html_writer::div(s($row->outcometext), 'fw-bold');
        if ($row->flagtext !== '') {
            $outcome .= html_writer::div(s($row->flagtext));
        }
        if ($row->reasontext !== '') {
            $outcome .= html_writer::div(s($row->reasontext), 'small');
        }
        if ($row->earlierversiontext !== '') {
            $outcome .= html_writer::div(s($row->earlierversiontext), 'small');
        }

        $override = '';
        if ($row->excluded) {
            $override = s(get_string('excludedby', 'local_attendancecatchup', (object) [
                'reason' => $row->exclreason,
                'by' => $row->exclby,
                'time' => $row->excltime,
            ]));
        }

        $cells = [
            $learner,
            s($row->sessionlabel !== '' ? $row->sessionlabel : $row->sessiondate),
            s($row->status),
            $requirements,
            $outstanding,
            s($row->lastcheckedtext),
            $outcome,
            $override,
        ];

        if ($canoverride) {
            $a = (object) ['name' => $row->fullname, 'session' => $row->sessionlabel ?: $row->sessiondate];
            $overrideparams = ['id' => $course->id, 'sessionid' => $row->sessionid, 'userid' => $row->userid];
            if ($row->canresume) {
                // Both actions give automation back, so they need the right to take attendance for the session.
                if (!array_key_exists((int) $row->sessionid, $cantake)) {
                    $rowsession = \local_attendancecatchup\local\attendance_adapter::get_session((int) $row->sessionid);
                    $cantake[(int) $row->sessionid] = $rowsession
                        && \local_attendancecatchup\local\attendance_adapter::can_take($rowsession, (int) $USER->id);
                }
                if (!$cantake[(int) $row->sessionid]) {
                    $cells[] = '';
                } else if ($row->excluded) {
                    $button = new single_button(
                        new moodle_url('/local/attendancecatchup/override.php', $overrideparams + ['action' => 'resume']),
                        get_string('removeexclusion', 'local_attendancecatchup'),
                        'post',
                        single_button::BUTTON_SECONDARY,
                        ['aria-label' => get_string('removeexclusionfor', 'local_attendancecatchup', $a)]
                    );
                    $cells[] = $OUTPUT->render($button);
                } else {
                    $button = new single_button(
                        new moodle_url('/local/attendancecatchup/override.php', $overrideparams + ['action' => 'resume']),
                        get_string('resumeautomation', 'local_attendancecatchup'),
                        'post',
                        single_button::BUTTON_SECONDARY,
                        ['aria-label' => get_string('resumeautomationfor', 'local_attendancecatchup', $a)]
                    );
                    $cells[] = $OUTPUT->render($button)
                        . html_writer::div(s(get_string('resumeautomationwarning', 'local_attendancecatchup')), 'small');
                }
            } else {
                $cells[] = html_writer::link(
                    new moodle_url('/local/attendancecatchup/override.php', $overrideparams + ['action' => 'exclude']),
                    s(get_string('excludeautomation', 'local_attendancecatchup')),
                    ['aria-label' => get_string('excludeautomationfor', 'local_attendancecatchup', $a)]
                );
            }
        }
        $table->data[] = new html_table_row($cells);
    }
}

echo html_writer::div(html_writer::table($table), 'table-responsive');
echo $OUTPUT->paging_bar($total, $page, report_data::PAGESIZE, $pageurl);

echo $OUTPUT->download_dataformat_selector(
    get_string('downloadas', 'table'),
    new moodle_url('/local/attendancecatchup/report.php'),
    'download',
    $params
);

echo $OUTPUT->footer();
