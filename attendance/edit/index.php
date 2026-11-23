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
 * Page de prise des présences.
 *
 * @package    local_apsolu
 * @copyright  2017 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.NamingConventions.ValidVariableName.VariableNameUnderscore

use UniversiteRennes2\Apsolu\Payment;
use local_apsolu\attendance\qrcode;
use local_apsolu\core\attendance;
use local_apsolu\core\attendancesession;
use local_apsolu\core\customfields;
use local_apsolu\enrolment;

defined('MOODLE_INTERNAL') || die;

require_once($CFG->dirroot . '/enrol/select/lib.php');
require_once($CFG->dirroot . '/local/apsolu/attendance/edit/edit_select_form.php');
require_once($CFG->dirroot . '/local/apsolu/classes/apsolu/payment.php');
require_once($CFG->dirroot . '/user/lib.php');

$sessionid = optional_param('sessionid', 0, PARAM_INT); // Session id.
$invalid_enrolments = optional_param('invalid_enrolments', 0, PARAM_INT);
$inactive_enrolments = optional_param('inactive_enrolments', 0, PARAM_INT);

$sessions = attendancesession::get_records(['courseid' => $courseid], $sort = 'sessiontime');

if (count($sessions) === 0) {
    $redirecturl = new moodle_url('/local/apsolu/attendance/index.php', ['page' => 'sessions', 'courseid' => $courseid]);
    redirect($redirecturl);
}

// Si la session n'est pas définie, on essaye de déterminer la prochaine session à venir.
$sessionduration = HOURSECS;
if ($sessionid === 0) {
    foreach ($sessions as $session) {
        // Note: on attend 24h pour considérer que la session est passée.
        if ($session->sessiontime + DAYSECS < time()) {
            continue;
        }

        $sessionid = $session->id;
        $sessionduration = $session->get_duration();
        break;
    }

    // Si aucune session n'a pu être trouvée, on utilise le dernier créneau de l'année.
    if ($sessionid === 0) {
        $sessionid = $session->id;
        $sessionduration = $session->get_duration();
    }
}

$session = $DB->get_record('apsolu_attendance_sessions', ['id' => $sessionid, 'courseid' => $courseid], '*', MUST_EXIST);

$enrolinstances = $DB->get_records('enrol', $conditions = ['courseid' => $courseid, 'enrol' => 'select'], $sort = 'sortorder');

// On vérifie si les inscriptions peuvent être modifiées sur cette session : on ne doit pas pouvoir modifier des inscriptions
// si la session consultée correspond à un semestre déjà terminé, ou à un semestre qui n'a pas encore débuté.
// On recherche donc s'il y a une méthode d'inscription active dont les dates de début et de fin incluent la session consultée.
foreach ($enrolinstances as $instance) {
    if (
        time() > $instance->enrolstartdate && // Les inscriptions ont débuté ?
        $session->sessiontime >= $instance->customint7 && // La session se situe après le début du cours ?
        (empty($instance->customint8) === true || // Le cours n'est pas terminé et la date de fin se trouve après la session, ou n'a pas de date de fin ?
            (time() < $instance->customint8 && $session->sessiontime <= $instance->customint8))
    ) {
        $activeenrolid = $instance->id;
    }
}

$customfields = customfields::getCustomFields();

$getinvalidenrolments = $invalid_enrolments !== 0;
$getinactiveenrolments = $inactive_enrolments !== 0;

// Récupérer tous les utilisateurs inscrits et vérifier l'état de leur inscription.
$students = enrol_select_plugin::get_session_enrolled_users($session);

// Récupèrer aussi les profils avec une présence enregistrée mais qui ne sont pas inscrits au cours.
$sql = "SELECT DISTINCT u.*, uid1.data AS apsolusesame
          FROM {user} u
          JOIN {apsolu_attendance_presences} aap ON u.id = aap.studentid
          JOIN {apsolu_attendance_sessions} aas ON aas.id = aap.sessionid
     LEFT JOIN {user_info_data} uid1 ON u.id = uid1.userid AND uid1.fieldid = :apsolusesame
         WHERE aas.courseid = :courseid
           AND aas.sessiontime = :sessiontime";
