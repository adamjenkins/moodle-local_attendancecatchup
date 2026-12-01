@local @local_attendancecatchup
Feature: Only authorised staff see learners' catch-up records; learners see only their own
  In order to keep attendance records private
  As a teacher
  I need the catch-up report and its actions limited by capability

  Background:
    Given the following "courses" exist:
      | fullname | shortname | format | numsections | enablecompletion | startdate     |
      | Course 1 | C1        | topics | 2           | 1                | ##-40 days## |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
      | teacher2 | Assistant | Two      |
      | student1 | Student   | One      |
      | student2 | Student   | Two      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher2 | C1     | teacher        |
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

  Scenario: An editing teacher sees the report with the exclusion action
    When I am on the "C1" "local_attendancecatchup > Report" page logged in as "teacher1"
    Then I should see "Catch-up report"
    And I should see "Absent (A)" in the "Student One" "table_row"
    And I should see "Absent (A)" in the "Student Two" "table_row"
    And "Exclude from automation" "link" should exist in the "Student One" "table_row"

  Scenario: A non-editing teacher sees the report but cannot exclude, configure or reconcile
    When I am on the "C1" "local_attendancecatchup > Report" page logged in as "teacher2"
    Then I should see "Catch-up report"
    And I should see "Absent (A)" in the "Student One" "table_row"
    And I should see "Absent (A)" in the "Student Two" "table_row"
    And "Exclude from automation" "link" should not exist
    And "Resume automation" "button" should not exist
    And I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "Week 6"
    And "Configure" "link" should not exist in the "region-main" "region"
    And "Reconcile now" "link" should not exist in the "region-main" "region"
    And I should be refused access to the "C1" catch-up "Reconcile" page
    And I should be refused access to the "Week 6 class" catch-up "Session setup" page

  Scenario: A learner cannot open the staff pages and sees only their own catch-up
    Given I log in as "student1"
    When I should be refused access to the "C1" catch-up "Report" page
    And I should be refused access to the "C1" catch-up "Audit trail" page
    And I should be refused access to the "C1" catch-up "Index" page
    And I am on the "C1" "local_attendancecatchup > My catch-up" page
    Then I should see "My catch-up"
    And I should see "Week 6"
    And I should see "Absent (A)"
    And I should see "1 activity still to do"
    And I should not see "Student Two" in the "region-main" "region"
