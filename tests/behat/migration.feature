@mod @mod_sisplay @mod_sisplay_migration
Feature: Migrate SuperVideo activities to SIS Play
  In order to move a course to SIS Play
  As a teacher
  I need to select the original activities, confirm and read the report

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | One      | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity   | name           | course | origem  | videourl                                    |
      | supervideo | Original video | C1     | youtube | https://www.youtube.com/watch?v=dQw4w9WgXcQ |
      | supervideo | Legacy link    | C1     | link    | http://example.com/video.mp4                |

  # Requires mod_supervideo to be installed in the Behat site. Not run in the plan 3 environment.
  Scenario: A teacher migrates the selected activity and reads the report
    Given I log in as "teacher1"
    And I am on "Course 1" course homepage
    When I visit the SIS Play migration page of course "C1"
    Then I should see "Original video"
    And I should see "Legacy link"
    And I should see "Insecure address"
    And I set the field "Original video" to "1"
    And I press "Migrate selected activities"
    And I should see "Confirm the migration"
    And I press "Migrate"
    And I run all adhoc tasks
    And I reload the page
    Then I should see "Original video"
    And I should see "Migrated" in the "Original video" "table_row"
    And I should see "Learners migrated"
