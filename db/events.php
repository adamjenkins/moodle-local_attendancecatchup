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
 * Event observers for local_attendancecatchup.
 *
 * Every observer only queues an ad-hoc task: the work runs later, after the source
 * transaction has committed, under the cron service identity (see classes/local/engine.php).
 *
 * @package    local_attendancecatchup
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\course_module_completion_updated',
        'callback' => '\local_attendancecatchup\observer::completion_updated',
        'internal' => false,
    ],
    [
        'eventname' => '\mod_attendance\event\attendance_taken',
        'callback' => '\local_attendancecatchup\observer::attendance_taken',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\course_reset_ended',
        'callback' => '\local_attendancecatchup\observer::course_reset_ended',
    ],
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\local_attendancecatchup\observer::course_deleted',
    ],
];
