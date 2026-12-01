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
 * Learner notifications (off unless a mapping turns them on).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notifier {
    /**
     * Tell a learner that a missed session is now Caught Up.
     *
     * @param stdClass $map
     * @param stdClass $session
     * @param int $userid
     */
    public static function caught_up(stdClass $map, stdClass $session, int $userid): void {
        $course = get_course((int) $map->courseid);
        $context = \context_course::instance($course->id);
        // A user record, not the id: core_date::get_user_timezone() reads a non-object as a forced timezone.
        $user = \core_user::get_user($userid);
        $a = (object) [
            // Plain-text message: no HTML escaping (an & must arrive as &).
            'course' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
            'session' => userdate(
                (int) $session->sessdate,
                get_string('strftimedatetime', 'langconfig'),
                $user ? \core_date::get_user_timezone($user) : 99
            ),
        ];
        $url = new \moodle_url('/local/attendancecatchup/my.php', ['id' => $course->id]);

        $message = new \core\message\message();
        $message->component = 'local_attendancecatchup';
        $message->name = 'caughtup';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $userid;
        $message->subject = get_string('notify:subject', 'local_attendancecatchup', $a);
        $message->fullmessage = get_string('notify:body', 'local_attendancecatchup', $a);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = get_string('notify:subject', 'local_attendancecatchup', $a);
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = get_string('myprogress', 'local_attendancecatchup');
        $message->courseid = $course->id;
        try {
            message_send($message);
        } catch (\Throwable $e) {
            // A failed notification never undoes or repeats the attendance change.
            debugging('local_attendancecatchup notification: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
