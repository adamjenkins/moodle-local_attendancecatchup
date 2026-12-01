@local @local_attendancecatchup
Feature: A duplicated course keeps its catch-up setups, relinked to its own sessions
  In order to reuse a course for a new cohort
  As a manager
  I need catch-up setups to follow the course to its copy, pointing at the copy's sessions and activities

  Background:
    Given the following config values are set as admin:
      | enableasyncbackup | 0 |
    And the following "courses" exist:
      | fullname | shortname | format | numsections | enablecompletion | startdate     |
      | Course 1 | C1        | topics | 2           | 1                | ##-40 days## |
    And the following "users" exist:
      | username | firstname | lastname |
      | student1 | Student   | One      |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    And the following "activities" exist:
      | activity | name             | course | section | completion | completionview |
      | page     | Week 6 recording | C1     | 1       | 2          | 1              |
      | page     | Extra reading    | C1     | 2       | 2          | 1              |
    And the following "local_attendancecatchup > attendance setups" exist:
      | course | name       |
      | C1     | Attendance |
    # Course start 40 days ago: Week 6 has ended, Week 8 is still to come.
    And the following "local_attendancecatchup > sessions" exist:
      | attendance | description  | sessdate     |
      | Attendance | Week 6 class | ##-3 days##  |
      | Attendance | Week 8 class | ##+10 days## |
    And the following "local_attendancecatchup > marks" exist:
      | session      | user     | status |
      | Week 6 class | student1 | A      |
    And the following "local_attendancecatchup > mappings" exist:
      | session      | activities       |
      | Week 6 class | Week 6 recording |
      | Week 8 class | Extra reading    |
    And I log in as "admin"

  @javascript
  Scenario: Restore into a new course relinks the setups; one whose activity was left out must be relinked by hand
    Given I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "On" in the "Week 6" "table_row"
    And I should see "On" in the "Week 8" "table_row"
    When I backup "Course 1" course using this options:
      | Initial      | Include enrolled users | 0               |
      | Schema       | Extra reading          | 0               |
      | Confirmation | Filename               | test_backup.mbz |
    And I restore "test_backup.mbz" backup into a new course using this options:
      | Schema | Course name       | Course 1 next cohort |
      | Schema | Course short name | C1N                  |
    And I should see "Course 1 next cohort"
    And I am on the "C1N" "local_attendancecatchup > Index" page
    # Week 6 has ended, so its restored setup waits for a reviewed run; Week 8 lost its only activity.
    Then I should see "On, waiting for a reviewed run" in the "Week 6" "table_row"
    And I should see "Needs relinking" in the "Week 8" "table_row"
    And I click on "Configure" "link" in the "Week 6" "table_row"
    And I should see "Course 1 next cohort"
    And I should see "Catch-up setup: Attendance"
    And I should see "Week 6, All learners"
    And the catch-up "required" field of "Week 6 recording" matches "1"
    And I should not see "This setup has problems"
    # Relink Week 8 explicitly to an activity of the new course.
    And I am on the "C1N" "local_attendancecatchup > Index" page
    And I click on "Configure" "link" in the "Week 8" "table_row"
    And I should see "This configuration came from a backup and some of its activities or statuses could not be matched. Check it and save it again."
    And I should not see "Extra reading" in the "region-main" "region"
    And I set the catch-up "required" field of "Week 6 recording" to "1"
    And I press "Save setup"
    And I should see "The catch-up setup was saved."
    And I should see "On" in the "Week 8" "table_row"
    And I should not see "Needs relinking" in the "Week 8" "table_row"
    # The new cohort inherits configuration only, not the previous learners' records.
    And I am on the "C1N" "local_attendancecatchup > Report" page
    And I should not see "Student One"
    And I am on the "C1N" "local_attendancecatchup > Audit trail" page
    And I should see "0 records found."
    # The original course is untouched.
    And I am on the "C1" "local_attendancecatchup > Index" page
    And I should see "On" in the "Week 6" "table_row"
    And I should not see "waiting for a reviewed run" in the "Week 6" "table_row"
    And I should not see "Needs relinking" in the "Week 8" "table_row"
