@local @local_attendancecatchup
Feature: Reconcile now previews catch-up changes and applies them only when confirmed
  In order to switch catch-up on for a session that has already ended without silent changes
  As a teacher
  I need to preview what would change, then apply it myself

  Background:
    Given the following "courses" exist:
      | fullname | shortname | format | numsections | enablecompletion | startdate     |
      | Course 1 | C1        | topics | 2           | 1                | ##-40 days## |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
      | student1 | Student   | One      |
      | student2 | Student   | Two      |
      | student3 | Student   | Three    |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
    And the following "activities" exist:
      | activity | name             | course | section | completion | completionview |
      | page     | Week 6 recording | C1     | 1       | 2          | 1              |
    And the following "local_attendancecatchup > attendance setups" exist:
      | course | name       |
      | C1     | Attendance |
    And the following "local_attendancecatchup > sessions" exist:
      | attendance | description  | sessdate    |
      | Attendance | Week 6 class | ##-3 days## |
    And the following "local_attendancecatchup > marks" exist:
      | session      | user     | status |
      | Week 6 class | student1 | A      |
      | Week 6 class | student2 | A      |
      | Week 6 class | student3 | P      |
    # Automation is on but, the session having ended, it waits for a reviewed run.
    And the following "local_attendancecatchup > mappings" exist:
      | session      | activities       | confirmed |
      | Week 6 class | Week 6 recording | 0         |
    # Work done before the setup was reviewed is not acted on automatically.
    And the following "local_attendancecatchup > completions" exist:
      | activity         | user     | state    |
      | Week 6 recording | student1 | complete |
    And I run all adhoc tasks
    And I run the scheduled task "\local_attendancecatchup\task\reconcile_all"

  Scenario: Preview changes nothing; applying changes only the learner the preview listed and starts automation
    Given I am on the "C1" "local_attendancecatchup > Index" page logged in as "teacher1"
    And I should see "On, waiting for a reviewed run" in the "Week 6" "table_row"
    And "student1" should have the attendance status "A" in session "Week 6 class"
    When I click on "Reconcile now" "link" in the "Week 6" "table_row"
    Then I should see "This is a preview: nothing has been changed yet."
    And I should see "Would change to Caught Up" in the "Student One" "table_row"
    And I should see "A - Absent" in the "Student One" "table_row"
    And I should see "Requirements outstanding" in the "Student Two" "table_row"
    And I should see "Week 6 recording" in the "Student Two" "table_row"
    And I should not see "Would change to Caught Up" in the "Student Two" "table_row"
    And I should see "Not absent" in the "Student Three" "table_row"
    And I should see "Would change: 1"
    And "student1" should have the attendance status "A" in session "Week 6 class"
    And I press "Apply 1 changes and start automation"
    And I should see "Changed to Caught Up: 1. Not changed (their record or work changed since the preview): 0. Failed: 0. Setups reviewed: 1."
    And I should see "C - Caught up" in the "Student One" "table_row"
    And I should see "A - Absent" in the "Student Two" "table_row"
    And I should see "P - Present" in the "Student Three" "table_row"
    And I should see "There is nothing to apply."
    And "student1" should have the attendance status "C" in session "Week 6 class"
    And "student2" should have the attendance status "A" in session "Week 6 class"
    And "student3" should have the attendance status "P" in session "Week 6 class"
    And I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "On" in the "Week 6" "table_row"
    And I should not see "waiting for a reviewed run" in the "Week 6" "table_row"
    # The change is recorded as the teacher's.
    And I am on the "C1" "local_attendancecatchup > Audit trail" page
    And I should see "Changed to Caught Up" in the "Student One" "table_row"
    And I should see "Staff" in the "Student One" "table_row"
    And I should see "Teacher One" in the "Student One" "table_row"
    # From now on automation acts by itself.
    And the following "local_attendancecatchup > completions" exist:
      | activity         | user     | state    |
      | Week 6 recording | student2 | complete |
    And I run all adhoc tasks
    And "student2" should have the attendance status "C" in session "Week 6 class"
