<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * @package    assignsubmission_comparativejudgement
 * @copyright  2026 Andrew Hancox at Open Source Learning <andrewdchancox@googlemail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignsubmission_comparativejudgement;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/assign/lib.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');
require_once($CFG->dirroot . '/mod/assign/tests/generator.php');
require_once($CFG->dirroot . '/mod/assign/submission/comparativejudgement/locallib.php');

use advanced_testcase;
use mod_assign_test_generator;
use moodle_url;
use table_sql;

/**
 * Sorting the manage tables must never produce a database error (issue #75).
 *
 * @group assignsubmission_comparativejudgement
 */
final class managetables_test extends advanced_testcase {
    use mod_assign_test_generator;

    /** @var \assign */
    private $assign;

    /** @var array */
    private $students = [];

    /** @var array Submission ids by student index. */
    private $submissionids = [];

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $this->assign = $this->create_instance($course, [
            'duedate'                                       => time() - HOURSECS,
            'submissiondrafts'                              => 1,
            'assignsubmission_onlinetext_enabled'           => 1,
            'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($this->assign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        for ($i = 0; $i < 3; $i++) {
            $this->students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($this->students[$i], $this->assign);
            $this->submit_for_grading($this->students[$i], $this->assign);
            $this->submissionids[$i] = $this->assign->get_user_submission($this->students[$i]->id, false)->id;
        }

        $assignmentid = $this->assign->get_instance()->id;
        $this->setUser($this->students[0]);
        comparison::recordcomparison(
            $assignmentid,
            30,
            $this->submissionids[1],
            comparison::POSITION_LEFT,
            $this->submissionids[2],
            'Clear argument',
            FORMAT_HTML,
            'Missing a conclusion'
        );
        $this->setUser($this->students[1]);
        comparison::recordcomparison(
            $assignmentid,
            40,
            $this->submissionids[0],
            comparison::POSITION_RIGHT,
            $this->submissionids[2]
        );

        // Exclude one submission and one judge so the include columns have something to sort on.
        $DB->insert_record('assignsubmission_exclusion', ['assignmentid' => $assignmentid,
            'type' => exclusion::EXCLUSION_TYPE_SUBMISSION, 'entityid' => $this->submissionids[2]]);
        $DB->insert_record('assignsubmission_exclusion', ['assignmentid' => $assignmentid,
            'type' => exclusion::EXCLUSION_TYPE_JUDGE, 'entityid' => $this->students[1]->id]);

        $this->setAdminUser();
    }

    /**
     * Build a manage table sorted by one column and run its query.
     *
     * @param string $type submissions, judges, comparisons or comparisoncomments
     * @param string $sortby
     * @param int $sortorder
     * @return table_sql
     */
    private function sortedtable(string $type, string $sortby, int $sortorder): table_sql {
        switch ($type) {
            case 'submissions':
                $table = new managesubmissionstable($this->assign, 'submissionid');
                break;
            case 'judges':
                $table = new managejudgestable($this->assign, 'judgeid', true);
                break;
            case 'comparisoncomments':
                $table = new managecomparisoncommentstable($this->assign, 'judgeid');
                break;
            default:
                $table = new managecomparisonstable($this->assign, 'timetaken');
        }
        $table->define_baseurl(new moodle_url('/'));
        $table->set_sortdata([['sortby' => $sortby, 'sortorder' => $sortorder]]);
        $table->setup();
        $table->query_db(100, false);

        return $table;
    }

    public static function table_provider(): array {
        return [
            'submissions' => ['submissions'],
            'judges'      => ['judges'],
            'comparisons' => ['comparisons'],
            'comparisoncomments' => ['comparisoncomments'],
        ];
    }

    /**
     * Every column must either sort without a database error or not be sortable at all.
     *
     * @dataProvider table_provider
     * @param string $type
     */
    public function test_every_column_sorts(string $type): void {
        $columns = array_keys($this->sortedtable($type, 'id', SORT_ASC)->columns);
        $this->assertNotEmpty($columns);

        // The header of a fullname column sorts by its name parts, never by "fullname" itself.
        if (in_array('fullname', $columns)) {
            $columns = array_merge(array_diff($columns, ['fullname']), ['firstname', 'lastname']);
        }

        foreach ($columns as $column) {
            foreach ([SORT_ASC, SORT_DESC] as $order) {
                $table = $this->sortedtable($type, $column, $order);
                $this->assertNotEmpty($table->rawdata, "Sorting $type by $column");

                if (!$table->is_sortable($column)) {
                    // A saved sort on a column that cannot be sorted is dropped rather than sent to the database.
                    $this->assertArrayNotHasKey($column, $table->get_sort_columns());
                }
            }
        }
    }

