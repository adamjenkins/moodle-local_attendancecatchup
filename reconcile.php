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
 * "Reconcile now": preview what catch-up would change for one setup or every setup of a course, then apply it.
 *
 * The preview is a dry run. Applying it is a human action: it needs mod/attendance:takeattendances for the
 * session (attendance_adapter::can_take()), changes only the learners the preview listed, re-checks each
 * one live, and marks each applied setup as reviewed so that automation may act on it from then on (the
 * first reviewed run of a setup for a session that has already ended; there is no silent backfill).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\engine;
use local_attendancecatchup\local\mapping;
use local_attendancecatchup\output\ui_helper;

$mapid = optional_param('mapid', 0, PARAM_INT);
$courseid = optional_param('id', 0, PARAM_INT);
$apply = optional_param('apply', 0, PARAM_BOOL);

if ($mapid) {
    $onemap = mapping::get($mapid);
    if (!$onemap) {
        require_login();
        throw new moodle_exception('invalidrecord', 'error', '', 'local_attendancecatchup_map');
    }
    if ($courseid && $courseid !== (int) $onemap->courseid) {
        require_login();
        throw new moodle_exception('invalidrecord', 'error', '', 'local_attendancecatchup_map');
    }
    $courseid = (int) $onemap->courseid;
} else if (!$courseid) {
    throw new moodle_exception('missingparam', '', '', 'id');
}

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);
require_capability('local/attendancecatchup:reconcile', $context);
// The same group visibility as the report: with separate groups, only learners in the user's own groups.
$visibility = new \local_attendancecatchup\local\report_data($course, $context, (int) $USER->id);

$component = 'local_attendancecatchup';
$indexurl = new moodle_url('/local/attendancecatchup/index.php', ['id' => $course->id]);
$pageurl = $mapid
    ? new moodle_url('/local/attendancecatchup/reconcile.php', ['mapid' => $mapid])
    : new moodle_url('/local/attendancecatchup/reconcile.php', ['id' => $course->id]);

$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('ui:reconcile:title', $component) . ': '
    . format_string($course->shortname, true, ['context' => $context]));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->navbar->add(get_string('pluginname', $component), $indexurl);
$PAGE->navbar->add(get_string('ui:reconcile:title', $component));

ui_helper::require_attendance();

// The setups in scope, in session date order, all from this course.
$sessions = attendance_adapter::get_course_sessions($course->id);
$coursemaps = mapping::get_course_mappings($course->id);
$maps = [];
foreach ($sessions as $sid => $session) {
    if (isset($coursemaps[(int) $sid]) && (!$mapid || (int) $coursemaps[(int) $sid]->id === $mapid)) {
        $maps[(int) $coursemaps[(int) $sid]->id] = $coursemaps[(int) $sid];
    }
}
if ($mapid && !isset($maps[$mapid])) {
    if (attendance_adapter::get_session((int) $onemap->sessionid)) {
        // The session exists but is not one of this course's sessions: refuse.
        throw new moodle_exception('invalidrecord', 'error', '', 'local_attendancecatchup_map');
    }
    // The session is gone: show the setup with that problem, never apply it.
    $maps[$mapid] = $onemap;
}

/**
 * Why a setup cannot be applied by the current user, or null when it can.
 *
 * @param stdClass $map
 * @param stdClass|null $session
 * @param int $userid
 * @return string|null
 */
function local_attendancecatchup_reconcile_blocker(stdClass $map, ?stdClass $session, int $userid): ?string {
    $component = 'local_attendancecatchup';
    if (!$session) {
        return get_string('problem:nosession', $component);
    }
    if (empty($map->enabled)) {
        return get_string('ui:reconcile:notenabled', $component);
    }
    $problems = mapping::get_problems($map, $session);
    if ($problems) {
        return get_string('ui:state:problem', $component, ui_helper::problem_text(reset($problems)));
    }
    if (!attendance_adapter::can_take($session, $userid)) {
        return get_string('ui:reconcile:cannottake', $component);
    }
    return null;
}

