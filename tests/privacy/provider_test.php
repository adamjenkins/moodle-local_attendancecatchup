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

namespace local_attendancecatchup\privacy;

use context_course;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use stdClass;

/**
 * Tests for the local_attendancecatchup privacy provider.
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_attendancecatchup\privacy\provider
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * A course with one Attendance session, its mapping, and records for two learners handled by one teacher.
     *
     * The mapping was last saved by $editor. The teacher excluded and audited both learners.
     *
     * @return stdClass course, context, sessionid, mapid, learner, other, teacher, editor, outsider
     */
    private function create_fixture(): stdClass {
        global $DB;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1, 'summary' => '']);
        $attendance = $generator->create_module('attendance', ['course' => $course->id]);
        $sessionid = (int) $DB->insert_record('attendance_sessions', (object) [
            'attendanceid' => $attendance->id,
            'groupid' => 0,
            'sessdate' => time() - WEEKSECS,
            'duration' => HOURSECS,
            'lasttaken' => 0,
            'lasttakenby' => 0,
            'timemodified' => time(),
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'statusset' => 0,
        ]);
        $learner = $generator->create_and_enrol($course, 'student');
        $other = $generator->create_and_enrol($course, 'student');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $editor = $generator->create_and_enrol($course, 'editingteacher');
        $outsider = $generator->create_user();

        $mapid = (int) $DB->insert_record('local_attendancecatchup_map', (object) [
            'courseid' => $course->id,
            'attendanceid' => $attendance->id,
            'sessionid' => $sessionid,
            'enabled' => 1,
            'usermodified' => $editor->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        foreach ([$learner, $other] as $user) {
            $this->add_learner_rows($course->id, $sessionid, $mapid, (int) $user->id, (int) $teacher->id);
        }

        return (object) [
            'course' => $course,
            'context' => context_course::instance($course->id),
            'sessionid' => $sessionid,
            'mapid' => $mapid,
            'learner' => $learner,
            'other' => $other,
            'teacher' => $teacher,
            'editor' => $editor,
            'outsider' => $outsider,
        ];
    }

    /**
     * Add a state, an audit row and an exclusion for one learner.
     *
     * @param int $courseid
     * @param int $sessionid
     * @param int $mapid
     * @param int $userid the learner
     * @param int $actorid the staff member
     */
    private function add_learner_rows(int $courseid, int $sessionid, int $mapid, int $userid, int $actorid): void {
        global $DB;
        $DB->insert_record('local_attendancecatchup_state', (object) [
            'mapid' => $mapid,
            'courseid' => $courseid,
            'sessionid' => $sessionid,
            'userid' => $userid,
            'outcome' => 'excluded',
            'lastchecked' => time(),
        ]);
        $DB->insert_record('local_attendancecatchup_log', (object) [
            'mapid' => $mapid,
            'courseid' => $courseid,
            'sessionid' => $sessionid,
            'userid' => $userid,
            'action' => 'excluded',
            'evidence' => '{}',
            'initiator' => 'manual',
            'actorid' => $actorid,
            'reason' => 'Agreed with the learner',
            'timecreated' => time(),
        ]);
        $DB->insert_record('local_attendancecatchup_excl', (object) [
            'courseid' => $courseid,
            'sessionid' => $sessionid,
            'userid' => $userid,
            'reason' => 'Agreed with the learner',
            'actorid' => $actorid,
            'timecreated' => time(),
        ]);
    }

    /**
     * The metadata describes the four tables and the message subsystem.
     */
    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('local_attendancecatchup'));
        $names = array_map(fn($item) => $item->get_name(), $collection->get_collection());
        $expected = [
            'local_attendancecatchup_state',
            'local_attendancecatchup_log',
            'local_attendancecatchup_excl',
            'local_attendancecatchup_map',
            'core_message',
        ];
        foreach ($expected as $name) {
            $this->assertContains($name, $names);
        }
    }

    /**
     * Learners, staff who acted and the last editor of a mapping all have the course context; outsiders do not.
     */
    public function test_get_contexts_for_userid(): void {
        $this->resetAfterTest();
        $fixture = $this->create_fixture();
        $contextid = (int) $fixture->context->id;

        foreach (['learner', 'other', 'teacher', 'editor'] as $who) {
            $contextlist = provider::get_contexts_for_userid((int) $fixture->$who->id);
            $this->assertEquals([$contextid], array_map('intval', $contextlist->get_contextids()), $who);
        }
        $this->assertEmpty(provider::get_contexts_for_userid((int) $fixture->outsider->id)->get_contextids());
    }

    /**
     * A learner's export holds their own progress, audit and exclusions; a teacher's holds the actions they took.
     */
    public function test_export_user_data(): void {
        $this->resetAfterTest();
        $fixture = $this->create_fixture();
        $component = 'local_attendancecatchup';
        $base = get_string('pluginname', $component);

        $this->export_context_data_for_user((int) $fixture->learner->id, $fixture->context, $component);
        $writer = writer::with_context($fixture->context);
        $this->assertTrue($writer->has_any_data());
        $states = $writer->get_data([$base, get_string('privacy:path:states', $component)]);
        $this->assertCount(1, $states->states);
        $this->assertEquals(get_string('outcome:excluded', $component), $states->states[0]['outcome']);
        $audit = $writer->get_data([$base, get_string('privacy:path:audit', $component)]);
        $this->assertCount(1, $audit->audit);
        $this->assertEquals('Agreed with the learner', $audit->audit[0]['reason']);
        $exclusions = $writer->get_data([$base, get_string('privacy:path:exclusions', $component)]);
        $this->assertCount(1, $exclusions->exclusions);
        $this->assertEmpty($writer->get_data([$base, get_string('privacy:path:actions', $component)]));

        writer::reset();
        $this->export_context_data_for_user((int) $fixture->teacher->id, $fixture->context, $component);
        $writer = writer::with_context($fixture->context);
        $actions = $writer->get_data([$base, get_string('privacy:path:actions', $component)]);
        // Two audit rows and two exclusions, one of each per learner; the learners are not named.
        $this->assertCount(4, $actions->actions);
        foreach ($actions->actions as $action) {
            $this->assertArrayNotHasKey('userid', $action);
        }
        $this->assertEmpty($writer->get_data([$base, get_string('privacy:path:states', $component)]));

        writer::reset();
        $this->export_context_data_for_user((int) $fixture->editor->id, $fixture->context, $component);
        $writer = writer::with_context($fixture->context);
        $actions = $writer->get_data([$base, get_string('privacy:path:actions', $component)]);
        $this->assertCount(1, $actions->actions);
    }

    /**
     * Deleting a learner removes their rows only; deleting a teacher keeps the learners' audit and clears the actor.
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $this->resetAfterTest();
        $fixture = $this->create_fixture();
        $component = 'local_attendancecatchup';
        $courseid = $fixture->course->id;
        $contextids = [$fixture->context->id];

        provider::delete_data_for_user(new approved_contextlist($fixture->learner, $component, $contextids));
        foreach (['local_attendancecatchup_state', 'local_attendancecatchup_log', 'local_attendancecatchup_excl'] as $table) {
            $this->assertFalse($DB->record_exists($table, ['userid' => $fixture->learner->id]), $table);
            $this->assertTrue($DB->record_exists($table, ['userid' => $fixture->other->id]), $table);
        }

        provider::delete_data_for_user(new approved_contextlist($fixture->teacher, $component, $contextids));
        $byteacher = ['courseid' => $courseid, 'actorid' => $fixture->teacher->id];
        $this->assertEquals(0, $DB->count_records('local_attendancecatchup_log', $byteacher));
        $this->assertEquals(0, $DB->count_records('local_attendancecatchup_excl', $byteacher));
        $log = $DB->get_record('local_attendancecatchup_log', ['userid' => $fixture->other->id], '*', MUST_EXIST);
        $this->assertEquals(0, $log->actorid);
        $excl = $DB->get_record('local_attendancecatchup_excl', ['userid' => $fixture->other->id], '*', MUST_EXIST);
        $this->assertEquals(0, $excl->actorid);

        provider::delete_data_for_user(new approved_contextlist($fixture->editor, $component, $contextids));
        $map = $DB->get_record('local_attendancecatchup_map', ['id' => $fixture->mapid], '*', MUST_EXIST);
        $this->assertEquals(0, $map->usermodified);
        $this->assertEquals($fixture->sessionid, $map->sessionid);
    }

    /**
     * Deleting a course context's data removes every learner record of that course only; the configuration stays.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        $this->resetAfterTest();
        $fixture = $this->create_fixture();
        $second = $this->create_fixture();

        provider::delete_data_for_all_users_in_context($fixture->context);

        foreach (['local_attendancecatchup_state', 'local_attendancecatchup_log', 'local_attendancecatchup_excl'] as $table) {
            $this->assertEquals(0, $DB->count_records($table, ['courseid' => $fixture->course->id]), $table);
            $this->assertEquals(2, $DB->count_records($table, ['courseid' => $second->course->id]), $table);
        }
        $map = $DB->get_record('local_attendancecatchup_map', ['id' => $fixture->mapid], '*', MUST_EXIST);
        $this->assertEquals(0, $map->usermodified);
        $usermodified = $DB->get_field('local_attendancecatchup_map', 'usermodified', ['id' => $second->mapid]);
        $this->assertEquals($second->editor->id, $usermodified);
    }

    /**
     * The userlist lists learners and staff, and deleting a userlist behaves like deleting each user.
     */
    public function test_userlist(): void {
        global $DB;
        $this->resetAfterTest();
        $fixture = $this->create_fixture();
        $component = 'local_attendancecatchup';

        $userlist = new userlist($fixture->context, $component);
        provider::get_users_in_context($userlist);
        $expected = array_map('intval', [
            $fixture->learner->id, $fixture->other->id, $fixture->teacher->id, $fixture->editor->id,
        ]);
        $actual = array_map('intval', $userlist->get_userids());
        sort($expected);
        sort($actual);
        $this->assertEquals($expected, $actual);

        $approved = new approved_userlist($fixture->context, $component, [$fixture->learner->id, $fixture->teacher->id]);
        provider::delete_data_for_users($approved);

        $this->assertFalse($DB->record_exists('local_attendancecatchup_state', ['userid' => $fixture->learner->id]));
        $this->assertFalse($DB->record_exists('local_attendancecatchup_log', ['userid' => $fixture->learner->id]));
        $this->assertFalse($DB->record_exists('local_attendancecatchup_excl', ['userid' => $fixture->learner->id]));
        $this->assertTrue($DB->record_exists('local_attendancecatchup_state', ['userid' => $fixture->other->id]));
        $log = $DB->get_record('local_attendancecatchup_log', ['userid' => $fixture->other->id], '*', MUST_EXIST);
        $this->assertEquals(0, $log->actorid);
        $usermodified = $DB->get_field('local_attendancecatchup_map', 'usermodified', ['id' => $fixture->mapid]);
        $this->assertEquals($fixture->editor->id, $usermodified);

        $userlist = new userlist($fixture->context, $component);
        provider::get_users_in_context($userlist);
        $remaining = array_map('intval', $userlist->get_userids());
        $this->assertContains((int) $fixture->editor->id, $remaining);
        $this->assertContains((int) $fixture->other->id, $remaining);
        $this->assertNotContains((int) $fixture->learner->id, $remaining);
        $this->assertNotContains((int) $fixture->teacher->id, $remaining);
    }
}
