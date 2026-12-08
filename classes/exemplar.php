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

use assign;
use core\persistent;
use dml_exception;
use stdClass;

class exemplar extends persistent {
    const TABLE = 'assignsubmission_exemplars';

    /**
     * @param assign $assignment
     * @return int|mixed
     * @throws dml_exception
     */
    public static function getnextuserid(assign $assignment) {
        global $DB;

        $nextuserid = $DB->get_field_sql(
            'select min(userid) from {assign_submission} where assignment = :assignment',
            ['assignment' => $assignment->get_instance()->id]
        );
        if ($nextuserid > 0) {
            $nextuserid = -1;
        } else {
            $nextuserid -= 1;
        }
        return $nextuserid;
    }

    protected static function define_properties() {
        return [
                'submissionid' => [
                        'type' => PARAM_INT,
                ],
                'title'        => [
                        'type'    => PARAM_TEXT,
                        'default' => '',
                ],
        ];
    }

    public static function save_exemplar_submission(stdClass $data, assign $assignment, $submission, &$notices) {
        global $DB;

        $trans = $DB->start_delegated_transaction();

        if (!$submission) {
            $nextuserid = self::getnextuserid($assignment);
            $submission = $assignment->get_user_submission($nextuserid, true);

            if ($assignment->new_submission_empty($data)) {
                $notices[] = get_string('submissionempty', 'mod_assign');
                return false;
            }
        }

        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;

        $pluginerror = false;
        self::toggleturnitinprocessing(false);
        foreach ($assignment->get_submission_plugins() as $plugin) {
            if ($plugin->is_enabled() && $plugin->is_visible()) {
                if (!$plugin->save($submission, $data)) {
                    $notices[] = $plugin->get_error();
                    $pluginerror = true;
                }
            }
        }
        self::toggleturnitinprocessing(true);

        $allempty = $assignment->submission_empty($submission);
        if ($pluginerror || $allempty) {
            if ($allempty) {
                $notices[] = get_string('submissionempty', 'mod_assign');
            }
            return false;
        }

        $DB->update_record('assign_submission', $submission);

        $exempler = self::get_record(['submissionid' => $submission->id]);
        if (!$exempler) {
            $exempler = new exemplar();
            $exempler->set('submissionid', $submission->id);
        }
        $exempler->set('title', $data->title);
        $exempler->save();

        $trans->allow_commit();
    }

    /**
     * Submission plugins whose content can be copied directly into an exemplar, keyed by plugin type.
     *
     * Each entry gives the plugin's data table, which is also the component its files belong to, and the file area
     * it stores its files in.
     *
     * @return array
     */
    private static function copyablesubmissionplugins(): array {
        return [
            'file'       => ['table' => 'assignsubmission_file', 'filearea' => 'submission_files'],
            'onlinetext' => ['table' => 'assignsubmission_onlinetext', 'filearea' => 'submissions_onlinetext'],
        ];
    }

    /**
     * Whether a submission plugin is enabled for an assignment.
     *
     * @param assign $assignment
     * @param string $type The plugin type, e.g. file.
     * @return bool
     */
    public static function is_submission_plugin_enabled(assign $assignment, string $type): bool {
        $plugin = $assignment->get_submission_plugin_by_type($type);
        return $plugin && $plugin->is_enabled() && $plugin->is_visible();
    }

    /**
     * Create an empty, submitted exemplar submission and its exemplar record.
     *
     * @param assign $assignment
     * @param string $title
     * @return stdClass The new assign_submission record.
     */
    private static function create_empty_exemplar(assign $assignment, string $title): stdClass {
        global $DB;

        $submission = $assignment->get_user_submission(self::getnextuserid($assignment), true);
        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        $DB->update_record('assign_submission', $submission);

        $exemplar = new exemplar();
        $exemplar->set('submissionid', $submission->id);
        $exemplar->set('title', $title);
        $exemplar->save();

        return $submission;
    }

