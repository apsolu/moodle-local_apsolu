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

namespace local_apsolu\core;

use context_course;
use local_apsolu\event\presence_deleted;

/**
 * Classe gérant les présences des sessions de cours.
 *
 * @package    local_apsolu
 * @copyright  2020 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\AllowDynamicProperties]
class attendancepresence extends record {
    /**
     * Nom de la table de référence en base de données.
     */
    const TABLENAME = 'apsolu_attendance_presences';

    /** @var int|string $id Identifiant numérique de la présence. */
    public $id = 0;

    /** @var int|string $studentid Identifiant numérique de l'utilisateur présent. */
    public $studentid = '';

    /** @var int|string $teacherid Identifiant numérique de l'utilisateur ayant pris la présence. */
    public $teacherid = '';

    /** @var int|string $statusid Identifiant numérique du statut de la présence. */
    public $statusid = '';

    /** @var string $description Commentaire autour de la présence. */
    public $description = '';

    /** @var int|string $timecreated Timestamp Unix de création de la présence. */
    public $timecreated = '';

    /** @var int|string $timemodified Timestamp Unix de modification de la présence. */
    public $timemodified = '';

    /** @var int|string $sessionid Identifiant numérique de la session lié à cette présence. */
    public $sessionid = '';

    /**
     * Supprime un objet en base de données.
     *
     * @throws dml_exception A DML specific exception is thrown for any errors.
     *
     * @return bool true.
     */
    public function delete() {
        global $DB;

        $session = $DB->get_record('apsolu_attendance_sessions', ['id' => $this->sessionid], $fields = '*', MUST_EXIST);
        $coursecontext = context_course::instance($session->courseid, MUST_EXIST);

        // Supprime l'objet en base de données.
        $DB->delete_records(self::TABLENAME, ['id' => $this->id]);

        // Enregistre un évènement.
        $event = presence_deleted::create([
            'objectid' => $this->id,
            'relateduserid' => $this->studentid,
            'context' => $coursecontext,
            'other' => ['statusid' => $this->statusid],
        ]);
        $event->trigger();

        return true;
    }

    /**
     * Enregistre un objet en base de données.
     *
     * @throws dml_exception A DML specific exception is thrown for any errors.
     *
     * @param object|null $data  StdClass représentant l'objet à enregistrer.
     * @param object|null $mform Mform représentant un formulaire Moodle nécessaire à la gestion d'un champ de type editor.
     *
     * @return void
     */
    public function save(?object $data = null, ?object $mform = null) {
        global $DB;

        if ($data !== null) {
            $this->set_vars($data);
        }

        $session = $DB->get_record('apsolu_attendance_sessions', ['id' => $this->sessionid], $fields = '*', MUST_EXIST);
        $coursecontext = context_course::instance($session->courseid, MUST_EXIST);

        if (empty($this->id) === true) {
            $this->id = $DB->insert_record(self::TABLENAME, $this);
            $eventclassname = '\local_apsolu\event\presence_added';
        } else {
            $DB->update_record(self::TABLENAME, $this);
            $eventclassname = '\local_apsolu\event\presence_updated';
        }

        // Enregistre un évènement.
        $event = $eventclassname::create([
            'objectid' => $this->id,
            'relateduserid' => $this->studentid,
            'context' => $coursecontext,
            'other' => ['statusid' => $this->statusid],
        ]);
        $event->trigger();
    }
}
