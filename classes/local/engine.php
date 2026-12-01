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
 * Decides, for one learner and one session, whether Absent becomes Caught Up, and makes the change.
 *
 * Service identity: automatic changes (events and the scheduled task) run only inside cron tasks, as
 * cron's user (the main administrator), and are recorded with takenby = the main administrator, so a
 * learner never appears as having marked their own attendance. A change started from "Reconcile now" is a
 * human action: it needs mod/attendance:takeattendances for the session and is recorded as that person's.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine {
    /** Not checked yet. */
    public const PENDING = 'pending';
    /** The mapping, the session or a requirement is unusable; nothing is changed (fail closed). */
    public const INVALID = 'invalid';
    /** The session has not ended. */
    public const NOTENDED = 'notended';
    /** A teacher excluded the learner from automation for this session. */
    public const EXCLUDED = 'excluded';
    /** Attendance does not list the learner for this session (enrolment, capability or group). */
    public const INELIGIBLE = 'ineligible';
    /** The learner has no attendance record for the session; one is never created. */
    public const UNMARKED = 'unmarked';
    /** The learner's status is not the mapping's Absent status. */
    public const NOTABSENT = 'notabsent';
    /** Requirements outstanding. */
    public const INCOMPLETE = 'incomplete';
    /** All requirements met, but after the deadline. */
    public const PASTDEADLINE = 'pastdeadline';
    /** All requirements met, but a completion time is unknown and a deadline applies: a teacher reviews it. */
    public const TIMINGREVIEW = 'timingreview';
    /** Dry run: this learner would be changed. */
    public const WOULDCHANGE = 'wouldchange';
    /** The shared session lock was busy; the next run retries. */
    public const LOCKED = 'locked';
    /** The check threw (logged); the learner goes to the back of the sweep and is retried later. */
    public const ERROR = 'error';
    /** This plugin changed Absent to Caught Up. */
    public const CAUGHTUP = 'caughtup';
    /** Someone changed the status after this plugin did; their decision stands and is never reverted. */
    public const SUPERSEDED = 'superseded';

    /** Review flag: a change was made, then the evidence was reset. Nothing is downgraded. */
    public const FLAG_EVIDENCERESET = 'evidencereset';
    /** Review flag: deadline set but completion time unknown. */
    public const FLAG_TIMINGREVIEW = 'timingreview';

    /** Who started a check. */
    public const INITIATOR_AUTO = 'auto';
    /** A staff member started it. */
    public const INITIATOR_MANUAL = 'manual';

    /**
     * Check one learner against one mapping and, unless $dryrun, apply the change.
     *
     * @param stdClass $map local_attendancecatchup_map row
     * @param int $userid the learner (never the actor)
     * @param bool $dryrun only report what would happen
     * @param string $initiator self::INITIATOR_AUTO or self::INITIATOR_MANUAL
     * @param int $actorid the staff member for a manual run; ignored for automatic runs
     * @return stdClass outcome, flag, reason (array|null), check (requirements::check() result or null), changed (bool)
     */
    public static function process(
        stdClass $map,
        int $userid,
        bool $dryrun = false,
        string $initiator = self::INITIATOR_AUTO,
        int $actorid = 0
    ): stdClass {
        global $DB;
        $result = (object) ['outcome' => self::PENDING, 'flag' => null, 'reason' => null, 'check' => null, 'changed' => false];
        $session = attendance_adapter::get_session((int) $map->sessionid);

        // 1. Fresh configuration, session and statuses.
        $problems = mapping::get_problems($map, $session);
        if ($problems) {
            $result->outcome = self::INVALID;
            $result->reason = $problems;
            return self::finish($map, $userid, $result, $dryrun);
        }
        $cm = attendance_adapter::get_cm($session);
        if (!$cm) {
            $result->outcome = self::INVALID;
            $result->reason = [['noattendance', null]];
            return self::finish($map, $userid, $result, $dryrun);
        }
        if (!attendance_adapter::has_ended($session)) {
            $result->outcome = self::NOTENDED;
            return self::finish($map, $userid, $result, $dryrun);
        }
        if (self::is_excluded((int) $map->sessionid, $userid)) {
            $result->outcome = self::EXCLUDED;
            return self::finish($map, $userid, $result, $dryrun);
        }
        if (!attendance_adapter::is_eligible($session, $cm, $userid)) {
            $result->outcome = self::INELIGIBLE;
            return self::finish($map, $userid, $result, $dryrun);
        }
        if (attendance_adapter::count_logs((int) $map->sessionid, $userid) > 1) {
            // Table attendance_log has no unique index, and save_log() would update whichever duplicate the database
            // returns last (get_session_log() has no ORDER BY): never write when the target row is ambiguous.
            $result->outcome = self::INVALID;
            $result->reason = [['duplicatelog', null]];
            return self::finish($map, $userid, $result, $dryrun);
        }
        $log = attendance_adapter::get_log((int) $map->sessionid, $userid);
        if (!$log) {
            $result->outcome = self::UNMARKED;
            return self::finish($map, $userid, $result, $dryrun);
        }

        $reqs = mapping::get_requirements((int) $map->id);
        $check = requirements::check((int) $map->courseid, $reqs, $userid);
        $result->check = $check;

        // 2. Earlier changes by this plugin: detect a human decision since, or evidence that went away.
        $state = self::get_state((int) $map->sessionid, $userid);
        if ($state && !empty($state->appliedlogid)) {
            // The status this plugin set (the mapping's target may have been edited since).
            $applied = (int) ($DB->get_field('local_attendancecatchup_log', 'newstatusid', ['id' => $state->appliedlogid])
                ?: $map->targetstatusid);
            if ($state->outcome === self::SUPERSEDED || (int) $log->statusid !== $applied) {
                // Someone else changed the status since (a teacher, an import). Their decision wins.
                $result->outcome = self::SUPERSEDED;
                if (!$dryrun && $state->outcome !== self::SUPERSEDED) {
                    self::audit(
                        $map,
                        $userid,
                        'superseded',
                        $applied,
                        (int) $log->statusid,
                        null,
                        $initiator,
                        $actorid
                    );
                }
                return self::finish($map, $userid, $result, $dryrun);
            }
            $result->outcome = self::CAUGHTUP;
            if (!$check->met) {
                $result->flag = self::FLAG_EVIDENCERESET;
                if (!$dryrun && $state->flag !== self::FLAG_EVIDENCERESET) {
                    self::audit(
                        $map,
                        $userid,
                        'evidencereset',
                        (int) $log->statusid,
                        (int) $log->statusid,
                        self::evidence($reqs, $check),
                        $initiator,
                        $actorid
                    );
                }
            }
            return self::finish($map, $userid, $result, $dryrun);
        }

        // 3. Only the configured Absent status is ever changed.
        if ((int) $log->statusid !== (int) $map->sourcestatusid) {
            $result->outcome = self::NOTABSENT;
            return self::finish($map, $userid, $result, $dryrun);
        }

        // 4. Every requirement satisfied, in time.
        if (!$check->met) {
            $result->outcome = self::INCOMPLETE;
            return self::finish($map, $userid, $result, $dryrun);
        }
        if (!empty($map->deadline)) {
            if (!$check->timeknown) {
                $result->outcome = self::TIMINGREVIEW;
                $result->flag = self::FLAG_TIMINGREVIEW;
                return self::finish($map, $userid, $result, $dryrun);
            }
            if ($check->satisfiedtime > (int) $map->deadline) {
                $result->outcome = self::PASTDEADLINE;
                return self::finish($map, $userid, $result, $dryrun);
            }
        }

        if ($dryrun) {
            $result->outcome = self::WOULDCHANGE;
            return $result;
        }

        // 5. Lock, re-read, write through Attendance's own path.
        $lock = attendance_adapter::get_session_lock((int) $map->sessionid);
        if (!$lock) {
            $result->outcome = self::LOCKED;
            return self::finish($map, $userid, $result, $dryrun);
        }
        try {
            // Re-read everything a concurrent change could have altered since this run loaded it: the mapping
            // (switched off, edited, version raised), an exclusion added a moment ago, and the learner's row.
            $fresh = mapping::get((int) $map->id);
            $stillon = $fresh && ($initiator === self::INITIATOR_MANUAL ? !empty($fresh->enabled) && empty($fresh->relink)
                : mapping::is_automatic($fresh));
            if (!$stillon || (int) $fresh->version !== (int) $map->version) {
                // The setup changed: decide again on the next run with the new setup.
                $result->outcome = self::PENDING;
                return self::finish($fresh ?: $map, $userid, $result, $dryrun);
            }
            if (self::is_excluded((int) $map->sessionid, $userid)) {
                $result->outcome = self::EXCLUDED;
                return self::finish($map, $userid, $result, $dryrun);
            }
            if (attendance_adapter::count_logs((int) $map->sessionid, $userid) > 1) {
                $result->outcome = self::INVALID;
                $result->reason = [['duplicatelog', null]];
                return self::finish($map, $userid, $result, $dryrun);
            }
            $log = attendance_adapter::get_log((int) $map->sessionid, $userid);
            if (!$log || (int) $log->statusid !== (int) $map->sourcestatusid) {
                // Changed while we were checking: a concurrent decision wins.
                $result->outcome = $log ? self::NOTABSENT : self::UNMARKED;
                return self::finish($map, $userid, $result, $dryrun);
            }
            $takenby = $initiator === self::INITIATOR_MANUAL ? $actorid : (int) get_admin()->id;
            // 6. The change, its audit row and the learner's state commit together or not at all.
            $transaction = $DB->start_delegated_transaction();
            try {
                attendance_adapter::set_status($session, $log, (int) $map->targetstatusid, $takenby);
                $logid = self::audit(
                    $map,
                    $userid,
                    'caughtup',
                    (int) $map->sourcestatusid,
                    (int) $map->targetstatusid,
                    self::evidence($reqs, $check),
                    $initiator,
                    $initiator === self::INITIATOR_MANUAL ? $actorid : 0
                );
                $result->outcome = self::CAUGHTUP;
                $result->changed = true;
                self::finish($map, $userid, $result, false, $logid);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                // Roll back here: callers that carry on with the next learner must not run inside a dead transaction.
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }

        if (!empty($map->notify)) {
            notifier::caught_up($map, $session, $userid);
        }
        return $result;
    }

    /**
     * Store the learner's latest state (not for dry runs) and return the result.
     *
     * @param stdClass $map
     * @param int $userid
     * @param stdClass $result
     * @param bool $dryrun
     * @param int $appliedlogid set when this run made the change
     * @return stdClass $result
     */
    protected static function finish(stdClass $map, int $userid, stdClass $result, bool $dryrun, int $appliedlogid = 0): stdClass {
        global $DB;
        if ($dryrun) {
            return $result;
        }
        $state = self::get_state((int) $map->sessionid, $userid);
        $row = $state ?: (object) [
            'sessionid' => (int) $map->sessionid,
            'userid' => $userid,
            'appliedlogid' => 0,
        ];
        $row->mapid = (int) $map->id;
        $row->courseid = (int) $map->courseid;
        $row->outcome = $result->outcome;
        $row->flag = $result->flag;
        $row->reason = $result->reason ? json_encode($result->reason) : null;
        $row->lastchecked = time();
        if ($appliedlogid) {
            $row->appliedlogid = $appliedlogid;
        }
        if (!empty($row->id)) {
            $DB->update_record('local_attendancecatchup_state', $row);
        } else {
            $DB->insert_record('local_attendancecatchup_state', $row);
        }
        return $result;
    }

    /**
     * The stored state of one learner in one session.
     *
     * @param int $sessionid
     * @param int $userid
     * @return stdClass|null
     */
    public static function get_state(int $sessionid, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record('local_attendancecatchup_state', ['sessionid' => $sessionid, 'userid' => $userid]) ?: null;
    }

    /**
     * Whether a learner is excluded from automation in a session.
     *
     * @param int $sessionid
     * @param int $userid
     * @return bool
     */
    public static function is_excluded(int $sessionid, int $userid): bool {
        global $DB;
        return $DB->record_exists('local_attendancecatchup_excl', ['sessionid' => $sessionid, 'userid' => $userid]);
    }

    /**
     * The evidence stored with a change: what was required and what was observed.
     *
     * @param stdClass[] $reqs
     * @param stdClass $check
     * @return string JSON
     */
    protected static function evidence(array $reqs, stdClass $check): string {
        $items = [];
        foreach ($check->items as $item) {
            $items[] = [
                'cmid' => $item->cmid,
                'rule' => $item->rule,
                'state' => $item->state,
                'timemodified' => $item->timemodified,
                'met' => $item->met,
            ];
        }
        return json_encode(['requirements' => $items, 'satisfiedtime' => $check->satisfiedtime]);
    }

    /**
     * Write one audit row.
     *
     * @param stdClass $map
     * @param int $userid the learner
     * @param string $action caughtup, superseded, evidencereset, excluded, included, resumed
     * @param int $prev
     * @param int $new
     * @param string|null $evidence
     * @param string $initiator
     * @param int $actorid the staff member for manual actions (stored as 0 for automatic ones)
     * @param string|null $reason
     * @return int the new row's id
     */
    public static function audit(
        stdClass $map,
        int $userid,
        string $action,
        int $prev,
        int $new,
        ?string $evidence,
        string $initiator,
        int $actorid,
        ?string $reason = null
    ): int {
        global $DB;
        return (int) $DB->insert_record('local_attendancecatchup_log', (object) [
            'mapid' => (int) $map->id,
            'courseid' => (int) $map->courseid,
            'sessionid' => (int) $map->sessionid,
            'userid' => $userid,
            'action' => $action,
            'prevstatusid' => $prev,
            'newstatusid' => $new,
            'mapversion' => (int) $map->version,
            'evidence' => $evidence,
            'initiator' => $initiator,
            // Automatic rows have no person behind them (initiator says so); takenby in attendance_log names the admin.
            'actorid' => $initiator === self::INITIATOR_AUTO ? 0 : $actorid,
            'reason' => $reason,
            'timecreated' => time(),
        ]);
    }

    /**
     * Exclude a learner from automation for one session (a manual override).
     *
     * @param stdClass $map
     * @param int $userid
     * @param string $reason
     * @param int $actorid
     */
    public static function exclude(stdClass $map, int $userid, string $reason, int $actorid): void {
        global $DB;
        if (self::is_excluded((int) $map->sessionid, $userid)) {
            return;
        }
        $DB->insert_record('local_attendancecatchup_excl', (object) [
            'courseid' => (int) $map->courseid,
            'sessionid' => (int) $map->sessionid,
            'userid' => $userid,
            'reason' => $reason,
            'actorid' => $actorid,
            'timecreated' => time(),
        ]);
        self::audit($map, $userid, 'excluded', 0, 0, null, self::INITIATOR_MANUAL, $actorid, $reason);
        self::finish($map, $userid, (object) ['outcome' => self::EXCLUDED, 'flag' => null, 'reason' => null], false);
    }

    /**
     * Give automation back a learner it had stopped for.
     *
     * Two different staff actions, chosen by the learner's situation:
     * - Excluded: the exclusion is lifted (audit "included"). Everything else is kept, including the memory of a
     *   change this plugin made and a person reversed afterwards, so a reversal is still never reapplied.
     * - Not excluded (superseded or flagged): automation resumes for real (audit "resumed", brief question 8): the
     *   earlier change is forgotten and the learner is judged on their current status only. If a person set them
     *   back to the Absent status, the next check may change them to Caught Up again.
     *
     * @param stdClass $map
     * @param int $userid
     * @param int $actorid
     * @param string $reason
     */
    public static function resume(stdClass $map, int $userid, int $actorid, string $reason = ''): void {
        global $DB;
        $excluded = self::is_excluded((int) $map->sessionid, $userid);
        $state = self::get_state((int) $map->sessionid, $userid);
        if ($excluded) {
            $DB->delete_records('local_attendancecatchup_excl', ['sessionid' => (int) $map->sessionid, 'userid' => $userid]);
            if ($state) {
                $state->outcome = self::PENDING;
                $DB->update_record('local_attendancecatchup_state', $state);
            }
        } else if ($state && ($state->outcome === self::SUPERSEDED || $state->flag)) {
            $state->appliedlogid = 0;
            $state->outcome = self::PENDING;
            $state->flag = null;
            $DB->update_record('local_attendancecatchup_state', $state);
        }
        self::audit($map, $userid, $excluded ? 'included' : 'resumed', 0, 0, null, self::INITIATOR_MANUAL, $actorid, $reason);
    }

    /**
     * Check every marked learner of a session (after attendance was taken, or by hand).
     *
     * @param stdClass $map
     * @param bool $dryrun
     * @param string $initiator
     * @param int $actorid
     * @return stdClass[] userid => result
     */
    public static function process_session(
        stdClass $map,
        bool $dryrun = false,
        string $initiator = self::INITIATOR_AUTO,
        int $actorid = 0
    ): array {
        $results = [];
        foreach (attendance_adapter::get_marked_userids((int) $map->sessionid) as $userid) {
            $results[$userid] = self::process_safely($map, $userid, $dryrun, $initiator, $actorid);
        }
        return $results;
    }

    /**
     * process(), but a failure for one learner is recorded and does not stop the caller's loop.
     *
     * The failed check's transaction has already been rolled back by process(). The learner's state gets
     * outcome ERROR and a new lastchecked, so a learner whose check keeps failing moves to the back of the
     * scheduled sweep instead of heading every batch.
     *
     * @param stdClass $map
     * @param int $userid
     * @param bool $dryrun
     * @param string $initiator
     * @param int $actorid
     * @return stdClass the result; outcome ERROR on a failure
     */
    public static function process_safely(
        stdClass $map,
        int $userid,
        bool $dryrun = false,
        string $initiator = self::INITIATOR_AUTO,
        int $actorid = 0
    ): stdClass {
        try {
            return self::process($map, $userid, $dryrun, $initiator, $actorid);
        } catch (\Throwable $e) {
            debugging('local_attendancecatchup: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $result = (object) ['outcome' => self::ERROR, 'flag' => null, 'reason' => [['exception', null]],
                'check' => null, 'changed' => false];
            if (!$dryrun) {
                try {
                    self::finish($map, $userid, $result, false);
                } catch (\Throwable $e2) {
                    debugging('local_attendancecatchup: ' . $e2->getMessage(), DEBUG_DEVELOPER);
                }
            }
            return $result;
        }
    }

    /**
     * Check one learner against every automatic mapping that requires an activity (after a completion change).
     *
     * @param int $cmid
     * @param int $userid
     * @return stdClass[] mapid => result
     */
    public static function process_completion(int $cmid, int $userid): array {
        global $DB;
        $sql = "SELECT m.*
                  FROM {local_attendancecatchup_map} m
                  JOIN {local_attendancecatchup_req} r ON r.mapid = m.id
                 WHERE r.cmid = :cmid AND m.enabled = 1 AND m.confirmed = 1 AND m.relink = 0";
        $results = [];
        foreach ($DB->get_records_sql($sql, ['cmid' => $cmid]) as $map) {
            // One failing mapping must not stop the others; the scheduled sweep retries it.
            $results[$map->id] = self::process_safely($map, $userid);
        }
        return $results;
    }

    /**
     * The scheduled sweep: learners still Absent (or changed by this plugin) in automatic mappings of ended
     * sessions, least recently checked first, at most $limit of them.
     *
     * Covers absences entered late or imported, missed events and earlier transient failures.
     *
     * @param int $limit
     * @return int learners checked
     */
    public static function process_batch(int $limit): int {
        global $DB;
        $now = time();
        $sql = "SELECT l.id AS logid, m.id AS mapid, l.studentid AS userid, COALESCE(s.lastchecked, 0) AS lastchecked
                  FROM {local_attendancecatchup_map} m
                  JOIN {attendance_sessions} ses ON ses.id = m.sessionid
                  JOIN {attendance_log} l ON l.sessionid = m.sessionid
             LEFT JOIN {local_attendancecatchup_state} s ON s.sessionid = m.sessionid AND s.userid = l.studentid
                 WHERE m.enabled = 1 AND m.confirmed = 1 AND m.relink = 0
                       AND ses.sessdate + ses.duration <= :now
                       AND (l.statusid = m.sourcestatusid OR (s.appliedlogid > 0 AND s.outcome <> :superseded))
                       AND (s.id IS NULL OR s.outcome NOT IN (:excluded, :pastdeadline))
              ORDER BY COALESCE(s.lastchecked, 0) ASC, l.id ASC";
        $rows = $DB->get_records_sql($sql, [
            'now' => $now,
            'superseded' => self::SUPERSEDED,
            'excluded' => self::EXCLUDED,
            'pastdeadline' => self::PASTDEADLINE,
        ], 0, $limit);
        $maps = [];
        $done = [];
        foreach ($rows as $row) {
            $key = $row->mapid . '-' . $row->userid;
            if (isset($done[$key])) {
                continue;
            }
            $done[$key] = true;
            $maps[$row->mapid] = $maps[$row->mapid] ?? mapping::get((int) $row->mapid);
            if (!$maps[$row->mapid]) {
                continue;
            }
            // One learner's failure must not stop the sweep; it is recorded and retried later.
            self::process_safely($maps[$row->mapid], (int) $row->userid);
        }
        return count($done);
    }
}
