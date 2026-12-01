# Changelog

All notable changes to this plugin are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [0.1.0] - 2026-12-01

First release.

### Added

- Tables `local_attendancecatchup_map` (one setup per Attendance session), `local_attendancecatchup_req` (required activities with
  their rule and manual-completion opt-in), `local_attendancecatchup_state` (latest check per learner and session),
  `local_attendancecatchup_log` (audit) and `local_attendancecatchup_excl` (exclusions).
- Status changes through `mod_attendance_structure::save_log()`, behind `local\attendance_adapter`, under the
  `mod_attendance_sessionwrite` lock shared with local_attendancezoomimport. Only a row whose status is the setup's
  Absent status is changed; no row is ever created.
- Observers for `course_module_completion_updated` and `mod_attendance\event\attendance_taken` (both queue ad hoc
  tasks), `course_reset_ended` and `course_deleted`; scheduled task `reconcile_all` every 15 minutes in batches
  (setting `batchsize`, default 500).
- Pages: sessions and setups, one session's setup, bulk copy with per-session review, "Reconcile now" with dry-run
  preview, exclusions, report and audit with downloads, and the learner's "My catch-up".
- Capabilities `configure`, `reconcile`, `viewreports`, `manageoverrides` and `viewownprogress`; message provider
  `caughtup` (used only where a setup turns notifications on).
- Course backup (`backup_local_attendancecatchup_plugin`): setups and requirements only, no learner data. Restore
  (`restore_local_attendancecatchup_plugin`) relinks session, statuses, Attendance and activities in
  `after_restore_course()` through the restore's id mappings; a setup with an unmatched status or activity is
  restored with `relink` = 1, one without its session is skipped, and a duplicate for an already configured session
  is dropped.
- Privacy provider: exports a learner's states, audit and exclusions and a staff member's actions; deletes learner
  rows and sets the actor fields (`actorid`, `usermodified`) to 0 on other learners' rows.
- PHPUnit tests, including `tests/backup_restore_test.php` and `tests/privacy/provider_test.php`.
