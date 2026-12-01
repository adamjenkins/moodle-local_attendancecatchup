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

namespace local_attendancecatchup\form;

use html_writer;
use local_attendancecatchup\local\requirements;
use local_attendancecatchup\output\ui_helper;
use MoodleQuickForm;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The catch-up setup of one Attendance session.
 *
 * The static helpers build, validate and read the same set of elements under a name prefix, so the bulk
 * review form shows and checks each target session exactly as this form does.
 *
 * Custom data: statuses (the session's status set, keyed by id), catalogue (requirements::get_catalogue()),
 * suggested (section number suggested for this session, or null).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mapping_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $statuses = $this->_customdata['statuses'];
        $catalogue = $this->_customdata['catalogue'];
        $suggested = $this->_customdata['suggested'] ?? null;

        $mform->addElement('header', 'settingshdr', get_string('ui:settings', 'local_attendancecatchup'));
        $mform->setExpanded('settingshdr');
        self::add_status_elements($mform, '', $statuses, true);

        $mform->addElement('header', 'activitieshdr', get_string('ui:requiredactivities', 'local_attendancecatchup'));
        $mform->setExpanded('activitieshdr');
        $mform->addElement('html', html_writer::tag('p', get_string('ui:requiredactivities_intro', 'local_attendancecatchup')));
        self::add_activity_elements($mform, '', $catalogue, $suggested);

        $this->add_action_buttons(true, get_string('ui:savesetup', 'local_attendancecatchup'));
    }

    /**
     * Server-side validation: nothing posted is trusted.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        return array_merge($errors, self::validate_setup(
            $data,
            '',
            $this->_customdata['statuses'],
            $this->_customdata['catalogue']
        ));
    }

    /**
     * Add the automation switch, the status selects, the deadline and the notification switch.
     *
     * @param MoodleQuickForm $mform
     * @param string $p element name prefix
     * @param stdClass[] $statuses the session's status set, keyed by id
     * @param bool $help whether to add help buttons (once per page is enough)
     */
    public static function add_status_elements(MoodleQuickForm $mform, string $p, array $statuses, bool $help): void {
        $component = 'local_attendancecatchup';

        $mform->addElement(
            'advcheckbox',
            $p . 'enabled',
            get_string('ui:enabled', $component),
            get_string('ui:enabled_text', $component)
        );
        $mform->setType($p . 'enabled', PARAM_INT);
        $mform->setDefault($p . 'enabled', 0);

        $options = ui_helper::status_options($statuses);
        $mform->addElement('select', $p . 'sourcestatusid', get_string('ui:sourcestatus', $component), $options);
        $mform->setType($p . 'sourcestatusid', PARAM_INT);
        $mform->addElement('select', $p . 'targetstatusid', get_string('ui:targetstatus', $component), $options);
        $mform->setType($p . 'targetstatusid', PARAM_INT);

        $mform->addElement('date_time_selector', $p . 'deadline', get_string('ui:deadline', $component), ['optional' => true]);
        $mform->setDefault($p . 'deadline', 0);

        $mform->addElement(
            'advcheckbox',
            $p . 'notify',
            get_string('ui:notify', $component),
            get_string('ui:notify_text', $component)
        );
        $mform->setType($p . 'notify', PARAM_INT);
        $mform->setDefault($p . 'notify', 0);

        if ($help) {
            $mform->addHelpButton($p . 'enabled', 'ui:enabled', $component);
            $mform->addHelpButton($p . 'sourcestatusid', 'ui:sourcestatus', $component);
            $mform->addHelpButton($p . 'targetstatusid', 'ui:targetstatus', $component);
            $mform->addHelpButton($p . 'deadline', 'ui:deadline', $component);
        }
    }

    /**
     * Add every course activity, grouped by section, with a "required" box, a rule and, for manual
     * completion, the explicit opt-in. Nothing is ticked here; defaults come only from set_data().
     *
     * @param MoodleQuickForm $mform
     * @param string $p element name prefix
     * @param array $catalogue requirements::get_catalogue()
     * @param int|null $suggested section number to mark as suggested (text only, never ticked)
     */
    public static function add_activity_elements(MoodleQuickForm $mform, string $p, array $catalogue, ?int $suggested): void {
        $component = 'local_attendancecatchup';
        $mform->setType($p . 'req', PARAM_INT);
        $mform->setType($p . 'rule', PARAM_ALPHA);
        $mform->setType($p . 'allowmanual', PARAM_INT);

        $any = false;
        foreach ($catalogue as $section) {
            if (!$section->activities) {
                continue;
            }
            $any = true;
            $mform->addElement('html', html_writer::tag('h4', $section->name, ['class' => 'h5 mt-4 mb-2']));
            $issuggested = $suggested !== null && (int) $section->num === $suggested;

            foreach ($section->activities as $activity) {
                $cmid = (int) $activity->cmid;
                if (!$activity->available) {
                    $mform->addElement(
                        'static',
                        $p . 'unavailable' . $cmid,
                        $activity->name,
                        get_string('ui:unavailable', $component, (object) [
                            'type' => s($activity->modfullname),
                            'reason' => $activity->reason,
                        ])
                    );
                    continue;
                }

                $details = [s($activity->modfullname), $activity->method];
                if ($issuggested) {
                    $details[] = html_writer::tag('strong', get_string('ui:suggested', $component));
                }
                $mform->addElement(
                    'advcheckbox',
                    $p . "req[$cmid]",
                    $activity->name,
                    get_string('ui:requiredtext', $component, implode(' · ', $details))
                );
                // No setDefault() on these array elements: QuickForm reads a flat "req[N]" default before the
                // nested values set_data() gives (_findValue(), lib/pear/HTML/QuickForm/element.php:345), so a
                // saved setup would always show unticked. An advcheckbox starts unticked; "complete" is the first rule.

                $rules = [];
                foreach ($activity->rules as $rule) {
                    $rules[$rule] = get_string('rule:' . $rule, $component);
                }
                $mform->addElement('select', $p . "rule[$cmid]", get_string('ui:rulefor', $component, $activity->name), $rules);
                $mform->hideIf($p . "rule[$cmid]", $p . "req[$cmid]", 'notchecked');

                if ($activity->manual) {
                    $mform->addElement(
                        'advcheckbox',
                        $p . "allowmanual[$cmid]",
                        get_string('ui:allowmanual', $component, $activity->name),
                        get_string('ui:allowmanual_text', $component)
                    );
                }
            }
        }
        if (!$any) {
            $mform->addElement('html', html_writer::tag('p', get_string('ui:noactivities', $component)));
        }
    }

    /**
     * The activities that may be required, keyed by cmid.
     *
     * @param array $catalogue
     * @return stdClass[]
     */
    public static function available_activities(array $catalogue): array {
        $available = [];
        foreach ($catalogue as $section) {
            foreach ($section->activities as $activity) {
                if ($activity->available) {
                    $available[(int) $activity->cmid] = $activity;
                }
            }
        }
        return $available;
    }

    /**
     * Check one setup. Every cmid must be an available activity of the course, every rule one the
     * activity offers, a manual activity needs the opt-in, the statuses must belong to the session's
     * status set, differ, and the target must be visible; switching automation on needs a requirement.
     *
     * @param array $data submitted data
     * @param string $p element name prefix
     * @param stdClass[] $statuses the session's status set, keyed by id
     * @param array $catalogue requirements::get_catalogue()
     * @return array errors keyed by element name
     */
    public static function validate_setup(array $data, string $p, array $statuses, array $catalogue): array {
        $component = 'local_attendancecatchup';
        $errors = [];

        $source = (int) ($data[$p . 'sourcestatusid'] ?? 0);
        $target = (int) ($data[$p . 'targetstatusid'] ?? 0);
        if (!isset($statuses[$source])) {
            $errors[$p . 'sourcestatusid'] = get_string('ui:error:choosestatus', $component);
        }
        if (!isset($statuses[$target])) {
            $errors[$p . 'targetstatusid'] = get_string('ui:error:choosestatus', $component);
        } else if (empty($statuses[$target]->visible)) {
            $errors[$p . 'targetstatusid'] = get_string('problem:targethidden', $component);
        } else if ($source === $target) {
            $errors[$p . 'targetstatusid'] = get_string('problem:samestatus', $component);
        }

        $available = self::available_activities($catalogue);
        $ticked = (array) ($data[$p . 'req'] ?? []);
        $rules = (array) ($data[$p . 'rule'] ?? []);
        $manual = (array) ($data[$p . 'allowmanual'] ?? []);
        $count = 0;
        foreach ($ticked as $cmid => $value) {
            if (empty($value)) {
                continue;
            }
            $cmid = (int) $cmid;
            if (!isset($available[$cmid])) {
                $errors[$p . 'enabled'] = get_string('ui:error:badactivity', $component);
                continue;
            }
            $activity = $available[$cmid];
            $rule = (string) ($rules[$cmid] ?? '');
            if (!in_array($rule, $activity->rules, true)) {
                $errors[$p . "rule[$cmid]"] = get_string('ui:error:badrule', $component);
            }
            if ($activity->manual && empty($manual[$cmid])) {
                $errors[$p . "allowmanual[$cmid]"] = get_string('ui:error:manualoptin', $component);
            }
            $count++;
        }
        if (!empty($data[$p . 'enabled']) && $count === 0 && !isset($errors[$p . 'enabled'])) {
            $errors[$p . 'enabled'] = get_string('ui:error:norequirements', $component);
        }
        return $errors;
    }

    /**
     * Read a validated setup into what mapping::save() takes.
     *
     * Only ticked activities that are available in the catalogue are kept.
     *
     * @param array $data validated data
     * @param string $p element name prefix
     * @param array $catalogue requirements::get_catalogue()
     * @return array [stdClass mapping data, array cmid => ['rule' => string, 'allowmanual' => int]]
     */
    public static function extract_setup(array $data, string $p, array $catalogue): array {
        $mapdata = (object) [
            'enabled' => empty($data[$p . 'enabled']) ? 0 : 1,
            'sourcestatusid' => (int) ($data[$p . 'sourcestatusid'] ?? 0),
            'targetstatusid' => (int) ($data[$p . 'targetstatusid'] ?? 0),
            'deadline' => (int) ($data[$p . 'deadline'] ?? 0),
            'notify' => empty($data[$p . 'notify']) ? 0 : 1,
        ];
        $available = self::available_activities($catalogue);
        $ticked = (array) ($data[$p . 'req'] ?? []);
        $rules = (array) ($data[$p . 'rule'] ?? []);
        $manual = (array) ($data[$p . 'allowmanual'] ?? []);
        $reqs = [];
        foreach ($ticked as $cmid => $value) {
            $cmid = (int) $cmid;
            if (empty($value) || !isset($available[$cmid])) {
                continue;
            }
            $reqs[$cmid] = [
                'rule' => (string) ($rules[$cmid] ?? requirements::RULE_COMPLETE),
                'allowmanual' => ($available[$cmid]->manual && !empty($manual[$cmid])) ? 1 : 0,
            ];
        }
        return [$mapdata, $reqs];
    }

    /**
     * Form defaults for a setup.
     *
     * With a mapping, its values (statuses only if they are in this session's set) and its requirements
     * that are still available. Without one, the Absent / Caught Up names guessed from the status set and
     * no activity at all.
     *
     * @param string $p element name prefix
     * @param stdClass|null $map existing mapping (or the source of a copy)
     * @param stdClass[] $reqs its requirements keyed by cmid
     * @param stdClass[] $statuses the session's status set
     * @param array $catalogue requirements::get_catalogue()
     * @param bool $copy true when $map is another session's (enabled and deadline are then not copied)
     * @return array
     */
    public static function defaults(
        string $p,
        ?stdClass $map,
        array $reqs,
        array $statuses,
        array $catalogue,
        bool $copy = false
    ): array {
        $source = $map && isset($statuses[(int) $map->sourcestatusid]) ? (int) $map->sourcestatusid : 0;
        $target = $map && isset($statuses[(int) $map->targetstatusid]) ? (int) $map->targetstatusid : 0;
        if (!$map || $copy) {
            $source = $source ?: ui_helper::guess_source($statuses);
            $target = $target ?: ui_helper::guess_target($statuses);
        }
        $defaults = [
            $p . 'enabled' => ($map && !$copy) ? (int) $map->enabled : 0,
            $p . 'sourcestatusid' => $source,
            $p . 'targetstatusid' => $target,
            $p . 'deadline' => ($map && !$copy) ? (int) $map->deadline : 0,
            $p . 'notify' => $map ? (int) $map->notify : 0,
            $p . 'req' => [],
            $p . 'rule' => [],
            $p . 'allowmanual' => [],
        ];
        $available = self::available_activities($catalogue);
        foreach ($reqs as $cmid => $req) {
            $cmid = (int) $cmid;
            if (!isset($available[$cmid])) {
                continue;
            }
            $defaults[$p . 'req'][$cmid] = 1;
            $defaults[$p . 'rule'][$cmid] = in_array($req->rule, $available[$cmid]->rules, true)
                ? $req->rule : requirements::RULE_COMPLETE;
            $defaults[$p . 'allowmanual'][$cmid] = $available[$cmid]->manual ? (int) $req->allowmanual : 0;
        }
        return $defaults;
    }
}
