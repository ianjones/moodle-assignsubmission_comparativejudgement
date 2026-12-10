@mod @mod_assign @assignsubmission @assignsubmission_comparativejudgement
Feature: A teacher can add many exemplars at once to an assignment with comparative judgement enabled.

  Background:
    Given the following "courses" exist:
      | fullname      | shortname | category |
      | Last year     | C1        | 0        |
      | This year     | C2        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | 1        | teacher1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher1 | C2     | editingteacher |
    And the following "activities" exist:
      | activity | course | name               | assignsubmission_comparativejudgement_enabled | assignsubmission_onlinetext_enabled | assignsubmission_file_enabled | assignsubmission_file_maxfiles | assignsubmission_file_maxsizebytes |
      | assign   | C1     | Old assignment     | 1                                             | 1                                   | 1                             | 1                              | 0                                  |
      | assign   | C2     | New assignment     | 1                                             | 1                                   | 1                             | 1                              | 0                                  |

  Scenario: A teacher can import the exemplars of another assignment.
    Given I am on the "Old assignment" Activity page logged in as teacher1
    And I follow "Manage exemplars"
    And I follow "Add exemplar"
    And I set the following fields to these values:
      | Title       | The first exemplar      |
      | Online text | An exemplar from last year |
    And I press "Save changes and add another"
    And I set the following fields to these values:
      | Title       | The second exemplar        |
      | Online text | Another exemplar from last year |
    And I press "Save changes"
    When I am on the "New assignment" Activity page
    And I follow "Manage exemplars"
    And I follow "Import exemplars"
    And I set the field "Copy exemplars from" to "Last year: Old assignment (2 exemplars)"
    And I press "Import exemplars"
    Then I should see "Exemplars imported: 2"
    And I should see "Manage exemplars (2)"
    And I should see "The first exemplar"
    And I should see "The second exemplar"
    And I am on the "Old assignment" Activity page
    And I follow "Manage exemplars"
    And I should see "Manage exemplars (2)"

  Scenario: A teacher is told when there is nothing to import.
    Given I am on the "New assignment" Activity page logged in as teacher1
    When I follow "Manage exemplars"
    And I follow "Import exemplars"
    Then I should see "There are no other assignments with exemplars that you can import from."

  @javascript @_file_upload
  Scenario: A teacher can upload several files and a zip file as separate exemplars.
    Given I am on the "New assignment" Activity page logged in as teacher1
    And I follow "Manage exemplars"
    And I follow "Bulk upload exemplars"
    And I upload "mod/assign/submission/comparativejudgement/tests/fixtures/exemplars.zip" file to "Files" filemanager
    And I upload "mod/assign/submission/comparativejudgement/tests/fixtures/Essay three.txt" file to "Files" filemanager
    When I press "Bulk upload exemplars"
    Then I should see "Exemplars added: 3"
    And I should see "Manage exemplars (3)"
    And I should see "Essay one"
    And I should see "Essay two"
    And I should see "Essay three"
