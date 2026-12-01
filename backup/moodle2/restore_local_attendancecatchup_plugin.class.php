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
 * Restore support for local_attendancecatchup.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_attendancecatchup\local\attendance_adapter;
use local_attendancecatchup\local\requirements;

/**
 * Restores the catch-up configuration of a course and relinks it to the restored sessions, statuses and activities.
 *
 * The course-level elements are read while the course settings are restored, before any activity exists, so
 * they are only stashed here. after_restore_course() runs in the final task, after every activity of the course
 * has been restored (restore_final_task adds restore_execute_after_restore as its last modifying step), and
 * writes the rows with the new ids. Rows are not inserted earlier with the old ids: local_attendancecatchup_map.sessionid
 * is unique, and on a same-site duplication the old session id still belongs to the source course's mapping.
 *
 * Relinking never guesses: an id is only ever replaced by the restore's own mapping of it.
 * - Session or Attendance activity not restored: the mapping is skipped (there is no session to attach it to).
 * - A status or a required activity not restored: the mapping is restored inactive (relink = 1) with that status
 *   unset (0) and that requirement left out, until a teacher checks and saves it again.
 * - Every id mapped: the mapping is active as backed up (relink = 0). It is confirmed only for a session still to
 *   come; one for an ended session waits for a reviewed "Reconcile now" run (no silent backfill).
 * - The target course already has a mapping for the session (merge restore): the restored duplicate is dropped.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_attendancecatchup_plugin extends restore_local_plugin {
    /** @var stdClass[] Mappings read from the backup, keyed by their old id, each with a reqs array. */
    protected $pendingmaps = [];

    /** @var int|null Old id of the mapping being read; its requirements follow it in the XML. */
    protected $currentmapid = null;

    /**
     * Declare the paths handled at course level.
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure() {
        return [
            new restore_path_element($this->get_namefor('map'), $this->get_pathfor('/attcatch_maps/attcatch_map')),
            new restore_path_element(
                $this->get_namefor('req'),
                $this->get_pathfor('/attcatch_maps/attcatch_map/attcatch_reqs/attcatch_req')
            ),
        ];
    }

    /**
     * Stash one mapping until the activities exist.
     *
     * @param array|stdClass $data
     * @return void
     */
    public function process_local_attendancecatchup_map($data) {
        $data = (object) $data;
        $oldid = (int) ($data->id ?? 0);
        $data->reqs = [];
        $this->pendingmaps[$oldid] = $data;
        $this->currentmapid = $oldid;
    }

    /**
     * Stash one requirement with its mapping.
     *
     * @param array|stdClass $data
     * @return void
     */
    public function process_local_attendancecatchup_req($data) {
        if ($this->currentmapid === null || !isset($this->pendingmaps[$this->currentmapid])) {
            return;
        }
        $this->pendingmaps[$this->currentmapid]->reqs[] = (object) $data;
    }

    /**
     * Write the stashed mappings now that every activity of the course has been restored.
     *
     * @return void
     */
    public function after_restore_course() {
        foreach ($this->pendingmaps as $source) {
            $this->restore_mapping($source);
        }
        $this->pendingmaps = [];
        $this->currentmapid = null;
    }

    /**
     * Relink and write one mapping with its requirements.
     *
     * The .mbz is untrusted input: rows are built from the known fields only, cleaned.
     *
     * @param stdClass $source the backed-up mapping with its reqs
     * @return void
     */
    protected function restore_mapping(stdClass $source): void {
        global $DB;

        $courseid = (int) $this->task->get_courseid();
        $sessionid = (int) $this->get_mappingid('attendance_session', (int) ($source->sessionid ?? 0), 0);
        $attendanceid = (int) $this->get_mappingid('attendance', (int) ($source->attendanceid ?? 0), 0);
        if (!$sessionid || !$attendanceid) {
            // The session or its Attendance activity was not restored: there is nothing to relink to.
            return;
        }
        $session = attendance_adapter::get_session($sessionid);
        if (!$session || (int) $session->attendanceid !== $attendanceid) {
            return;
        }
        if ($DB->record_exists('local_attendancecatchup_map', ['sessionid' => $sessionid])) {
            // Merge restore into a course that already configures this session: keep the existing mapping.
            return;
        }

        $relink = false;
        $statusids = [];
        foreach (['sourcestatusid', 'targetstatusid'] as $field) {
            $old = (int) ($source->$field ?? 0);
            $new = $old ? (int) $this->get_mappingid('attendance_status', $old, 0) : 0;
            if (!$new) {
                $relink = true;
            }
            $statusids[$field] = $new;
        }

        $reqs = [];
        foreach ($source->reqs as $req) {
            $cmid = (int) $this->get_mappingid('course_module', (int) ($req->cmid ?? 0), 0);
            if (!$cmid || isset($reqs[$cmid])) {
                // The required activity was not restored: never point at another course's activity.
                $relink = true;
                continue;
            }
            $rule = clean_param($req->rule ?? '', PARAM_ALPHA);
            if (!in_array($rule, requirements::all_rules(), true)) {
                $rule = requirements::RULE_COMPLETE;
                $relink = true;
            }
            $reqs[$cmid] = (object) [
                'cmid' => $cmid,
                'rule' => $rule,
                'allowmanual' => empty($req->allowmanual) ? 0 : 1,
            ];
        }
        if (!$reqs) {
            $relink = true;
        }

        $now = time();
        $deadline = max(0, (int) ($source->deadline ?? 0));
        $map = new stdClass();
        $map->courseid = $courseid;
        $map->attendanceid = $attendanceid;
        $map->sessionid = $sessionid;
        $map->sourcestatusid = $statusids['sourcestatusid'];
        $map->targetstatusid = $statusids['targetstatusid'];
        $map->enabled = empty($source->enabled) ? 0 : 1;
        $map->relink = $relink ? 1 : 0;
        // No silent backfill: only a mapping for a session still to come may act without a reviewed run.
        // And only when the restoring user could switch it on themselves (configure + take attendance).
        $restorer = (int) $this->task->get_userid();
        $map->confirmed = (!$relink && !attendance_adapter::has_ended($session)
            && has_capability('local/attendancecatchup:configure', \context_course::instance($courseid), $restorer)
            && attendance_adapter::can_take($session, $restorer)) ? 1 : 0;
        $map->deadline = $deadline ? (int) $this->apply_date_offset($deadline) : 0;
        $map->notify = empty($source->notify) ? 0 : 1;
        $map->version = max(1, (int) ($source->version ?? 1));
        $map->usermodified = (int) $this->task->get_userid();
        $map->timecreated = $now;
        $map->timemodified = $now;

        $transaction = $DB->start_delegated_transaction();
        $mapid = $DB->insert_record('local_attendancecatchup_map', $map);
        foreach ($reqs as $req) {
            $req->mapid = $mapid;
            $DB->insert_record('local_attendancecatchup_req', $req);
        }
        $transaction->allow_commit();
    }
}