    public function test_submissions_sort_by_include(): void {
        // Ascending puts unticked (excluded) rows first, as for any other yes/no column.
        $rows = array_values($this->sortedtable('submissions', 'include', SORT_ASC)->rawdata);
        $this->assertEquals($this->submissionids[2], $rows[0]->submissionid);

        $rows = array_values($this->sortedtable('submissions', 'include', SORT_DESC)->rawdata);
        $this->assertEquals($this->submissionids[2], end($rows)->submissionid);
    }

    public function test_judges_sort_by_include_and_sidespicked(): void {
        $rows = array_values($this->sortedtable('judges', 'include', SORT_ASC)->rawdata);
        $this->assertEquals($this->students[1]->id, $rows[0]->judgeid);

        // Student 0 picked the left-hand submission once; student 1 never did.
        $rows = array_values($this->sortedtable('judges', 'sidespicked', SORT_DESC)->rawdata);
        $this->assertEquals($this->students[0]->id, $rows[0]->judgeid);
    }

    /**
     * The judge count matches the rows shown, with or without inactive judges (issue #73).
     */
    public function test_judges_count_matches_rows(): void {
        foreach ([true => 3, false => 2] as $showinactive => $expected) {
            $table = new managejudgestable($this->assign, 'judgeid', (bool)$showinactive);
            $table->define_baseurl(new moodle_url('/'));
            $table->setup();
            // A page smaller than the result set makes the table rely on its count query.
            $table->query_db(1, false);

            $this->assertEquals($expected, $table->totalrows, 'showinactive: ' . (int)$showinactive);
        }
    }

    public function test_comparisons_identify_winner_and_loser(): void {
        $rows = $this->sortedtable('comparisons', 'timetaken', SORT_ASC)->rawdata;
        $row = current(array_filter($rows, fn($row) => $row->winsubmissionid == $this->submissionids[1]));

        $this->assertEquals($this->submissionids[2], $row->loosesubmissionid);
        $this->assertEquals($this->students[1]->id, $row->winuserid);
        $this->assertEquals($this->students[2]->id, $row->looseuserid);
    }

    public function test_comparisons_team_submissions(): void {
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->create_instance($course, [
            'teamsubmission'                                => 1,
            'requireallteammemberssubmit'                   => 0,
            'duedate'                                       => time() - HOURSECS,
            'submissiondrafts'                              => 1,
            'assignsubmission_onlinetext_enabled'           => 1,
            'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($assign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $groups = [];
        $submissionids = [];
        for ($i = 0; $i < 2; $i++) {
            $groups[$i] = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            groups_add_member($groups[$i], $student);
            $this->add_submission($student, $assign);
            $this->submit_for_grading($student, $assign);
            $submissionids[$i] = $assign->get_group_submission($student->id, 0, false)->id;
        }

        $this->setUser($student);
        comparison::recordcomparison(
            $assign->get_instance()->id,
            30,
            $submissionids[0],
            comparison::POSITION_LEFT,
            $submissionids[1]
        );
        $this->setAdminUser();

        $table = new managecomparisonstable($assign, 'timetaken');
        $table->define_baseurl(new moodle_url('/'));
        $table->setup();
        $table->query_db(100, false);

        $this->assertCount(1, $table->rawdata);
        $row = current($table->rawdata);
        $this->assertEquals($submissionids[0], $row->winsubmissionid);
        $this->assertEquals($groups[0]->name, $row->wingroupname);
        $this->assertEquals($submissionids[1], $row->loosesubmissionid);
        $this->assertEquals($groups[1]->name, $row->loosegroupname);

        // The page renders, with each submission labelled by its group.
        $html = $table->col_winsubmission($row) . $table->col_loosesubmission($row);
        $this->assertStringContainsString($groups[0]->name, $html);
        $this->assertStringContainsString($groups[1]->name, $html);
    }
}
