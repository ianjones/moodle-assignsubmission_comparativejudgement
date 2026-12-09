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
 * @copyright 2020 Andrew Hancox at Open Source Learning <andrewdchancox@googlemail.com>
 * @copyright 2020 Ian Jones at Loughborough University <I.Jones@lboro.ac.uk>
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

/**
 * @group assignsubmission_comparativejudgement
 */
final class comparisongetpair_test extends advanced_testcase {
    // Use the generator helper.
    use mod_assign_test_generator;

    public function test_canuserjudge_fakerole_assignment_do_comparisons(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        // Assignment with submissions.
        $secondassign = $this->create_instance($course, [
                'name'                                          => 'Assignment with submissions',
                'duedate'                                       => time(),
                'attemptreopenmethod'                           => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'maxattempts'                                   => 3,
                'submissiondrafts'                              => 1,
                'assignsubmission_onlinetext_enabled'           => 1,
                'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($secondassign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        $students = [];
        for ($i = 0; $i < 4; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $secondassign);
            $this->submit_for_grading($students[$i], $secondassign);
        }

        $this->setUser($students[0]);

        $comparisonmanager = new comparisonmanager($students[0]->id, $secondassign);
        $getpairtojudge1 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge1);
        $this->assertCount(2, $comparisonmanager->getpairtojudge(true));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge1)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge1)->id
        );

        $getpairtojudge2 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge2);
        $this->assertCount(1, array_intersect_key($getpairtojudge1, $getpairtojudge2));

        $this->assertFalse($comparisonmanager->getpairtojudge(true));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge2)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge2)->id
        );

        $getpairtojudge3 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge3);
        $this->assertCount(1, array_intersect_key($getpairtojudge3, $getpairtojudge2));
        $this->assertCount(1, array_intersect_key($getpairtojudge3, $getpairtojudge1));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge3)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge3)->id
        );

        // Every pair has now been judged once, so repeat comparisons are offered.
        $getpairtojudge4 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge4);
        $pairkey = function (array $pair): string {
            $keys = array_keys($pair);
            sort($keys);
            return implode('|', $keys);
        };
        $this->assertContains(
            $pairkey($getpairtojudge4),
            [$pairkey($getpairtojudge1), $pairkey($getpairtojudge2), $pairkey($getpairtojudge3)]
        );
    }

    public function test_canuserjudge_fakerole_assignment_do_infinite_comparisons(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        // Assignment with submissions.
        $secondassign = $this->create_instance($course, [
                'name'                                                    => 'Assignment with submissions',
                'duedate'                                                 => time(),
                'attemptreopenmethod'                                     => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'maxattempts'                                             => 3,
                'submissiondrafts'                                        => 1,
                'assignsubmission_onlinetext_enabled'                     => 1,
                'assignsubmission_comparativejudgement_enabled'           => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($secondassign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        $students = [];
        for ($i = 0; $i < 4; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $secondassign);
            $this->submit_for_grading($students[$i], $secondassign);
        }

        $this->setUser($students[0]);

        $comparisonmanager = new comparisonmanager($students[0]->id, $secondassign);
        $comparisonmanager->disablerandomness();
        $getpairtojudge1 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge1);
        $this->assertCount(2, $comparisonmanager->getpairtojudge(true));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge1)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge1)->id
        );

        $getpairtojudge2 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge2);
        $this->assertCount(1, array_intersect_key($getpairtojudge1, $getpairtojudge2));

        $this->assertFalse($comparisonmanager->getpairtojudge(true));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge2)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge2)->id
        );

        $getpairtojudge3 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge3);
        $this->assertCount(1, array_intersect_key($getpairtojudge3, $getpairtojudge2));
        $this->assertCount(1, array_intersect_key($getpairtojudge3, $getpairtojudge1));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge3)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge3)->id
        );

        $getpairtojudge4 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge4);
        $this->assertCount(2, array_intersect_key($getpairtojudge1, $getpairtojudge4));

        comparison::recordcomparison(
            $secondassign->get_instance()->id,
            50,
            current($getpairtojudge4)->id,
            comparison::POSITION_RIGHT,
            next($getpairtojudge4)->id
        );

        $getpairtojudge5 = $comparisonmanager->getpairtojudge();
        $this->assertCount(2, $getpairtojudge5);
        $this->assertCount(2, array_intersect_key($getpairtojudge2, $getpairtojudge5));
    }

    public function test_canuserjudge_fakerole_assignment_do_loads_of_comparisons(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        // Assignment with submissions.
        $secondassign = $this->create_instance($course, [
                'name'                                          => 'Assignment with submissions',
                'duedate'                                       => time(),
                'attemptreopenmethod'                           => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'maxattempts'                                   => 3,
                'submissiondrafts'                              => 1,
                'assignsubmission_onlinetext_enabled'           => 1,
                'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($secondassign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        $students = [];
        for ($i = 0; $i < 10; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $secondassign);
            $this->submit_for_grading($students[$i], $secondassign);
        }

        $compared = [];
        for ($i = 0; $i < 10; $i++) {
            $student = $students[$i];

            $compared[$i] = [];
            $this->setUser($student);
            $comparisonmanager = new comparisonmanager($student->id, $secondassign);
            // Each judge has 9 other submissions, giving 36 unique pairs. These should all be
            // presented before any pair is repeated.
            for ($j = 0; $j < 36; $j++) {
                $getpairtojudge = $comparisonmanager->getpairtojudge();
                $this->assertNotEmpty($getpairtojudge);

                comparison::recordcomparison(
                    $secondassign->get_instance()->id,
                    50,
                    current($getpairtojudge)->id,
                    comparison::POSITION_RIGHT,
                    next($getpairtojudge)->id
                );

                $akeys = array_keys($getpairtojudge);
                sort($akeys);
                $key = implode('|', $akeys);
                $this->assertNotContains($key, $compared[$i]);
                $compared[$i][] = $key;
            }

            // Repeat comparisons are always allowed, so the judge is still offered a pair.
            $getpairtojudge = $comparisonmanager->getpairtojudge();
            $this->assertNotEmpty($getpairtojudge);
            $akeys = array_keys($getpairtojudge);
            sort($akeys);
            $this->assertContains(implode('|', $akeys), $compared[$i]);

            if ($i > 0) {
                $this->assertNotEquals(
                    array_slice($compared[$i], 0, 3),
                    array_slice($compared[$i - 1], 0, 3)
                );
            }
        }
    }

    public function test_canuserjudge_fakerole_assignment_do_loads_of_comparisons_checkrandomnessdistribution(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        // Assignment with submissions.
        $secondassign = $this->create_instance($course, [
                'name'                                          => 'Assignment with submissions',
                'duedate'                                       => time(),
                'attemptreopenmethod'                           => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'maxattempts'                                   => 3,
                'submissiondrafts'                              => 1,
                'assignsubmission_onlinetext_enabled'           => 1,
                'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($secondassign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        // Add a bunch of learners/submissions.
        $students = [];
        for ($i = 0; $i < 10; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $secondassign);
            $this->submit_for_grading($students[$i], $secondassign);
        }

        // Have each of the first 5 learners do 200 judgements.
        $compared = [];
        for ($i = 0; $i < 5; $i++) {
            $student = $students[$i];

            $compared[$i] = [];
            $this->setUser($student);
            $comparisonmanager = new comparisonmanager($student->id, $secondassign);

            for ($i = 0; $i < 200; $i++) {
                $getpairtojudge = $comparisonmanager->getpairtojudge();

                if ($getpairtojudge) {
                    comparison::recordcomparison(
                        $secondassign->get_instance()->id,
                        50,
                        current($getpairtojudge)->id,
                        comparison::POSITION_RIGHT,
                        next($getpairtojudge)->id
                    );
                }
            }
        }

        $counts = $DB->get_records_sql('select submissionid, count(id) as judgements
                                                from {assignsubmission_compsubs}
                                                group by submissionid');

        // Check the judgements are roughly equally distributed across the submissions.
        foreach ($counts as $count) {
            $lastcount = $count->judgements;

            if (isset($lastcount)) {
                $this->assertGreaterThan($lastcount - 5, $count->judgements);
                $this->assertLessThan($lastcount + 5, $count->judgements);
            }
        }

        // Add some more submissions.
        for ($i = 0; $i < 10; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $secondassign);
            $this->submit_for_grading($students[$i], $secondassign);
        }

        // Have each of the first 5 learners do 200 judgements again.
        $compared = [];
        for ($i = 0; $i < 5; $i++) {
            $student = $students[$i];

            $compared[$i] = [];
            $this->setUser($student);
            $comparisonmanager = new comparisonmanager($student->id, $secondassign);

            for ($i = 0; $i < 200; $i++) {
                $getpairtojudge = $comparisonmanager->getpairtojudge();

                if ($getpairtojudge) {
                    comparison::recordcomparison(
                        $secondassign->get_instance()->id,
                        50,
                        current($getpairtojudge)->id,
                        comparison::POSITION_RIGHT,
                        next($getpairtojudge)->id
                    );
                }
            }
        }

        // Check the judgements are STILL roughly equally distributed across the submissions.
        $counts = $DB->get_records_sql('select submissionid, count(id) as judgements
                                                from {assignsubmission_compsubs}
                                                group by submissionid');

        foreach ($counts as $count) {
            $lastcount = $count->judgements;

            if (isset($lastcount)) {
                $this->assertGreaterThan($lastcount - 5, $count->judgements);
                $this->assertLessThan($lastcount + 5, $count->judgements);
            }
        }
    }

    public function test_canuserjudge_fakerole_assignment_do_comparisons_exemplar_rand(): void {
        global $DB;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();

        // Assignment with submissions.
        $secondassign = $this->create_instance($course, [
                'name'                                          => 'Assignment with submissions',
                'duedate'                                       => time(),
                'attemptreopenmethod'                           => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'maxattempts'                                   => 3,
                'submissiondrafts'                              => 1,
                'assignsubmission_onlinetext_enabled'           => 1,
                'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($secondassign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        $students = [];
        $studentsubmissions = [];
        for ($i = 0; $i < 8; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $secondassign);
            $this->submit_for_grading($students[$i], $secondassign);
            $studentsubmissions[] = $secondassign->get_user_submission($students[$i]->id, false)->id;
        }
        // Add exemplars.
        $exemplarsubmissions = [];
        for ($i = 0; $i < 2; $i++) {
            $nextuserid = exemplar::getnextuserid($secondassign);
            $submission = $secondassign->get_user_submission($nextuserid, true);
            $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
            $DB->update_record('assign_submission', $submission);
            $exemplar = new exemplar();
            $exemplar->set('submissionid', $submission->id);
            $exemplar->save();
            $exemplarsubmissions[] = $submission->id;
        }

        $compared = [];
        $this->setUser($students[0]);
        $comparisonmanager = new comparisonmanager($students[0]->id, $secondassign);
        // 9 other submissions give 36 pairs, less the single pair of exemplars. These should all be
        // presented before any pair is repeated.
        for ($i = 0; $i < 35; $i++) {
            $getpairtojudge = $comparisonmanager->getpairtojudge();
            $this->assertNotEmpty($getpairtojudge);

            comparison::recordcomparison(
                $secondassign->get_instance()->id,
                50,
                current($getpairtojudge)->id,
                comparison::POSITION_RIGHT,
                next($getpairtojudge)->id
            );

            $akeys = array_keys($getpairtojudge);
            sort($akeys);
            $key = implode('|', $akeys);
            $this->assertNotContains($key, $compared);
            $compared[] = $key;
        }

        // Repeat comparisons are always allowed, so the judge is still offered a pair, but never two exemplars.
        $getpairtojudge = $comparisonmanager->getpairtojudge();
        $this->assertNotEmpty($getpairtojudge);
        $akeys = array_keys($getpairtojudge);
        sort($akeys);
        $this->assertContains(implode('|', $akeys), $compared);

        $compared = [];
        $this->setUser($students[1]);
        $comparisonmanager = new comparisonmanager($students[1]->id, $secondassign);
        // 9 other submissions give 36 pairs, less the single pair of exemplars. These should all be
        // presented before any pair is repeated.
        for ($i = 0; $i < 35; $i++) {
            $getpairtojudge = $comparisonmanager->getpairtojudge();
            $this->assertNotEmpty($getpairtojudge);

            comparison::recordcomparison(
                $secondassign->get_instance()->id,
                50,
                current($getpairtojudge)->id,
                comparison::POSITION_RIGHT,
                next($getpairtojudge)->id
            );

            $akeys = array_keys($getpairtojudge);
            sort($akeys);
            $key = implode('|', $akeys);
            $this->assertNotContains($key, $compared);
            $compared[] = $key;
        }

        // Repeat comparisons are always allowed, so the judge is still offered a pair, but never two exemplars.
        $getpairtojudge = $comparisonmanager->getpairtojudge();
        $this->assertNotEmpty($getpairtojudge);
        $akeys = array_keys($getpairtojudge);
        sort($akeys);
        $this->assertContains(implode('|', $akeys), $compared);
    }

    /**
     * Set up an assignment with four submitted students, acting as the first of them.
     *
     * @param int $duedate
     * @return array [assign, plugin, comparisonmanager]
     */
    private function setupredirectscenario(int $duedate): array {
        $course = $this->getDataGenerator()->create_course();

        $assign = $this->create_instance($course, [
                'name'                                          => 'Assignment with submissions',
                'duedate'                                       => $duedate,
                'submissiondrafts'                              => 1,
                'assignsubmission_onlinetext_enabled'           => 1,
                'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
        $plugin = \assign_submission_comparativejudgement::getplugin($assign);
        $plugin->set_config('judges', \assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED);

        $students = [];
        for ($i = 0; $i < 4; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $this->add_submission($students[$i], $assign);
            $this->submit_for_grading($students[$i], $assign);
        }

        $this->setUser($students[0]);

        $comparisonmanager = new comparisonmanager($students[0]->id, $assign);
        $comparisonmanager->disablerandomness();

        return [$assign, $plugin, $comparisonmanager];
    }

    /**
     * Assert that redirectusertojudge() gives the same answer with and without the pair-known shortcut.
     *
     * @param comparisonmanager $comparisonmanager
     * @param bool $expected
     */
    private function assertredirectmatches(comparisonmanager $comparisonmanager, bool $expected): void {
        // The shortcut is only valid when the caller has just had a pair back.
        $this->assertNotFalse($comparisonmanager->getpairtojudge());

        $this->assertSame($expected, $comparisonmanager->redirectusertojudge());
        $this->assertSame($expected, $comparisonmanager->redirectusertojudge(true));
    }

    /**
     * Record a judgement on the next pair offered to the user.
     *
     * @param assign $assign
     * @param comparisonmanager $comparisonmanager
     */
    private function judgenextpair(\assign $assign, comparisonmanager $comparisonmanager): void {
        $pair = $comparisonmanager->getpairtojudge();
        comparison::recordcomparison(
            $assign->get_instance()->id,
            50,
            current($pair)->id,
            comparison::POSITION_RIGHT,
            next($pair)->id
        );
    }

    public function test_redirectusertojudge_pairknown_dates_past(): void {
        $this->resetAfterTest();

        [$assign, $plugin, $comparisonmanager] = $this->setupredirectscenario(time() - 10);
        $this->assertTrue($comparisonmanager->alldatespastorempty());

        // No minimum judgements per user, so never redirect.
        $this->assertredirectmatches($comparisonmanager, false);

        // Below the minimum, so redirect.
        $plugin->set_config('minjudgementsperuser', 2);
        $this->assertredirectmatches($comparisonmanager, true);

        // Minimum reached with a pair still available, so stop redirecting.
        $this->judgenextpair($assign, $comparisonmanager);
        $this->judgenextpair($assign, $comparisonmanager);
        $this->assertredirectmatches($comparisonmanager, false);
    }

    public function test_redirectusertojudge_pairknown_dates_not_past(): void {
        $this->resetAfterTest();

        [$assign, $plugin, $comparisonmanager] = $this->setupredirectscenario(time() + HOURSECS);
        $this->assertFalse($comparisonmanager->alldatespastorempty());

        $plugin->set_config('minjudgementsperuser', 3);
        $plugin->set_config('minjudgementspersubmission', 1);

        // Every submission is below the per-submission minimum, so there is an urgent pair.
        $this->assertNotFalse($comparisonmanager->getpairtojudge(true));
        $this->assertredirectmatches($comparisonmanager, true);

        // Two of the three submissions now meet the minimum, so no urgent pair remains even though a
        // non-urgent one does. Knowing a pair exists must not short-circuit the urgent check.
        $this->judgenextpair($assign, $comparisonmanager);
        $this->assertFalse($comparisonmanager->getpairtojudge(true));
        $this->assertredirectmatches($comparisonmanager, false);
    }
}
