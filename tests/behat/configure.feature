@local @local_attendancecatchup
Feature: Teachers choose the activities that let an absent learner catch up on a session
  In order to record catch-up work without checking it by hand
  As a teacher
  I need to choose, for one Attendance session, exactly which activities count

  Background:
    Given the following "courses" exist:
      | fullname | shortname | format | numsections | enablecompletion | startdate     |
      | Course 1 | C1        | topics | 2           | 1                | ##-40 days## |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity | name              | course | section | completion | completionview |
      | page     | Week 6 recording  | C1     | 1       | 2          | 1              |
      | page     | Week 6 reflection | C1     | 1       | 1          | 0              |
      | page     | Week 6 notes      | C1     | 1       | 0          | 0              |
    And the following "local_attendancecatchup > attendance setups" exist:
      | course | name       |
      | C1     | Attendance |
    And the following "local_attendancecatchup > sessions" exist:
      | attendance | description  | sessdate    |
      | Attendance | Week 6 class | ##-3 days## |

  Scenario: A new setup has nothing ticked, warns about manual ticks and explains unavailable activities
    Given I log in as "teacher1"
    And I am on "Course 1" course homepage
    When I navigate to "Attendance catch-up" in current page administration
    Then I should see "Not configured" in the "Week 6" "table_row"
    And I click on "Configure" "link" in the "Week 6" "table_row"
    And I should see "This session has no catch-up setup yet. No activity is ticked for you"
    And the field "id_enabled" matches value "0"
    And the catch-up "required" field of "Week 6 recording" matches "0"
    And the catch-up "required" field of "Week 6 reflection" matches "0"
    And the catch-up "manual opt-in" field of "Week 6 reflection" matches "0"
    And I should see "Manual completion (the learner ticks it)" in the "Week 6 reflection" "form_row"
    And I should see "Learners mark this activity complete themselves. Their tick counts as catch-up evidence only if this box is ticked."
    And I should see "Automatic completion" in the "Week 6 recording" "form_row"
    And I should see "Page: cannot be used. This activity does not track completion." in the "Week 6 notes" "form_row"
    And "Week 6 notes" "checkbox" should not exist in the "region-main" "region"

  Scenario: Invalid setups are refused with a reason next to the field
    Given I am on the "Week 6 class" "local_attendancecatchup > Session setup" page logged in as "teacher1"
    # Automation without any required activity.
    When I set the field "id_enabled" to "1"
    And I press "Save setup"
    Then I should see "Tick at least one required activity before switching automation on."
    # A manual activity without the opt-in, and the same status twice.
    And I set the catch-up "required" field of "Week 6 reflection" to "1"
    And I set the field "id_targetstatusid" to "A - Absent"
    And I press "Save setup"
    And I should see "This activity uses manual completion. Tick the box to accept the learner's own tick, or untick the activity."
    And I should see "The Absent and Caught Up statuses must be different."
    And I should not see "Tick at least one required activity before switching automation on."
    # No status chosen.
    And I set the field "id_targetstatusid" to "Choose..."
    And I press "Save setup"
    And I should see "Choose a status from this session's status set."
    And I should not see "The Absent and Caught Up statuses must be different."
    # Nothing was stored by the refused attempts.
    And I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "Not configured" in the "Week 6" "table_row"

  Scenario: A valid setup for an ended session is saved but waits for a reviewed run
    Given I am on the "Week 6 class" "local_attendancecatchup > Session setup" page logged in as "teacher1"
    When I set the field "id_enabled" to "1"
    And I set the field "id_sourcestatusid" to "A - Absent"
    And I set the field "id_targetstatusid" to "C - Caught up"
    And I set the catch-up "required" field of "Week 6 recording" to "1"
    And I set the catch-up "required" field of "Week 6 reflection" to "1"
    And I set the catch-up "manual opt-in" field of "Week 6 reflection" to "1"
    And I press "Save setup"
    Then I should see "Saved. This session has already ended, so automation starts only after you review and apply a \"Reconcile now\" run. Nothing has been changed yet."
    And I should see "Reconcile now"
    And I should see "Nobody has an attendance record for this session yet."
    And I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "On, waiting for a reviewed run" in the "Week 6" "table_row"
    And I should not see "Not configured" in the "Week 6" "table_row"
    And I click on "Configure" "link" in the "Week 6" "table_row"
    And the catch-up "required" field of "Week 6 recording" matches "1"
    And the catch-up "required" field of "Week 6 reflection" matches "1"
    And the catch-up "manual opt-in" field of "Week 6 reflection" matches "1"
    And I should see "Automation is on, but this session has already ended, so nothing is changed until you review and apply a \"Reconcile now\" run."
