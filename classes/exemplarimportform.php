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
 * Form for copying the exemplars of another assignment into this one.
 */
class exemplarimportform extends moodleform {
    protected function definition() {
        $mform = $this->_form;
        [$sources] = $this->_customdata;

        $mform->addElement(
            'static',
            'importintro',
            '',
            get_string('importexemplarsintro', 'assignsubmission_comparativejudgement')
        );

        $mform->addElement(
            'select',
            'sourcecmid',
            get_string('importexemplarsfrom', 'assignsubmission_comparativejudgement'),
            ['' => get_string('choosedots')] + $sources
        );
        $mform->setType('sourcecmid', PARAM_INT);
        $mform->addRule('sourcecmid', null, 'required');

        $this->add_action_buttons(true, get_string('importexemplars', 'assignsubmission_comparativejudgement'));
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        [$sources] = $this->_customdata;

        if (empty($data['sourcecmid']) || !isset($sources[$data['sourcecmid']])) {
            $errors['sourcecmid'] = get_string('required');
        }

        return $errors;
    }
}