if (empty($students) == false) {
    [$insql, $params] = $DB->get_in_or_equal(array_keys($students), SQL_PARAMS_NAMED, 'excl', false);
    $sql = $sql . " AND u.id $insql";
}

$params['apsolusesame'] = $customfields['apsolusesame']->id;
$params['courseid'] = $courseid;
$params['sessiontime'] = $session->sessiontime;

$notenroledusers = $DB->get_records_sql($sql, $params);
foreach ($notenroledusers as $student) {
    $student->raid = null;
    $student->isguest = true;
    $student->enrolment = new stdClass();
    $students[$student->id] = $student;
}

// Trier les étudiants alphabétiquement.
$collator = new Collator(get_string('locale', 'langconfig'));
uasort($students, fn($a, $b) =>
    $collator->compare($a->lastname, $b->lastname)
    ?: $collator->compare($a->firstname, $b->firstname));

// Traiter les données du formulaire pour mettre à jour les présences de la session.
$presences = $DB->get_records(
    'apsolu_attendance_presences',
    ['sessionid' => $sessionid],
    $sort = '',
    $fields = 'studentid, statusid, description, id'
);

$roles = role_fix_names($DB->get_records('role'));

$notification = false;
if (isset($_POST['apsolu']) === true) {
    if (isset($_POST['presences']) === false) {
        $_POST['presences'] = [];
    }

    foreach ($_POST['presences'] as $userid => $status) {
        // Ajouter une présence à l'utilisateur.
        if (isset($presences[$userid]) === false) {
            $presence = new stdClass();
            $presence->studentid = $userid;
            $presence->teacherid = $USER->id;
            $presence->statusid = $status;
            $presence->description = '';
            $presence->timecreated = time();
            $presence->timemodified = time();
            $presence->sessionid = $sessionid;

            if (isset($_POST['comment'][$userid]) === true) {
                $presence->description = $_POST['comment'][$userid];
            }

            $presence->id = $DB->insert_record('apsolu_attendance_presences', $presence);
            $presences[$userid] = $presence;
            $notification = true;
        } else {
            // Mettre à jour la présence déjà enregistrée.
            $comment = '';
            if (isset($_POST['comment'][$userid]) === true) {
                $comment = $_POST['comment'][$userid];
            }

            $presence = $presences[$userid];
            if ($presence->statusid !== $status || $presence->description !== $comment) {
                $presence->teacherid = $USER->id;
                $presence->statusid = $status;
                $presence->description = $comment;
                $presence->timemodified = time();

                $DB->update_record('apsolu_attendance_presences', $presence);
                $presences[$userid] = $presence;
                $notification = true;
            }
        }

        $modified[$userid] = $userid;
    }

    // Traite les suppressions de présences.
    foreach ($presences as $userid => $presence) {
        if (isset($modified[$userid]) === true) {
            continue;
        }

        $DB->delete_records('apsolu_attendance_presences', ['id' => $presence->id]);
        unset($presences[$userid]);
    }
}

$global_presences = attendance::getAllCalendarPresences($sessionid);
$statuses = $DB->get_records('apsolu_attendance_statuses', $conditions = null, $sort = 'sortorder');
$payments = Payment::get_users_cards_status_per_course($courseid);
$paymentsimages = Payment::get_statuses_images();

// Construction des profils utilisateurs à afficher dans le tableau.
$processed_students = [];

