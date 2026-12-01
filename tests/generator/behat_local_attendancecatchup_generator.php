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
 * Behat data generator for local_attendancecatchup.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Behat entities for Attendance fixtures and catch-up mappings, backed by the PHPUnit generator.
 *
 * Sessions are referred to by their description (unique per Attendance activity), activities by name or
 * idnumber, users by username and statuses by acronym (P, L, E, A and C for the "Caught up" status that
 * every attendance setup adds).
 *
 * Example:
 *     Given the following "local_attendancecatchup > attendance setups" exist:
 *       | course | name       |
 *       | C1     | Attendance |
 *     And the following "local_attendancecatchup > sessions" exist:
 *       | attendance | description  | sessdate     |
 *       | Attendance | Week 6 class | ##-3 days##  |
 *     And the following "local_attendancecatchup > marks" exist:
 *       | session      | user     | status |
 *       | Week 6 class | student1 | A      |
 *     And the following "local_attendancecatchup > mappings" exist:
 *       | session      | activities                          | allowmanual       |
 *       | Week 6 class | Week 6 recording, Week 6 reflection | Week 6 reflection |
 *     And the following "local_attendancecatchup > completions" exist:
 *       | activity         | user     | state    |
 *       | Week 6 recording | student1 | complete |
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_attendancecatchup_generator extends behat_generator_base {
    /**
     * The entities this generator can create.
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'attendance setups' => [
                'singular' => 'attendance setup',
                'datagenerator' => 'attendance_setup',
                'required' => ['course'],
                'switchids' => ['course' => 'courseid'],
            ],
            'sessions' => [
                'singular' => 'session',
                'datagenerator' => 'session',
                'required' => ['attendance', 'description'],
                'switchids' => ['group' => 'groupid'],
            ],
            'marks' => [
                'singular' => 'mark',
                'datagenerator' => 'mark',
                'required' => ['session', 'user', 'status'],
                'switchids' => ['user' => 'userid'],
            ],
            'mappings' => [
                'singular' => 'mapping',
                'datagenerator' => 'mapping',
                'required' => ['session', 'activities'],
            ],
            'completions' => [
                'singular' => 'completion',
                'datagenerator' => 'completion',
                'required' => ['activity', 'user'],
                'switchids' => ['user' => 'userid'],
            ],
        ];
    }

    /**
     * The PHPUnit generator of this plugin.
     *
     * @return local_attendancecatchup_generator
     */
    protected function plugingenerator(): local_attendancecatchup_generator {
        return testing_util::get_data_generator()->get_plugin_generator('local_attendancecatchup');
    }

    /**
     * Create an Attendance activity with the default statuses plus "Caught up" (acronym C).
     *
     * Columns: course (shortname, required), name, idnumber, section.
     *
     * @param array $data
     */
    protected function process_attendance_setup(array $data): void {
        $activity = [];
        foreach (['name', 'idnumber', 'section'] as $field) {
            if (isset($data[$field]) && $data[$field] !== '') {
                $activity[$field] = $data[$field];
            }
        }
        $this->plugingenerator()->create_attendance_setup([
            'course' => (int) $data['courseid'],
            'attendance' => $activity,
        ]);
    }

    /**
     * Create an Attendance session.
     *
     * Columns: attendance (name or idnumber, required), description (required, used to refer to the session),
     * sessdate (timestamp, e.g. ##-3 days##; default two days ago), duration (seconds, default 3600),
     * group (group idnumber).
     *
     * @param array $data
     */
    protected function process_session(array $data): void {
        global $DB;
        $cm = $this->get_cm_by_activity_name('attendance', $data['attendance']);
        $description = trim($data['description']);
        $exists = $DB->record_exists_select(
            'attendance_sessions',
            'attendanceid = :attid AND ' . $DB->sql_compare_text('description') . ' = ' . $DB->sql_compare_text(':descr'),
            ['attid' => (int) $cm->instance, 'descr' => $description]
        );
        if ($exists) {
            throw new Exception('The Attendance activity "' . $data['attendance'] . '" already has a session "' .
                $description . '"');
        }
        $setup = (object) ['attendance' => $DB->get_record('attendance', ['id' => $cm->instance], '*', MUST_EXIST)];
        $opts = ['description' => $description, 'descriptionformat' => FORMAT_HTML];
        if (isset($data['sessdate']) && $data['sessdate'] !== '') {
            $opts['sessdate'] = (int) $data['sessdate'];
        }
        if (isset($data['duration']) && $data['duration'] !== '') {
            $opts['duration'] = (int) $data['duration'];
        }
        if (!empty($data['groupid'])) {
            $opts['groupid'] = (int) $data['groupid'];
        }
        $this->plugingenerator()->create_session($setup, $opts);
    }

    /**
     * Mark a learner in a session with a status acronym (an attendance_log fixture row).
     *
     * Columns: session (description, required), user (username, required), status (acronym, required),
     * attendance (name or idnumber, needed only when several activities have a session of that description),
     * remarks.
     *
     * @param array $data
     */
    protected function process_mark(array $data): void {
        $session = $this->find_session($data['session'], $data['attendance'] ?? '');
        $statusid = $this->find_status_id($session, $data['status']);
        $this->plugingenerator()->mark($session, (int) $data['userid'], $statusid, (string) ($data['remarks'] ?? ''));
    }

    /**
     * Create a catch-up mapping for a session through mapping::save().
     *
     * Columns: session (description, required), activities (comma-separated names or idnumbers in the session's
     * course, required), rules (comma-separated "activity:rule" pairs; rule complete, completeorfail or pass;
     * default complete), allowmanual (comma-separated activities whose manual tick is accepted), enabled (default 1),
     * confirmed (default 1; 0 leaves the mapping waiting for a reviewed run when the session has ended), notify
     * (default 0), deadline (timestamp, default none), sourcestatus and targetstatus (acronyms, default A and C),
     * attendance (only to tell apart sessions of the same description).
     *
     * @param array $data
     */
    protected function process_mapping(array $data): void {
        global $DB;
        $session = $this->find_session($data['session'], $data['attendance'] ?? '');
        $attendance = $DB->get_record('attendance', ['id' => $session->attendanceid], '*', MUST_EXIST);
        $setup = (object) [
            'attendance' => $attendance,
            'course' => get_course((int) $attendance->course),
        ];
        $generator = $this->plugingenerator();
        $generator->refresh_statuses($setup);

        $courseid = (int) $attendance->course;
        $cmids = [];
        foreach ($this->split_list($data['activities']) as $activity) {
            $cmids[$activity] = $this->find_cmid($activity, $courseid);
        }
        if (!$cmids) {
            throw new Exception('A catch-up mapping needs at least one activity');
        }

        $rules = [];
        foreach ($this->split_list($data['rules'] ?? '') as $pair) {
            $parts = explode(':', $pair, 2);
            if (count($parts) !== 2) {
                throw new Exception('Write each rule as "activity:rule", not "' . $pair . '"');
            }
            $activity = trim($parts[0]);
            if (!isset($cmids[$activity])) {
                throw new Exception('The rule names "' . $activity . '", which is not one of the mapping\'s activities');
            }
            $rules[$cmids[$activity]] = trim($parts[1]);
        }
        $allowmanual = [];
        foreach ($this->split_list($data['allowmanual'] ?? '') as $activity) {
            if (!isset($cmids[$activity])) {
                throw new Exception('allowmanual names "' . $activity . '", which is not one of the mapping\'s activities');
            }
            $allowmanual[$cmids[$activity]] = 1;
        }

        $opts = [
            'rules' => $rules,
            'allowmanual' => $allowmanual,
            'enabled' => $this->flag($data, 'enabled', 1),
            'notify' => $this->flag($data, 'notify', 0),
            'confirmed' => $this->flag($data, 'confirmed', 1),
        ];
        if (!empty($data['deadline'])) {
            $opts['deadline'] = (int) $data['deadline'];
        }
        if (!empty($data['sourcestatus'])) {
            $opts['sourcestatusid'] = $this->find_status_id($session, $data['sourcestatus']);
        }
        if (!empty($data['targetstatus'])) {
            $opts['targetstatusid'] = $this->find_status_id($session, $data['targetstatus']);
        }
        $generator->create_mapping($setup, $session, array_values($cmids), $opts);
    }

    /**
     * Set a learner's completion state of an activity through the Completion API (fires the completion event).
     *
     * Columns: activity (name or idnumber, required), user (username, required), state (complete, pass, fail or
     * incomplete; default complete), course (shortname, only to tell apart activities of the same name).
     *
     * @param array $data
     */
    protected function process_completion(array $data): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $states = [
            'complete' => COMPLETION_COMPLETE,
            'pass' => COMPLETION_COMPLETE_PASS,
            'fail' => COMPLETION_COMPLETE_FAIL,
            'incomplete' => COMPLETION_INCOMPLETE,
        ];
        $state = strtolower(trim((string) ($data['state'] ?? 'complete')));
        if (!isset($states[$state])) {
            throw new Exception('Unknown completion state "' . $state . '": use complete, pass, fail or incomplete');
        }
        $courseid = !empty($data['course']) ? (int) $this->get_course_id($data['course']) : null;
        $cmid = $this->find_cmid($data['activity'], $courseid);
        $this->plugingenerator()->set_completion($cmid, (int) $data['userid'], $states[$state]);
    }

    /**
     * Find a session by its description, optionally within one Attendance activity.
     *
     * @param string $description
     * @param string $attendance Attendance activity name or idnumber, '' for any
     * @return stdClass attendance_sessions row
     */
    protected function find_session(string $description, string $attendance): stdClass {
        global $DB;
        $where = $DB->sql_compare_text('description') . ' = ' . $DB->sql_compare_text(':descr');
        $params = ['descr' => trim($description)];
        if (trim($attendance) !== '') {
            $cm = $this->get_cm_by_activity_name('attendance', trim($attendance));
            $where .= ' AND attendanceid = :attid';
            $params['attid'] = (int) $cm->instance;
        }
        $sessions = $DB->get_records_select('attendance_sessions', $where, $params);
        if (!$sessions) {
            throw new Exception('There is no Attendance session "' . $description . '"');
        }
        if (count($sessions) > 1) {
            throw new Exception('Several Attendance sessions are called "' . $description .
                '": add an "attendance" column to say which');
        }
        return reset($sessions);
    }

    /**
     * The id of a status of a session's status set, by acronym.
     *
     * @param stdClass $session
     * @param string $acronym
     * @return int
     */
    protected function find_status_id(stdClass $session, string $acronym): int {
        global $DB;
        $id = $DB->get_field('attendance_statuses', 'id', [
            'attendanceid' => (int) $session->attendanceid,
            'setnumber' => (int) $session->statusset,
            'acronym' => trim($acronym),
            'deleted' => 0,
        ]);
        if (!$id) {
            throw new Exception('The status set of session "' . $session->description . '" has no status "' . $acronym . '"');
        }
        return (int) $id;
    }

    /**
     * Find a course module by name or idnumber, optionally within one course.
     *
     * @param string $activity
     * @param int|null $courseid
     * @return int cmid
     */
    protected function find_cmid(string $activity, ?int $courseid): int {
        global $DB;
        $activity = trim($activity);
        $params = ['idnumber' => $activity];
        $where = 'cm.idnumber = :idnumber';
        if ($courseid) {
            $where = '(' . $where . ') AND cm.course = :courseid';
            $params['courseid'] = $courseid;
        }
        $found = $DB->get_fieldset_sql("SELECT cm.id FROM {course_modules} cm WHERE $where", $params);
        if (!$found) {
            // Not an idnumber: look the name up in each course's modinfo (names live in the module tables).
            $courses = $courseid ? [$courseid] : $DB->get_fieldset_select('course', 'id', 'id <> :site', ['site' => SITEID]);
            foreach ($courses as $id) {
                foreach (get_fast_modinfo((int) $id)->get_cms() as $cm) {
                    if ($cm->name === $activity) {
                        $found[] = (int) $cm->id;
                    }
                }
            }
        }
        if (!$found) {
            throw new Exception('There is no activity called "' . $activity . '"');
        }
        if (count($found) > 1) {
            throw new Exception('Several activities are called "' . $activity . '": give a course or use an idnumber');
        }
        return (int) reset($found);
    }

    /**
     * Split a comma-separated list, dropping blanks.
     *
     * @param string $list
     * @return string[]
     */
    protected function split_list(string $list): array {
        return array_values(array_filter(array_map('trim', explode(',', $list)), fn($item) => $item !== ''));
    }

    /**
     * A 0/1 column with a default.
     *
     * @param array $data
     * @param string $field
     * @param int $default
     * @return int
     */
    protected function flag(array $data, string $field, int $default): int {
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            return $default;
        }
        return empty($data[$field]) ? 0 : 1;
    }
}
