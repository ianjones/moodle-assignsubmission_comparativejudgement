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
use assign_form;
use context_module;
use html_writer;
use stdClass;

class exemplarcontroller extends basecontroller {
    public function summary() {
        return html_writer::link(
            $this->getinternallink('manageexemplars'),
            get_string('manageexemplars', 'assignsubmission_comparativejudgement'),
            ['class' => 'btn btn-secondary m-1']
        );
    }

    public function viewdelete() {
        $exemplarid = required_param('exemplarid', PARAM_INT);

        $mform = new exemplardeleteform($this->getinternallink('deleteexemplar'));

        if ($mform->is_cancelled()) {
            redirect($this->getinternallink('manageexemplars'));
        } else if ($data = $mform->get_data()) {
            $exemplar = exemplar::get_record(['id' => $data->exemplarid]);
            $exemplar->delete_exemplar_submission($this->assignment);
            redirect($this->getinternallink('manageexemplars'));
        } else {
            $mform->set_data(['exemplarid' => $exemplarid]);
        }

        $o = $this->getheader(get_string('deleteexemplar', 'assignsubmission_comparativejudgement'));
        $o .= $this->renderer->render(new assign_form('editsubmissionform', $mform));
        $o .= $this->getfooter();

        return $o;
    }

    public function viewmanageexemplars() {
        global $OUTPUT;

        $sort = optional_param('tsort', 'lastname, firstname', PARAM_ALPHA);
        $table = new exemplartable($this->assignment, $sort);
        $table->define_baseurl($this->getinternallink('manageexemplars'));

        $o = $this->getheader(get_string('manageexemplars', 'assignsubmission_comparativejudgement'));
        ob_start();
        $table->out(25, false);
        $contents = ob_get_contents();
        ob_end_clean();
        $o .= html_writer::tag(
            'h2',
            get_string('manageexemplarswithcount', 'assignsubmission_comparativejudgement', $table->totalrows)
        );
        $o .= $contents;

        $o .= html_writer::link(
            $this->getinternallink('addexemplar'),
            get_string('addexemplar', 'assignsubmission_comparativejudgement'),
            ['class' => 'btn btn-primary m-1']
        );

        if (exemplar::is_submission_plugin_enabled($this->assignment, 'file')) {
            $o .= html_writer::link(
                $this->getinternallink('bulkuploadexemplars'),
                get_string('bulkuploadexemplars', 'assignsubmission_comparativejudgement'),
                ['class' => 'btn btn-secondary m-1']
            );
        }

        $o .= html_writer::link(
            $this->getinternallink('importexemplars'),
            get_string('importexemplars', 'assignsubmission_comparativejudgement'),
            ['class' => 'btn btn-secondary m-1']
        );

        $o .= $this->getfooter();

        return $o;
    }

    /**
     * Redirect to the manage exemplars page, reporting how many were added and anything that was skipped.
     *
     * @param string $successstring Language string for the number added.
     * @param int $count
     * @param array $notices
     */
    private function redirectwithresults(string $successstring, int $count, array $notices) {
        $message = get_string($successstring, 'assignsubmission_comparativejudgement', $count);
        $type = \core\output\notification::NOTIFY_SUCCESS;
        if (!empty($notices)) {
            $message .= html_writer::alist($notices);
            $type = \core\output\notification::NOTIFY_WARNING;
        }
        redirect($this->getinternallink('manageexemplars'), $message, null, $type);
    }

    public function viewbulkupload() {
        global $PAGE;

        $url = $this->getinternallink('bulkuploadexemplars');
        $PAGE->set_url($url);

        if (!exemplar::is_submission_plugin_enabled($this->assignment, 'file')) {
            redirect(
                $this->getinternallink('manageexemplars'),
                get_string('bulkuploadneedsfilesubmissions', 'assignsubmission_comparativejudgement'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }

        $mform = new exemplarbulkuploadform($url, [$this->assignment]);

        if ($mform->is_cancelled()) {
            redirect($this->getinternallink('manageexemplars'));
        } else if ($data = $mform->get_data()) {
            $notices = [];
            $count = exemplar::create_exemplars_from_draft_area(
                $this->assignment,
                $data->exemplarfiles,
                !empty($data->extractzips),
                $notices
            );
            $this->redirectwithresults('bulkuploadexemplarsdone', $count, $notices);
        }

        $o = $this->getheader(get_string('bulkuploadexemplars', 'assignsubmission_comparativejudgement'));
        $o .= $this->renderer->render(new assign_form('bulkuploadexemplarsform', $mform));
        $o .= $this->getfooter();

        return $o;
    }

    public function viewimport() {
        global $PAGE, $OUTPUT;

        $url = $this->getinternallink('importexemplars');
        $PAGE->set_url($url);

        $sources = exemplar::get_import_sources($this->assignment);

        if (empty($sources)) {
            $o = $this->getheader(get_string('importexemplars', 'assignsubmission_comparativejudgement'));
            $o .= $OUTPUT->notification(
                get_string('importexemplarsnosources', 'assignsubmission_comparativejudgement'),
                \core\output\notification::NOTIFY_INFO
            );
            $o .= $OUTPUT->single_button($this->getinternallink('manageexemplars'), get_string('back'), 'get');
            $o .= $this->getfooter();
            return $o;
        }

        $mform = new exemplarimportform($url, [$sources]);

        if ($mform->is_cancelled()) {
            redirect($this->getinternallink('manageexemplars'));
        } else if ($data = $mform->get_data()) {
            $sourcecontext = context_module::instance($data->sourcecmid);
            require_capability('assignsubmission/comparativejudgement:manageexemplars', $sourcecontext);
            $source = new assign($sourcecontext, null, null);

            $notices = [];
            $count = exemplar::import_from_assignment($this->assignment, $source, $notices);
            $this->redirectwithresults('importexemplarsdone', $count, $notices);
        }

        $o = $this->getheader(get_string('importexemplars', 'assignsubmission_comparativejudgement'));
        $o .= $this->renderer->render(new assign_form('importexemplarsform', $mform));
        $o .= $this->getfooter();

        return $o;
    }

    public function view() {
        global $PAGE, $DB;

        $exemplarid = optional_param('exemplarid', false, PARAM_INT);
        if ($exemplarid) {
            $exemplar = exemplar::get_record(['id' => $exemplarid]);
            $submission = $DB->get_record('assign_submission', ['id' => $exemplar->get('submissionid'), 'latest' => 1]);

            $data = new stdClass();
            $data->userid = $submission->userid;
        } else {
            $submission = null;

            $data = new stdClass();
            $data->userid = exemplar::getnextuserid($this->assignment);
        }
        $url = $this->getinternallink('addexemplar');
        $url->param('exemplarid', $exemplarid);
        $PAGE->set_url($url);

        $mform = new exemplarform($url, [$this->assignment, $data, $submission]);

        if ($mform->is_cancelled()) {
            redirect($this->getinternallink('manageexemplars'));
        } else if ($data = $mform->get_data()) {
            exemplar::save_exemplar_submission($data, $this->assignment, $submission, $notices);
            // Do something with notices.
            if (empty($data->submitandaddanother)) {
                redirect($this->getinternallink('manageexemplars'));
            } else {
                redirect($this->getinternallink('addexemplar'));
            }
        }

        $o = $this->getheader(get_string('editexemplar', 'assignsubmission_comparativejudgement'));
        $o .= $this->renderer->render(new assign_form('editsubmissionform', $mform));
        $o .= $this->getfooter();

        return $o;
    }
}