foreach ($students as $student) {
    if (
        // Les utilisateurs (hors invités) sans inscription valide / active si l'option correspondante
        // n'est pas cochée : ne sont pas affichés (même avec une présence saisie).
        $student->isguest == false && ( !($getinvalidenrolments || $student->enrolment->isvalid) ||
        !($getinactiveenrolments || $student->enrolment->isactive))
    ) {
        continue;
    }

    // 1. Données liées au profil.
    $processed_student = new stdClass();
    $processed_student->id = $student->id;

    // Affichage du lien vers le profil utilisateur.
    if ($student->isguest) {
        // Si l'étudiant n'est pas inscrit au cours : la photo renvoie vers le profil
        // à condition que l'utilisateur courant aie le droit de consulter ce profil, soit parce qu'il est
        // gestionnaire ou administrateur soit parce que l'étudiant est inscrit dans un autre de ses cours.
        if (user_can_view_profile($student, null)) {
            $processed_student->profilelink = new moodle_url('/user/profile.php', ['id' => $student->id]);
        }
    } else {
        // Si l'étudiant est inscrit : la photo renvoie vers la vue du profil utilisateur dans le contexte du cours.
        $processed_student->profilelink = new moodle_url('/user/view.php', ['id' => $student->id, 'course' => $course->id]);
    }

    $processed_student->picture = $OUTPUT->user_picture($student, ['size' => 50, 'link' => false]);
    $processed_student->firstname = $student->firstname;
    $processed_student->lastname = $student->lastname;
    $processed_student->idnumber = $student->idnumber;
    $processed_student->email = $student->email;
    $processed_student->informations_alert = 0; // Le bloc Informations contient-il une donnée à mettre en avant ?

    $profileinformations = [];
    if (isset($student->apsolusesame) === false || $student->apsolusesame !== '1') {
        $profileinformations[] = get_string('attendance_invalid_account', 'local_apsolu');
        $processed_student->informations_alert = 1;
    }
    if (isset($payments[$student->id]) === true) {
        foreach ($payments[$student->id] as $card) {
            $profileinformations[] = $paymentsimages[$card->status]->image . ' ' . $card->fullname;
            if ($card->status === Payment::DUE) {
                $processed_student->informations_alert = 1;
            }
        }
    }
    $processed_student->profileinformations = $profileinformations;

    // 2. Données liées aux présences.
    $processed_student->presence_status = "0";
    if (isset($presences[$student->id])) { // Il y a déjà une présence enregistrée ?
        $processed_student->presence_status = $presences[$student->id]->statusid;
    }

    if (isset($presences[$student->id]->description) === false) {
        $presences[$student->id] = new stdClass();
        $presences[$student->id]->description = '';
    }
    $processed_student->comment = $presences[$student->id]->description;

    // Calcul le nombre de présences au cours.
    $processed_student->presence_course = 0;
    $processed_student->presence_activity = 0;
    if (isset($global_presences[$student->id])) {
        $processed_student->presence_course = $global_presences[$student->id]->total_course;
        // On n'affiche le total par activité uniquement si il difféère du total par cours.
        if ($global_presences[$student->id]->total_course != $global_presences[$student->id]->total_activity) {
            $processed_student->presence_activity = $global_presences[$student->id]->total_activity;
        }
    }

    // 3. Données liées à l'inscription.
    if ($student->isguest) {
        $processed_student->isguest = true;
        $processed_student->enrolment_type = '-';
        $processed_student->enrolment_list = get_string('no_enrolment', 'local_apsolu');
    } else {
        $processed_student->enrolid = $student->enrolment->enrolid;
        $processed_student->roleid = $student->enrolment->roleid;
        $processed_student->statusid = $student->enrolment->status;

        // Inscription en cours ou passée ?
        $processed_student->active_enrolment = $student->enrolment->isactive;

        // Type d'inscription (rôle).
        $processed_student->enrolment_type = $roles[$student->enrolment->roleid]->name ?? '-';

        // Liste d'inscription.
        $processed_student->enrolment_list = get_enrol_list_fieldvalue($student->enrolment->status, 'status', false, false);
        if ($getinvalidenrolments) {
            $processed_student->enrolment_icon = get_list_icon_classname($student->enrolment->status);
        }

        // L'inscription existe, mais n'est pas valide (rôle, cohorte, population...).
        $unauthorizedenrolments = [];
        if ($student->enrolment->isroleauthorized === false) {
            $unauthorizedenrolments[] = get_string('attendance_forbidden_role', 'local_apsolu');
            $processed_student->informations_alert = 1;
        }
        if ($student->enrolment->isuserauthorized === false) {
            $unauthorizedenrolments[] = get_string('attendance_forbidden_userprofile', 'local_apsolu');
            $processed_student->informations_alert = 1;
        }
        $processed_student->unauthorizedenrolments = implode(" ", $unauthorizedenrolments);
    }

    // Critère pour savoir si l'étudiant possède une inscription active (méthode d'enrolment + dates de début et de fin
    // d'enrolment de l'utilisateur) par rapport à la date de la session.
    $processed_student->isenroled = $student->isguest == false && $student->enrolment->isactive == true;

    $processed_students[] = $processed_student;
}