    /**
     * Turn a file name into an exemplar title by dropping its extension.
     *
     * @param string $filename
     * @return string
     */
    public static function title_from_filename(string $filename): string {
        $title = trim(pathinfo($filename, PATHINFO_FILENAME));
        return $title === '' ? $filename : $title;
    }

    /**
     * The file types the assignment's file submission plugin accepts, plus zip so that archives can be uploaded.
     *
     * @param assign $assignment
     * @return array|string Accepted types for a filemanager element, '*' for any.
     */
    public static function get_bulk_upload_accepted_types(assign $assignment) {
        $whitelist = self::get_file_type_whitelist($assignment);
        if (empty($whitelist)) {
            return '*';
        }
        $whitelist[] = '.zip';
        return array_values(array_unique($whitelist));
    }

    /**
     * The normalised list of file types the file submission plugin accepts, empty for any.
     *
     * @param assign $assignment
     * @return array
     */
    private static function get_file_type_whitelist(assign $assignment): array {
        $util = new \core_form\filetypes_util();
        $plugin = $assignment->get_submission_plugin_by_type('file');
        return $util->normalize_file_types((string) $plugin->get_config('filetypeslist'));
    }

    /**
     * Create one exemplar for each file in a draft area, unpacking zip files into one exemplar per file inside them.
     *
     * Each exemplar is titled with its file name, minus the extension.
     *
     * @param assign $assignment
     * @param int $draftitemid The draft area holding the uploaded files.
     * @param bool $extractzips Whether to unpack zip files rather than treat each as a single exemplar.
     * @param array $notices Receives a message for every file that was skipped.
     * @return int The number of exemplars created.
     */
    public static function create_exemplars_from_draft_area(
        assign $assignment,
        int $draftitemid,
        bool $extractzips,
        array &$notices
    ): int {
        global $USER;

        if (!self::is_submission_plugin_enabled($assignment, 'file')) {
            throw new \moodle_exception('bulkuploadneedsfilesubmissions', 'assignsubmission_comparativejudgement');
        }

        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        $uploaded = $fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'filename', false);

