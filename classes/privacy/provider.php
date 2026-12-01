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

namespace local_attendancecatchup\privacy;

use context;
use context_course;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\lifecycle;
use stdClass;

/**
 * Privacy provider for local_attendancecatchup.
 *
 * All data lives in course contexts. A learner's own rows (state, audit, exclusions) are deleted with the learner.
 * Where a user only acted on someone else's row (log.actorid, excl.actorid, map.usermodified), that field is set
 * to 0 instead, so the other learner's audit trail survives.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** Tables holding learner rows (column userid), all with a courseid column. */
    protected const LEARNER_TABLES = lifecycle::USER_TABLES;

    /** Tables and columns naming a staff member who acted (the row is about someone else). */
    protected const ACTOR_FIELDS = [
        'local_attendancecatchup_log' => 'actorid',
        'local_attendancecatchup_excl' => 'actorid',
        'local_attendancecatchup_map' => 'usermodified',
    ];

    /**
     * Describe the personal data stored.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_attendancecatchup_state', [
            'userid' => 'privacy:metadata:local_attendancecatchup_state:userid',
            'sessionid' => 'privacy:metadata:local_attendancecatchup_state:sessionid',
            'outcome' => 'privacy:metadata:local_attendancecatchup_state:outcome',
            'flag' => 'privacy:metadata:local_attendancecatchup_state:flag',
            'reason' => 'privacy:metadata:local_attendancecatchup_state:reason',
            'lastchecked' => 'privacy:metadata:local_attendancecatchup_state:lastchecked',
        ], 'privacy:metadata:local_attendancecatchup_state');

        $collection->add_database_table('local_attendancecatchup_log', [
            'userid' => 'privacy:metadata:local_attendancecatchup_log:userid',
            'sessionid' => 'privacy:metadata:local_attendancecatchup_log:sessionid',
            'mapversion' => 'privacy:metadata:local_attendancecatchup_log:mapversion',
            'action' => 'privacy:metadata:local_attendancecatchup_log:action',
            'prevstatusid' => 'privacy:metadata:local_attendancecatchup_log:prevstatusid',
            'newstatusid' => 'privacy:metadata:local_attendancecatchup_log:newstatusid',
            'evidence' => 'privacy:metadata:local_attendancecatchup_log:evidence',
            'initiator' => 'privacy:metadata:local_attendancecatchup_log:initiator',
            'actorid' => 'privacy:metadata:local_attendancecatchup_log:actorid',
            'reason' => 'privacy:metadata:local_attendancecatchup_log:reason',
            'timecreated' => 'privacy:metadata:local_attendancecatchup_log:timecreated',
        ], 'privacy:metadata:local_attendancecatchup_log');

        $collection->add_database_table('local_attendancecatchup_excl', [
            'userid' => 'privacy:metadata:local_attendancecatchup_excl:userid',
            'sessionid' => 'privacy:metadata:local_attendancecatchup_excl:sessionid',
            'reason' => 'privacy:metadata:local_attendancecatchup_excl:reason',
            'actorid' => 'privacy:metadata:local_attendancecatchup_excl:actorid',
            'timecreated' => 'privacy:metadata:local_attendancecatchup_excl:timecreated',
        ], 'privacy:metadata:local_attendancecatchup_excl');

        $collection->add_database_table('local_attendancecatchup_map', [
            'usermodified' => 'privacy:metadata:local_attendancecatchup_map:usermodified',
        ], 'privacy:metadata:local_attendancecatchup_map');

        $collection->link_subsystem('core_message', 'privacy:metadata:core_message');

        return $collection;
    }

    /**
     * The SQL selecting the courses where a user appears in any role, with its parameters.
     *
     * @param int $userid
     * @return array [string sql selecting courseid, array params]
     */
    protected static function user_courses_sql(int $userid): array {
        $parts = [];
        $params = [];
        $i = 0;
        foreach (self::LEARNER_TABLES as $table) {
            $i++;
            $parts[] = "SELECT courseid FROM {{$table}} WHERE userid = :u{$i}";
            $params["u{$i}"] = $userid;
        }
        foreach (self::ACTOR_FIELDS as $table => $field) {
            $i++;
            $parts[] = "SELECT courseid FROM {{$table}} WHERE {$field} = :u{$i}";
            $params["u{$i}"] = $userid;
        }
        return [implode(' UNION ', $parts), $params];
    }

    /**
     * The course contexts holding data about or by a user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        [$coursesql, $params] = self::user_courses_sql($userid);
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                 WHERE ctx.contextlevel = :courselevel
                   AND ctx.instanceid IN ($coursesql)";
        $params['courselevel'] = CONTEXT_COURSE;
        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, $params);
        return $contextlist;
    }

    /**
     * The users with data in a course context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof context_course) {
            return;
        }
        $params = ['courseid' => $context->instanceid];
        foreach (self::LEARNER_TABLES as $table) {
            $userlist->add_from_sql('userid', "SELECT userid FROM {{$table}} WHERE courseid = :courseid", $params);
        }
        foreach (self::ACTOR_FIELDS as $table => $field) {
            $sql = "SELECT {$field} FROM {{$table}} WHERE courseid = :courseid AND {$field} > 0";
            $userlist->add_from_sql($field, $sql, $params);
        }
    }

    /**
     * Export the user's data in each approved course context.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_course) {
                continue;
            }
            $courseid = (int) $context->instanceid;
            $writer = writer::with_context($context);

            $own = ['courseid' => $courseid, 'userid' => $userid];
            $rows = [];
            foreach ($DB->get_records('local_attendancecatchup_state', $own, 'id ASC') as $row) {
                $rows[] = self::export_state($row);
            }
            self::export_section($writer, 'states', $rows);

            $rows = [];
            foreach ($DB->get_records('local_attendancecatchup_log', $own, 'id ASC') as $row) {
                $rows[] = self::export_log($row, $userid);
            }
            self::export_section($writer, 'audit', $rows);

            $rows = [];
            foreach ($DB->get_records('local_attendancecatchup_excl', $own, 'id ASC') as $row) {
                $rows[] = self::export_excl($row, $userid);
            }
            self::export_section($writer, 'exclusions', $rows);

            // Actions this user performed on other learners' records: what was done and when, not who it was about.
            $actions = [];
            $select = 'courseid = :courseid AND actorid = :actorid AND userid <> :userid';
            $params = ['courseid' => $courseid, 'actorid' => $userid, 'userid' => $userid];
            foreach ($DB->get_records_select('local_attendancecatchup_log', $select, $params, 'id ASC') as $row) {
                $actions[] = [
                    'type' => get_string('privacy:path:audit', 'local_attendancecatchup'),
                    'session' => self::session_label((int) $row->sessionid),
                    'action' => self::action_label((string) $row->action),
                    'initiator' => self::initiator_label((string) $row->initiator),
                    'reason' => (string) $row->reason,
                    'timecreated' => transform::datetime($row->timecreated),
                ];
            }
            foreach ($DB->get_records_select('local_attendancecatchup_excl', $select, $params, 'id ASC') as $row) {
                $actions[] = [
                    'type' => get_string('privacy:path:exclusions', 'local_attendancecatchup'),
                    'session' => self::session_label((int) $row->sessionid),
                    'action' => get_string('action:excluded', 'local_attendancecatchup'),
                    'reason' => (string) $row->reason,
                    'timecreated' => transform::datetime($row->timecreated),
                ];
            }
            $mine = ['courseid' => $courseid, 'usermodified' => $userid];
            foreach ($DB->get_records('local_attendancecatchup_map', $mine, 'id ASC') as $row) {
                $actions[] = [
                    'type' => get_string('privacy:path:mappings', 'local_attendancecatchup'),
                    'session' => self::session_label((int) $row->sessionid),
                    'timemodified' => transform::datetime($row->timemodified),
                ];
            }
            self::export_section($writer, 'actions', $actions);
        }
    }

    /**
     * Write one section of a course's export under "Attendance catch-up", if it has rows.
     *
     * @param \core_privacy\local\request\content_writer $writer
     * @param string $section states, audit, exclusions or actions
     * @param array $rows
     */
    protected static function export_section($writer, string $section, array $rows): void {
        if (!$rows) {
            return;
        }
        $path = [
            get_string('pluginname', 'local_attendancecatchup'),
            get_string('privacy:path:' . $section, 'local_attendancecatchup'),
        ];
        $writer->export_data($path, (object) [$section => $rows]);
    }

    /**
     * One state row for export.
     *
     * @param stdClass $row
     * @return array
     */
    protected static function export_state(stdClass $row): array {
        $outcome = (string) $row->outcome;
        $sm = get_string_manager();
        return [
            'session' => self::session_label((int) $row->sessionid),
            'outcome' => $sm->string_exists('outcome:' . $outcome, 'local_attendancecatchup')
                ? get_string('outcome:' . $outcome, 'local_attendancecatchup') : $outcome,
            'flag' => ($row->flag && $sm->string_exists('flag:' . $row->flag, 'local_attendancecatchup'))
                ? get_string('flag:' . $row->flag, 'local_attendancecatchup') : (string) $row->flag,
            'reason' => (string) $row->reason,
            'lastchecked' => $row->lastchecked ? transform::datetime($row->lastchecked) : '',
        ];
    }

    /**
     * One audit row about the user for export.
     *
     * @param stdClass $row
     * @param int $userid the exported user
     * @return array
     */
    protected static function export_log(stdClass $row, int $userid): array {
        return [
            'session' => self::session_label((int) $row->sessionid),
            'action' => self::action_label((string) $row->action),
            'prevstatusid' => (int) $row->prevstatusid,
            'newstatusid' => (int) $row->newstatusid,
            'mapversion' => (int) $row->mapversion,
            'evidence' => (string) $row->evidence,
            'initiator' => self::initiator_label((string) $row->initiator),
            'actedbyyou' => transform::yesno((int) $row->actorid === $userid),
            'reason' => (string) $row->reason,
            'timecreated' => transform::datetime($row->timecreated),
        ];
    }

    /**
     * One exclusion row about the user for export.
     *
     * @param stdClass $row
     * @param int $userid the exported user
     * @return array
     */
    protected static function export_excl(stdClass $row, int $userid): array {
        return [
            'session' => self::session_label((int) $row->sessionid),
            'reason' => (string) $row->reason,
            'actedbyyou' => transform::yesno((int) $row->actorid === $userid),
            'timecreated' => transform::datetime($row->timecreated),
        ];
    }

    /**
     * A session's date for export, or its id when the session no longer exists.
     *
     * @param int $sessionid
     * @return string
     */
    protected static function session_label(int $sessionid): string {
        $session = attendance_adapter::get_session($sessionid);
        if (!$session) {
            return (string) $sessionid;
        }
        return transform::datetime($session->sessdate);
    }

    /**
     * Human-readable audit action.
     *
     * @param string $action
     * @return string
     */
    protected static function action_label(string $action): string {
        if (get_string_manager()->string_exists('action:' . $action, 'local_attendancecatchup')) {
            return get_string('action:' . $action, 'local_attendancecatchup');
        }
        return $action;
    }

    /**
     * Human-readable initiator.
     *
     * @param string $initiator
     * @return string
     */
    protected static function initiator_label(string $initiator): string {
        if (get_string_manager()->string_exists('initiator:' . $initiator, 'local_attendancecatchup')) {
            return get_string('initiator:' . $initiator, 'local_attendancecatchup');
        }
        return $initiator;
    }

    /**
     * Delete every learner record of a course context; staff traces on the configuration are cleared.
     *
     * @param context $context
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        global $DB;
        if (!$context instanceof context_course) {
            return;
        }
        $courseid = (int) $context->instanceid;
        foreach (self::LEARNER_TABLES as $table) {
            $DB->delete_records($table, ['courseid' => $courseid]);
        }
        $DB->set_field('local_attendancecatchup_map', 'usermodified', 0, ['courseid' => $courseid]);
    }

    /**
     * Delete one user's data in the approved course contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_course) {
                self::delete_users_in_course((int) $context->instanceid, [$userid]);
            }
        }
    }

    /**
     * Delete the data of several users in one course context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof context_course) {
            return;
        }
        $userids = array_map('intval', $userlist->get_userids());
        if ($userids) {
            self::delete_users_in_course((int) $context->instanceid, $userids);
        }
    }

    /**
     * Delete users' learner rows in a course and clear them as actors on other learners' rows.
     *
     * @param int $courseid
     * @param int[] $userids
     */
    protected static function delete_users_in_course(int $courseid, array $userids): void {
        global $DB;
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = array_merge(['courseid' => $courseid], $inparams);
        foreach (self::LEARNER_TABLES as $table) {
            $DB->delete_records_select($table, "courseid = :courseid AND userid $insql", $params);
        }
        foreach (self::ACTOR_FIELDS as $table => $field) {
            $DB->set_field_select($table, $field, 0, "courseid = :courseid AND {$field} $insql", $params);
        }
    }
}