// Construction des paramètres de la page.
$data = new stdClass();
$data->wwwroot = $CFG->wwwroot;
$data->courseid = $courseid;
$data->enrolid = $activeenrolid ?? '0';
$data->isactive = $data->enrolid != '0';
$data->session = $session;
$data->notification = $notification;
$data->invalid_enrolments = $invalid_enrolments;
$data->inactive_enrolments = $inactive_enrolments;
$data->students = $processed_students;
$data->student_count = count($processed_students);
$data->calendar = attendance::getCalendarFromSession($sessionid);

// Informations pour les différents statuts de présence, sous forme de 2 boutons avec un cycle pour faire défiler les libellés.
$presence_statuses_absence = [];
$presence_statuses_presence = [];

// Important : $statuses doivent être triés par sortorder.
foreach ($statuses as $status) {
    // TODO : améliorer l'attribution des icônes en ajoutant un champ dans la table mdl_apsolu_attendance_statuses.
    $status->label = $status->longlabel;

    if (empty($status->absence) == true) {  // Statut correspondant à une présence (Présent, En retard...).
        if ($status->label == 'En retard') {
            $status->icon = 'fa-clock';
        } else {
            // Tous les statuts présent sauf "En retard" ont l'icône fa-check.
            $status->icon = 'fa-check';
        }
        $presence_statuses_presence[] = $status;
    } else { // Statut correspondant à une absence (Absent, Dispensé, Excusé...)
        if ($status->label == 'Dispensé') {
            $status->icon = 'fa-hand';
            $presence_statuses_absence[] = $status;
        } else {
            // Les autres statuts "absent" : icône fa-xmark.
            $status->icon = 'fa-xmark';
            if ($status->label == 'Absent') { // En premier dans la liste des statuts "absent".
                array_unshift($presence_statuses_absence, $status);
            } else {
                $presence_statuses_absence[] = $status;
            }
        }
    }
}
$presence_statuses = array_merge($presence_statuses_presence, $presence_statuses_absence);

if (isset($_POST['exportcsv']) === true || isset($_POST['exportexcel']) === true) {
    $filename = 'extraction de la session ' . $session->name;

    // Définit les entêtes.
    $headers = [];
    $headers[] = get_string('name');
    $headers[] = get_string('date');
    if (empty($data->inactive_enrolments) === false) {
        $headers[] = strip_tags(get_string('attendance_enrolment_state', 'local_apsolu'));
    }
    $headers[] = get_string('firstname');
    $headers[] = get_string('lastname');
    $headers[] = get_string('idnumber');
    $headers[] = get_string('email');
    $headers[] = get_string('attendance_presence', 'local_apsolu');
    $headers[] = get_string('attendance_comment', 'local_apsolu');
    $headers[] = sprintf('%s (%s)', strip_tags(get_string('attendance_presences_count', 'local_apsolu')), get_string(
        'course',
        'local_apsolu'
    ));
    $headers[] = sprintf('%s (%s)', strip_tags(get_string('attendance_presences_count', 'local_apsolu')), get_string(
        'activity',
        'local_apsolu'
    ));
    $headers[] = get_string('attendance_enrolment_type', 'local_apsolu');
    if (empty($data->invalid_enrolments) === false) {
        $headers[] = get_string('attendance_enrolment_list', 'local_apsolu');
    }

    // Définit le contenu principal.
    $rows = [];
    foreach ($data->students as $student) {
        $row = [];
        $row[] = $session->name;
        $row[] = userdate($session->sessiontime, get_string('strftimedatetime'));
        if (empty($data->inactive_enrolments) === false) {
            if (empty($student->active_enrolment) === true) {
                $row[] = get_string('inactive');
            } else {
                $row[] = get_string('active');
            }
        }

        $row[] = $student->firstname;
        $row[] = $student->lastname;
        $row[] = $student->idnumber;
        $row[] = $student->email;

        $status = '';
        if (isset($statuses[$student->presence_status])) {
            // Seuls les statuts de présence valides sont exportés.
            $status = $statuses[$student->presence_status]->label;
        }
        $row[] = $status;

        $row[] = $student->comment;
        $row[] = $student->presence_course;
        $row[] = $student->presence_activity;
        $row[] = $student->enrolment_type;
        if (empty($data->invalid_enrolments) === false) {
            $row[] = $student->enrolment_list;
        }

        $rows[] = $row;
    }

    if (isset($_POST['exportcsv']) === true) {
        // Exporte les données au format CSV.
        require_once($CFG->libdir . '/csvlib.class.php');

        $csvexport = new csv_export_writer();
        $csvexport->set_filename($filename);

        $csvexport->add_data($headers);

        foreach ($rows as $row) {
            $csvexport->add_data($row);
        }

        $csvexport->download_file();
        exit();
    }

    // Export au format excel.
    require_once($CFG->libdir . '/excellib.class.php');

    $workbook = new MoodleExcelWorkbook("-");
    $workbook->send($filename);
    $myxls = $workbook->add_worksheet();

    if (class_exists('PHPExcel_Style_Border') === true) {
        // Jusqu'à Moodle 3.7.x.
        $properties = ['border' => PHPExcel_Style_Border::BORDER_THIN];
    } else {
        // Depuis Moodle 3.8.x.
        $properties = ['border' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN];
    }

    $excelformat = new MoodleExcelFormat($properties);

    foreach ($headers as $position => $value) {
        $myxls->write_string(0, $position, $value, $excelformat);
    }

    // Définit le contenu principal.
    $line = 1;
    foreach ($rows as $row) {
        foreach ($row as $i => $col) {
            $myxls->write_string($line, $i, $col, $excelformat);
        }

        $line++;
    }

    // MDL-83543: positionne un cookie pour qu'un script js déverrouille le bouton submit après le téléchargement.
    setcookie('moodledownload_' . sesskey(), time());

    // Transmet le fichier au navigateur.
    $workbook->close();
    exit(0);
}