// Apply: only learners the preview listed, each re-checked live by the engine.
if ($apply) {
    require_sesskey();
    $changed = 0;
    $unchanged = 0;
    $failed = 0;
    $confirmed = 0;
    $partial = 0;
    $skipped = [];
    $postedmaps = array_filter(array_map('intval', explode(',', optional_param('maps', '', PARAM_SEQUENCE))));
    foreach ($postedmaps as $pmapid) {
        if (!isset($maps[$pmapid])) {
            continue;
        }
        $map = mapping::get($pmapid);
        if (!$map || (int) $map->courseid !== (int) $course->id) {
            continue;
        }
        $session = attendance_adapter::get_session((int) $map->sessionid);
        $blocker = local_attendancecatchup_reconcile_blocker($map, $session, (int) $USER->id);
        if ($blocker !== null) {
            $skipped[] = $blocker;
            continue;
        }
        $marked = array_flip(attendance_adapter::get_marked_userids((int) $map->sessionid));
        $posted = array_map('intval', explode(',', optional_param('u' . $pmapid, '', PARAM_SEQUENCE)));
        foreach ($posted as $userid) {
            if (!$userid || !isset($marked[$userid]) || !$visibility->can_see_user($userid)) {
                continue;
            }
            try {
                $result = engine::process($map, $userid, false, engine::INITIATOR_MANUAL, (int) $USER->id);
                if (!empty($result->changed)) {
                    $changed++;
                } else {
                    $unchanged++;
                }
            } catch (\Throwable $e) {
                $failed++;
                debugging('local_attendancecatchup: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        // Automation may take over only after a review of EVERY learner it would act on: a user limited to some
        // groups has reviewed only those, so the setup stays unconfirmed for someone who can see everyone.
        if ($visibility->can_see_all(array_keys($marked))) {
            mapping::confirm((int) $map->id);
            $confirmed++;
        } else {
            $partial++;
        }
    }
    $message = get_string('ui:reconcile:applied', $component, (object) [
        'changed' => $changed,
        'unchanged' => $unchanged,
        'failed' => $failed,
        'confirmed' => $confirmed,
    ]);
    if ($skipped) {
        $message .= ' ' . get_string('ui:reconcile:appliedskipped', $component, count($skipped));
    }
    if ($partial) {
        $message .= ' ' . get_string('ui:reconcile:notconfirmedgroups', $component, $partial);
    }
    redirect($pageurl, $message, null, $failed ? \core\output\notification::NOTIFY_WARNING
        : \core\output\notification::NOTIFY_SUCCESS);
}

// Preview.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('ui:reconcile:title', $component));
echo html_writer::tag('p', get_string('ui:reconcile:intro', $component));

if (!$maps) {
    echo $OUTPUT->notification(get_string('ui:reconcile:nomaps', $component), \core\output\notification::NOTIFY_INFO);
    echo $OUTPUT->continue_button($indexurl);
    echo $OUTPUT->footer();
    die();
}

$namefields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
$total = 0;
$params = ['apply' => 1];
$applicable = [];
$unconfirmed = 0;

foreach ($maps as $map) {
    $session = attendance_adapter::get_session((int) $map->sessionid);
    if ($session) {
        $session->attendancename = $sessions[(int) $session->id]->attendancename ?? '';
    }
    $heading = $session ? ui_helper::session_label($course, $session, $context) : get_string('problem:nosession', $component);
    echo $OUTPUT->heading($heading, 3);

    $blocker = local_attendancecatchup_reconcile_blocker($map, $session, (int) $USER->id);
    if (!$session) {
        echo $OUTPUT->notification($blocker, \core\output\notification::NOTIFY_WARNING);
        continue;
    }

    $statuses = attendance_adapter::get_statuses($session);
    $userids = array_values(array_filter(
        attendance_adapter::get_marked_userids((int) $session->id),
        fn($id) => $visibility->can_see_user((int) $id)
    ));
    $users = $userids ? $DB->get_records_list('user', 'id', $userids, '', $namefields) : [];

    $table = new html_table();
    $table->caption = get_string('ui:reconcile:caption', $component, $heading);
    $table->attributes['class'] = 'generaltable';
    $table->head = [
        get_string('ui:col:learner', $component),
        get_string('ui:col:date', $component),
        get_string('ui:col:status', $component),
        get_string('ui:col:outcome', $component),
        get_string('ui:col:outstanding', $component),
    ];
    $wouldchange = [];
    foreach ($userids as $userid) {
        $result = engine::process($map, $userid, true);
        if ($result->outcome === engine::WOULDCHANGE) {
            $wouldchange[] = $userid;
        }
        $log = attendance_adapter::get_log((int) $session->id, $userid);
        $status = $log && isset($statuses[(int) $log->statusid])
            ? ui_helper::status_label($statuses[(int) $log->statusid])
            : get_string('ui:unknownstatus', $component);

        $outcome = get_string('outcome:' . $result->outcome, $component);
        if (!empty($result->flag)) {
            $outcome .= html_writer::div(get_string('flag:' . $result->flag, $component), 'small');
        }
        if ($result->outcome === engine::INVALID && !empty($result->reason)) {
            $outcome .= html_writer::div(ui_helper::problem_text(reset($result->reason)), 'small');
        }

        $outstanding = [];
        if (!empty($result->check)) {
            foreach ($result->check->items as $item) {
                if (!$item->met) {
                    $outstanding[] = $item->name !== '' ? $item->name : get_string('problem:cmmissing', $component, $item->cmid);
                }
            }
        }

        $table->data[] = [
            isset($users[$userid]) ? s(fullname($users[$userid])) : get_string('ui:unknownuser', $component, $userid),
            ui_helper::date_label($session),
            $status,
            $outcome,
            $outstanding ? html_writer::alist($outstanding) : '-',
        ];
    }

    if ($userids) {
        echo html_writer::table($table);
    } else {
        echo html_writer::tag('p', get_string('ui:reconcile:nolearners', $component));
    }
    echo html_writer::tag('p', get_string('ui:reconcile:wouldchange', $component, count($wouldchange)));

    if ($blocker !== null) {
        echo $OUTPUT->notification(
            get_string('ui:reconcile:cannotapply', $component, $blocker),
            \core\output\notification::NOTIFY_WARNING
        );
        continue;
    }
    $applicable[] = (int) $map->id;
    $params['u' . $map->id] = implode(',', $wouldchange);
    $total += count($wouldchange);
    if (empty($map->confirmed)) {
        $unconfirmed++;
    }
}

if ($applicable && ($total > 0 || $unconfirmed > 0)) {
    $params['maps'] = implode(',', $applicable);
    if ($total > 0) {
        $label = $unconfirmed ? get_string('ui:reconcile:applystart', $component, $total)
            : get_string('ui:reconcile:apply', $component, $total);
    } else {
        $label = get_string('ui:reconcile:startonly', $component);
    }
    echo $OUTPUT->heading(get_string('ui:reconcile:confirm', $component), 3);
    echo html_writer::tag('p', get_string('ui:reconcile:confirm_text', $component));
    echo $OUTPUT->single_button(
        new moodle_url($pageurl, $params),
        $label,
        'post',
        ['type' => single_button::BUTTON_PRIMARY]
    );
} else {
    echo $OUTPUT->notification(get_string('ui:reconcile:nothing', $component), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->continue_button($indexurl);

echo $OUTPUT->footer();
