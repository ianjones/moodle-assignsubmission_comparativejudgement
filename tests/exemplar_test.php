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
 * @copyright 2026 Andrew Hancox at Open Source Learning <andrewdchancox@googlemail.com>
 * @copyright 2026 Ian Jones at Loughborough University <I.Jones@lboro.ac.uk>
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
use assign;
use mod_assign_test_generator;

/**
 * Tests for bulk uploading exemplars and importing them from another assignment.
 *
 * @group assignsubmission_comparativejudgement
 * @covers \assignsubmission_comparativejudgement\exemplar
 */
final class exemplar_test extends advanced_testcase {
    use mod_assign_test_generator;

    /**
     * Create a comparative judgement assignment.
     *
     * @param \stdClass $course
     * @param array $params Extra settings.
     * @return assign
     */
    private function create_cj_assignment($course, array $params = []): assign {
        return $this->create_instance($course, $params + [
            'assignsubmission_onlinetext_enabled'           => 1,
            'assignsubmission_file_enabled'                 => 1,
            'assignsubmission_file_maxfiles'                => 5,
            'assignsubmission_file_maxsizebytes'            => 0,
            'assignsubmission_comparativejudgement_enabled' => 1,
        ]);
    }

    /**
     * Put files in a new draft area belonging to the current user.
     *
     * @param array $files File name => content.
     * @return int The draft item id.
     */
    private function create_draft_area(array $files): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        $fs = get_file_storage();
        foreach ($files as $filename => $content) {
            $fs->create_file_from_string([
                'contextid' => \context_user::instance($USER->id)->id,
                'component' => 'user',
                'filearea'  => 'draft',
                'itemid'    => $draftitemid,
                'filepath'  => '/',
                'filename'  => $filename,
            ], $content);
        }
        return $draftitemid;
    }

    /**
     * Add a zip file holding the given files to a draft area.
     *
     * @param int $draftitemid
     * @param string $zipname
     * @param array $files Path inside the zip => content.
     */
    private function add_zip_to_draft_area(int $draftitemid, string $zipname, array $files): void {
        global $USER;

        $contents = [];
        foreach ($files as $path => $content) {
            $contents[$path] = [$content];
        }
        $packer = get_file_packer('application/zip');
        $packer->archive_to_storage(
            $contents,
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            '/',
            $zipname
        );
    }

    /**
     * The exemplars of an assignment as title => list of submitted file names.
     *
     * @param assign $assignment
     * @return array
     */
    private function get_exemplar_files(assign $assignment): array {
        $fs = get_file_storage();
        $result = [];
        foreach (exemplar::get_exemplarsbyassignmentid($assignment->get_instance()->id) as $exemplar) {
            $files = $fs->get_area_files(
                $assignment->get_context()->id,
                'assignsubmission_file',
                'submission_files',
                $exemplar->get('submissionid'),
                'filename',
                false
            );
            $result[$exemplar->get('title')] = array_values(array_map(fn($file) => $file->get_filename(), $files));
        }
        ksort($result);
        return $result;
    }

    public function test_title_from_filename(): void {
        $this->assertEquals('Essay one', exemplar::title_from_filename('Essay one.pdf'));
        $this->assertEquals('archive.tar', exemplar::title_from_filename('archive.tar.gz'));
        $this->assertEquals('README', exemplar::title_from_filename('README'));
    }

    public function test_bulk_upload_creates_an_exemplar_per_file(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->create_cj_assignment($course);
        $this->setAdminUser();

        $draftitemid = $this->create_draft_area([
            'Essay one.pdf' => 'one',
            'Essay two.pdf' => 'two',
        ]);
        $this->add_zip_to_draft_area($draftitemid, 'more.zip', [
            'Essay three.pdf'             => 'three',
            'nested/Essay four.pdf'       => 'four',
            '__MACOSX/._Essay three.pdf'  => 'junk',
            '.DS_Store'                   => 'junk',
        ]);

        $notices = [];
        $count = exemplar::create_exemplars_from_draft_area($assignment, $draftitemid, true, $notices);

        $this->assertEquals(4, $count);
        $this->assertEmpty($notices);
        $this->assertEquals([
            'Essay four'  => ['Essay four.pdf'],
            'Essay one'   => ['Essay one.pdf'],
            'Essay three' => ['Essay three.pdf'],
            'Essay two'   => ['Essay two.pdf'],
        ], $this->get_exemplar_files($assignment));

        // Each exemplar is a submitted submission by its own pseudo user, with its file counted.
        $submissions = $DB->get_records('assign_submission', ['assignment' => $assignment->get_instance()->id]);
        $this->assertCount(4, $submissions);
        $this->assertCount(4, array_unique(array_column($submissions, 'userid')));
        foreach ($submissions as $submission) {
            $this->assertLessThan(0, $submission->userid);
            $this->assertEquals(ASSIGN_SUBMISSION_STATUS_SUBMITTED, $submission->status);
            $this->assertEquals(1, $DB->get_field('assignsubmission_file', 'numfiles', ['submission' => $submission->id]));
        }

        // The temporary area the zip was unpacked into has been tidied away.
        $this->assertEquals(0, $DB->count_records_select(
            'files',
            "component = 'user' AND filearea = 'draft' AND itemid <> :itemid AND filename <> '.'",
            ['itemid' => $draftitemid]
        ));
    }

    public function test_bulk_upload_can_keep_zips_whole(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->create_cj_assignment($course);
        $this->setAdminUser();

        $draftitemid = $this->create_draft_area([]);
        $this->add_zip_to_draft_area($draftitemid, 'Project.zip', ['a.txt' => 'a', 'b.txt' => 'b']);

        $notices = [];
        $count = exemplar::create_exemplars_from_draft_area($assignment, $draftitemid, false, $notices);

        $this->assertEquals(1, $count);
        $this->assertEquals(['Project' => ['Project.zip']], $this->get_exemplar_files($assignment));
    }

    public function test_bulk_upload_skips_file_types_the_assignment_does_not_accept(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->create_cj_assignment($course, ['assignsubmission_file_filetypes' => '.pdf']);
        $this->setAdminUser();

        $this->assertEquals(['.pdf', '.zip'], exemplar::get_bulk_upload_accepted_types($assignment));

        $draftitemid = $this->create_draft_area(['Essay one.pdf' => 'one']);
        $this->add_zip_to_draft_area($draftitemid, 'more.zip', ['Essay two.pdf' => 'two', 'notes.txt' => 'notes']);

        $notices = [];
        $count = exemplar::create_exemplars_from_draft_area($assignment, $draftitemid, true, $notices);

        $this->assertEquals(2, $count);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('notes.txt', $notices[0]);
        $this->assertEquals(['Essay one', 'Essay two'], array_keys($this->get_exemplar_files($assignment)));
    }

    public function test_bulk_upload_needs_file_submissions(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->create_cj_assignment($course, ['assignsubmission_file_enabled' => 0]);
        $this->setAdminUser();

        $notices = [];
        $this->expectException(\moodle_exception::class);
        exemplar::create_exemplars_from_draft_area($assignment, $this->create_draft_area(['a.pdf' => 'a']), true, $notices);
    }

    public function test_import_from_assignment_copies_text_and_files(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $lastyear = $generator->create_course();
        $thisyear = $generator->create_course();
        $source = $this->create_cj_assignment($lastyear);
        $target = $this->create_cj_assignment($thisyear);
        $onlinetextonly = $this->create_cj_assignment($thisyear, ['assignsubmission_file_enabled' => 0]);
        $this->setAdminUser();

        // A file exemplar and an online text exemplar in last year's assignment.
        $notices = [];
        exemplar::create_exemplars_from_draft_area($source, $this->create_draft_area(['Essay one.pdf' => 'one']), true, $notices);
        $data = (object) [
            'title'             => 'Typed exemplar',
            'onlinetext_editor' => ['text' => '<p>Some typed text</p>', 'format' => FORMAT_HTML, 'itemid' => 0],
            'files_filemanager' => $this->create_draft_area([]),
        ];
        exemplar::save_exemplar_submission($data, $source, null, $notices);
        $this->assertEmpty($notices);

        $count = exemplar::import_from_assignment($target, $source, $notices);

        $this->assertEquals(2, $count);
        $this->assertEmpty($notices);
        $this->assertEquals([
            'Essay one'      => ['Essay one.pdf'],
            'Typed exemplar' => [],
        ], $this->get_exemplar_files($target));

        $copiedtext = $DB->get_record_sql(
            'SELECT ot.*
               FROM {assignsubmission_onlinetext} ot
               JOIN {assignsubmission_exemplars} ex ON ex.submissionid = ot.submission
              WHERE ex.title = :title AND ot.assignment = :assignment',
            ['title' => 'Typed exemplar', 'assignment' => $target->get_instance()->id],
            MUST_EXIST
        );
        $this->assertEquals('<p>Some typed text</p>', $copiedtext->onlinetext);

        // The source assignment is left untouched.
        $this->assertCount(2, exemplar::get_exemplarsbyassignmentid($source->get_instance()->id));

        // An assignment without file submissions only gets the exemplars it can show.
        $notices = [];
        $count = exemplar::import_from_assignment($onlinetextonly, $source, $notices);
        $this->assertEquals(1, $count);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('Essay one', $notices[0]);
    }

    public function test_import_sources_only_lists_assignments_the_user_can_manage(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $mycourse = $generator->create_course(['fullname' => 'My course']);
        $myoldcourse = $generator->create_course(['fullname' => 'My old course']);
        $othercourse = $generator->create_course(['fullname' => 'Someone else\'s course']);

        $target = $this->create_cj_assignment($mycourse);
        $mine = $this->create_cj_assignment($myoldcourse, ['name' => 'Old assignment']);
        $empty = $this->create_cj_assignment($myoldcourse, ['name' => 'No exemplars']);
        $notmine = $this->create_cj_assignment($othercourse);

        $this->setAdminUser();
        $notices = [];
        foreach ([$target, $mine, $notmine] as $assignment) {
            exemplar::create_exemplars_from_draft_area($assignment, $this->create_draft_area(['a.pdf' => 'a']), true, $notices);
        }

        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $mycourse->id, 'editingteacher');
        $generator->enrol_user($teacher->id, $myoldcourse->id, 'editingteacher');
        $this->setUser($teacher);

        $sources = exemplar::get_import_sources($target);

        $this->assertEquals([$mine->get_course_module()->id], array_keys($sources));
        $this->assertEquals('My old course: Old assignment (1 exemplars)', reset($sources));
        $this->assertNotContains($empty->get_course_module()->id, array_keys($sources));
    }

    /**
     * Back up a course and restore it into a new course.
     *
     * @param \stdClass $course
     * @param bool $userdata Whether to include user data.
     * @return int The new course id.
     */
    private function backup_and_restore($course, bool $userdata): int {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value($userdata);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $backupid = 'cjexemplars' . ($userdata ? 'users' : 'nousers');
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), "$CFG->tempdir/backup/$backupid");

        $newcourseid = \restore_dbops::create_new_course('Restored course', 'R' . $backupid, $course->category);
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value($userdata);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }

    /**
     * The single assignment in a course.
     *
     * @param int $courseid
     * @return assign
     */
    private function get_course_assignment(int $courseid): assign {
        $cms = get_fast_modinfo($courseid)->get_instances_of('assign');
        $cm = reset($cms);
        return new assign(\context_module::instance($cm->id), $cm, $courseid);
    }

    public function test_exemplars_are_restored_only_with_user_data(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->create_cj_assignment($course);
        $this->setAdminUser();

        $notices = [];
        exemplar::create_exemplars_from_draft_area(
            $assignment,
            $this->create_draft_area(['Essay one.pdf' => 'one', 'Essay two.pdf' => 'two']),
            true,
            $notices
        );

        $restored = $this->get_course_assignment($this->backup_and_restore($course, true));
        $this->assertEquals([
            'Essay one' => ['Essay one.pdf'],
            'Essay two' => ['Essay two.pdf'],
        ], $this->get_exemplar_files($restored));

        $restored = $this->get_course_assignment($this->backup_and_restore($course, false));
        $this->assertEquals([], $this->get_exemplar_files($restored));
    }
}
