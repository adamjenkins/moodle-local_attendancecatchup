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

/**
 * Check one learner after their completion of one activity changed.
 *
 * Custom data: cmid, userid (the learner whose completion changed).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reconcile_completion extends \core\task\adhoc_task {
    /**
     * Run the check. A failure is thrown so the task API retries it; the re-read under the lock keeps a
     * retry from changing anything twice.
     */
    public function execute(): void {
        if (!attendance_adapter::is_available()) {
            return;
        }
        $data = $this->get_custom_data();
        engine::process_completion((int) $data->cmid, (int) $data->userid);
    }
}
