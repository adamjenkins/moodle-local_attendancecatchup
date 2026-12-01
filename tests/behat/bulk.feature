@local @local_attendancecatchup
Feature: Teachers copy a catch-up setup to other sessions after reviewing each one
  In order to set up a whole term without repeating the same choices
  As a teacher
  I need to propose one session's setup for other sessions and confirm each one separately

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
      | activity | name             | course | section | completion | completionview |
      | page     | Week 6 recording | C1     | 1       | 2          | 1              |
      | page     | Week 7 recording | C1     | 2       | 2          | 1              |
    And the following "local_attendancecatchup > attendance setups" exist:
      | course | name       |
      | C1     | Attendance |
    And the following "local_attendancecatchup > sessions" exist:
      | attendance | description  | sessdate    |
      | Attendance | Week 6 class | ##-3 days## |
      | Attendance | Week 7 class | ##+4 days## |
      | Attendance | Week 8 class | ##+11 days## |
    And the following "local_attendancecatchup > mappings" exist:
      | session      | activities       |
      | Week 6 class | Week 6 recording |

  Scenario: Only the sessions whose proposed setup is confirmed are saved
    Given I am on the "C1" "local_attendancecatchup > Bulk setup" page logged in as "teacher1"
    When I set the catch-up bulk "source" field of session "Week 6 class" to "1"
    And I set the catch-up bulk "target" field of session "Week 7 class" to "1"
    And I set the catch-up bulk "target" field of session "Week 8 class" to "1"
    And I press "Review the proposed setups"
    Then I should see "Proposed from the setup of"
    And the catch-up bulk "required" field of "Week 6 recording" in session "Week 7 class" matches "1"
    And the catch-up bulk "required" field of "Week 7 recording" in session "Week 7 class" matches "0"
    And the catch-up bulk "required" field of "Week 6 recording" in session "Week 8 class" matches "1"
    And I set the catch-up bulk "save" field of session "Week 7 class" to "1"
    And I set the catch-up bulk "enabled" field of session "Week 7 class" to "1"
    And I press "Save the confirmed setups"
    And I should see "Setups saved: 1. Sessions left unchanged: 1."
    And I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "On" in the "Week 7" "table_row"
    And I should not see "Not configured" in the "Week 7" "table_row"
    And I should see "Not configured" in the "Week 8" "table_row"
    And I should see "On" in the "Week 6" "table_row"
