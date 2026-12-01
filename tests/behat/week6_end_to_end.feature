@local @local_attendancecatchup
Feature: A learner who missed Week 6 is marked as caught up when the catch-up work is done
  In order to stop checking catch-up work by hand
  As a teacher
  I need an Absent record to change to Caught up once every required activity is complete, and nothing else to change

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
      | activity | name              | course | section | completion | completionview |
      | page     | Week 6 recording  | C1     | 1       | 2          | 1              |
      | page     | Week 6 reflection | C1     | 1       | 1          | 0              |
    And the following "local_attendancecatchup > attendance setups" exist:
      | course | name       |
      | C1     | Attendance |
    # Course start 40 days ago: these dates fall in course weeks 1 to 6.
    And the following "local_attendancecatchup > sessions" exist:
      | attendance | description  | sessdate     |
      | Attendance | Week 1 class | ##-38 days## |
      | Attendance | Week 2 class | ##-31 days## |
      | Attendance | Week 3 class | ##-24 days## |
      | Attendance | Week 4 class | ##-17 days## |
      | Attendance | Week 5 class | ##-10 days## |
      | Attendance | Week 6 class | ##-3 days##  |
    And the following "local_attendancecatchup > marks" exist:
      | session      | user     | status |
      | Week 1 class | student1 | P      |
      | Week 2 class | student1 | P      |
      | Week 3 class | student1 | P      |
      | Week 4 class | student1 | P      |
      | Week 5 class | student1 | P      |
      | Week 6 class | student1 | A      |
      | Week 6 class | student2 | A      |
    And the following "local_attendancecatchup > mappings" exist:
      | session      | activities                          | allowmanual       |
      | Week 6 class | Week 6 recording, Week 6 reflection | Week 6 reflection |

  @javascript
  Scenario: Completing both required activities changes Week 6 to Caught up and leaves Weeks 1 to 5 alone
    Given I am on the "C1" "local_attendancecatchup > My catch-up" page logged in as "student1"
    And I should see "Week 6"
    And I should see "Absent (A)"
    And I should see "2 activities still to do"
    And I should see "Not done yet" in the "Week 6 recording" "table_row"
    # The learner does the catch-up work: views the recording, ticks the reflection.
    When I am on the "Week 6 recording" "page activity" page
    And I am on "Course 1" course homepage
    And I toggle the manual completion state of "Week 6 reflection"
    And the manual completion button of "Week 6 reflection" is displayed as "Done"
    And I am on the "C1" "local_attendancecatchup > My catch-up" page
    And I should see "All activities are done. Your attendance will be updated at the next check."
    And I run all adhoc tasks
    And I run the scheduled task "\local_attendancecatchup\task\reconcile_all"
    And I reload the page
    Then I should see "Caught up (C)"
    And I should not see "Absent (A)"
    And I should not see "Not done yet"
    And I should not see "Week 5"
    And "student1" should have the attendance status "C" in session "Week 6 class"
    And "student1" should have the attendance status "P" in session "Week 1 class"
    And "student1" should have the attendance status "P" in session "Week 2 class"
    And "student1" should have the attendance status "P" in session "Week 3 class"
    And "student1" should have the attendance status "P" in session "Week 4 class"
    And "student1" should have the attendance status "P" in session "Week 5 class"
    And "student2" should have the attendance status "A" in session "Week 6 class"
    And I log out
    # The teacher's report and audit trail.
    And I am on the "C1" "local_attendancecatchup > Report" page logged in as "teacher1"
    And I should see "Week 6" in the "Student One" "table_row"
    And I should see "Caught up (C)" in the "Student One" "table_row"
    And I should not see "Absent (A)" in the "Student One" "table_row"
    And I should see "Absent (A)" in the "Student Two" "table_row"
    And I should see "Requirements outstanding" in the "Student Two" "table_row"
    And I should see "2 outstanding" in the "Student Two" "table_row"
    And I should not see "Caught up" in the "Student Two" "table_row"
    And I click on "Catch-up audit trail" "link"
    And I should see "Changed to Caught Up" in the "Student One" "table_row"
    And I should see "Automatic" in the "Student One" "table_row"
    And I should see "Absent (A)" in the "Student One" "table_row"
    And I should see "Caught up (C)" in the "Student One" "table_row"
    And I should not see "Student Two" in the "table.generaltable" "css_element"

  Scenario: The learner sees only their own missed session, and nothing changes while work is outstanding
    Given the following "local_attendancecatchup > completions" exist:
      | activity         | user     | state    |
      | Week 6 recording | student1 | complete |
    When I run all adhoc tasks
    And I am on the "C1" "local_attendancecatchup > My catch-up" page logged in as "student1"
    Then I should see "1 activity still to do"
    And I should see "Absent (A)"
    And I should not see "Caught up (C)"
    And I should not see "Student Two"
    And "student1" should have the attendance status "A" in session "Week 6 class"
