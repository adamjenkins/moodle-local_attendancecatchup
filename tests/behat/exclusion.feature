@local @local_attendancecatchup
Feature: Staff exclude a learner from catch-up automation and resume it later
  In order to keep a manual decision about one learner's attendance
  As a teacher
  I need to stop automation for that learner and session, with a reason, and give it back later

  Background:
    Given the following "courses" exist:
      | fullname | shortname | format | numsections | enablecompletion | startdate     |
      | Course 1 | C1        | topics | 2           | 1                | ##-40 days## |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
      | student1 | Student   | One      |
      | student2 | Student   | Two      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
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
    And the following "local_attendancecatchup > mappings" exist:
      | session      | activities       |
      | Week 6 class | Week 6 recording |

  Scenario: An excluded learner is skipped by automation until staff resume it
    Given I am on the "C1" "local_attendancecatchup > Report" page logged in as "teacher1"
    When I click on "Exclude from automation" "link" in the "Student One" "table_row"
    Then I should see "Excluding a learner does not change their attendance."
    And I press "Exclude"
    And I should see "Required"
    And I set the field "Reason" to "Medical note agreed with the learner"
    And I press "Exclude"
    And I should see "Student One is now excluded from automation for this session. Their attendance was not changed."
    And I should see "Excluded: Medical note agreed with the learner" in the "Student One" "table_row"
    And "Remove exclusion" "button" should exist in the "Student One" "table_row"
    And "Resume automation" "button" should not exist in the "Student One" "table_row"
    And "Exclude from automation" "link" should not exist in the "Student One" "table_row"
    And "Exclude from automation" "link" should exist in the "Student Two" "table_row"
    # Both learners complete the work; automation runs by event and by schedule.
    And the following "local_attendancecatchup > completions" exist:
      | activity         | user     | state    |
      | Week 6 recording | student1 | complete |
      | Week 6 recording | student2 | complete |
    And I run all adhoc tasks
    And I run the scheduled task "\local_attendancecatchup\task\reconcile_all"
    And I reload the page
    And I should see "Absent (A)" in the "Student One" "table_row"
    And I should not see "Caught up" in the "Student One" "table_row"
    And I should see "Caught up (C)" in the "Student Two" "table_row"
    And "student1" should have the attendance status "A" in session "Week 6 class"
    And "student2" should have the attendance status "C" in session "Week 6 class"
    # Remove the exclusion: the next run judges the learner on their current status.
    And I press "Remove exclusion"
    And I should see "Exclusion removed for Student One. Automation checks them again on the next run, but it still never reapplies a change that a person reversed."
    And I should not see "Excluded: Medical note agreed with the learner" in the "Student One" "table_row"
    And "Exclude from automation" "link" should exist in the "Student One" "table_row"
    And I run the scheduled task "\local_attendancecatchup\task\reconcile_all"
    And I reload the page
    And I should see "Caught up (C)" in the "Student One" "table_row"
    And "student1" should have the attendance status "C" in session "Week 6 class"
    And I am on the "C1" "local_attendancecatchup > Audit trail" page
    And I set the field "local_attendancecatchup_filter_userid" to "Student One"
    And I press "local_attendancecatchup_filter_submit"
    And I should see "Student One" in the "Excluded from automation" "table_row"
    And I should see "Medical note agreed with the learner" in the "Excluded from automation" "table_row"
    And I should see "Teacher One" in the "Excluded from automation" "table_row"
    And I should see "Student One" in the "Exclusion removed" "table_row"
    And I should see "Student One" in the "Changed to Caught Up" "table_row"
    And I should see "Automatic" in the "Changed to Caught Up" "table_row"
    And I should not see "Student Two" in the "table.generaltable" "css_element"
