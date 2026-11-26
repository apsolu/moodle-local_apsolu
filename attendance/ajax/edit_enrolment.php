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
 * Script ajax gérant l'inscription à un cours depuis la page de gestion des présences.
 *
 * @package    local_apsolu
 * @copyright  2017 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_apsolu\core\customfields;
use UniversiteRennes2\Apsolu\Payment;
use local_apsolu\attendance\presence;

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/enrol/select/lib.php');
require_once($CFG->dirroot . '/local/apsolu/attendance/ajax/edit_enrolment_form.php');
require_once($CFG->dirroot . '/local/apsolu/classes/apsolu/payment.php');

$userid = required_param('userid', PARAM_INT); // User id.
$courseid = required_param('courseid', PARAM_INT); // Course id.
$enrolid = required_param('enrolid', PARAM_INT); // Enrolment method id (currently open).
$ueid = optional_param('ueid', 0, PARAM_INT); // User enrolment id (for already enrolled users only).

// Set permissions.
$course = get_course($courseid);
require_login($course, $autologinguest = false);

$student = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);

$context = context_course::instance($courseid);
require_capability('moodle/course:update', $context);

$PAGE->set_context($context);

// The user is already enroled (with active enrolment).
if (empty($ueid) == false) {
    $sql = "SELECT ue.enrolid, ue.status, ra.roleid, ra.contextid
                FROM {user_enrolments} ue
                JOIN {role_assignments} ra ON ra.itemid = ue.enrolid AND ra.userid = :userid
                WHERE ue.id = :ueid";
    $userenrolment = $DB->get_record_sql($sql, ['ueid' => $ueid, 'userid' => $userid]);
    // The user enrolment method is not the same as the only currently available enrolment method.
    if (empty($userenrolment) == true || $userenrolment->enrolid != $enrolid) {
        // Should not happen (enrolment manage button is supposed to be hidden in those cases).
        echo json_encode([
            'html'    => null,
            'error'   => new moodle_exception('Incorrect user enrolment : please check your enrol methods end dates')->getMessage(),
        ]);
        exit;
    }

    $isenroled = true;
    $statusid = $userenrolment->status;
    $roleid = $userenrolment->roleid;
    $formtitle = get_string("attendance_edit_enrolment", "local_apsolu");
} else {
    // The user is not yed enroled.
    $isenroled = false;
    $statusid = $roleid = 0;
    $formtitle = get_string("attendance_enrol_now", "local_apsolu");
}

$data = (object) ['userid' => $userid, 'courseid' => $courseid, 'enrolid' => $enrolid,
    'statusid' => $statusid, 'roleid' => $roleid, 'ueid' => $ueid];

$statuses = [];
foreach (enrol_select_plugin::$states as $stateid => $state) {
    $statuses[$stateid] = get_enrol_list_fieldvalue($stateid, 'listname', false, false);
}

$roles = [];
foreach (enrol_select_get_custom_student_roles() as $role) {
    $roles[$role->id] = $role->name;
}

$json = new stdClass();

// Initialize form.
$url = new moodle_url('/local/apsolu/attendance/ajax/edit_enrolment.php');
$params = [$data, $statuses, $roles];

$mform = new edit_enrolment_form($url, $params);

// Handle submitted form data.
if ($data = $mform->get_data()) {
    $transaction = $DB->start_delegated_transaction();

    try {
        if ($userenrolment) {
            if ($userenrolment->status == $data->statusid && $userenrolment->roleid == $data->roleid) {
                // No modifications.
                $json->success = false;
                $json->notification = get_string('no_modifications_detected', 'local_apsolu');
            } else if ($userenrolment->roleid != $data->roleid) {
                // Trying to change role : will fail if the role assignment context is not the same.
                $coursecontext = context_course::instance($courseid);
                if ($userenrolment->contextid != $coursecontext->id) {
                    $json->success = false;
                    $json->notification = get_string('impossible_update_due_to_invalid_context', 'local_apsolu');
                }
            }
        }

        if ($json->success !== false) {
            $instance = $DB->get_record('enrol', ['id' => $enrolid, 'enrol' => 'select'], '*', MUST_EXIST);

            $enrolselectplugin = new enrol_select_plugin();
            $enrolselectplugin->enrol_user(
                $instance,
                $student->id,
                $data->roleid,
                $timestart = 0,
                $timeend = 0,
                $status = $data->statusid,
                $recovergrades = null
            );

            $json->status = $statuses[$data->statusid];
            $json->statusid = $data->statusid;
            $json->role = $roles[$data->roleid];
            $json->roleid = $data->roleid;
            $json->userid = $student->id;

            $json->notification = get_string('changessaved');

            $transaction->allow_commit();

            $processedstudent = process_user($userid, $enrolid, $courseid);
            $json->newuserhtml = $OUTPUT->render_from_template('local_apsolu/attendance_user_presence', $processedstudent);
            $json->success = true;
        }
    } catch (Exception $exception) {
        try {
            $transaction->rollback($exception);
        } catch (Throwable $rethrown) {
            // Attendu : rollback() relance l'exception après avoir annulé la transaction.
            // On l'absorbe ici pour pouvoir répondre proprement en JSON.
            $json->success = false;
        }

        $json->notification = get_string('error', 'error');
    }
} else {
    $json->form = $mform->render();
}

