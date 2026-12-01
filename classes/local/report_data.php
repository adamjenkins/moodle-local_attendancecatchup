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

namespace local_attendancecatchup\local;

use context_course;
use stdClass;

/**
 * Data for the course report, its audit view, the exports and the learner's own page.
 *
 * Every value in a built row is plain text (never HTML), so the same row serves the HTML table
 * (escaped with s() at the sink) and the dataformat download. Attendance tables are only read here.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_data {
    /** Rows per page in the HTML view. */
    public const PAGESIZE = 50;

    /** Outcome filter value: any learner whose state carries a review flag. */
    public const OUTCOME_FLAGGED = 'flagged';

    /** @var stdClass the course */
    protected $course;

    /** @var context_course */
    protected $context;

    /** @var int the user looking at the report */
    protected $viewerid;

    /** @var int session filter, 0 = all */
    protected $sessionid = 0;

    /** @var int group filter, 0 = all the viewer may see */
    protected $groupid = 0;

    /** @var int learner filter, 0 = all */
    protected $userid = 0;

    /** @var string outcome filter (report view), '' = all */
    protected $outcome = '';

    /** @var string action filter (audit view), '' = all */
    protected $action = '';

    /** @var int[]|null group ids the viewer is limited to, null when not limited */
    protected $allowedgroups = null;

    /** @var stdClass[]|null mapped sessions, keyed by session id */
    protected $sessions = null;

    /** @var stdClass[] status records by id */
    protected $statuses = [];

    /** @var string[] user full names by id */
    protected $names = [];

    /** @var array requirement rows by map id */
    protected $reqs = [];

    /**
     * Set up the report for one viewer.
     *
     * @param stdClass $course
     * @param context_course $context
     * @param int $viewerid the user looking at the report (group visibility is theirs)
     * @param array $filters sessionid, groupid, userid, outcome, action
     */
    public function __construct(stdClass $course, context_course $context, int $viewerid, array $filters = []) {
        $this->course = $course;
        $this->context = $context;
        $this->viewerid = $viewerid;

        // Attendance applies its activity's group mode (forced by the course when set), so restrict the viewer
        // to their own groups if ANY Attendance activity of the course uses separate groups.
        $separate = false;
        foreach (get_fast_modinfo($course)->get_instances_of('attendance') as $attcm) {
            if ((int) groups_get_activity_groupmode($attcm, $course) === SEPARATEGROUPS) {
                $separate = true;
                break;
            }
        }
        if ($separate && !has_capability('moodle/site:accessallgroups', $context, $viewerid)) {
            $this->allowedgroups = array_map('intval', array_keys(groups_get_all_groups($course->id, $viewerid, 0, 'g.id')));
        }

        $sessionid = (int) ($filters['sessionid'] ?? 0);
        if ($sessionid && isset($this->get_sessions()[$sessionid])) {
            $this->sessionid = $sessionid;
        }
        $groupid = (int) ($filters['groupid'] ?? 0);
        if ($groupid && isset($this->get_group_options()[$groupid])) {
            $this->groupid = $groupid;
        }
        $this->userid = max(0, (int) ($filters['userid'] ?? 0));
        $outcome = (string) ($filters['outcome'] ?? '');
        if ($outcome !== '' && isset(self::get_outcome_options()[$outcome])) {
            $this->outcome = $outcome;
        }
        $action = (string) ($filters['action'] ?? '');
        if ($action !== '' && isset(self::get_action_options()[$action])) {
            $this->action = $action;
        }
    }

    /**
     * The filters in force after validation, for building URLs.
     *
     * @return array sessionid, groupid, userid, outcome, action
     */
    public function get_filters(): array {
        return [
            'sessionid' => $this->sessionid,
            'groupid' => $this->groupid,
            'userid' => $this->userid,
            'outcome' => $this->outcome,
            'action' => $this->action,
        ];
    }

    /**
     * Turn formatted (HTML-safe) text into plain text.
     *
     * @param string $formatted
     * @return string
     */
    public static function plain(string $formatted): string {
        // Strip tags again after decoding, so "&lt;script&gt;" typed into a name cannot become markup in an
        // HTML or PDF download (those writers print cells raw).
        return trim(strip_tags(html_entity_decode(strip_tags($formatted), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * The course week a date falls in, counted in civil days from the course start, or null before the start.
     *
     * A week is a display aid only; sessions are always identified by their id.
     *
     * @param stdClass $course
     * @param int $time
     * @return int|null
     */
    public static function get_week(stdClass $course, int $time): ?int {
        $start = (int) ($course->startdate ?? 0);
        if ($start <= 0 || $time < $start) {
            return null;
        }
        $tz = \core_date::get_user_timezone_object();
        $from = (new \DateTimeImmutable('@' . $start))->setTimezone($tz)->setTime(0, 0);
        $to = (new \DateTimeImmutable('@' . $time))->setTimezone($tz)->setTime(0, 0);
        return intdiv((int) $from->diff($to)->days, 7) + 1;
    }

    /**
     * The mapped sessions of the course, oldest first, with display labels.
     *
     * @return stdClass[] keyed by session id: the attendance_sessions row plus map, week, datetext, label
     */
    public function get_sessions(): array {
        if ($this->sessions !== null) {
            return $this->sessions;
        }
        $this->sessions = [];
        if (!attendance_adapter::is_available()) {
            return $this->sessions;
        }
        $maps = mapping::get_course_mappings((int) $this->course->id);
        if (!$maps) {
            return $this->sessions;
        }
        $all = attendance_adapter::get_course_sessions((int) $this->course->id);
        $activities = [];
        foreach ($all as $session) {
            $activities[(int) $session->attendanceid] = true;
        }
        foreach ($all as $id => $session) {
            if (!isset($maps[(int) $id])) {
                continue;
            }
            $session->map = $maps[(int) $id];
            self::label_session($this->course, $session, count($activities) > 1);
            $this->sessions[(int) $id] = $session;
        }
        return $this->sessions;
    }

    /**
     * Add week, datetext and label to a session record.
     *
     * @param stdClass $course
     * @param stdClass $session attendance_sessions row (attendancename used when $withactivity)
     * @param bool $withactivity add the Attendance activity's name (when the course has several)
     */
    public static function label_session(stdClass $course, stdClass $session, bool $withactivity = false): void {
        $session->week = self::get_week($course, (int) $session->sessdate);
        $session->datetext = userdate((int) $session->sessdate, get_string('strftimedatetimeshort', 'langconfig'));
        $session->weektext = $session->week ? get_string('weekn', 'local_attendancecatchup', $session->week) : '';
        $label = $session->week
            ? get_string('sessionlabel', 'local_attendancecatchup', (object) ['week' => $session->weektext,
                'date' => $session->datetext])
            : $session->datetext;
        if (!empty($session->groupid)) {
            $group = groups_get_group((int) $session->groupid, 'id, name');
            if ($group) {
                $groupname = format_string($group->name, true, ['context' => context_course::instance($course->id)]);
                $label = get_string('sessionlabelgroup', 'local_attendancecatchup', (object) [
                    'label' => $label,
                    'group' => self::plain($groupname),
                ]);
            }
        }
        if ($withactivity && !empty($session->attendancename)) {
            $label = get_string('sessionlabelactivity', 'local_attendancecatchup', (object) ['label' => $label,
                'activity' => self::plain($session->attendancename)]);
        }
        $session->label = $label;
    }

    /**
     * Session filter choices.
     *
     * @return string[] session id => label
     */
    public function get_session_options(): array {
        $options = [];
        foreach ($this->get_sessions() as $id => $session) {
            $options[$id] = $session->label;
        }
        return $options;
    }

    /**
     * Group filter choices: every course group, or only the viewer's own in separate groups mode.
     *
     * @return string[] group id => name
     */
    public function get_group_options(): array {
        $groups = groups_get_all_groups($this->course->id, 0, 0, 'g.id, g.name');
        $options = [];
        foreach ($groups as $group) {
            if ($this->allowedgroups !== null && !in_array((int) $group->id, $this->allowedgroups, true)) {
                continue;
            }
            $options[(int) $group->id] = self::plain(format_string($group->name, true, ['context' => $this->context]));
        }
        return $options;
    }

    /**
     * Outcome filter choices.
     *
     * @return string[] value => label
     */
    public static function get_outcome_options(): array {
        $options = [self::OUTCOME_FLAGGED => get_string('outcomeflagged', 'local_attendancecatchup')];
        foreach (
            [engine::PENDING, engine::INCOMPLETE, engine::CAUGHTUP, engine::EXCLUDED, engine::SUPERSEDED,
                engine::PASTDEADLINE, engine::TIMINGREVIEW, engine::INVALID, engine::NOTABSENT, engine::NOTENDED,
                engine::INELIGIBLE, engine::UNMARKED, engine::LOCKED, engine::ERROR] as $outcome
        ) {
            $options[$outcome] = get_string('outcome:' . $outcome, 'local_attendancecatchup');
        }
        return $options;
    }

    /**
     * Action filter choices for the audit view.
     *
     * @return string[] value => label
     */
    public static function get_action_options(): array {
        $options = [];
        foreach (['caughtup', 'superseded', 'evidencereset', 'excluded', 'included', 'resumed'] as $action) {
            $options[$action] = get_string('action:' . $action, 'local_attendancecatchup');
        }
        return $options;
    }

    /**
     * Whether the viewer may see every one of these learners (group visibility).
     *
     * @param int[] $userids
     * @return bool
     */
    public function can_see_all(array $userids): bool {
        foreach ($userids as $userid) {
            if (!$this->can_see_user((int) $userid)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the viewer may see a learner at all (separate groups: only learners in the viewer's own groups).
     *
     * @param int $userid
     * @return bool
     */
    public function can_see_user(int $userid): bool {
        if ($this->allowedgroups === null) {
            return true;
        }
        foreach ($this->allowedgroups as $groupid) {
            if (groups_is_member($groupid, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * SQL restricting a learner column to the group filter and the viewer's group visibility.
     *
     * @param string $usercol
     * @return array [sql, params]
     */
    protected function group_sql(string $usercol): array {
        global $DB;
        if ($this->groupid) {
            return ["EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = $usercol AND gm.groupid = :fgroupid)",
                ['fgroupid' => $this->groupid]];
        }
        if ($this->allowedgroups === null) {
            return ['1 = 1', []];
        }
        if (!$this->allowedgroups) {
            return ['1 = 0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($this->allowedgroups, SQL_PARAMS_NAMED, 'fgrp');
        return ["EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = $usercol AND gm.groupid $insql)", $params];
    }

    /**
     * FROM and WHERE of the report rows: the newest attendance_log row of every learner of every mapped session.
     *
     * @param bool $withlearner apply the learner filter
     * @param bool $withoutcome apply the outcome filter
     * @return array [from, where, params]
     */
    protected function rows_sql(bool $withlearner = true, bool $withoutcome = true): array {
        $from = "{attendance_log} l
                 JOIN {local_attendancecatchup_map} m ON m.sessionid = l.sessionid
                 JOIN {attendance_sessions} ses ON ses.id = l.sessionid
                 JOIN {user} u ON u.id = l.studentid
            LEFT JOIN {local_attendancecatchup_state} st ON st.sessionid = l.sessionid AND st.userid = l.studentid
            LEFT JOIN {local_attendancecatchup_excl} e ON e.sessionid = l.sessionid AND e.userid = l.studentid";
        $where = ["m.courseid = :courseid", "u.deleted = 0",
            "NOT EXISTS (SELECT 1 FROM {attendance_log} l2
                          WHERE l2.sessionid = l.sessionid AND l2.studentid = l.studentid AND l2.id > l.id)"];
        $params = ['courseid' => (int) $this->course->id];
        if ($this->sessionid) {
            $where[] = 'l.sessionid = :fsessionid';
            $params['fsessionid'] = $this->sessionid;
        }
        if ($withlearner && $this->userid) {
            $where[] = 'l.studentid = :fuserid';
            $params['fuserid'] = $this->userid;
        }
        [$gsql, $gparams] = $this->group_sql('l.studentid');
        $where[] = $gsql;
        $params += $gparams;
        if ($withoutcome && $this->outcome !== '') {
            if ($this->outcome === self::OUTCOME_FLAGGED) {
                $where[] = 'st.flag IS NOT NULL';
            } else if ($this->outcome === engine::PENDING) {
                $where[] = '(st.id IS NULL OR st.outcome = :foutcome)';
                $params['foutcome'] = $this->outcome;
            } else if ($this->outcome === engine::EXCLUDED) {
                $where[] = '(e.id IS NOT NULL OR st.outcome = :foutcome)';
                $params['foutcome'] = $this->outcome;
            } else {
                $where[] = 'st.outcome = :foutcome';
                $params['foutcome'] = $this->outcome;
            }
        }
        return [$from, implode(' AND ', $where), $params];
    }

    /**
     * The full report query.
     *
     * @return array [sql, params]
     */
    protected function rows_select(): array {
        [$from, $where, $params] = $this->rows_sql();
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
        $sql = "SELECT l.id AS logid, l.sessionid, l.studentid AS userid, l.statusid, m.id AS mapid,
                       m.version AS mapversion, ses.sessdate, st.outcome, st.flag, st.reason, st.lastchecked,
                       e.id AS exclid, e.reason AS exclreason, e.actorid AS exclactorid, e.timecreated AS excltime,
                       cu.mapversion AS cuversion $names
                  FROM $from
             LEFT JOIN {local_attendancecatchup_log} cu ON cu.id = (
                           SELECT MAX(c2.id) FROM {local_attendancecatchup_log} c2
                            WHERE c2.sessionid = l.sessionid AND c2.userid = l.studentid AND c2.action = :caughtup)
                 WHERE $where
              ORDER BY ses.sessdate ASC, ses.id ASC, u.lastname ASC, u.firstname ASC, u.id ASC";
        $params['caughtup'] = 'caughtup';
        return [$sql, $params];
    }

    /**
     * How many report rows match the filters.
     *
     * @return int
     */
    public function count_rows(): int {
        global $DB;
        if (!$this->get_sessions()) {
            return 0;
        }
        [$from, $where, $params] = $this->rows_sql();
        return (int) $DB->count_records_sql("SELECT COUNT(1) FROM $from WHERE $where", $params);
    }

    /**
     * One page of report rows.
     *
     * @param int $page 0-based
     * @param int $perpage
     * @return stdClass[]
     */
    public function get_rows(int $page = 0, int $perpage = self::PAGESIZE): array {
        global $DB;
        if (!$this->get_sessions()) {
            return [];
        }
        [$sql, $params] = $this->rows_select();
        $rows = [];
        foreach ($DB->get_records_sql($sql, $params, max(0, $page) * $perpage, $perpage) as $record) {
            $rows[] = $this->build_row($record);
        }
        return $rows;
    }

    /**
     * Every report row matching the filters, one at a time (for the download).
     *
     * @return \Generator of stdClass
     */
    public function iterate_rows(): \Generator {
        global $DB;
        if (!$this->get_sessions()) {
            return;
        }
        [$sql, $params] = $this->rows_select();
        $rs = $DB->get_recordset_sql($sql, $params);
        try {
            foreach ($rs as $record) {
                yield $this->build_row($record);
            }
        } finally {
            $rs->close();
        }
    }

    /**
     * Learners who appear in the report (for the learner filter), within the session and group filters.
     *
     * @return string[] user id => full name
     */
    public function get_learner_options(): array {
        global $DB;
        if (!$this->get_sessions()) {
            return [];
        }
        [$from, $where, $params] = $this->rows_sql(false, false);
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
        $sql = "SELECT DISTINCT u.id $names
                  FROM $from
                 WHERE $where
              ORDER BY u.lastname ASC, u.firstname ASC, u.id ASC";
        $options = [];
        foreach ($DB->get_records_sql($sql, $params) as $user) {
            $options[(int) $user->id] = fullname($user, has_capability('moodle/site:viewfullnames', $this->context));
        }
        return $options;
    }

    /**
     * A status as text: description and acronym.
     *
     * Reads the status by id so that a status deleted since still has a name in the audit.
     *
     * @param int $statusid
     * @return string
     */
    public function status_text(int $statusid): string {
        global $DB;
        if ($statusid <= 0) {
            return get_string('nochange', 'local_attendancecatchup');
        }
        if (!array_key_exists($statusid, $this->statuses)) {
            $this->statuses[$statusid] = $DB->get_record(
                'attendance_statuses',
                ['id' => $statusid],
                'id, acronym, description'
            ) ?: null;
        }
        $status = $this->statuses[$statusid];
        if (!$status) {
            return get_string('unknownstatus', 'local_attendancecatchup', $statusid);
        }
        return get_string('statuslabel', 'local_attendancecatchup', (object) [
            'acronym' => self::plain(format_string($status->acronym, true, ['context' => $this->context])),
            'description' => self::plain(format_string($status->description, true, ['context' => $this->context])),
        ]);
    }

    /**
     * A user's full name (cached), or '' for id 0.
     *
     * @param int $userid
     * @return string
     */
    protected function user_name(int $userid): string {
        if ($userid <= 0) {
            return '';
        }
        if (!isset($this->names[$userid])) {
            $user = \core_user::get_user($userid);
            $this->names[$userid] = $user ? fullname($user, has_capability('moodle/site:viewfullnames', $this->context)) : '';
        }
        return $this->names[$userid];
    }

    /**
     * A completion state as text.
     *
     * @param int $state completion state constant
     * @return string
     */
    public static function state_text(int $state): string {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        switch ($state) {
            case COMPLETION_COMPLETE:
                return get_string('state:complete', 'local_attendancecatchup');
            case COMPLETION_COMPLETE_PASS:
                return get_string('state:completepass', 'local_attendancecatchup');
            case COMPLETION_COMPLETE_FAIL:
            case COMPLETION_COMPLETE_FAIL_HIDDEN:
                return get_string('state:completefail', 'local_attendancecatchup');
        }
        return get_string('state:incomplete', 'local_attendancecatchup');
    }

    /**
     * Reasons stored as JSON [[identifier, a], ...] as text.
     *
     * @param string|null $json
     * @return string
     */
    public static function reason_text(?string $json): string {
        if ($json === null || $json === '') {
            return '';
        }
        $reasons = json_decode($json, true);
        if (!is_array($reasons)) {
            return '';
        }
        $texts = [];
        $sm = get_string_manager();
        foreach ($reasons as $reason) {
            if (!is_array($reason) || !isset($reason[0]) || !is_string($reason[0])) {
                continue;
            }
            $key = 'problem:' . $reason[0];
            if ($sm->string_exists($key, 'local_attendancecatchup')) {
                $a = $reason[1] ?? null;
                $texts[] = get_string($key, 'local_attendancecatchup', is_scalar($a) ? self::plain((string) $a) : null);
            }
        }
        return implode(' ', $texts);
    }

    /**
     * An outcome as text.
     *
     * @param string|null $outcome
     * @return string
     */
    public static function outcome_text(?string $outcome): string {
        $outcome = $outcome ?: engine::PENDING;
        if (get_string_manager()->string_exists('outcome:' . $outcome, 'local_attendancecatchup')) {
            return get_string('outcome:' . $outcome, 'local_attendancecatchup');
        }
        return $outcome;
    }

    /**
     * A review flag as text.
     *
     * @param string|null $flag
     * @return string
     */
    public static function flag_text(?string $flag): string {
        if ($flag === null || $flag === '') {
            return '';
        }
        if (get_string_manager()->string_exists('flag:' . $flag, 'local_attendancecatchup')) {
            return get_string('flag:' . $flag, 'local_attendancecatchup');
        }
        return $flag;
    }

    /**
     * The name of a required activity as plain text.
     *
     * @param int $cmid
     * @param string $formattedname '' when the activity no longer exists
     * @return string
     */
    protected static function activity_name(int $cmid, string $formattedname): string {
        if ($formattedname !== '') {
            return self::plain($formattedname);
        }
        return get_string('missingactivity', 'local_attendancecatchup', $cmid);
    }

    /**
     * The requirements of a mapping (cached).
     *
     * @param int $mapid
     * @return stdClass[]
     */
    protected function get_requirements(int $mapid): array {
        if (!isset($this->reqs[$mapid])) {
            $this->reqs[$mapid] = mapping::get_requirements($mapid);
        }
        return $this->reqs[$mapid];
    }

    /**
     * Build one report row from a query record.
     *
     * @param stdClass $record
     * @return stdClass plain-text values
     */
    protected function build_row(stdClass $record): stdClass {
        $sessions = $this->get_sessions();
        $session = $sessions[(int) $record->sessionid] ?? null;
        $reqs = $this->get_requirements((int) $record->mapid);
        $check = requirements::check((int) $this->course->id, $reqs, (int) $record->userid);

        $requirements = [];
        $outstanding = [];
        foreach ($check->items as $item) {
            $name = self::activity_name((int) $item->cmid, (string) $item->name);
            $text = get_string('requirementstate', 'local_attendancecatchup', (object) [
                'name' => $name,
                'state' => self::state_text((int) $item->state),
            ]);
            $requirements[] = $text;
            if (!$item->met) {
                $outstanding[] = $name;
            }
        }

        $outcome = $record->outcome ?: engine::PENDING;
        $excluded = !empty($record->exclid);
        $earlier = $record->cuversion !== null && (int) $record->cuversion < (int) $record->mapversion;

        return (object) [
            'userid' => (int) $record->userid,
            'fullname' => fullname($record, has_capability('moodle/site:viewfullnames', $this->context)),
            'sessionid' => (int) $record->sessionid,
            'sessdate' => (int) $record->sessdate,
            'sessiondate' => $session->datetext ?? userdate(
                (int) $record->sessdate,
                get_string('strftimedatetimeshort', 'langconfig')
            ),
            'week' => $session->week ?? null,
            'weektext' => $session->weektext ?? '',
            'sessionlabel' => $session->label ?? '',
            'mapid' => (int) $record->mapid,
            'statusid' => (int) $record->statusid,
            'status' => $this->status_text((int) $record->statusid),
            'requirements' => $requirements,
            'requirementstext' => implode('; ', $requirements),
            'outstandingcount' => count($outstanding),
            'outstanding' => $outstanding,
            'outstandingtext' => implode('; ', $outstanding),
            'lastchecked' => (int) $record->lastchecked,
            'lastcheckedtext' => $record->lastchecked ? userdate(
                (int) $record->lastchecked,
                get_string('strftimedatetimeshort', 'langconfig')
            ) : get_string('never'),
            'outcome' => $outcome,
            'outcometext' => self::outcome_text($outcome),
            'flag' => $record->flag,
            'flagtext' => self::flag_text($record->flag),
            'reasontext' => self::reason_text($record->reason),
            'excluded' => $excluded,
            'exclreason' => $excluded ? (string) $record->exclreason : '',
            'exclby' => $excluded ? $this->user_name((int) $record->exclactorid) : '',
            'excltime' => $excluded ? userdate((int) $record->excltime, get_string('strftimedatetimeshort', 'langconfig')) : '',
            'earlierversion' => $earlier,
            'earlierversiontext' => $earlier ? get_string('earliersetup', 'local_attendancecatchup') : '',
            'canresume' => $excluded || $outcome === engine::SUPERSEDED || !empty($record->flag),
        ];
    }

    /**
     * Download column headers of the report.
     *
     * @return string[] key => header
     */
    public static function get_export_columns(): array {
        $columns = [];
        foreach (
            ['userid', 'fullname', 'sessionid', 'sessiondate', 'week', 'status', 'requirements', 'outstandingcount',
                'outstanding', 'lastchecked', 'outcome', 'flag', 'reason', 'exclreason', 'exclby', 'excltime',
                'earlierversion'] as $key
        ) {
            $columns[$key] = get_string('col:' . $key, 'local_attendancecatchup');
        }
        return $columns;
    }

    /**
     * A report row as download values, in the order of get_export_columns().
     *
     * @param stdClass $row from build_row()
     * @return array
     */
    public static function export_row(stdClass $row): array {
        return array_map([self::class, 'safe_cell'], [
            $row->userid,
            $row->fullname,
            $row->sessionid,
            $row->sessiondate,
            $row->weektext,
            $row->status,
            $row->requirementstext,
            $row->outstandingcount,
            $row->outstandingtext,
            $row->lastcheckedtext,
            $row->outcometext,
            $row->flagtext,
            $row->reasontext,
            $row->exclreason,
            $row->exclby,
            $row->excltime,
            $row->earlierversiontext,
        ]);
    }

    /**
     * One download cell, neutralised against spreadsheet formula injection.
     *
     * A text that a spreadsheet would read as a formula (starting with =, +, -, @, a tab or a carriage return)
     * gets a leading apostrophe, as local_attendancezoomimport and mod_trackedvideo do. Numbers are left alone.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function safe_cell($value) {
        if (!is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /**
     * FROM and WHERE of the audit view.
     *
     * @return array [from, where, params]
     */
    protected function audit_sql(): array {
        $from = "{local_attendancecatchup_log} a
                 JOIN {user} u ON u.id = a.userid";
        $where = ['a.courseid = :courseid'];
        $params = ['courseid' => (int) $this->course->id];
        if ($this->sessionid) {
            $where[] = 'a.sessionid = :fsessionid';
            $params['fsessionid'] = $this->sessionid;
        }
        if ($this->userid) {
            $where[] = 'a.userid = :fuserid';
            $params['fuserid'] = $this->userid;
        }
        if ($this->action !== '') {
            $where[] = 'a.action = :faction';
            $params['faction'] = $this->action;
        }
        [$gsql, $gparams] = $this->group_sql('a.userid');
        $where[] = $gsql;
        $params += $gparams;
        return [$from, implode(' AND ', $where), $params];
    }

    /**
     * The audit query.
     *
     * @return array [sql, params]
     */
    protected function audit_select(): array {
        [$from, $where, $params] = $this->audit_sql();
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
        $sql = "SELECT a.id, a.mapid, a.sessionid, a.userid, a.action, a.prevstatusid, a.newstatusid, a.mapversion,
                       a.evidence, a.initiator, a.actorid, a.reason, a.timecreated $names
                  FROM $from
                 WHERE $where
              ORDER BY a.timecreated DESC, a.id DESC";
        return [$sql, $params];
    }

    /**
     * How many audit rows match the filters.
     *
     * @return int
     */
    public function count_audit(): int {
        global $DB;
        [$from, $where, $params] = $this->audit_sql();
        return (int) $DB->count_records_sql("SELECT COUNT(1) FROM $from WHERE $where", $params);
    }

    /**
     * One page of audit rows.
     *
     * @param int $page 0-based
     * @param int $perpage
     * @return stdClass[]
     */
    public function get_audit_rows(int $page = 0, int $perpage = self::PAGESIZE): array {
        global $DB;
        [$sql, $params] = $this->audit_select();
        $rows = [];
        foreach ($DB->get_records_sql($sql, $params, max(0, $page) * $perpage, $perpage) as $record) {
            $rows[] = $this->build_audit_row($record);
        }
        return $rows;
    }

    /**
     * Every audit row matching the filters, one at a time (for the download).
     *
     * @return \Generator of stdClass
     */
    public function iterate_audit_rows(): \Generator {
        global $DB;
        [$sql, $params] = $this->audit_select();
        $rs = $DB->get_recordset_sql($sql, $params);
        try {
            foreach ($rs as $record) {
                yield $this->build_audit_row($record);
            }
        } finally {
            $rs->close();
        }
    }

    /**
     * The evidence JSON of an audit row as text: each activity, its observed state and completion time.
     *
     * @param string|null $json
     * @return string
     */
    public function evidence_text(?string $json): string {
        if ($json === null || $json === '') {
            return '';
        }
        $evidence = json_decode($json, true);
        if (!is_array($evidence) || empty($evidence['requirements']) || !is_array($evidence['requirements'])) {
            return '';
        }
        $modinfo = get_fast_modinfo($this->course);
        $texts = [];
        foreach ($evidence['requirements'] as $item) {
            if (!is_array($item) || !isset($item['cmid'])) {
                continue;
            }
            $cmid = (int) $item['cmid'];
            $cm = $modinfo->cms[$cmid] ?? null;
            $a = (object) [
                'name' => self::activity_name($cmid, $cm ? $cm->get_formatted_name() : ''),
                'state' => self::state_text((int) ($item['state'] ?? 0)),
                'time' => !empty($item['timemodified'])
                    ? userdate((int) $item['timemodified'], get_string('strftimedatetimeshort', 'langconfig')) : '',
            ];
            $texts[] = $a->time !== ''
                ? get_string('evidenceitem', 'local_attendancecatchup', $a)
                : get_string('evidenceitemnotime', 'local_attendancecatchup', $a);
        }
        return implode('; ', $texts);
    }

    /**
     * Build one audit row from a query record.
     *
     * @param stdClass $record
     * @return stdClass plain-text values
     */
    protected function build_audit_row(stdClass $record): stdClass {
        $sessions = $this->get_sessions();
        $session = $sessions[(int) $record->sessionid] ?? null;
        if (!$session) {
            $session = attendance_adapter::is_available() ? attendance_adapter::get_session((int) $record->sessionid) : null;
            if ($session) {
                self::label_session($this->course, $session);
            }
        }
        $action = (string) $record->action;
        $actiontext = get_string_manager()->string_exists('action:' . $action, 'local_attendancecatchup')
            ? get_string('action:' . $action, 'local_attendancecatchup') : $action;
        $initiator = (string) $record->initiator;
        $initiatortext = get_string_manager()->string_exists('initiator:' . $initiator, 'local_attendancecatchup')
            ? get_string('initiator:' . $initiator, 'local_attendancecatchup') : $initiator;
        return (object) [
            'id' => (int) $record->id,
            'userid' => (int) $record->userid,
            'fullname' => fullname($record, has_capability('moodle/site:viewfullnames', $this->context)),
            'sessionid' => (int) $record->sessionid,
            'sessiondate' => $session->datetext
                ?? get_string('deletedsession', 'local_attendancecatchup', (int) $record->sessionid),
            'weektext' => $session->weektext ?? '',
            'action' => $action,
            'actiontext' => $actiontext,
            'prevstatus' => $this->status_text((int) $record->prevstatusid),
            'newstatus' => $this->status_text((int) $record->newstatusid),
            'mapversion' => (int) $record->mapversion,
            'evidencetext' => $this->evidence_text($record->evidence),
            'initiatortext' => $initiatortext,
            'actorname' => $this->user_name((int) $record->actorid),
            'reason' => (string) $record->reason,
            'timecreated' => (int) $record->timecreated,
            'timetext' => userdate((int) $record->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
        ];
    }

    /**
     * Download column headers of the audit view.
     *
     * @return string[] key => header
     */
    public static function get_audit_export_columns(): array {
        $columns = [];
        foreach (
            ['userid', 'fullname', 'sessionid', 'sessiondate', 'week', 'action', 'prevstatus', 'newstatus', 'mapversion',
                'evidence', 'initiator', 'actor', 'reason', 'time'] as $key
        ) {
            $columns[$key] = get_string('col:' . $key, 'local_attendancecatchup');
        }
        return $columns;
    }

    /**
     * An audit row as download values, in the order of get_audit_export_columns().
     *
     * @param stdClass $row from build_audit_row()
     * @return array
     */
    public static function export_audit_row(stdClass $row): array {
        return array_map([self::class, 'safe_cell'], [
            $row->userid,
            $row->fullname,
            $row->sessionid,
            $row->sessiondate,
            $row->weektext,
            $row->actiontext,
            $row->prevstatus,
            $row->newstatus,
            $row->mapversion,
            $row->evidencetext,
            $row->initiatortext,
            $row->actorname,
            $row->reason,
            $row->timetext,
        ]);
    }

    /**
     * The learner's own catch-up sessions, for the "My catch-up" page. Never anyone else's data.
     *
     * A session is listed when its mapping is enabled, it has ended, and the learner's attendance is the
     * mapping's Absent status, or this plugin changed it to Caught Up.
     *
     * @param stdClass $course
     * @param int $userid always the current user
     * @return stdClass[] datetext, weektext, label, status, deadline (int), items[] (name, url|null, ruletext,
     *                    met, statetext), remaining (int), caughtup (bool), outcome (string)
     */
    public static function get_learner_sessions(stdClass $course, int $userid): array {
        if (!attendance_adapter::is_available()) {
            return [];
        }
        $maps = mapping::get_course_mappings((int) $course->id);
        if (!$maps) {
            return [];
        }
        $modinfo = get_fast_modinfo($course, $userid);
        $sessions = attendance_adapter::get_course_sessions((int) $course->id);
        $result = [];
        foreach ($sessions as $sessionid => $session) {
            $map = $maps[(int) $sessionid] ?? null;
            if (!$map || empty($map->enabled) || !attendance_adapter::has_ended($session)) {
                continue;
            }
            $log = attendance_adapter::get_log((int) $sessionid, $userid);
            if (!$log) {
                continue;
            }
            $state = engine::get_state((int) $sessionid, $userid);
            $caughtup = $state && $state->outcome === engine::CAUGHTUP;
            if (!$caughtup && (int) $log->statusid !== (int) $map->sourcestatusid) {
                continue;
            }
            self::label_session($course, $session);
            $statuses = attendance_adapter::get_statuses($session);
            $status = $statuses[(int) $log->statusid] ?? null;

            $reqs = mapping::get_requirements((int) $map->id);
            $check = requirements::check((int) $course->id, $reqs, $userid);
            $items = [];
            $remaining = 0;
            foreach ($check->items as $item) {
                $cm = $modinfo->cms[(int) $item->cmid] ?? null;
                $url = ($cm && $cm->uservisible && $cm->url) ? $cm->url : null;
                $items[] = (object) [
                    'name' => self::activity_name((int) $item->cmid, (string) $item->name),
                    'url' => $url,
                    'ruletext' => get_string_manager()->string_exists('rule:' . $item->rule, 'local_attendancecatchup')
                        ? get_string('rule:' . $item->rule, 'local_attendancecatchup') : (string) $item->rule,
                    'met' => (bool) $item->met,
                    'statetext' => $item->met ? get_string('mydone', 'local_attendancecatchup')
                        : get_string('mynotdone', 'local_attendancecatchup'),
                ];
                if (!$item->met) {
                    $remaining++;
                }
            }

            if ($caughtup) {
                $outcome = get_string('outcome:caughtup', 'local_attendancecatchup');
            } else if ($remaining === 1) {
                $outcome = get_string('myremainingone', 'local_attendancecatchup');
            } else if ($remaining > 1) {
                $outcome = get_string('myremaining', 'local_attendancecatchup', $remaining);
            } else if ($state && $state->outcome === engine::PASTDEADLINE) {
                $outcome = get_string('outcome:pastdeadline', 'local_attendancecatchup');
            } else if (!mapping::is_automatic($map)) {
                // Requirements met, but automation is not running for this session yet: staff review it first.
                $outcome = get_string('myallmetreview', 'local_attendancecatchup');
            } else {
                $outcome = get_string('myallmet', 'local_attendancecatchup');
            }

            $result[] = (object) [
                'sessionid' => (int) $sessionid,
                'datetext' => $session->datetext,
                'weektext' => $session->weektext,
                'label' => $session->label,
                'status' => $status ? get_string('statuslabel', 'local_attendancecatchup', (object) [
                    'acronym' => self::plain(format_string($status->acronym)),
                    'description' => self::plain(format_string($status->description)),
                ]) : get_string('unknownstatus', 'local_attendancecatchup', (int) $log->statusid),
                'deadline' => (int) $map->deadline,
                'deadlinetext' => $map->deadline ? userdate((int) $map->deadline) : '',
                'items' => $items,
                'remaining' => $remaining,
                'caughtup' => $caughtup,
                'outcome' => $outcome,
            ];
        }
        return $result;
    }
}
