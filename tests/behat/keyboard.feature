@local @local_attendancecatchup
Feature: The catch-up setup can be reached and saved with the keyboard
  In order to use the catch-up pages without a mouse
  As a teacher
  I need to reach a session's setup, tick an activity and save it with the keyboard

  Background:
    Given the following "courses" exist:
      | fullname | shortname | format | numsections | enablecompletion | startdate     |
      | Course 1 | C1        | topics | 1           | 1                | ##-40 days## |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Teacher   | One      |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    # The only activity that can be required, alone in its section, so the tab order on the form is known.
    And the following "activities" exist:
      | activity | name              | course | section | completion | completionview |
      | page     | Session recording | C1     | 1       | 2          | 1              |
    And the following "local_attendancecatchup > attendance setups" exist:
      | course | name       | section |
      | C1     | Attendance | 0       |
    And the following "local_attendancecatchup > sessions" exist:
      | attendance | description  | sessdate    |
      | Attendance | Week 6 class | ##-3 days## |

  @javascript
  Scenario: Reach the setup from the session list, tick the activity and save, using the keyboard
    Given I am on the "C1" "local_attendancecatchup > Index" page logged in as "teacher1"
    # Start the tab sequence in the Week column of the session's row; the next stop is its Configure link.
    When I press tab key in "//td[normalize-space(.) = 'Week 6']" "xpath_element"
    Then the focused element is "Configure" "link" in the "Week 6" "table_row"
    And I press the enter key
    And I should see "Catch-up setup: Attendance"
    # Start the tab sequence at the introduction of the activity list; the next stop is the activity's box.
    And I press tab key in "//p[contains(., 'Tick every activity a learner must complete.')]" "xpath_element"
    And the focused element is "Session recording" "checkbox"
    And I press the space key
    And the catch-up "required" field of "Session recording" matches "1"
    # Ticking the box shows the activity's rule, which is the next stop, then the save button.
    And I press the tab key
    And the focused element is "Rule for Session recording" "select"
    And I press the tab key
    And the focused element is "Save setup" "button"
    And I press the enter key
    And I should see "The catch-up setup was saved."
    And I should see "Off" in the "Week 6" "table_row"
    And I should not see "Not configured" in the "Week 6" "table_row"
    And I click on "Configure" "link" in the "Week 6" "table_row"
    And the catch-up "required" field of "Session recording" matches "1"
