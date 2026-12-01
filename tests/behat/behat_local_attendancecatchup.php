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
 * Behat steps for local_attendancecatchup.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

use Behat\Mink\Exception\ExpectationException;

/**
 * Behat steps for local_attendancecatchup: page names, the per-activity fields of the setup form, refused
 * access and the stored attendance status of a learner.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_attendancecatchup extends behat_base {
    /**
     * Convert page names to URLs for steps like 'When I am on the "C1" "local_attendancecatchup > Report" page'.
     *
     * Recognised page names are:
     * | Type          | identifier meaning                  | Description                              |
     * | Index         | Course shortname, fullname, idnumber | Sessions and their catch-up setups       |
     * | Report        | Course shortname, fullname, idnumber | Learners' catch-up progress               |
     * | Audit trail   | Course shortname, fullname, idnumber | The catch-up audit trail                  |
     * | My catch-up   | Course shortname, fullname, idnumber | The current learner's own progress        |
     * | Reconcile     | Course shortname, fullname, idnumber | "Reconcile all" preview of the course     |
     * | Bulk setup    | Course shortname, fullname, idnumber | Copy a setup to other sessions            |
     * | Session setup | Session description                 | The setup form of one Attendance session  |
     *
     * @param string $type identifies which type of page this is
     * @param string $identifier identifies the particular page
     * @return moodle_url the corresponding URL
     * @throws Exception with a meaningful error message if the specified page cannot be found
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        $type = core_text::strtolower(trim($type));
        if ($type === 'session setup') {
            return new moodle_url('/local/attendancecatchup/edit.php', ['sessionid' => $this->get_session_id($identifier)]);
        }
        $courseid = $this->get_course_id($identifier);
        if (!$courseid) {
            throw new Exception('There is no course "' . $identifier . '"');
        }
        switch ($type) {
            case 'index':
                return new moodle_url('/local/attendancecatchup/index.php', ['id' => $courseid]);
            case 'report':
                return new moodle_url('/local/attendancecatchup/report.php', ['id' => $courseid]);
            case 'audit trail':
                return new moodle_url('/local/attendancecatchup/report.php', ['id' => $courseid, 'view' => 'audit']);
            case 'my catch-up':
                return new moodle_url('/local/attendancecatchup/my.php', ['id' => $courseid]);
            case 'reconcile':
                return new moodle_url('/local/attendancecatchup/reconcile.php', ['id' => $courseid]);
            case 'bulk setup':
                return new moodle_url('/local/attendancecatchup/bulk.php', ['id' => $courseid]);
        }
        throw new Exception('Unrecognised local_attendancecatchup page type "' . $type . '"');
    }

    /**
     * Set one per-activity field of the catch-up setup form, finding the activity by its exact name.
     *
     * "required" is the activity's "Required" box, "rule" its rule select and "manual opt-in" the box that
     * accepts the learner's own tick. Field labels all contain the activity name, so they are located by the
     * activity's course module id rather than by label.
     *
     * @When /^I set the catch-up "(?P<field>required|rule|manual opt-in)" field of "(?P<activity>[^"]*)" to "(?P<value>[^"]*)"$/
     *
     * @param string $field required, rule or manual opt-in
     * @param string $activity the activity name, exactly as listed on the form
     * @param string $value the value, as for "I set the field"
     */
    public function i_set_the_catch_up_field_of_to(string $field, string $activity, string $value): void {
        $this->execute('behat_forms::i_set_the_field_to', [$this->catch_up_field_id($field, $activity), $value]);
    }

    /**
     * Check one per-activity field of the catch-up setup form, finding the activity by its exact name.
     *
     * @Then /^the catch-up "(?P<field>required|rule|manual opt-in)" field of "(?P<activity>[^"]*)" matches "(?P<value>[^"]*)"$/
     *
     * @param string $field required, rule or manual opt-in
     * @param string $activity the activity name, exactly as listed on the form
     * @param string $value the expected value, as for "the field ... matches value"
     */
    public function the_catch_up_field_of_matches_value(string $field, string $activity, string $value): void {
        $this->execute('behat_forms::the_field_matches_value', [$this->catch_up_field_id($field, $activity), $value]);
    }

    /**
     * Set a field of the bulk setup screen that belongs to one session, finding the session by its description.
     *
     * "source" is the session to copy from (step 1), "target" its "copy to" box (step 1), "save" the session's
     * "Save this session's setup" box and "enabled" its automation switch (step 2). Session labels show the date
     * and week, not the description, so the fields are located by session id.
     *
     * @When /^I set the catch-up bulk "(source|target|save|enabled)" field of session "([^"]*)" to "([^"]*)"$/
     *
     * @param string $field source, target, save or enabled
     * @param string $session the session description
     * @param string $value the value, as for "I set the field" (ignored for "source")
     */
    public function i_set_the_catch_up_bulk_field_of_session_to(string $field, string $session, string $value): void {
        $sessionid = $this->get_session_id($session);
        $ids = [
            'source' => ['id_source', (string) $sessionid],
            'target' => ['id_targets_' . $sessionid, $value],
            'save' => ['id_s' . $sessionid . '_save', $value],
            'enabled' => ['id_s' . $sessionid . '_enabled', $value],
        ];
        [$id, $setvalue] = $ids[$field];
        $this->execute('behat_forms::i_set_the_field_to', [$id, $setvalue]);
    }

    /**
     * Check whether an activity is ticked as required in one session's proposed setup on the bulk review screen.
     *
     * @Then /^the catch-up bulk "required" field of "([^"]*)" in session "([^"]*)" matches "([^"]*)"$/
     *
     * @param string $activity the activity name, exactly as listed on the form
     * @param string $session the session description
     * @param string $value the expected value, as for "the field ... matches value"
     */
    public function the_catch_up_bulk_required_field_matches(string $activity, string $session, string $value): void {
        $prefix = 's' . $this->get_session_id($session) . '_req[';
        $name = behat_context_helper::escape($activity);
        $xpath = "//input[@type='checkbox'][starts-with(@name, '{$prefix}')]" .
            "[@id = //label[normalize-space(.) = {$name}]/@for]";
        $checkbox = $this->find('xpath', $xpath, new ExpectationException(
            'The proposed setup of "' . $session . '" lists no activity "' . $activity . '"',
            $this->getSession()
        ));
        $this->execute('behat_forms::the_field_matches_value', [(string) $checkbox->getAttribute('id'), $value]);
    }

    /**
     * Open a catch-up page directly and check that the current user is refused with the capability error.
     *
     * Every step is followed by a check for exceptions on the page, so this step checks the error itself
     * and then leaves the error page for the course page.
     *
     * @Then /^I should be refused access to the "(?P<identifier>[^"]*)" catch-up "(?P<type>[^"]*)" page$/
     *
     * @param string $identifier course shortname, fullname or idnumber (session description for "Session setup")
     * @param string $type a page type of resolve_page_instance_url()
     * @throws ExpectationException if the page opened, or failed for another reason
     */
    public function i_should_be_refused_access_to_the_catch_up_page(string $identifier, string $type): void {
        $url = $this->resolve_page_instance_url($type, $identifier);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));

        $error = $this->getSession()->getPage()->find('xpath', "//div[@data-rel='fatalerror']");
        if (!$error) {
            throw new ExpectationException(
                'The "' . $type . '" page opened; access should have been refused',
                $this->getSession()
            );
        }
        $capabilities = [
            'report' => 'local/attendancecatchup:viewreports',
            'audit trail' => 'local/attendancecatchup:viewreports',
            'reconcile' => 'local/attendancecatchup:reconcile',
            'bulk setup' => 'local/attendancecatchup:configure',
            'session setup' => 'local/attendancecatchup:configure',
            'my catch-up' => 'local/attendancecatchup:viewownprogress',
        ];
        $key = core_text::strtolower(trim($type));
        if (isset($capabilities[$key])) {
            $expected = get_string('nopermissions', 'error', get_capability_string($capabilities[$key]));
        } else {
            // The index page accepts any of four capabilities; check the common part of the message.
            $expected = trim(str_replace('()', '', get_string('nopermissions', 'error', '')), " .");
        }
        $text = $error->getText();
        if (!str_contains($text, $expected)) {
            throw new ExpectationException("Expected '{$expected}' but the page showed: {$text}", $this->getSession());
        }

        $courseid = $key === 'session setup' ? $this->get_session_courseid($identifier) : $this->get_course_id($identifier);
        $this->getSession()->visit($this->locate_path((new moodle_url('/course/view.php', ['id' => $courseid]))
            ->out_as_local_url(false)));
    }

    /**
     * Check the attendance status stored for a learner in a session (the newest attendance_log row).
     *
     * Used to show that sessions the plugin must not touch keep their status.
     *
     * @Then /^"(?P<username>[^"]*)" should have the attendance status "(?P<acronym>[^"]*)" in session "(?P<session>[^"]*)"$/
     *
     * @param string $username
     * @param string $acronym the expected status acronym
     * @param string $session the session description
     * @throws ExpectationException if the status differs or there is no record
     */
    public function user_should_have_the_attendance_status_in_session(
        string $username,
        string $acronym,
        string $session
    ): void {
        global $DB;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $sessionid = $this->get_session_id($session);
        $logs = $DB->get_records('attendance_log', ['sessionid' => $sessionid, 'studentid' => $userid], 'id DESC', '*', 0, 1);
        if (!$logs) {
            throw new ExpectationException(
                '"' . $username . '" has no attendance record in session "' . $session . '"',
                $this->getSession()
            );
        }
        $log = reset($logs);
        $actual = $DB->get_field('attendance_statuses', 'acronym', ['id' => $log->statusid]);
        if ($actual !== $acronym) {
            throw new ExpectationException('"' . $username . '" has the status "' . $actual . '" in session "' .
                $session . '", not "' . $acronym . '"', $this->getSession());
        }
    }

    /**
     * The form element id of a per-activity field of the setup form.
     *
     * The "Required" box is the checkbox named req[<cmid>] whose form label is exactly the activity name.
     *
     * @param string $field required, rule or manual opt-in
     * @param string $activity
     * @return string element id
     * @throws ExpectationException if the activity is not on the form
     */
    protected function catch_up_field_id(string $field, string $activity): string {
        $name = behat_context_helper::escape($activity);
        $xpath = "//input[@type='checkbox'][starts-with(@name, 'req[')]" .
            "[@id = //label[normalize-space(.) = {$name}]/@for]";
        $exception = new ExpectationException(
            'The setup form lists no activity "' . $activity . '" that can be required',
            $this->getSession()
        );
        $checkbox = $this->find('xpath', $xpath, $exception);
        if (!preg_match('/^id_req_(\d+)$/', (string) $checkbox->getAttribute('id'), $matches)) {
            throw $exception;
        }
        $prefixes = ['required' => 'id_req_', 'rule' => 'id_rule_', 'manual opt-in' => 'id_allowmanual_'];
        return $prefixes[$field] . $matches[1];
    }

    /**
     * The id of an Attendance session, by its description.
     *
     * @param string $description
     * @return int
     * @throws Exception if there is no such session or several
     */
    protected function get_session_id(string $description): int {
        global $DB;
        $ids = $DB->get_fieldset_select(
            'attendance_sessions',
            'id',
            $DB->sql_compare_text('description') . ' = ' . $DB->sql_compare_text(':descr'),
            ['descr' => trim($description)]
        );
        if (count($ids) !== 1) {
            throw new Exception(count($ids) . ' Attendance sessions are called "' . $description . '"; expected one');
        }
        return (int) reset($ids);
    }

    /**
     * The course of an Attendance session, by its description.
     *
     * @param string $description
     * @return int
     */
    protected function get_session_courseid(string $description): int {
        global $DB;
        return (int) $DB->get_field_sql(
            "SELECT a.course
               FROM {attendance_sessions} s
               JOIN {attendance} a ON a.id = s.attendanceid
              WHERE s.id = :id",
            ['id' => $this->get_session_id($description)],
            MUST_EXIST
        );
    }
}
