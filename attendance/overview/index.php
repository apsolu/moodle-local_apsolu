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
 * Page récapitulative des présences.
 *
 * @package    local_apsolu
 * @copyright  2017 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

require_once($CFG->dirroot . '/user/lib.php');

$calendarid = optional_param('calendarid', null, PARAM_INT); // Calendar id.
$sessionid = optional_param('sessionid', 0, PARAM_INT); // Session id.

$streditcoursesettings = get_string('attendance_overview', 'local_apsolu');

$PAGE->navbar->add($streditcoursesettings);

$title = $streditcoursesettings;
$fullname = $course->fullname;

$PAGE->set_title($title);
$PAGE->set_heading($fullname);

// Call javascript.
$options = [];
$options['widthFixed'] = true;
$options['widgets'] = ['stickyHeaders'];
$options['widgetOptions'] = ['stickyHeaders_filteredToTop' => true, 'stickyHeaders_offset' => '50px'];
$PAGE->requires->js_call_amd('local_apsolu/sort', 'initialise', [$options]);

// Ajoute le lien pour afficher la vue complète.
$url = new moodle_url('/local/apsolu/attendance/index.php', ['page' => 'overview', 'courseid' => $courseid, 'calendarid' => 0]);
$calendars = [0 => (object) ['active' => false, 'name' => get_string('fullview', 'local_apsolu'), 'url' => $url]];

// Affiche des onglets pour choisir son semestre.
$sql = "SELECT DISTINCT ac.id, ac.coursestartdate, ac.courseenddate, ac.name
          FROM {apsolu_calendars} ac
          JOIN {enrol} e ON e.customchar1 = ac.id
         WHERE e.enrol = 'select'
           AND e.courseid = :courseid
           AND e.status = 0
      ORDER BY ac.coursestartdate, ac.courseenddate";
foreach ($DB->get_records_sql($sql, ['courseid' => $courseid]) as $calendar) {
    $params = ['page' => 'overview', 'courseid' => $courseid, 'calendarid' => $calendar->id];
    $url = new moodle_url('/local/apsolu/attendance/index.php', $params);

    $calendar->url = $url;
    $calendar->active = ((int) $calendar->id === $calendarid);
    if ($calendarid === null && $calendar->coursestartdate < time() && $calendar->courseenddate > time()) {
        $calendarid = $calendar->id;
        $calendar->active = true;
    }

    $calendars[$calendar->id] = $calendar;
}

// Définit un calendrier par défaut, si ce n'est pas déjà fait.
if ($calendarid === null || isset($calendars[$calendarid]) === false) {
    $calendarid = 0;
}

// Supprime l'affichage complet si il n'y a qu'un semestre dans le cours.
// Note: 1 calendrier fictif "affichage complet" + 1 calendrier === 2.
if (count($calendars) === 2) {
    // Supprime l'affichage complet.
    unset($calendars[0]);

    // Rend le calendrier restant actif.
    foreach ($calendars as $key => $value) {
        $calendarid = $key;
        $calendars[$key]->active = true;
    }
}

if ($calendarid !== 0) {
    // Récupère toutes les sessions disponibles correspondant au semestre sélectionné.
    $starttime = $calendars[$calendarid]->coursestartdate;
    $endtime = $calendars[$calendarid]->courseenddate;

    $sql = "SELECT aas.*
              FROM {apsolu_attendance_sessions} aas
             WHERE aas.courseid = :courseid
               AND aas.sessiontime BETWEEN :starttime AND :endtime
             ORDER BY aas.sessiontime";
    $params = ['courseid' => $courseid, 'starttime' => $starttime, 'endtime' => $endtime];
    $sessions = $DB->get_records_sql($sql, $params);
} else {
    // Rend l'onglet de vue d'ensemble de toutes les sessions actif.
    $calendars[0]->active = true;

    // Récupère toutes les sessions disponibles.
    $sessions = $DB->get_records('apsolu_attendance_sessions', ['courseid' => $courseid], $sort = 'sessiontime');
}
$statuses = $DB->get_records('apsolu_attendance_statuses', $conditions = null, $sort = 'sortorder');

// Initialise la variable globale pour la template.
$data = new stdClass();
$data->calendars = array_values($calendars);
$data->count_calendars = count($data->calendars);

// Récupère les sessions disponibles/sélectionnées.
$data->sessions = [];
$data->count_sessions = 0;
foreach ($sessions as $session) {
    $data->sessions[] = userdate($session->sessiontime, get_string('strftimeabbrday', 'local_apsolu'));
    $data->count_sessions++;
}

// Récupère les différents statuts de présence.
$data->statuses = [];
$data->count_statuses = count($statuses);
$totalpresences = [];
foreach ($statuses as $status) {
    $data->statuses[] = $status->longlabel;
    $totalpresences[$status->id] = 0;
}

$totalpresencespersessions = [];

// Construit la liste des utilisateurs.
$users = [];

// Récupère la liste des utilisateurs inscrits aux cours.
// TODO: retrouver pourquoi on affiche les utilisateurs inscrits manuellement.
$sql = "SELECT DISTINCT u.*, '0' AS guest, ra.roleid, ue.timecreated AS timestart
          FROM {user} u
          JOIN {user_enrolments} ue ON u.id = ue.userid
          JOIN {enrol} e ON e.id = ue.enrolid
          JOIN {role_assignments} ra ON u.id = ra.userid AND ((e.id = ra.itemid) OR (e.enrol = 'manual' AND ra.itemid = 0))
          JOIN {role} r ON r.id = ra.roleid
         WHERE ue.status = 0
           AND e.status = 0
           AND r.archetype = 'student'
           AND e.courseid = :courseid";