        $files = [];
        $tempareas = [];
        foreach ($uploaded as $file) {
            if ($extractzips && strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) === 'zip') {
                $tempitemid = file_get_unused_draft_itemid();
                $tempareas[] = $tempitemid;
                $packer = get_file_packer('application/zip');
                if (!$file->extract_to_storage($packer, $usercontext->id, 'user', 'draft', $tempitemid, '/')) {
                    $notices[] = get_string('bulkuploadbadzip', 'assignsubmission_comparativejudgement', $file->get_filename());
                    continue;
                }
                $extracted = $fs->get_area_files($usercontext->id, 'user', 'draft', $tempitemid, 'filepath, filename', false);
                foreach ($extracted as $extractedfile) {
                    if (self::is_junk_archive_entry($extractedfile)) {
                        continue;
                    }
                    $files[] = $extractedfile;
                }
            } else {
                $files[] = $file;
            }
        }

        $whitelist = self::get_file_type_whitelist($assignment);
        $util = new \core_form\filetypes_util();
        $maxbytes = (int) $assignment->get_submission_plugin_by_type('file')->get_config('maxsubmissionsizebytes');

        $created = 0;
        foreach ($files as $file) {
            $filename = $file->get_filename();
            if (!empty($whitelist) && !$util->is_allowed_file_type($filename, $whitelist)) {
                $notices[] = get_string('bulkuploadfiletypenotallowed', 'assignsubmission_comparativejudgement', $filename);
                continue;
            }
            if ($maxbytes > 0 && $file->get_filesize() > $maxbytes) {
                $notices[] = get_string('bulkuploadfiletoolarge', 'assignsubmission_comparativejudgement', $filename);
                continue;
            }

            self::create_exemplar_from_file($assignment, $file, self::title_from_filename($filename));
            $created++;
        }

        foreach ($tempareas as $tempitemid) {
            $fs->delete_area_files($usercontext->id, 'user', 'draft', $tempitemid);
        }

        return $created;
    }

    /**
     * Whether a file unpacked from an archive is operating system clutter rather than content.
     *
     * @param \stored_file $file
     * @return bool
     */
    private static function is_junk_archive_entry(\stored_file $file): bool {
        if (strpos($file->get_filepath(), '/__MACOSX/') !== false) {
            return true;
        }
        $filename = $file->get_filename();
        return $filename[0] === '.' || in_array(strtolower($filename), ['thumbs.db', 'desktop.ini']);
    }

    /**
     * Create an exemplar whose content is a single file submission.
     *
     * @param assign $assignment
     * @param \stored_file $file
     * @param string $title
     * @return stdClass The new assign_submission record.
     */
    public static function create_exemplar_from_file(assign $assignment, \stored_file $file, string $title): stdClass {
        global $DB;

        $trans = $DB->start_delegated_transaction();

        $submission = self::create_empty_exemplar($assignment, $title);

        get_file_storage()->create_file_from_storedfile([
            'contextid' => $assignment->get_context()->id,
            'component' => 'assignsubmission_file',
            'filearea'  => 'submission_files',
            'itemid'    => $submission->id,
            'filepath'  => '/',
        ], $file);

        $DB->insert_record('assignsubmission_file', (object) [
            'assignment' => $assignment->get_instance()->id,
            'submission' => $submission->id,
            'numfiles'   => 1,
        ]);

        $trans->allow_commit();

        return $submission;
    }

    /**
     * Other assignments the current user can copy exemplars from.
     *
     * @param assign $assignment The assignment the exemplars would be copied into.
     * @return array Course module id => description, ordered by course then assignment name.
     */
    public static function get_import_sources(assign $assignment): array {
        global $DB;

        $sql = "SELECT cm.id AS cmid, a.name, c.fullname AS coursename, COUNT(ex.id) AS numexemplars
                  FROM {assignsubmission_exemplars} ex
                  JOIN {assign_submission} s ON s.id = ex.submissionid
                  JOIN {assign} a ON a.id = s.assignment
                  JOIN {course} c ON c.id = a.course
                  JOIN {modules} m ON m.name = :modname
                  JOIN {course_modules} cm ON cm.instance = a.id AND cm.module = m.id AND cm.deletioninprogress = 0
                 WHERE a.id <> :assignmentid
              GROUP BY cm.id, a.name, c.fullname
              ORDER BY c.fullname, a.name";
        $records = $DB->get_records_sql($sql, ['modname' => 'assign', 'assignmentid' => $assignment->get_instance()->id]);

        $sources = [];
        foreach ($records as $record) {
            $context = \context_module::instance($record->cmid, IGNORE_MISSING);
            if (!$context || !has_capability('assignsubmission/comparativejudgement:manageexemplars', $context)) {
                continue;
            }
            $sources[$record->cmid] = get_string('importexemplarssource', 'assignsubmission_comparativejudgement', [
                'course'     => format_string($record->coursename, true, ['context' => $context]),
                'assignment' => format_string($record->name, true, ['context' => $context]),
                'count'      => $record->numexemplars,
            ]);
        }

        return $sources;
    }

    /**
     * Copy every exemplar from one assignment into another.
     *
     * The online text and file content of each exemplar is copied, so long as the matching submission type is
     * enabled in the target assignment.
     *
     * @param assign $target The assignment to copy exemplars into.
     * @param assign $source The assignment to copy exemplars from.
     * @param array $notices Receives a message for every exemplar that could not be copied.
     * @return int The number of exemplars copied.
     */
    public static function import_from_assignment(assign $target, assign $source, array &$notices): int {
        global $DB;

        $fs = get_file_storage();
        $plugins = [];
        foreach (self::copyablesubmissionplugins() as $type => $plugin) {
            if (self::is_submission_plugin_enabled($target, $type)) {
                $plugins[$type] = $plugin;
            }
        }

        $exemplars = self::get_exemplarsbyassignmentid($source->get_instance()->id);
        usort($exemplars, fn($a, $b) => $a->get('id') <=> $b->get('id'));

        $copied = 0;
        foreach ($exemplars as $exemplar) {
            $sourcesubmissionid = $exemplar->get('submissionid');

            $content = [];
            foreach ($plugins as $type => $plugin) {
                $records = $DB->get_records($plugin['table'], ['submission' => $sourcesubmissionid]);
                if ($records) {
                    $content[$type] = $records;
                }
            }
            if (empty($content)) {
                $notices[] = get_string(
                    'importexemplarnocontent',
                    'assignsubmission_comparativejudgement',
                    $exemplar->get('title')
                );
                continue;
            }

            $trans = $DB->start_delegated_transaction();

            $submission = self::create_empty_exemplar($target, $exemplar->get('title'));

            foreach ($content as $type => $records) {
                $plugin = $plugins[$type];
                foreach ($records as $record) {
                    unset($record->id);
                    $record->assignment = $target->get_instance()->id;
                    $record->submission = $submission->id;
                    $DB->insert_record($plugin['table'], $record);
                }

                $files = $fs->get_area_files(
                    $source->get_context()->id,
                    $plugin['table'],
                    $plugin['filearea'],
                    $sourcesubmissionid,
                    'id',
                    false
                );
                foreach ($files as $file) {
                    $fs->create_file_from_storedfile([
                        'contextid' => $target->get_context()->id,
                        'itemid'    => $submission->id,
                    ], $file);
                }
            }

            $trans->allow_commit();
            $copied++;
        }

        return $copied;
    }

    private static function toggleturnitinprocessing(bool $state) {
        global $CFG;

        static $oldvalue = null;

        if (!isset($CFG->forced_plugin_settings)) {
            $CFG->forced_plugin_settings = [];
        }
        if (!isset($CFG->forced_plugin_settings['plagiarism_turnitin'])) {
            $CFG->forced_plugin_settings['plagiarism_turnitin'] = [];
        }

        if ($state === false) {
            if (!isset($oldvalue)) {
                $oldvalue = $CFG->forced_plugin_settings['plagiarism_turnitin']['plagiarism_turnitin_mod_assign'] ?? null;
            }
            $CFG->forced_plugin_settings['plagiarism_turnitin']['plagiarism_turnitin_mod_assign'] = false;
        } else if (isset($oldvalue)) {
            $CFG->forced_plugin_settings['plagiarism_turnitin']['plagiarism_turnitin_mod_assign'] = $oldvalue;
        } else {
            unset($CFG->forced_plugin_settings['plagiarism_turnitin']['plagiarism_turnitin_mod_assign']);
        }
    }

    public static function get_exemplarsbyassignmentid($assignmentid) {
        global $DB;

        $records =
                $DB->get_records_sql('select asex.*
                                            from {assignsubmission_exemplars} asex
                                            inner join {assign_submission} subs on asex.submissionid = subs.id
                                            where subs.assignment = :assignmentid', ['assignmentid' => $assignmentid]);
        $instances = [];

        foreach ($records as $record) {
            $newrecord = new static(0, $record);
            $instances[] = $newrecord;
        }
        return $instances;
    }

    public function delete_exemplar_submission(assign $assignment) {
        global $DB;

        $exemplar = self::get_record(['id' => $this->get('id')]);
        $submission = $DB->get_record('assign_submission', ['id' => $exemplar->get('submissionid'), 'latest' => 1]);

        $plugins = $assignment->get_submission_plugins();
        foreach ($plugins as $plugin) {
            if ($plugin->is_enabled() && $plugin->is_visible()) {
                $plugin->remove($submission);
            }
        }

        $DB->delete_records('assign_submission', ['id' => $exemplar->get('submissionid')]);

        $exemplar->delete();
    }
}
