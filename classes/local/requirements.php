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

use cm_info;
use completion_info;
use stdClass;

/**
 * Course activities as catch-up evidence, read only through modinfo and the Completion API.
 *
 * There is no list of module types: any activity or resource that publishes standard Moodle
 * completion qualifies, including modules installed later.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class requirements {
    /** Complete, or complete and passed. A failed completion does not count. */
    public const RULE_COMPLETE = 'complete';
    /** Complete, passed or failed: the organisation accepts completed work that did not pass. */
    public const RULE_COMPLETEORFAIL = 'completeorfail';
    /** Complete and passed only; offered where the activity's completion requires a passing grade. */
    public const RULE_PASS = 'pass';

    /**
     * Every rule identifier.
     *
     * @return string[]
     */
    public static function all_rules(): array {
        return [self::RULE_COMPLETE, self::RULE_COMPLETEORFAIL, self::RULE_PASS];
    }

    /**
     * Load completion code.
     */
    protected static function require_completion(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        // The catalogue needs the course library for section names.
        require_once($CFG->dirroot . '/course/lib.php');
    }

    /**
     * Whether an activity's completion has a meaningful "passed" state.
     *
     * @param cm_info $cm
     * @return bool
     */
    public static function supports_pass(cm_info $cm): bool {
        self::require_completion();
        return (int) $cm->completion === COMPLETION_TRACKING_AUTOMATIC && !empty($cm->completionpassgrade);
    }

    /**
     * The rules a teacher may choose for an activity.
     *
     * @param cm_info $cm
     * @return string[]
     */
    public static function rules_for(cm_info $cm): array {
        $rules = [self::RULE_COMPLETE, self::RULE_COMPLETEORFAIL];
        if (self::supports_pass($cm)) {
            $rules[] = self::RULE_PASS;
        }
        return $rules;
    }

    /**
     * Every activity and resource in a course, grouped by section, with whether it can be catch-up evidence.
     *
     * @param int $courseid
     * @return array of section objects: num, name, activities[] (cmid, name, modname, completion, method,
     *               available, reason, supportspass, rules)
     */
    public static function get_catalogue(int $courseid): array {
        self::require_completion();
        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course);
        $completion = new completion_info($course);
        $courseenabled = $completion->is_enabled();

        $sections = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            $entry = (object) [
                'num' => (int) $section->section,
                'name' => get_section_name($course, $section),
                'activities' => [],
            ];
            foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                if ($cm->deletioninprogress || $cm->modname === 'attendance' || $cm->modname === 'subsection') {
                    continue;
                }
                $entry->activities[] = self::describe($cm, $courseenabled);
            }
            $sections[] = $entry;
        }
        return $sections;
    }

    /**
     * How one activity can serve as evidence.
     *
     * @param cm_info $cm
     * @param bool $courseenabled whether completion tracking is on for the course
     * @return stdClass
     */
    public static function describe(cm_info $cm, bool $courseenabled): stdClass {
        self::require_completion();
        $tracking = (int) $cm->completion;
        $available = true;
        $reason = '';
        if (!$courseenabled) {
            $available = false;
            $reason = get_string('unavailable:coursecompletion', 'local_attendancecatchup');
        } else if ($tracking === COMPLETION_TRACKING_NONE) {
            $available = false;
            $reason = get_string('unavailable:nocompletion', 'local_attendancecatchup');
        }
        if ($tracking === COMPLETION_TRACKING_MANUAL) {
            $method = get_string('method:manual', 'local_attendancecatchup');
        } else if ($tracking === COMPLETION_TRACKING_AUTOMATIC) {
            $method = self::supports_pass($cm)
                ? get_string('method:automaticpass', 'local_attendancecatchup')
                : get_string('method:automatic', 'local_attendancecatchup');
        } else {
            $method = get_string('method:none', 'local_attendancecatchup');
        }
        return (object) [
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(),
            'modname' => $cm->modname,
            'modfullname' => $cm->get_module_type_name(),
            'sectionnum' => (int) $cm->sectionnum,
            'completion' => $tracking,
            'manual' => $tracking === COMPLETION_TRACKING_MANUAL,
            'method' => $method,
            'available' => $available,
            'reason' => $reason,
            'supportspass' => self::supports_pass($cm),
            'rules' => self::rules_for($cm),
        ];
    }

    /**
     * What makes a stored requirement unusable now, or null when it is usable.
     *
     * @param int $courseid
     * @param stdClass $req local_attendancecatchup_req row
     * @return array|null [problem identifier, string parameter]
     */
    public static function get_requirement_problem(int $courseid, stdClass $req): ?array {
        self::require_completion();
        $modinfo = get_fast_modinfo($courseid);
        $cm = $modinfo->cms[(int) $req->cmid] ?? null;
        if (!$cm || $cm->deletioninprogress) {
            return ['cmmissing', (string) $req->cmid];
        }
        $name = $cm->get_formatted_name();
        $completion = new completion_info($modinfo->get_course());
        if (!$completion->is_enabled()) {
            return ['coursecompletion', $name];
        }
        $tracking = (int) $cm->completion;
        if ($tracking === COMPLETION_TRACKING_NONE) {
            return ['nocompletion', $name];
        }
        if ($tracking === COMPLETION_TRACKING_MANUAL && empty($req->allowmanual)) {
            return ['manualnotallowed', $name];
        }
        if (!in_array($req->rule, self::all_rules(), true)) {
            return ['badrule', $name];
        }
        if ($req->rule === self::RULE_PASS && !self::supports_pass($cm)) {
            return ['passunsupported', $name];
        }
        return null;
    }

    /**
     * Whether a completion state satisfies a rule.
     *
     * COMPLETION_COMPLETE_FAIL_HIDDEN (a fail whose grade the learner cannot see yet) counts as a fail.
     *
     * @param string $rule
     * @param int $state completion state constant
     * @return bool
     */
    public static function state_meets_rule(string $rule, int $state): bool {
        self::require_completion();
        switch ($rule) {
            case self::RULE_COMPLETE:
                return in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
            case self::RULE_COMPLETEORFAIL:
                return in_array(
                    $state,
                    [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS, COMPLETION_COMPLETE_FAIL, COMPLETION_COMPLETE_FAIL_HIDDEN],
                    true
                );
            case self::RULE_PASS:
                return $state === COMPLETION_COMPLETE_PASS;
        }
        return false;
    }

    /**
     * Read every requirement of a mapping for one learner.
     *
     * @param int $courseid
     * @param stdClass[] $reqs local_attendancecatchup_req rows
     * @param int $userid
     * @return stdClass met (bool), satisfiedtime (int, 0 when any completion time is unknown), items[]
     *                  (cmid, name, rule, state, timemodified, met)
     */
    public static function check(int $courseid, array $reqs, int $userid): stdClass {
        self::require_completion();
        $modinfo = get_fast_modinfo($courseid);
        $completion = new completion_info($modinfo->get_course());
        $result = (object) ['met' => !empty($reqs), 'satisfiedtime' => 0, 'timeknown' => true, 'items' => []];
        foreach ($reqs as $req) {
            $cm = $modinfo->cms[(int) $req->cmid] ?? null;
            $item = (object) [
                'cmid' => (int) $req->cmid,
                'name' => $cm ? $cm->get_formatted_name() : '',
                'rule' => $req->rule,
                'state' => COMPLETION_INCOMPLETE,
                'timemodified' => 0,
                'met' => false,
            ];
            if ($cm && !$cm->deletioninprogress) {
                $data = $completion->get_data($cm, false, $userid);
                $item->state = (int) $data->completionstate;
                $item->timemodified = (int) ($data->timemodified ?? 0);
                $item->met = self::state_meets_rule($req->rule, $item->state);
            }
            if (!$item->met) {
                $result->met = false;
            } else if ($item->timemodified <= 0) {
                $result->timeknown = false;
            } else {
                $result->satisfiedtime = max($result->satisfiedtime, $item->timemodified);
            }
            $result->items[] = $item;
        }
        if (!$result->timeknown) {
            $result->satisfiedtime = 0;
        }
        return $result;
    }
}
