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
 * Step 2 of copying a setup: review the proposal for each target session and confirm each one separately.
 *
 * Each target gets the full setup (the same elements and checks as the single-session form, under the
 * prefix "s<sessionid>_") and a "Save this session's setup" box. Only targets whose box is ticked are
 * validated and saved.
 *
 * Custom data: catalogue (requirements::get_catalogue()), targets (session id => object with label
 * (escaped), statuses, existing (bool), suggested (int|null)).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bulk_review_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_attendancecatchup';
        $catalogue = $this->_customdata['catalogue'];

        $first = true;
        foreach ($this->_customdata['targets'] as $sessionid => $target) {
            $p = self::prefix((int) $sessionid);
            $mform->addElement('header', $p . 'hdr', $target->label);
            $mform->setExpanded($p . 'hdr');
            if ($target->existing) {
                $mform->addElement('html', html_writer::div(
                    get_string('ui:bulk:replaces', $component),
                    'alert alert-warning'
                ));
            }
            mapping_form::add_status_elements($mform, $p, $target->statuses, $first);
            mapping_form::add_activity_elements($mform, $p, $catalogue, $target->suggested);
            $mform->addElement(
                'advcheckbox',
                $p . 'save',
                get_string('ui:bulk:save', $component),
                get_string('ui:bulk:save_text', $component, $target->label)
            );
            $mform->setType($p . 'save', PARAM_INT);
            $mform->setDefault($p . 'save', 0);
            $first = false;
        }

        $this->add_action_buttons(true, get_string('ui:bulk:savechecked', $component));
    }

    /**
     * The element name prefix for one target session.
     *
     * @param int $sessionid
     * @return string
     */
    public static function prefix(int $sessionid): string {
        return 's' . $sessionid . '_';
    }

    /**
     * Validate each target whose confirmation box is ticked, exactly as the single-session form does.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        foreach ($this->_customdata['targets'] as $sessionid => $target) {
            $p = self::prefix((int) $sessionid);
            if (empty($data[$p . 'save'])) {
                continue;
            }
            $errors = array_merge($errors, mapping_form::validate_setup(
                $data,
                $p,
                $target->statuses,
                $this->_customdata['catalogue']
            ));
        }
        return $errors;
    }
}
