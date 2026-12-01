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
 * Scheduled sweep of enabled mappings, in bounded batches.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reconcile_all extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:reconcileall', 'local_attendancecatchup');
    }

    /**
     * Run the sweep.
     */
    public function execute(): void {
        if (!attendance_adapter::is_available()) {
            mtrace('mod_attendance is not available; nothing to do.');
            return;
        }
        $limit = (int) get_config('local_attendancecatchup', 'batchsize');
        $count = engine::process_batch($limit > 0 ? $limit : 500);
        mtrace("Checked {$count} learner(s).");
    }
}
