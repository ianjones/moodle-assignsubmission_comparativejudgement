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
use assign_submission_comparativejudgement;
use core_availability\info_module;
use stdClass;

class comparisonmanager {
    private $userid;
    private $assignment;
    private $assignmentinstance;
    private $randomise = true;

    /**
     * Function comment.
     */
    public function __construct($userid, assign $assignment) {
        $this->userid = $userid;
        $this->assignment = $assignment;
        $this->assignmentinstance = $this->assignment->get_instance($userid);

        if (defined('BEHAT_SITE_RUNNING')) {
            $this->randomise = false;
        }
    }

    public function disablerandomness() {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
            throw new \Exception('disbalerandomness only applicable within unit tests');
        }

        $this->randomise = false;
    }

    private function getsubmission() {
        if ($this->assignmentinstance->teamsubmission) {
            return $this->assignment->get_group_submission($this->userid, 0, false);
        } else {
            return $this->assignment->get_user_submission($this->userid, false);
        }
    }

    private function getsettings() {
        return assign_submission_comparativejudgement::getpluginsettings($this->assignment);
    }

    // User has not judged this combination ever.
    // Not both exemplars.
    // Not their own submission.
    // Submission is fully submitted.
    // User has not judged either assignment.
    // Number of judgements on this assignment.
    // Variable $urgent means below min or never judged.
    public function getpairtojudge(bool $urgent = false) {
        if (!$this->canuserjudge()) {
            return false;
        }

        return $this->findpair($urgent);
    }

    /**
     * Find a pair for the user to judge without checking whether they are allowed to judge.
     *
     * Callers must already have established that canuserjudge() is true.
     *
     * @param bool $urgent Only return submissions below the minimum judgements threshold.
     * @return array|false
     */
    private function findpair(bool $urgent) {
        global $DB, $CFG;

        $submission = $this->getsubmission();

        if (!empty($submission)) {
            $submissiontoexclude = $submission->id;
        } else {
            $submissiontoexclude = -1;
        }

        $assignmentid = $this->assignmentinstance->id;

        // Moodle does not allow a named parameter to appear more than once, so each occurrence gets its own name.
        $params = [
            'pairhistoryuserid'       => $this->userid,
            'pairhistoryassignmentid' => $assignmentid,
        ];

        if ($this->assignmentinstance->teamsubmission) {
            $teamfrag = ' sub.userid <= 0 '; // Don't return individual submissions that make up the group.
        } else {
            $teamfrag = ' sub.userid <> 0 '; // Don't return rogue group submissions.
        }

        $settings = $this->getsettings();

        // Get all submissions that have not been judged against every other submission by this user.
        for ($i = 0; $i < 2; $i++) {
            $params["userid_$i"] = $this->userid;
            $params["excludesubmissionid_$i"] = $submissiontoexclude;
            $params["status_$i"] = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
            $params["assignmentid_$i"] = $assignmentid;

            if ($urgent) {
                $threshold = "HAVING SUM(CASE WHEN comp.usermodified = :thresholduserid_$i THEN 1 ELSE 0 END)
                    < :threshold_$i";
                $params["thresholduserid_$i"] = $this->userid;
                $params["threshold_$i"] = !empty($settings->minjudgementspersubmission) ?
                    (int)$settings->minjudgementspersubmission : 1;
            } else {
                $threshold = '';
            }

            $sql[$i] = "SELECT
                        sub.id AS id_$i,
                        sub.assignment AS assignment_$i,
                        sub.userid AS userid_$i,
                        sub.timecreated as timecreated_$i,
                        sub.timemodified AS timemodified_$i,
                        sub.status AS status_$i,
                        sub.groupid AS groupid_$i,
                        sub.attemptnumber AS attemptnumber_$i,
                        sub.latest AS latest_$i,
                        COUNT(comp.id) AS totaljudgements_$i,
                        SUM(CASE WHEN comp.usermodified = :userid_$i THEN 1 ELSE 0 END) AS totaluserjudgements_$i,
                        exemp.id AS exemp_$i
                FROM {assign_submission} sub
                         LEFT JOIN {assignsubmission_compsubs} compsub ON compsub.submissionid = sub.id
                         LEFT JOIN {assignsubmission_comp} comp ON compsub.judgementid = comp.id
                         LEFT JOIN {assignsubmission_exemplars} exemp ON exemp.submissionid = sub.id
                WHERE sub.id <> :excludesubmissionid_$i
                  AND sub.status = :status_$i
                  AND sub.latest = 1
                  AND sub.assignment = :assignmentid_$i
                  AND $teamfrag
                GROUP BY sub.id, sub.assignment, sub.userid, sub.timecreated, sub.timemodified,
                      sub.status, sub.groupid, sub.attemptnumber, sub.latest, exemp.id $threshold";
        }

        if (empty($settings->allowrepeatcomparisons)) {
            $preventrepeats = " COALESCE(subs.timescomparedbyuser, 0) = 0 ";
        } else {
            $preventrepeats = ' 1 = 1 ';
        }

        if (!empty($settings->allowcompareexemplars)) {
            $preventcompareexemplars = ' 1 = 1 ';
        } else {
            $preventcompareexemplars = " (subone.exemp_1 IS NULL OR subzero.exemp_0 IS NULL) ";
        }

        if ($this->randomise) {
            $rand = ($CFG->dbtype == 'pgsql') ? "RANDOM() " : "RAND()";
        } else {
            $rand = 'subone.userid_1, subzero.userid_0';
        }

        $sql = "
            SELECT
                subone.*,
                subzero.*
            FROM ($sql[0]) AS subzero
            INNER JOIN ($sql[1]) AS subone ON subzero.id_0 <> subone.id_1
            LEFT JOIN (
                SELECT
                    SUM(subsinner.timescompared) AS timescompared,
                    SUM(subsinner.timescomparedbyuser) AS timescomparedbyuser,
                    CASE WHEN subsinner.winning < subsinner.losing THEN subsinner.losing ELSE subsinner.winning END as subone,
                    CASE WHEN subsinner.winning > subsinner.losing THEN subsinner.losing ELSE subsinner.winning END as subtwo
                FROM (
                    SELECT
                        count(comp.id) AS timescompared,
                        SUM(CASE WHEN comp.usermodified = :pairhistoryuserid THEN 1 ELSE 0 END) AS timescomparedbyuser,
                        comp.winningsubmission AS winning,
                        compsub.submissionid AS losing
                    FROM {assignsubmission_comp} comp
                    INNER JOIN {assignsubmission_compsubs} compsub ON
                        compsub.judgementid = comp.id AND compsub.submissionid <> comp.winningsubmission
                    WHERE comp.assignmentid = :pairhistoryassignmentid
                    GROUP BY comp.winningsubmission, compsub.submissionid
                ) AS subsinner
                GROUP BY
                CASE WHEN subsinner.winning < subsinner.losing THEN subsinner.losing ELSE subsinner.winning END,
                CASE WHEN subsinner.winning > subsinner.losing THEN subsinner.losing ELSE subsinner.winning END
            )  AS subs ON
                subs.subone = CASE WHEN subzero.id_0 > subone.id_1 THEN subzero.id_0 ELSE subone.id_1 END
                AND subs.subtwo = CASE WHEN subzero.id_0 > subone.id_1 THEN subone.id_1 ELSE subzero.id_0 END
            WHERE $preventrepeats AND $preventcompareexemplars
            ORDER BY
                COALESCE(subs.timescomparedbyuser, 0) ASC,
                COALESCE(subs.timescompared, 0) ASC,
                (subzero.totaluserjudgements_0 + subone.totaluserjudgements_1) ASC,
                subzero.totaluserjudgements_0 ASC,
                subone.totaluserjudgements_1 ASC,
                (subzero.totaljudgements_0 + subone.totaljudgements_1) ASC,
                subzero.totaljudgements_0 ASC,
                subone.totaljudgements_1 ASC,
                $rand";

        // Sorted on:
        // number of times the user has seen this exact pair
        // number of times anyone has seen this exact pair
        // number of times the user has seen either and then each of the submissions
        // number of times anyone has seen either and then each of the submissions
        // random factor applied (unless phpunit in which case submission userids to make it testable).

        $submissions = $DB->get_records_sql($sql, $params, 0, 1);

        if (count($submissions) < 1) {
            return false;
        }

        $submissionpair = reset($submissions);
        $subone = new stdClass();
        $subtwo = new stdClass();

        foreach ((array)$submissionpair as $key => $value) {
            [$key, $index] = explode('_', $key);
            if ($index == 0) {
                $subone->{$key} = $value;
            } else if ($index == 1) {
                $subtwo->{$key} = $value;
            }
        }

        return [$subone->id => $subone, $subtwo->id => $subtwo];
    }

    public function getalljudges() {
        global $CFG, $DB;

        $users = [];
        $settings = $this->getsettings();

        if (empty($settings->judges)) {
            return $users;
        }

        $judges = $settings->judges;

        if (in_array(assign_submission_comparativejudgement::FAKEROLE_GRADABLE_USERS, $judges)) {
            $judges = array_merge($judges, explode(',', $CFG->gradebookroles));
        }

        if (in_array(assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED, $judges)) {
            // It doesn't look like it but this does cover group submissions as well.
            // Each member of a group submission should have a personal submission record with no content as well.
            $users = array_merge($users, array_keys($DB->get_records_sql(
                'SELECT userid FROM {assign_submission} WHERE assignment = :assignment AND
                    status = :status AND groupid = 0 AND latest = 1 GROUP BY userid',
                ['status' => ASSIGN_SUBMISSION_STATUS_SUBMITTED, 'assignment' => $this->assignmentinstance->id]
            )));
        }

        foreach ($judges as $roleid) {
            if ($roleid < 0) {
                continue;
            }
            if (empty($roleid)) {
                continue;
            }
            $users = array_merge($users, array_keys(get_role_users($roleid, $this->assignment->get_context(), true)));
        }

        $info = new info_module($this->assignment->get_course_module());
        return array_keys($info->filter_user_list(array_combine($users, $users)));
    }

    /**
     * Should the user be sent to the judging page?
     *
     * @param bool $pairknown Pass true when the caller has just had a pair back from getpairtojudge(), so the
     *                        permission check and non-urgent pair lookup need not be repeated.
     * @return bool
     */
    public function redirectusertojudge(bool $pairknown = false) {
        if (!$pairknown && !$this->canuserjudge()) {
            return false;
        }

        $settings = $this->getsettings();
        // Are they over the minimum number of judgements or is minjudgements empty.
        $comparisoncount = static::countjudgementsmade($this->userid, $this->assignmentinstance->id);
        if (empty($settings->minjudgementsperuser) || $comparisoncount >= $settings->minjudgementsperuser) {
            return false;
        }

        // If the user is gradable but hasn't yet submitted a response then definitely don't redirect.
        if ($this->isusergradable() && $this->getsubmission()->status !== ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
            return false;
        }

        if ($this->alldatespastorempty()) {
            return $pairknown || !empty($this->findpair(false));
        } else {
            return !empty($this->findpair(true));
        }
    }

    public static function countjudgementsmade($userid, $assignmentid) {
        return comparison::count_records(['usermodified' => $userid, 'assignmentid' => $assignmentid]);
    }

    private function isusergradable() {
        global $CFG;

        $userroles = get_user_roles($this->assignment->get_context(), $this->userid);
        $gradebookroles = explode(',', $CFG->gradebookroles);
        foreach ($userroles as $role) {
            if (in_array($role->roleid, $gradebookroles)) {
                return true;
            }
        }

        return false;
    }

    public function isuserajudge() {
        $settings = $this->getsettings();
        $plugin = assign_submission_comparativejudgement::getplugin($this->assignment);
        if (!$plugin->is_enabled() || empty($settings->judges)) {
            return false;
        }

        $userroles = get_user_roles($this->assignment->get_context(), $this->userid);

        // Deal with actual roles.
        foreach ($userroles as $role) {
            if (in_array($role->roleid, $settings->judges)) {
                return true;
            }
        }

        if (in_array(assign_submission_comparativejudgement::FAKEROLE_GRADABLE_USERS, $settings->judges)) {
            if ($this->isusergradable()) {
                return true;
            }
        }

        $submission = $this->getsubmission();
        if (in_array(assign_submission_comparativejudgement::FAKEROLE_ASSIGNMENT_SUBMITTED, $settings->judges)) {
            if (!empty($submission) && $submission->status == ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
                return true;
            }
        }

        return false;
    }

    /*
        Can the user judge (CAN):
        Is judgementstartdate set and past
        Is max judgements unset or is user below max judgements
        Is user unable to edit submissions
        Is the user in the pool of judges?
    */
    public function canuserjudge() {
        $plugin = assign_submission_comparativejudgement::getplugin($this->assignment);
        if (!$plugin->is_enabled()) {
            return false;
        }

        $now = time();

        $settings = $this->getsettings();
        // Be after start of judgements.
        if (!empty($settings->judgementstartdate) && $now < $settings->judgementstartdate) {
            return false;
        }

        // Not have exceeded max judgements per user.
        $comparisoncount =
            comparison::count_records(['usermodified' => $this->userid, 'assignmentid' => $this->assignmentinstance->id]);
        if (!empty($settings->maxjudgementsperuser) && $comparisoncount >= $settings->maxjudgementsperuser) {
            return false;
        }

        if (
            $this->isusergradable() && empty($settings->judgementswhileeditable) &&
            $this->assignment->submissions_open($this->userid)
        ) {
            return false;
        }

        if (!$this->isuserajudge()) {
            return false;
        }

        return true;
    }

    public function alldatespastorempty() {
        $now = time();

        $settings = $this->getsettings();

        // Be after start of judgements.
        if (!empty($settings->judgementstartdate)) {
            return $now > $settings->judgementstartdate;
        }

        $duedate = $this->assignmentinstance->duedate;
        $cutoffdate = $this->assignmentinstance->cutoffdate;

        if (!empty($cutoffdate)) {
            $lastdate = $cutoffdate;
        } else {
            $lastdate = $duedate;
        }

        if (!empty($lastdate)) {
            return $now > $lastdate;
        }

        return true;
    }

    public function getlastdate() {
        $settings = $this->getsettings();

        // Be after start of judgements.
        if (!empty($settings->judgementstartdate)) {
            return $settings->judgementstartdate;
        }

        $duedate = $this->assignmentinstance->duedate;
        $cutoffdate = $this->assignmentinstance->cutoffdate;

        if (!empty($cutoffdate)) {
            return $cutoffdate;
        } else {
            return $duedate;
        }
    }
}
