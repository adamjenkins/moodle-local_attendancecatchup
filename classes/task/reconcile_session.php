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

namespace local_attendancecatchup\task;

use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\engine;
use local_attendancecatchup\local\mapping;

/**
 * Check every marked learner of one session after its attendance was saved.
 *
 * Custom data: sessionid.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reconcile_session extends \core\task\adhoc_task {
    /**
     * Run the check for an automatic mapping only.
     */
    public function execute(): void {
        if (!attendance_adapter::is_available()) {
            return;
        }
        $map = mapping::get_by_session((int) $this->get_custom_data()->sessionid);
        if (!$map || !mapping::is_automatic($map)) {
            return;
        }
        engine::process_session($map);
    }
}
