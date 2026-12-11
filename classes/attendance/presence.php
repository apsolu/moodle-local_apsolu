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

namespace local_apsolu\attendance;

use stdClass;
use local_apsolu\core\attendancepresence;
use UniversiteRennes2\Apsolu\Payment;

/**
 * Classe gérant la prise des présences.
 *
 * @package    local_apsolu
 * @copyright  2026 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class presence {
    /**
     * Crée l'objet représentant un étudiant dans le tableau de prise des présences, à partir des données issues
     * de différentes sources.
     *
     * @param stdClass $student informations sur l'étudiant.
     * @param int $courseid cours correspondant à la session.
     * @param array $paymentsimages images correspondant aux différents statuts de paiement.
     * @param array $roles liste des rôles (types d'inscription).
     * @return stdClass informations de l'étudiant formatées pour la ligne du tableau des présences.
     */
    public static function process_student(stdClass $student, int $courseid, array $paymentsimages, array $roles): stdClass {
        // 1. Données liées au profil.
        $processed = new stdClass();
        $processed->id = $student->id;

        // Affichage du lien vers le profil utilisateur.
        if ($student->isguest) {
            // Si l'étudiant n'est pas inscrit au cours : la photo renvoie vers le profil
            // à condition que l'utilisateur courant aie le droit de consulter ce profil, soit parce qu'il est
            // gestionnaire ou administrateur soit parce que l'étudiant est inscrit dans un autre de ses cours.
            if (user_can_view_profile($student, null)) {
                $processed->profilelink = new \moodle_url('/user/profile.php', ['id' => $student->id]);
            }
        } else {
            // Si l'étudiant est inscrit : la photo renvoie vers la vue du profil utilisateur dans le contexte du cours.
            $processed->profilelink = new \moodle_url('/user/view.php', ['id' => $student->id, 'course' => $courseid]);
        }

        $processed->picture = $student->picture ?? "";
        $processed->firstname = $student->firstname;
        $processed->lastname = $student->lastname;
        $processed->idnumber = $student->idnumber;
        $processed->email = $student->email;
        $processed->informations_alert = 0; // Le bloc "Informations" contient-il une donnée à mettre en avant ?

        $profileinformations = [];
        if (isset($student->apsolusesame) === false || $student->apsolusesame !== '1') {
            $profileinformations[] = get_string('attendance_invalid_account', 'local_apsolu');
            $processed->informations_alert = 1;
        }
        if (empty($student->payments) === false) {
            foreach ($student->payments as $card) {
                $profileinformations[] = $paymentsimages[$card->status]->image . ' ' . $card->fullname;
                if ($card->status === Payment::DUE) {
                    $processed->informations_alert = 1;
                }
            }
        }
        $processed->profileinformations = $profileinformations;

        // 2. Données liées aux présences.
        $processed->presence_status = "0";
        $processed->comment = "";
        if (empty($student->presence) === false) {
            // Il y a déjà une présence enregistrée ?
            $processed->presence_status = $student->presence->statusid;
            $processed->comment = $student->presence->description ?? "";
        }

        // Calcul le nombre de présences au cours.
        $processed->presence_course = 0;
        $processed->presence_activity = 0;
        if (empty($student->globalpresences) == false) {
            $processed->presence_course = $student->globalpresences->total_course;
            // On n'affiche le total par activité uniquement si il diffère du total par cours.
            if ($student->globalpresences->total_course != $student->globalpresences->total_activity) {
                $processed->presence_activity = $student->globalpresences->total_activity;
            }
        }

        // 3. Données liées à l'inscription.
        if ($student->isguest) {
            $processed->isguest = true;
            $processed->enrolment_type = '-';
            $processed->enrolment_list = get_string('no_enrolment', 'local_apsolu');
        } else {
            $processed->ueid = $student->enrolment->ueid;
            $processed->roleid = $student->enrolment->roleid;
            $processed->statusid = $student->enrolment->status;

            // Inscription en cours ou passée ?
            $processed->active_enrolment = $student->enrolment->isactive;

            // Type d'inscription (rôle).
            $processed->enrolment_type = $roles[$student->enrolment->roleid]->name ?? '-';

            // Liste d'inscription.
            $processed->enrolment_list = get_enrol_list_fieldvalue($student->enrolment->status, 'status', false, false);

            $processed->enrolment_icon = get_list_icon_classname($student->enrolment->status);

            // L'inscription existe, mais n'est pas valide (rôle, cohorte, population...).
            $unauthorizedenrolments = [];
            if ($student->enrolment->isroleauthorized === false) {
                $unauthorizedenrolments[] = get_string('attendance_forbidden_role', 'local_apsolu');
                $processed->informations_alert = 1;
            }
            if ($student->enrolment->isuserauthorized === false) {
                $unauthorizedenrolments[] = get_string('attendance_forbidden_userprofile', 'local_apsolu');
                $processed->informations_alert = 1;
            }
            $processed->unauthorizedenrolments = implode(" ", $unauthorizedenrolments);
        }

        // Critère pour savoir si l'étudiant possède une inscription active (méthode d'enrolment + dates de début et de fin
        // d'enrolment de l'utilisateur) par rapport à la date de la session.
        $processed->isenroled = $student->isguest == false && $student->enrolment->isactive == true;

        return $processed;
    }

    /**
     * Retourne la liste des présences enregistrées pour une session de cours.
     *
     * @param int $sessionid
     * @return array
     */
    public static function get_session_presences(int $sessionid): array {
        $presences = [];

        foreach (attendancepresence::get_records(['sessionid' => $sessionid]) as $record) {
            $presences[$record->studentid] = $record;
        }

        return $presences;
    }
    /**
     * Retourne la liste des différentes statuts de présences, avec les icônes et classes associées.
     *
     * @return array
     */
    public static function get_statuses(): array {
        global $DB;

        $statuses = $DB->get_records('apsolu_attendance_statuses', $conditions = null, $sort = 'sortorder');

        $absences = [];
        $presences = [];

        // Important : $statuses doivent être triés par sortorder.
        foreach ($statuses as $status) {
            // TODO : améliorer l'attribution des icônes en ajoutant un champ dans la table mdl_apsolu_attendance_statuses.
            $status->label = $status->longlabel;

            if (empty($status->absence) == true) {
                // Statut correspondant à une présence (Présent, En retard...).
                if ($status->label == 'En retard') {
                    $status->icon = 'fa-clock';
                } else {
                    // Tous les statuts présent sauf "En retard" ont l'icône fa-check.
                    $status->icon = 'fa-check';
                }
                $presences[] = $status;
            } else {
                // Statut correspondant à une absence (Absent, Dispensé, Excusé...)
                if ($status->label == 'Dispensé') {
                    $status->icon = 'fa-hand';
                    $absences[] = $status;
                } else {
                    // Les autres statuts "absent" : icône fa-xmark.
                    $status->icon = 'fa-xmark';
                    if ($status->label == 'Absent') {
                        // En premier dans la liste des statuts "absent".
                        array_unshift($absences, $status);
                    } else {
                        $absences[] = $status;
                    }
                }
            }
        }
        return array_merge($presences, $absences);
    }
}
