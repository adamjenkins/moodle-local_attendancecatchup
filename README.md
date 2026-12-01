# Attendance catch-up (local_attendancecatchup)

A Moodle local plugin that changes a learner's **Absent** mark in the
[Attendance](https://moodle.org/plugins/mod_attendance) activity to **Caught up** once they have completed the
activities a teacher chose for the session they missed.

A learner misses the Week 6 class and is marked Absent. The teacher has said that Week 6 is caught up by watching the
session recording and completing the post-session quiz. When the learner completes both, Moodle's own activity
completion records it, and this plugin changes their Week 6 mark from Absent to Caught up. Weeks 1 to 5 stay as they
were. The learner does not submit anything extra, and the teacher no longer has to check and change the mark by hand.

It works with any activity or resource that uses standard Moodle activity completion: core modules (Assignment, Quiz,
Forum, Lesson, SCORM, H5P, Page, URL, File and the rest) and third-party modules, including ones installed later. No
module needs its own integration.

## Requirements

| Moodle | Attendance (`mod_attendance`) branch |
|---|---|
| 5.2 | `MOODLE_501_STABLE`, version 2026042103 or later |
| 5.3 | `MOODLE_503_STABLE` |

- Completion tracking must be turned on for the course and on each activity you want to require.
- Cron must run: changes are made by scheduled and ad hoc tasks, never while a page loads.

## Installation

1. Put the plugin in `local/attendancecatchup`.
2. Visit *Site administration > Notifications* to install it.
3. Optional: *Site administration > Plugins > Local plugins > Attendance catch-up* has one setting, **Learners per
   scheduled run** (default 500), the most learner and session pairs the scheduled task checks in one run.

## Before you start: a "Caught up" status in Attendance

This plugin never creates or changes Attendance statuses or their points. Each Attendance activity needs a status for
caught-up sessions in every status set you use:

1. In the Attendance activity, open **Status set**.
2. Add a status, for example acronym `C`, description `Caught up`, and the points your organisation gives a session
   that was missed and then caught up.
3. Save.

Give Caught up **its own points, different from Present**. Reports and grades use the points you set, so a caught-up
session counts exactly as your status set says. If Caught up has the same points as Present, other tools that look for
the "highest" status cannot tell them apart; for example local_attendancezoomimport then asks the teacher which
status is the highest.

## Setting up catch-up for a session

Staff open **Attendance catch-up** from the course's **More** menu. The page lists every session of every Attendance
activity in the course, by date, with its group and its catch-up setup.

For one session, choose **Set up** (or **Edit**):

- **Absent status** and **Caught up status**: pick the actual statuses from that session's status set. They must be
  different.
- **Required activities**: the course's activities, grouped by section, with each one's completion method. Nothing is
  ticked for you. Activities without completion tracking are shown as unavailable, with the reason. Every ticked
  activity must meet its rule:
  - **Completed**: completed, or completed with a passing grade. A failing grade does not count.
  - **Completed, even with a failing grade**: any completion, pass or fail.
  - **Completed with a passing grade**: offered only where the activity's completion requires a passing grade.
- **Manual completion**: an activity the learner ticks as done themselves is only accepted as evidence if you opt in for
  that activity. A warning explains why automatic completion is safer.
- **Deadline** (optional, none by default): work completed after it does not count. The completion time Moodle
  recorded is used, so a slow cron run never makes timely work late. If a completion time is unknown, the learner is
  flagged for review instead.
- **Notify the learner** (off by default): send a Moodle notification when the session changes to Caught up.
- **Enabled**: automation is off until you turn it on.

Saving a changed setup increases its version, which is recorded with every later change, so the audit shows which
version of the requirements a learner met.

### Copying a setup to other sessions

**Bulk copy** takes one session's setup and proposes it for the sessions you pick. Each proposal is shown in full
and is saved only if you tick it. Week 6's activities are never silently reused for Week 7: review and change the
activities for each session.

## What automation does, and never does

When a learner's completion changes, or attendance is saved for a session, the plugin queues a check. A scheduled task
(every 15 minutes) also works through all enabled sessions in batches, catching late absences, imports and anything
missed.

A learner's mark is changed only when **all** of these are true:

- the session has ended and the setup is enabled, valid and confirmed (see "Reconcile now" below);
- the learner is listed for the session under Attendance's own rules (enrolment, `mod/attendance:canbelisted`, the
  session's group and the activity's grouping);
- their current mark is the setup's **Absent** status;
- every required activity meets its rule (and the deadline, if any);
- they are not excluded from automation for that session.

It **never**:

- creates an attendance mark: an unmarked learner stays unmarked;
- changes any status other than Absent, and changes Absent only to Caught up;
- changes a Caught up mark back to Absent. If a learner's completion is later reset, the record is flagged for a
  teacher to review;
- overrides a person. If someone changes a Caught up mark the plugin made (for example to Present), the plugin records
  it as "Changed by someone else afterwards" and never changes it again;
- acts on an empty list of requirements, a missing activity or status, or completion that has been turned off. It
  stops and shows the reason instead;
- changes status points, completion settings, grades or course settings;
- rewrites history: changing a setup does not change marks already made.

Automatic changes run under cron as the site's main administrator, the service identity, so Attendance shows the
administrator as having taken the attendance. A learner never appears as having marked their own attendance. The
change is made through Attendance's own saving code, so Attendance's grades, reports and its "attendance taken" event
behave as if a teacher had saved the mark. The learner's remarks are kept.

### Reconcile now and the dry run

There is **no silent backfill**. A setup enabled for a session that has already ended does nothing until a teacher has
reviewed a **Reconcile now** run for it. A setup for a session still to come acts automatically once it ends.