echo json_encode($json);
exit;

/**
 * Génère à nouveau les informations de l'étudiant afin de mettre à jour le template avec les données
 * impactées par la modification de l'inscription.
 *
 * @param int $userid user id
 * @param int $enrolid enrol id
 * @param int $courseid course id
 * @return stdClass
 */
function process_user(int $userid, int $enrolid, int $courseid): stdClass {
    global $DB, $OUTPUT;
    // Les données liées à la présence ne sont pas modifiées donc on ne les récupère pas ici.
    // Les donnnées liées à l'inscription, le lien vers le profil, et la section "informations" doivent être recalculées.
    $customfields = customfields::getCustomFields();
    $paymentsimages = Payment::get_statuses_images();
    $roles = role_fix_names($DB->get_records('role'));

    $sql = "SELECT u.*, uid1.data AS apsolusesame
            FROM {user} u
            LEFT JOIN {user_info_data} uid1 ON u.id = uid1.userid AND uid1.fieldid = :apsolusesame
            WHERE u.id = :uid";
    $params = ['uid' => $userid, 'apsolusesame' => $customfields['apsolusesame']->id];
    $student = $DB->get_record_sql($sql, $params);
    if (empty($student) == true) {
        throw new moodle_exception('invalid user id');
    }

    $student->isguest = false;
    $student->picture = $OUTPUT->user_picture($student, ['size' => 50, 'link' => false]);

    $sql = "SELECT ue.id AS ueid, ue.status, ue.timestart, ue.timeend, ue.enrolid, ue.userid,
            ra.roleid AS roleid FROM {user_enrolments} ue
            JOIN {enrol} e ON e.id = ue.enrolid
            JOIN {role_assignments} ra ON ue.userid = ra.userid AND e.id = ra.itemid
            JOIN {role} r ON r.id = ra.roleid
            WHERE ue.userid = :uid AND ue.enrolid = :enrolid";
    $params = ['uid' => $userid, 'enrolid' => $enrolid];
    $enrolment = $DB->get_record_sql($sql, $params);
    if (empty($enrolment) == true || $enrolment->enrolid != $enrolid) {
        throw new moodle_exception('No enrolment found');
    }
    $enrolment->isactive = true;
    $enrolment->isvalid = $enrolment->status == enrol_select_plugin::ACCEPTED;
    $diagnosis = enrol_select_plugin::diagnose_enrolment(
        $enrolment->userid,
        $enrolment->enrolid,
        $enrolment->roleid,
        $enrolment->ueid,
        $courseid
    );

    // 1. On vérifie si l'étudiant est dans une cohorte et une population autorisées à s'inscrire à ce cours
    // avec ce rôle (indépendemment de la validité du rôle).
    $enrolment->isuserauthorized = $diagnosis["isuserauthorized"];
    $enrolment->isroleauthorized = $diagnosis["isroleauthorized"];

    $student->enrolment = $enrolment;
    // On expose la valeur pour le template, elle ne sera affichée que si l'option est réellement cochée.
    $processedstudent = presence::process_student($student, $courseid, $paymentsimages, $roles);
    $processedstudent->enrolid = $enrolid;
    $processedstudent->invalid_enrolments = true;
    $processedstudent->inactive_enrolments = true;
    $processedstudent->isactive = true;
    $processedstudent->courseid = $courseid;

    return $processedstudent;
}