/*** Construction de la page ***/

$title = get_string('attendance', 'local_apsolu');

$PAGE->set_title($title);
$PAGE->set_heading($course->fullname);

// Fil d'ariane.
$PAGE->navbar->add($course->shortname, new moodle_url('/course/view.php', ['id' => $course->id]));
$PAGE->navbar->add($title);

// Dépendances Javascript.
$options = [];
$options['headers'] = [];
for ($i = 0; $i <= 11; $i++) {
    $options['headers'][$i] = ['sorter' => false];
}

$options['widgets'] = ['stickyHeaders'];
$options['widgetOptions'] = ['stickyHeaders_filteredToTop' => true, 'stickyHeaders_offset' => '50px'];

$PAGE->requires->js_call_amd('local_apsolu/sort', 'initialise', [$options]);
$PAGE->requires->js_call_amd('local_apsolu/attendance', 'initialise', [$presence_statuses]);
$PAGE->requires->js_call_amd('core/copy_to_clipboard');

// Select form pour la session et les options.
$qrcodeid = null;
if (empty($qrcodeenabled) === false && isset($sessions[$sessionid]) === true) {
    $qrcodeid = 0; // Valeur permettant d'afficher le bouton "Générer un QR code".

    $qrcode = qrcode::get_record(['sessionid' => $sessionid]);
    if ($qrcode !== false) {
        $qrcodeid = $qrcode->id; // Valeur permettrant d'afficher le bouton dropdown "Afficher le QR code".
    } else if ($sessions[$sessionid]->has_expired() === true) {
        $qrcodeid = -1; // Valeur permettant de griser le bouton "Générer un QR code".
    }
}

$select_args = [
    'courseid' => $course->id,
    'sessionid' => $sessionid,
    'sessions' => $sessions,
    'invalid_enrolments' => $invalid_enrolments,
    'inactive_enrolments' => $inactive_enrolments,
    'qrcodeid' => $qrcodeid,
];

$url = new moodle_url('/local/apsolu/attendance/index.php', ['page' => 'edit', 'courseid' => $courseid]);
$selectform = new edit_select_form($url->out(false), $select_args);

// Ecriture finale.
echo $OUTPUT->header();
echo $OUTPUT->tabtree($tabsbar, 'edit');
echo $OUTPUT->heading($title);

$selectform->display();

echo $OUTPUT->render_from_template('local_apsolu/attendance_edit', $data);

echo $OUTPUT->footer();
