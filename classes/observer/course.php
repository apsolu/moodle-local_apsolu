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

namespace local_apsolu\observer;

use Exception;
use core\event\course_deleted;
use core\event\course_updated;
use core\notification;
use local_apsolu\core\attendancesession;
use local_apsolu\core\course as apsolu_course;
use moodle_url;
use stdClass;

/**
 * Classe permettant d'écouter les évènements diffusés par Moodle.
 *
 * @package   local_apsolu
 * @copyright 2021 Université Rennes 2
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course {
    /**
     * Écoute l'évènement course_deleted.
     *
     * @param course_deleted $event Évènement diffusé par Moodle.
     *
     * @return void
     */
    public static function deleted(course_deleted $event) {
        global $DB;

        $context = $event->get_context();

        $course = $DB->get_record(apsolu_course::TABLENAME, ['id' => $context->instanceid]);
        if ($course === false) {
            // Ce n'est pas un cours de type APSOLU.
            return;
        }

        $sessions = attendancesession::get_records(['courseid' => $course->id]);
        foreach ($sessions as $session) {
            $session->delete();
        }

        $DB->delete_records(apsolu_course::TABLENAME, ['id' => $course->id]);

        // Invalide le cache du cours.
        apsolu_course::purge_cache($course->id);
    }

    /**
     * Écoute l'évènement course_updated.
     *
     * Pour les cours APSOLU, gère lorsque le cours change de catégorie.
     *
     * @param course_updated $event Évènement diffusé par Moodle.
     *
     * @return void
     */
    public static function updated(course_updated $event) {
        global $DB, $OUTPUT, $PAGE;

        $context = $event->get_context();

        // Invalide le cache du cours.
        apsolu_course::purge_cache($context->instanceid);

        $url = new moodle_url('/local/apsolu/courses/index.php');
        if (PHPUNIT_TEST === false && $PAGE->url->compare($url, URL_MATCH_BASE) === true) {
            // N'applique pas ce hook lorsque la mise à jour est provoquée par l'interface de gestion des créneaux d'APSOLU.
            return;
        }

        $course = apsolu_course::get_record(['id' => $context->instanceid]);
        if ($course === false) {
            // L'id du cours n'est pas valide.
            return;
        }

        if (isset($course->customfields['type']) === false || empty($course->customfields['type']->get_value()) === true) {
            // Ce n'est pas un cours de type APSOLU.
            return;
        }

        // Supprime les champs personnalisés qui ne sont pas associés à ce type de cours.
        $course->clean_unused_custom_fields();

        if (
            isset($event->other['updatedfields']['shortname']) === false &&
            isset($event->other['updatedfields']['fullname']) === false &&
            isset($event->other['updatedfields']['category']) === false
        ) {
            // Le nom abrégé, le nom complet et la catégorie n'ont pas été modifiés.
            return;
        }

        $changed = false;

        // Valide la nouvelle catégorie du cours.
        if (isset($event->other['updatedfields']['category']) === true) {
            $categoryid = $event->other['updatedfields']['category'];
        } else {
            $categoryid = $course->category;
        }

        $sql = "SELECT cc.id, cc.name
                  FROM {course_categories} cc
                  JOIN {apsolu_courses_categories} acc ON cc.id = acc.id
                 WHERE cc.id = :categoryid";
        $category = $DB->get_record_sql($sql, ['categoryid' => $categoryid]);

        if ($category === false) {
            // Le cours n'a pas été déplacé dans une autre catégorie "activité sportive".
            preg_match('/^(.*) [A-Za-z]+ \d\d:\d\d/', $course->fullname, $matches);

            $category = false;
            if (isset($matches[1]) === true) {
                // On essaye de déterminer la catégorie d'origine du cours.
                $sql = "SELECT cc.id, cc.name
                          FROM {course_categories} cc
                          JOIN {apsolu_courses_categories} acc ON cc.id = acc.id
                         WHERE cc.name = :name";
                $category = $DB->get_record_sql($sql, ['name' => $matches[1]]);
            }

            if ($category === false) {
                // On prend n'importe quelle catégorie "activité sportive".
                $sql = "SELECT cc.id, cc.name
                          FROM {course_categories} cc
                          JOIN {apsolu_courses_categories} acc ON cc.id = acc.id";
                $categories = $DB->get_records_sql($sql);
                $category = current($categories);
            }
        }

        if ($course->category !== $category->id) {
            // Affiche un avertissement à l'utilisateur.
            $params = new stdClass();
            $params->fullname = $course->fullname;
            $params->category = $category->name;
            $stringid = 'course_has_been_moved_to_because_selected_category_did_not_match_to_grouping_of_sports_activities';
            $message = get_string($stringid, 'local_apsolu', $params);
            notification::add($message, notification::WARNING);

            // Met à jour la valeur.
            $changed = true;
            $course->category = $category->id;
        }

        // Recalcule le nom complet du cours.
        $data = $course->get_course_data();
        $data->id = $course->id;
        $data->customfield_category['categoryid'] = $course->category;
        $fullname = apsolu_course::get_fullname($data);

        if ($course->fullname !== $fullname) {
            // Affiche un avertissement à l'utilisateur.
            $params = new stdClass();
            $params->oldname = $course->fullname;
            $params->newname = $fullname;
            $message = get_string('fullname_course_has_been_renamed_to', 'local_apsolu', $params);
            notification::add($message, notification::WARNING);

            // Met à jour la valeur.
            $changed = true;
            $course->fullname = $fullname;
        }

        // Recalcule le nom abrégé du cours.
        $shortname = apsolu_course::get_shortname($course->id, $fullname);
        if ($course->shortname !== $shortname) {
            // Affiche un avertissement à l'utilisateur.
            $params = new stdClass();
            $params->oldname = $course->shortname;
            $params->newname = $shortname;
            $message = get_string('shortname_course_has_been_renamed_to', 'local_apsolu', $params);
            notification::add($message, notification::WARNING);

            // Met à jour la valeur.
            $changed = true;
            $course->shortname = $shortname;
        }

        // Enregistre les modifications.
        if ($changed === true) {
            $DB->update_record('course', $course);
        }
    }
}
