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
 * Tests for the web services.
 *
 * @package    assignsubmission_comparativejudgement
 * @copyright 2026 Andrew Hancox at Open Source Learning <andrewdchancox@googlemail.com>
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
use invalid_parameter_exception;
use mod_assign_test_generator;
use require_login_exception;
use required_capability_exception;

/**
 * Tests for including and excluding submissions, judges and comments.
 *
 * @group assignsubmission_comparativejudgement
 * @covers \assignsubmission_comparativejudgement\external
 */
final class external_test extends advanced_testcase {
    use mod_assign_test_generator;

    /** @var \stdClass */
    private $course;

    /** @var \assign */
    private $assign;

    /** @var \stdClass[] */
    private $students = [];

    /** @var int[] Submission ids by student index. */
    private $submissionids = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $this->course = $this->getDataGenerator()->create_course();
        $this->assign = $this->create_assignment();

        for ($i = 0; $i < 3; $i++) {
            $this->students[$i] = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
            $this->add_submission($this->students[$i], $this->assign);
            $this->submit_for_grading($this->students[$i], $this->assign);
            $this->submissionids[$i] = $this->assign->get_user_submission($this->students[$i]->id, false)->id;
        }

        $this->setUser($this->students[0]);
        comparison::recordcomparison(
            $this->assign->get_instance()->id,
            30,
            $this->submissionids[1],
            comparison::POSITION_LEFT,
            $this->submissionids[2],
            'Clear argument',
            FORMAT_HTML,
            'Missing a conclusion'
        );

        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
    }

    /**
     * Create an assignment that uses comparative judgement.
     *
     * @return \assign
     */
    private function create_assignment(): \assign {
        return $this->create_instance($this->course, [
            'duedate'                                       => time() - HOURSECS,
            'submissiondrafts'                              => 1,
            'assignsubmission_onlinetext_enabled'           => 1,
            'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
    }

    /**
     * People who can grade can exclude each kind of entity, and include it again.
     */
    public function test_toggle_exclusion(): void {
        global $DB;

        $assignmentid = $this->assign->get_instance()->id;
        $entities = [
            exclusion::EXCLUSION_TYPE_SUBMISSION => $this->submissionids[0],
            exclusion::EXCLUSION_TYPE_JUDGE => $this->students[0]->id,
            exclusion::EXCLUSION_TYPE_COMPARISONCOMMENT => $DB->get_field(
                'assignsubmission_compsubs',
                'id',
                ['submissionid' => $this->submissionids[1]]
            ),
        ];

        foreach ($entities as $type => $entityid) {
            $params = ['assignmentid' => $assignmentid, 'entityid' => $entityid, 'type' => $type];

            external::toggle_exclusion($assignmentid, $entityid, false, $type);
            $this->assertTrue($DB->record_exists('assignsubmission_exclusion', $params));

            external::toggle_exclusion($assignmentid, $entityid, true, $type);
            $this->assertFalse($DB->record_exists('assignsubmission_exclusion', $params));
        }
    }

    /**
     * The entity has to be part of the assignment.
     */
    public function test_toggle_exclusion_for_another_assignment(): void {
        $other = $this->create_assignment();

        $this->expectException(invalid_parameter_exception::class);
        external::toggle_exclusion(
            $other->get_instance()->id,
            $this->submissionids[0],
            false,
            exclusion::EXCLUSION_TYPE_SUBMISSION
        );
    }

    /**
     * The entity type has to be a known one.
     */
    public function test_toggle_exclusion_with_unknown_type(): void {
        $this->expectException(invalid_parameter_exception::class);
        external::toggle_exclusion($this->assign->get_instance()->id, $this->submissionids[0], false, 99);
    }

    /**
     * Students cannot change what is included.
     */
    public function test_toggle_exclusion_requires_capability(): void {
        $this->setUser($this->students[0]);

        $this->expectException(required_capability_exception::class);
        external::toggle_exclusion(
            $this->assign->get_instance()->id,
            $this->submissionids[0],
            false,
            exclusion::EXCLUSION_TYPE_SUBMISSION
        );
    }

    /**
     * People need access to the course.
     */
    public function test_toggle_exclusion_requires_course_access(): void {
        $this->setUser($this->getDataGenerator()->create_user());

        $this->expectException(require_login_exception::class);
        external::toggle_exclusion(
            $this->assign->get_instance()->id,
            $this->submissionids[0],
            false,
            exclusion::EXCLUSION_TYPE_SUBMISSION
        );
    }
}
