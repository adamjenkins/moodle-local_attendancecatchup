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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the activity catalogue, rules and completion checks.
 *
 * @package    local_attendancecatchup
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\local\requirements
 */
#[\PHPUnit\Framework\Attributes\CoversClass(requirements::class)]
final class requirements_test extends \advanced_testcase {
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass page, automatic view completion */
    protected $page;
    /** @var \stdClass assignment, completion requires a passing grade */
    protected $assign;
    /** @var \stdClass URL, automatic view completion */
    protected $url;
    /** @var \stdClass label, no completion */
    protected $label;
    /** @var \stdClass page, manual completion */
    protected $manual;

    /**
     * Create the course and Attendance fixtures every test starts from.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enablecompletion', 1);
        $this->setAdminUser();
        $dg = $this->getDataGenerator();
        $this->course = $dg->create_course(['enablecompletion' => 1, 'summary' => '', 'numsections' => 2]);
        $this->page = $dg->create_module('page', ['course' => $this->course->id, 'section' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
        $this->assign = $dg->create_module('assign', ['course' => $this->course->id, 'section' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1, 'completionpassgrade' => 1,
            'gradepass' => 50, 'grade' => 100]);
        $this->url = $dg->create_module('url', ['course' => $this->course->id, 'section' => 2,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
        $this->label = $dg->create_module('label', ['course' => $this->course->id, 'section' => 2]);
        $this->manual = $dg->create_module('page', ['course' => $this->course->id, 'section' => 2,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $dg->get_plugin_generator('local_attendancecatchup')->create_attendance_setup(['course' => $this->course]);
    }

    /**
     * The catalogue's activities, keyed by cmid.
     *
     * @return \stdClass[]
     */
    protected function catalogue_by_cmid(): array {
        $bycmid = [];
        foreach (requirements::get_catalogue((int) $this->course->id) as $section) {
            foreach ($section->activities as $activity) {
                $this->assertSame($section->num, $activity->sectionnum);
                $bycmid[$activity->cmid] = $activity;
            }
        }
        return $bycmid;
    }

    public function test_catalogue_lists_every_module_dynamically(): void {
        $acts = $this->catalogue_by_cmid();

        $this->assertCount(5, $acts, 'Every activity except Attendance itself.');
        foreach ([$this->page, $this->assign, $this->url, $this->manual] as $mod) {
            $this->assertTrue($acts[(int) $mod->cmid]->available);
            $this->assertSame('', $acts[(int) $mod->cmid]->reason);
        }
        $this->assertSame(1, $acts[(int) $this->page->cmid]->sectionnum);
        $this->assertSame(2, $acts[(int) $this->url->cmid]->sectionnum);
        $this->assertSame('url', $acts[(int) $this->url->cmid]->modname);

        $label = $acts[(int) $this->label->cmid];
        $this->assertFalse($label->available);
        $this->assertSame(get_string('unavailable:nocompletion', 'local_attendancecatchup'), $label->reason);
        $this->assertSame(get_string('method:none', 'local_attendancecatchup'), $label->method);

        $this->assertTrue($acts[(int) $this->manual->cmid]->manual);
        $this->assertSame(get_string('method:manual', 'local_attendancecatchup'), $acts[(int) $this->manual->cmid]->method);
        $this->assertSame(
            get_string('method:automaticpass', 'local_attendancecatchup'),
            $acts[(int) $this->assign->cmid]->method
        );
        $this->assertSame(get_string('method:automatic', 'local_attendancecatchup'), $acts[(int) $this->page->cmid]->method);
        $this->assertTrue($acts[(int) $this->assign->cmid]->supportspass);
        $this->assertFalse($acts[(int) $this->page->cmid]->supportspass);
    }

    public function test_catalogue_with_course_completion_disabled(): void {
        global $DB;
        $DB->set_field('course', 'enablecompletion', 0, ['id' => $this->course->id]);
        rebuild_course_cache((int) $this->course->id, true);

        $acts = $this->catalogue_by_cmid();

        $this->assertCount(5, $acts);
        foreach ($acts as $act) {
            $this->assertFalse($act->available);
            $this->assertSame(get_string('unavailable:coursecompletion', 'local_attendancecatchup'), $act->reason);
        }
    }

