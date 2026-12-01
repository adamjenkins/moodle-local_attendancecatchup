# Changes

## v0.1.0 (2026-12-01)

First release (alpha), for Moodle 5.2 and 5.3 with the Attendance activity.

- **Absent becomes Caught up automatically.** For each Attendance session a
  teacher chooses the course activities that catch up a missed session. When
  a learner marked Absent has completed all of them, their mark changes to
  the session's Caught up status. Any activity or resource with standard
  Moodle completion can be required, including third-party ones.
- **Per-activity rules:** completed (a fail does not count), completed even
  with a failing grade, or completed with a passing grade (only where the
  activity's completion needs a pass). A learner's own manual tick counts
  only if the teacher opts in for that activity. Optional deadline and
  optional learner notification, both off by default.
- **Safe by design.** Never creates an attendance mark, changes only Absent
  to Caught up, never changes a mark back, and never overrides a person's
  later change. Problems (a deleted activity, completion turned off, a
  missing status) stop automation and show the reason.
- **No silent backfill.** A setup switched on for a session that has
  already ended waits for a reviewed "Reconcile now" run, which previews
  every change before applying it.
- **Bulk copy** of a setup to other sessions, with a review of each one.
- **Exclusions:** staff can exclude a learner from automation for a session,
  with a reason, and resume it later.
- **Report and audit** with filters and downloads, and a "My catch-up" page
  where learners see what is left to do for their own missed sessions.
- Course backup, restore and duplication carry the configuration only and
  relink it to the new sessions, statuses and activities; anything that
  cannot be matched is left inactive for a teacher to check. Learner records
  are never copied.
- Privacy provider, course reset and course deletion support.
