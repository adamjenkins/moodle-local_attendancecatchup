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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Step 1 of copying a setup: the session to copy from and the sessions to copy to.
 *
 * Custom data: labels (session id => escaped label, every session of the course in date order),
 * mapped (session id => true for sessions that have a setup).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bulk_select_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_attendancecatchup';
        $labels = $this->_customdata['labels'];
        $mapped = $this->_customdata['mapped'];

        $mform->addElement('header', 'sourcehdr', get_string('ui:bulk:source', $component));
        $mform->setExpanded('sourcehdr');
        $options = [0 => get_string('choosedots')];
        foreach ($labels as $sessionid => $label) {
            if (isset($mapped[$sessionid])) {
                $options[$sessionid] = $label;
            }
        }
        $mform->addElement('select', 'source', get_string('ui:bulk:sourcesession', $component), $options);
        $mform->setType('source', PARAM_INT);
        $mform->addHelpButton('source', 'ui:bulk:sourcesession', $component);

        $mform->addElement('header', 'targetshdr', get_string('ui:bulk:targets', $component));
        $mform->setExpanded('targetshdr');
        $mform->addElement('html', html_writer::tag('p', get_string('ui:bulk:targets_intro', $component)));
        $mform->setType('targets', PARAM_INT);
        foreach ($labels as $sessionid => $label) {
            $text = isset($mapped[$sessionid]) ? get_string('ui:bulk:hassetup', $component) : '';
            $mform->addElement('advcheckbox', "targets[$sessionid]", $label, $text);
            $mform->setDefault("targets[$sessionid]", 0);
        }

        $this->add_action_buttons(true, get_string('ui:bulk:next', $component));
    }

    /**
     * The source must be a session with a setup; at least one other session must be ticked.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $component = 'local_attendancecatchup';
        $source = (int) ($data['source'] ?? 0);
        if (!isset($this->_customdata['mapped'][$source])) {
            $errors['source'] = get_string('ui:bulk:error:source', $component);
        }
        $targets = self::selected_targets($data, $this->_customdata['labels'], $source);
        if (!$targets && $this->_customdata['labels']) {
            $first = array_key_first($this->_customdata['labels']);
            $errors["targets[$first]"] = get_string('ui:bulk:error:notargets', $component);
        }
        return $errors;
    }

    /**
     * The ticked target sessions that belong to the course, without the source.
     *
     * @param array $data
     * @param array $labels session id => label (the course's sessions)
     * @param int $source
     * @return int[]
     */
    public static function selected_targets(array $data, array $labels, int $source): array {
        $targets = [];
        foreach ((array) ($data['targets'] ?? []) as $sessionid => $value) {
            $sessionid = (int) $sessionid;
            if (!empty($value) && isset($labels[$sessionid]) && $sessionid !== $source) {
                $targets[] = $sessionid;
            }
        }
        return $targets;
    }
}