    public function test_rules_for_offers_pass_only_with_pass_grade_completion(): void {
        $modinfo = get_fast_modinfo($this->course->id);
        $this->assertSame(
            [requirements::RULE_COMPLETE, requirements::RULE_COMPLETEORFAIL, requirements::RULE_PASS],
            requirements::rules_for($modinfo->get_cm((int) $this->assign->cmid))
        );
        $this->assertSame(
            [requirements::RULE_COMPLETE, requirements::RULE_COMPLETEORFAIL],
            requirements::rules_for($modinfo->get_cm((int) $this->page->cmid))
        );
        $this->assertSame(
            [requirements::RULE_COMPLETE, requirements::RULE_COMPLETEORFAIL],
            requirements::rules_for($modinfo->get_cm((int) $this->manual->cmid))
        );
    }

    /**
     * Data provider: every state against every rule.
     *
     * @return array
     */
    public static function state_rule_provider(): array {
        $expected = [
            'complete' => [
                COMPLETION_INCOMPLETE => false, COMPLETION_COMPLETE => true, COMPLETION_COMPLETE_PASS => true,
                COMPLETION_COMPLETE_FAIL => false, COMPLETION_COMPLETE_FAIL_HIDDEN => false,
            ],
            'completeorfail' => [
                COMPLETION_INCOMPLETE => false, COMPLETION_COMPLETE => true, COMPLETION_COMPLETE_PASS => true,
                COMPLETION_COMPLETE_FAIL => true, COMPLETION_COMPLETE_FAIL_HIDDEN => true,
            ],
            'pass' => [
                COMPLETION_INCOMPLETE => false, COMPLETION_COMPLETE => false, COMPLETION_COMPLETE_PASS => true,
                COMPLETION_COMPLETE_FAIL => false, COMPLETION_COMPLETE_FAIL_HIDDEN => false,
            ],
        ];
        $cases = [];
        foreach ($expected as $rule => $states) {
            foreach ($states as $state => $meets) {
                $cases["{$rule}, state {$state}"] = [$rule, $state, $meets];
            }
        }
        return $cases;
    }

    /**
     * The rule matrix.
     *
     * @param string $rule
     * @param int $state
     * @param bool $meets
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('state_rule_provider')]
    public function test_state_meets_rule(string $rule, int $state, bool $meets): void {
        $this->assertSame($meets, requirements::state_meets_rule($rule, $state));
    }

    public function test_unknown_rule_never_meets(): void {
        $this->assertFalse(requirements::state_meets_rule('bogus', COMPLETION_COMPLETE_PASS));
    }

    public function test_check_reads_completion_and_times(): void {
        $dg = $this->getDataGenerator();
        $gen = $dg->get_plugin_generator('local_attendancecatchup');
        $learner = $dg->create_and_enrol($this->course, 'student');
        $reqs = [
            (object) ['cmid' => $this->page->cmid, 'rule' => 'complete', 'allowmanual' => 0],
            (object) ['cmid' => $this->assign->cmid, 'rule' => 'pass', 'allowmanual' => 0],
        ];

        $check = requirements::check((int) $this->course->id, $reqs, (int) $learner->id);
        $this->assertFalse($check->met);
        $this->assertCount(2, $check->items);

        $gen->set_completion((int) $this->page->cmid, (int) $learner->id, COMPLETION_COMPLETE, 1000);
        $gen->set_completion((int) $this->assign->cmid, (int) $learner->id, COMPLETION_COMPLETE_FAIL, 2000);
        $check = requirements::check((int) $this->course->id, $reqs, (int) $learner->id);
        $this->assertFalse($check->met);

        $gen->set_completion((int) $this->assign->cmid, (int) $learner->id, COMPLETION_COMPLETE_PASS, 3000);
        $check = requirements::check((int) $this->course->id, $reqs, (int) $learner->id);
        $this->assertTrue($check->met);
        $this->assertTrue($check->timeknown);
        $this->assertSame(3000, $check->satisfiedtime);
        $this->assertSame(COMPLETION_COMPLETE_PASS, $check->items[1]->state);
        $this->assertSame(3000, $check->items[1]->timemodified);

        // No requirements: never met.
        $this->assertFalse(requirements::check((int) $this->course->id, [], (int) $learner->id)->met);
    }

    public function test_requirement_problem_for_manual_needs_opt_in(): void {
        $req = (object) ['cmid' => $this->manual->cmid, 'rule' => 'complete', 'allowmanual' => 0];
        $this->assertSame(
            ['manualnotallowed', format_string($this->manual->name)],
            requirements::get_requirement_problem((int) $this->course->id, $req)
        );
        $req->allowmanual = 1;
        $this->assertNull(requirements::get_requirement_problem((int) $this->course->id, $req));
    }
}
