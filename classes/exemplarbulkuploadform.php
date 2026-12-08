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

require_once($CFG->libdir . '/formslib.php');

use moodleform;

/**
 * Form for uploading many files at once, each becoming its own exemplar.
 */
class exemplarbulkuploadform extends moodleform {
    protected function definition() {
        $mform = $this->_form;
        [$assignment] = $this->_customdata;

        $mform->addElement(
            'static',
            'bulkuploadintro',
            '',
            get_string('bulkuploadexemplarsintro', 'assignsubmission_comparativejudgement')
        );

        $maxbytes = (int) $assignment->get_submission_plugin_by_type('file')->get_config('maxsubmissionsizebytes');
        $mform->addElement(
            'filemanager',
            'exemplarfiles',
            get_string('bulkuploadfiles', 'assignsubmission_comparativejudgement'),
            null,
            [
                'subdirs'        => 0,
                'maxfiles'       => -1,
                'maxbytes'       => $maxbytes,
                'accepted_types' => exemplar::get_bulk_upload_accepted_types($assignment),
                'return_types'   => FILE_INTERNAL,
            ]
        );
        $mform->addRule('exemplarfiles', null, 'required');

        $mform->addElement(
            'advcheckbox',
            'extractzips',
            get_string('bulkuploadextractzips', 'assignsubmission_comparativejudgement')
        );
        $mform->addHelpButton('extractzips', 'bulkuploadextractzips', 'assignsubmission_comparativejudgement');
        $mform->setDefault('extractzips', 1);

        $this->add_action_buttons(true, get_string('bulkuploadexemplars', 'assignsubmission_comparativejudgement'));
    }
}