**Reconcile now** first shows a preview (a dry run) of what would change and why, for one setup or every setup in the
course. Applying it changes only the learners in the preview, after checking each one again, and confirms the setup so
automation takes over from then on. Applying needs the reconcile capability and Attendance's own
`mod/attendance:takeattendances` for that session (for a group session in separate-groups mode, also access to the
session's group, as on Attendance's Take page); the person who applies it is recorded as having taken the attendance.
The same Attendance permission is needed to switch automation on for a session still to come (without it the setup
is saved but waits for a reviewed run by someone who has it), to resume automation for a learner, and for a restored
setup to start working without a review.

### Manual overrides

Staff with the override capability can **exclude** a learner from automation for one session, with a reason. An
exclusion changes no marks; it only stops automation for that learner and session. **Remove exclusion** lifts it; the
plugin still remembers a change of its own that a person reversed, and never reapplies it.

When a person changed a learner's Caught up mark after the plugin set it (shown as "Changed by staff after catch-up"),
or a review flag is shown, **Resume automation** gives the learner back to automation for real: the earlier change is
forgotten, and if the learner is Absent again with the work done, the next check changes them to Caught up again.
Both actions need the right to take attendance for the session, and both are recorded in the audit.

## Report and CSV

The **Report** lists each learner of each set-up session: current attendance status, the required activities and
their completion, what is outstanding, the last check, the automation outcome and any exclusion or review flag. It
filters by session, group, learner and outcome, and downloads in any enabled format (CSV and others) with the same
filters. It respects separate groups. The audit view lists every change and staff decision: learner, session, the
status before and after, the setup version, the activities and completion states seen, when, whether it was automatic
or by staff, and the reason.

## The learner's page

Learners open **My catch-up** from the course's **More** menu. It shows only their own missed sessions and which
required activities are still to do. Nobody else's attendance is visible. The activities keep their ordinary completion
indicators.

## Capabilities

All are checked in the course context.

| Capability | What it allows | Default roles |
|---|---|---|
| `local/attendancecatchup:configure` | Set up, change and copy catch-up setups | Editing teacher, Manager |
| `local/attendancecatchup:reconcile` | Preview and apply "Reconcile now" (applying also needs Attendance's take or change attendance capability) | Editing teacher, Manager |
| `local/attendancecatchup:viewreports` | See the report, audit and downloads | Non-editing teacher, Editing teacher, Manager |
| `local/attendancecatchup:manageoverrides` | Exclude learners from automation and resume it | Editing teacher, Manager |
| `local/attendancecatchup:viewownprogress` | See "My catch-up" | Student |

## Privacy

The plugin stores, per course: the latest check for each learner and session, an audit of every change and staff
decision (including the evidence seen), exclusions with their reasons, and who last changed each setup. The privacy
provider exports a learner's own records and the actions a staff member took, and deletes them on request. Deleting a
staff member's data keeps the learners' audit and removes the staff member from it (the actor is set to 0). Optional
notifications are sent through Moodle's messaging system.

Course reset: when the reset deletes Attendance's records or sessions, this plugin's learner records for the course are
deleted too, and setups whose session no longer exists are removed. Deleting a course deletes everything the plugin
stored for it. Uninstalling the plugin removes its tables, tasks, settings and notification preferences.

## Backup, restore and course duplication

Course backups include the catch-up **configuration only**: the setups and their required activities. Learner
records, the audit and exclusions are never backed up, with or without user data, so a new cohort starts clean.

On restore or duplication into a new course, each setup is relinked to the restored session, statuses, Attendance
activity and required activities through the restore's own id mapping, never by name:

- all of them restored: the setup is active as it was. For a session that has already ended it waits for a reviewed
  "Reconcile now" run;
- a status or a required activity not restored (for example, left out of the backup): the setup is restored
  **inactive and marked for relinking**, without the missing items. Check it and save it again to use it;
- the session itself not restored: the setup is not restored;
- the target course already has a setup for the session: the existing one is kept.

Course-level settings, and with them this configuration, are restored only into a new course or when the restore
overwrites the course configuration. An import into an existing course without that option brings no catch-up setups.

## Known limitations

- **No link inside Attendance.** Attendance offers no hook or callback for other plugins to add links to its pages, so
  the entry point is the course's **More** menu ("Attendance catch-up" for staff, "My catch-up" for learners).
- **Attendance's session description.** Attendance's own save code (`mod_attendance_structure::save_log()`), used by
  its Take page, by imports and by this plugin, reads the session through `get_session_info()`, which replaces an empty
  description with "No description" and rewrites embedded file links, and then writes that back to the session. So any
  save, including one by this plugin, can store "No description" or absolute file URLs in a session's description.
  This is upstream behaviour in mod_attendance, not specific to this plugin.
- **Attendance's Take page takes no lock.** This plugin and local_attendancezoomimport share a lock for their writes,
  and re-read the learner's record inside it. A teacher's save on the Take page that lands in the milliseconds between
  that re-read and the write can be overwritten. The window is very small.
- **Duplicate attendance records.** If a learner has more than one record for a session (Attendance allows it), the
  plugin does not change either of them and reports the problem until the duplicate is removed in Attendance.
- **The scheduled check keeps rechecking.** Every Absent learner of every enabled setup is checked again in turn, least
  recently checked first, in batches (site setting "Learners per scheduled run"). On very large sites, lower the batch
  size or the task frequency.
- **Two checks at once.** An event-driven check and the scheduled check can meet on the same learner. Attendance is
  safe (shared lock, re-read). The catch-up state can show "Not absent" over "Caught up" until the next check, and
  two first-time checks of one learner can collide and are retried.

## Licence

GNU GPL v3 or later. Copyright 2026 Adam Jenkins <adam@wisecat.net>.
