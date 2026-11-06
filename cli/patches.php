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

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

try {
    $dbman = $DB->get_manager();

    // Ajoute une table pour gérer l'historique des numéros de licences FFSU.
    $table = new xmldb_table('apsolu_federation_numbers_history');
    if ($dbman->table_exists($table) === false) {
        $previous = null;
        $nodefault = null;
        $nosequence = null;
        $notnull = XMLDB_NOTNULL;

        // Ajoute les champs.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, $notnull, XMLDB_SEQUENCE, $nodefault, $previous);
        $table->add_field('federationnumber', XMLDB_TYPE_CHAR, '255', XMLDB_UNSIGNED, $notnull, $nosequence, $nodefault);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', XMLDB_UNSIGNED, XMLDB_NOTNULL, $nosequence, $nodefault, $previous);

        // Ajoute la clé primaire.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);

        // Ajoute les index.
        $table->add_index($indexname = 'unique_userid', XMLDB_INDEX_UNIQUE, $fields = ['userid']);

        // Crée la table.
        $dbman->create_table($table);

        $field = $DB->get_record('user_info_field', ['shortname' => 'apsolufederationnumber']);
        if ($field !== false) {
            $fields = 'userid, federationnumber, timelicensed';
            $licenses = $DB->get_records('apsolu_federation_adhesions', $conditions = [], $sort = '', $fields);

            // Parcours tous les numéros de licences FFSU.
            foreach ($DB->get_records('user_info_data', ['fieldid' => $field->id]) as $record) {
                if (empty($record->data) === true) {
                    continue;
                }

                if (
                    isset($licenses[$record->userid]) === true &&
                    empty($licenses[$record->userid]->timelicensed) === false &&
                    $record->data !== $licenses[$record->userid]->federationnumber
                ) {
                    mtrace('Le numéro de licence du l\'utilisateur #' . $record->userid . ' est différent
                        dans la table user_info_field (' . $record->data . ') et
                        dans la table apsolu_federation_adhesions (' . $licenses[$record->userid]->federationnumber . ')');
                    $record->data = $licenses[$record->userid]->federationnumber;
                }

                // Migre le numéro de licences dans la nouvelle table.
                $history = new stdClass();
                $history->federationnumber = $record->data;
                $history->userid = $record->userid;
                $DB->insert_record('apsolu_federation_numbers_history', $history);

                // Supprime les licences non actuelles de la table user_info_field.
                if (isset($licenses[$record->userid]) === false || empty($licenses[$record->userid]->timelicensed) === true) {
                    $record->data = '';
                    $DB->update_record('user_info_data', $record);
                }
            }
        }
    }

    mtrace(get_string('success'));
} catch (Exception $exception) {
    mtrace(get_string('error'));
    mtrace($exception->getMessage());
}