$params = ['courseid' => $courseid];

if ($calendarid !== 0) {
    $sql .= " AND e.customchar1 = :calendarid";
    $params['calendarid'] = $calendarid;
}

$recordset = $DB->get_recordset_sql($sql, $params);
foreach ($recordset as $user) {
    $id = $user->lastname . ' ' . $user->firstname . ' ' . $user->institution . ' ' . $user->id;
    $users[$id] = $user;
}
$recordset->close();

// Récupère la liste des utilisateurs ayant une présence dans ce cours.
$sql = "SELECT DISTINCT u.*, '1' AS guest
          FROM {user} u
          JOIN {apsolu_attendance_presences} aap ON u.id = aap.studentid
          JOIN {apsolu_attendance_sessions} aas ON aas.id = aap.sessionid
         WHERE aas.courseid = :courseid";
$params = ['courseid' => $courseid];

if ($calendarid !== 0) {
    $sql .= " AND aas.sessiontime BETWEEN :starttime AND :endtime";
    $params['starttime'] = $calendars[$calendarid]->coursestartdate;
    $params['endtime'] = $calendars[$calendarid]->courseenddate;
}

foreach ($DB->get_records_sql($sql, $params) as $user) {
    $id = $user->lastname . ' ' . $user->firstname . ' ' . $user->institution . ' ' . $user->id;

    if (isset($users[$id])) {
        continue;
    }

    $users[$id] = $user;
}

$roles = role_fix_names($DB->get_records('role'));

ksort($users);

$data->users = [];
foreach ($users as $user) {
    $student = new stdClass();
    $student->id = $user->id;
    $student->lastname = $user->lastname;
    $student->firstname = $user->firstname;
    $student->email = $user->email;
    $student->guest = $user->guest;
    $student->presences_per_sessions = [];
    $student->total_presences_per_statuses = $totalpresences;

    if ($student->guest) {
        // Si l'étudiant n'est pas inscrit au cours : la photo renvoie vers le profil
        // à condition que l'utilisateur courant aie le droit de consulter ce profil, soit parce qu'il est
        // gestionnaire ou administrateur soit parce que l'étudiant est inscrit dans un autre de ses cours.
        if (user_can_view_profile($user, null)) {
            $student->profilelink = new \moodle_url('/user/profile.php', ['id' => $user->id]);
        }
    } else {
        // Si l'étudiant est inscrit : la photo renvoie vers la vue du profil utilisateur dans le contexte du cours.
        $student->profilelink = new \moodle_url('/user/view.php', ['id' => $user->id, 'course' => $courseid]);
    }
    $student->picture = $OUTPUT->user_picture($user, ['size' => 40, 'link' => false]);

    // TODO: optimiser en sortant cette requête dans la boucle.
    $fields = 'sessionid, statusid, description';
    $presences = $DB->get_records('apsolu_attendance_presences', ['studentid' => $user->id], $sort = '', $fields);
    foreach ($sessions as $session) {
        if (isset($totalpresencespersessions[$session->id]) === false) {
            // Initialise le compteur de présence de cette session.
            $totalpresencespersessions[$session->id] = $totalpresences;
        }

        $presence = new stdClass();
        if (isset($presences[$session->id]) === true) {
            $id = $presences[$session->id]->statusid;

            // Incrémente le compteur de présences pour la session.
            $totalpresencespersessions[$session->id][$id]++;
            $student->total_presences_per_statuses[$id]++;

            // Récupère les informations à afficher sur le template.
            $presence->description = $presences[$session->id]->description;
            $presence->abbr = $statuses[$id]->shortlabel;
            $presence->sortorder = $statuses[$id]->sortorder;
            $presence->label = $statuses[$id]->longlabel;
            $presence->style = $statuses[$id]->color;
        } else {
            // Marque une absence de prise de présence pour cette session.
            $presence->label = '-';
            if (isset($user->timestart) === false || $user->timestart > $session->sessiontime) {
                // Distingue le cas où l'étudiant n'était pas inscrit au cours pour cette session.
                $presence->label = '';
                $presence->style = 'secondary';
            }
        }
        $student->presences_per_sessions[] = $presence;
    }

    // Type d'inscription.
    if (isset($roles[$user->roleid]) === true) {
        $rolename = $roles[$user->roleid]->name;
        $rolenameshort = $roles[$user->roleid]->shortname;
        $roleorder = $roles[$user->roleid]->sortorder;
    } else {
        $rolename = '';
        $rolenameshort = '';
        $roleorder = 999;
    }

    $student->enrolment_type = $rolename;
    $student->enrolment_type_short = $rolenameshort;
    $student->enrolment_type_order = $roleorder;

    $student->total_presences_per_statuses = array_values($student->total_presences_per_statuses);
    $data->users[] = $student;
}

$data->total_per_statuses = [];
foreach ($totalpresences as $id => $value) {
    $status = new stdClass();
    $status->label = $statuses[$id]->sumlabel;
    $status->sessions = [];
    foreach ($totalpresencespersessions as $presence) {
        $status->sessions[] = $presence[$id];
    }

    $data->total_per_statuses[] = $status;
}

if ($calendarid !== 0) {
    $data->show_enrolment_type = 1;
}

// Affichage de la page.
echo $OUTPUT->header();
echo $OUTPUT->tabtree($tabsbar, 'overview');
echo $OUTPUT->render_from_template('local_apsolu/attendance_sessions_overview', $data);
echo $OUTPUT->footer();
