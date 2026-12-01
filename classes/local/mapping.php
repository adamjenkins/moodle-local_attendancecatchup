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

namespace local_attendancecatchup\local;

use stdClass;

/**
 * Catch-up mappings: one Attendance session, its Absent and Caught Up statuses and its required activities.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mapping {
    /**
     * One mapping.
     *
     * @param int $id
     * @return stdClass|null
     */
    public static function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record('local_attendancecatchup_map', ['id' => $id]) ?: null;
    }

    /**
     * The mapping of a session.
     *
     * @param int $sessionid
     * @return stdClass|null
     */
    public static function get_by_session(int $sessionid): ?stdClass {
        global $DB;
        return $DB->get_record('local_attendancecatchup_map', ['sessionid' => $sessionid]) ?: null;
    }

    /**
     * Every mapping of a course, keyed by session id.
     *
     * @param int $courseid
     * @return stdClass[]
     */
    public static function get_course_mappings(int $courseid): array {
        global $DB;
        $maps = $DB->get_records('local_attendancecatchup_map', ['courseid' => $courseid]);
        $bysession = [];
        foreach ($maps as $map) {
            $bysession[(int) $map->sessionid] = $map;
        }
        return $bysession;
    }

    /**
     * The required activities of a mapping, keyed by cmid.
     *
     * @param int $mapid
     * @return stdClass[]
     */
    public static function get_requirements(int $mapid): array {
        global $DB;
        $reqs = $DB->get_records('local_attendancecatchup_req', ['mapid' => $mapid], 'id ASC');
        $bycm = [];
        foreach ($reqs as $req) {
            $bycm[(int) $req->cmid] = $req;
        }
        return $bycm;
    }

    /**
     * Whether automation may act on a mapping on its own (events and the scheduled task).
     *
     * @param stdClass $map
     * @return bool
     */
    public static function is_automatic(stdClass $map): bool {
        return !empty($map->enabled) && !empty($map->confirmed) && empty($map->relink);
    }

    /**
     * Create or update a mapping and its requirements.
     *
     * Any change to statuses, deadline or requirements raises the mapping version, so audit rows
     * written under an older version can be told apart. Existing statuses are never rewritten.
     *
     * @param stdClass $session the attendance_sessions row
     * @param int $courseid
     * @param stdClass $data sourcestatusid, targetstatusid, enabled, deadline, notify
     * @param array $reqs cmid => ['rule' => string, 'allowmanual' => int]
     * @param int $userid who made the change
     * @return stdClass the saved mapping
     */
    public static function save(stdClass $session, int $courseid, stdClass $data, array $reqs, int $userid): stdClass {
        global $DB;
        $now = time();
        $transaction = $DB->start_delegated_transaction();

        $map = self::get_by_session((int) $session->id);
        $isnew = !$map;
        if ($isnew) {
            $map = new stdClass();
            $map->courseid = $courseid;
            $map->attendanceid = (int) $session->attendanceid;
            $map->sessionid = (int) $session->id;
            $map->version = 1;
            $map->confirmed = 0;
            $map->relink = 0;
            $map->timecreated = $now;
        }
        $oldreqs = $isnew ? [] : self::get_requirements((int) $map->id);
        $changed = $isnew
            || (int) $map->sourcestatusid !== (int) $data->sourcestatusid
            || (int) $map->targetstatusid !== (int) $data->targetstatusid
            || (int) $map->deadline !== (int) $data->deadline
            || self::requirements_differ($oldreqs, $reqs);

        $wasenabled = !$isnew && !empty($map->enabled);
        $map->sourcestatusid = (int) $data->sourcestatusid;
        $map->targetstatusid = (int) $data->targetstatusid;
        $map->enabled = empty($data->enabled) ? 0 : 1;
        $map->deadline = (int) $data->deadline;
        $map->notify = empty($data->notify) ? 0 : 1;
        $map->relink = 0;
        $map->usermodified = $userid;
        $map->timemodified = $now;
        if ($changed && !$isnew) {
            $map->version = (int) $map->version + 1;
        }
        // No silent backfill: a mapping switched on for a session that has already ended waits for a
        // reviewed "Reconcile now" run. One for a session still to come acts automatically, but only if the
        // person switching it on may take attendance for it themselves; otherwise it waits for someone who can.
        if ($map->enabled && (!$wasenabled || $changed)) {
            $map->confirmed = (!attendance_adapter::has_ended($session) && attendance_adapter::can_take($session, $userid))
                ? 1 : 0;
        }

        if ($isnew) {
            $map->id = $DB->insert_record('local_attendancecatchup_map', $map);
        } else {
            $DB->update_record('local_attendancecatchup_map', $map);
        }

        foreach ($oldreqs as $cmid => $old) {
            if (!isset($reqs[$cmid])) {
                $DB->delete_records('local_attendancecatchup_req', ['id' => $old->id]);
            }
        }
        foreach ($reqs as $cmid => $req) {
            $row = (object) [
                'mapid' => $map->id,
                'cmid' => (int) $cmid,
                'rule' => $req['rule'],
                'allowmanual' => empty($req['allowmanual']) ? 0 : 1,
            ];
            if (isset($oldreqs[$cmid])) {
                $row->id = $oldreqs[$cmid]->id;
                $DB->update_record('local_attendancecatchup_req', $row);
            } else {
                $DB->insert_record('local_attendancecatchup_req', $row);
            }
        }

        if ($changed && !$isnew) {
            // Learners set aside under the old setup (completed after the old deadline) are judged again.
            $DB->set_field(
                'local_attendancecatchup_state',
                'outcome',
                engine::PENDING,
                ['mapid' => $map->id, 'outcome' => engine::PASTDEADLINE]
            );
        }

        $transaction->allow_commit();
        return self::get((int) $map->id);
    }

    /**
     * Whether two requirement sets differ.
     *
     * @param stdClass[] $old cmid => req row
     * @param array $new cmid => ['rule', 'allowmanual']
     * @return bool
     */
    protected static function requirements_differ(array $old, array $new): bool {
        if (count($old) !== count($new)) {
            return true;
        }
        foreach ($new as $cmid => $req) {
            if (!isset($old[$cmid])) {
                return true;
            }
            if ($old[$cmid]->rule !== $req['rule'] || (int) $old[$cmid]->allowmanual !== (empty($req['allowmanual']) ? 0 : 1)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mark a mapping as confirmed after a reviewed run, so automation may act on it from now on.
     *
     * @param int $mapid
     */
    public static function confirm(int $mapid): void {
        global $DB;
        $DB->set_field('local_attendancecatchup_map', 'confirmed', 1, ['id' => $mapid]);
    }

    /**
     * Delete a mapping with its requirements. Learner records stay as audit until the course is reset or deleted.
     *
     * @param int $mapid
     */
    public static function delete(int $mapid): void {
        global $DB;
        $DB->delete_records('local_attendancecatchup_req', ['mapid' => $mapid]);
        $DB->delete_records('local_attendancecatchup_map', ['id' => $mapid]);
    }

    /**
     * What is wrong with a mapping, if anything. Automation fails closed on any problem.
     *
     * @param stdClass $map
     * @param stdClass|null $session null when the session no longer exists
     * @return array of [string identifier, mixed a] for get_string('problem:<identifier>', ...)
     */
    public static function get_problems(stdClass $map, ?stdClass $session): array {
        $problems = [];
        if (!attendance_adapter::is_available()) {
            return [['noattendance', null]];
        }
        if (!$session) {
            return [['nosession', null]];
        }
        if (!empty($map->relink)) {
            $problems[] = ['relink', null];
        }
        $statuses = attendance_adapter::get_statuses($session);
        if (!isset($statuses[(int) $map->sourcestatusid])) {
            $problems[] = ['nosourcestatus', null];
        }
        if (!isset($statuses[(int) $map->targetstatusid])) {
            $problems[] = ['notargetstatus', null];
        } else if (empty($statuses[(int) $map->targetstatusid]->visible)) {
            $problems[] = ['targethidden', null];
        }
        if ((int) $map->sourcestatusid === (int) $map->targetstatusid) {
            $problems[] = ['samestatus', null];
        }
        $reqs = self::get_requirements((int) $map->id);
        if (!$reqs) {
            $problems[] = ['norequirements', null];
        }
        foreach ($reqs as $req) {
            $reason = requirements::get_requirement_problem((int) $map->courseid, $req);
            if ($reason !== null) {
                $problems[] = [$reason[0], $reason[1]];
            }
        }
        return $problems;
    }
}
