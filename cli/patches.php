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
 * Ce script permet de modifier le schéma de base de données sans avoir à changer le numéro de version du module.
 *
 * Ce script est utile pour déployer des fonctionnalités sans avoir à mettre en maintenance Moodle.
 *
 * @package    local_apsolu
 * @copyright  2025 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\param;
use core_text;

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

try {
    $dbman = $DB->get_manager();

    // Corrige les libellés cours de la table apsolu_courses_types.
    foreach ($DB->get_records('apsolu_courses_types') as $record) {
        $shortname = param::ALPHANUMEXT->clean($record->shortname);
        if ($shortname === $record->shortname) {
            continue;
        }

        // Remplace les espaces par des underscores.
        $record->shortname = str_replace(' ', '_', $record->shortname);

        // Transforme en minuscule.
        $record->shortname = strtolower($record->shortname);

        // Remplace les caractères non ascii.
        $record->shortname = core_text::specialtoascii($record->shortname);

        // Supprime tous les caractères non autorisés.
        $record->shortname = param::ALPHANUMEXT->clean($record->shortname);

        // Enregistre le nouveau nom abrégé.
        $DB->update_record('apsolu_courses_types', $record);
    }

    // Réinitialise la définition des webservices du module enrol_select.
    require_once($CFG->libdir . '/clilib.php');
    require_once($CFG->libdir . '/upgradelib.php');

    external_update_descriptions('enrol_select');

    mtrace(get_string('success'));
} catch (Exception $exception) {
    mtrace(get_string('error'));
    mtrace($exception->getMessage());
}
