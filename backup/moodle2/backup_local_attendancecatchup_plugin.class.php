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
 * Backup support for local_attendancecatchup.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Backs up the catch-up configuration of a course: one mapping per Attendance session with its required activities.
 *
 * Configuration only. Learner states, the audit log and exclusions are never backed up, with or without user
 * data, so a new cohort inherits the set-up and nothing about the previous learners. Nothing user-related is
 * annotated (usermodified is not included).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_attendancecatchup_plugin extends backup_local_plugin {
    /**
     * Attach the course's mappings and their requirements to the course backup.
     *
     * @return backup_plugin_element
     */
    protected function define_course_plugin_structure() {
        $plugin = $this->get_plugin_element();

        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);

        $maps = new backup_nested_element('attcatch_maps');
        $map = new backup_nested_element('attcatch_map', ['id'], [
            'attendanceid', 'sessionid', 'sourcestatusid', 'targetstatusid', 'enabled', 'deadline', 'notify', 'version',
        ]);
        $reqs = new backup_nested_element('attcatch_reqs');
        $req = new backup_nested_element('attcatch_req', ['id'], ['cmid', 'rule', 'allowmanual']);

        $wrapper->add_child($maps);
        $maps->add_child($map);
        $map->add_child($reqs);
        $reqs->add_child($req);

        $map->set_source_table('local_attendancecatchup_map', ['courseid' => backup::VAR_COURSEID], 'id ASC');
        $req->set_source_table('local_attendancecatchup_req', ['mapid' => backup::VAR_PARENTID], 'id ASC');

        return $plugin;
    }
}
