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

// phpcs:disable moodle.NamingConventions.ValidFunctionName.LowercaseMethod
// phpcs:disable moodle.NamingConventions.ValidVariableName.MemberNameUnderscore

namespace local_apsolu\core;

use ReflectionClass;
use coding_exception;
use context_block;
use context_course;
use core_cache\cache;
use core_course_category;
use core_course\customfield\course_handler;
use core_php_time_limit;
use dml_missing_record_exception;
use grade_category;
use grade_item;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Classe gérant les créneaux horaires APSOLU (cours Moodle).
 *
 * @package    local_apsolu
 * @copyright  2019 Université Rennes 2
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course extends record {
    /**
     * Nom de la table de référence en base de données.
     */
    const TABLENAME = 'course';

    /** @var int|string Identifiant numérique du créneau horaire. */
    public $id = 0;

    /** @var string $shortname Nom abrégé du créneau horaire. */
    public $shortname = '';

    /** @var string $fullname Nom complet du créneau horaire. */
    public $fullname = '';

    /** @var string $idnumber Identifiant du créneau horaire. */
    public $idnumber = '';

    /** @var int|string $categoryid Entier représentant l'identifiant de l'activité sportive. */
    public $category = '';

    /** @var int|string $visible Entier booléen déterminant si le cours est visible ou non. */
    public $visible = '';

    /** @var array $customfields Liste de champs personnalisés. */
    public $customfields = [];

    /** @var array $managers Liste des contacts du cours. Propriété remplie via la méthode get_contacts(). */
    public $managers = [];

    /**
     * Affiche une représentation textuelle de l'objet.
     *
     * @return string.
     */
    public function __toString() {
        return $this->fullname;
    }

    /**
     * Nettoie/supprime les champs personnalisés non utiles/non associés au cours.
     *
     * @return void
     */
    public function clean_unused_custom_fields() {
        // On récupère les champs personnalisés utilisés par notre format de cours.
        $coursefields = [];
        foreach (coursefield::get_records(['coursetypeid' => $this->customfields['type']->get_value()]) as $record) {
            $coursefields[$record->customfieldid] = $record;
        }

        // On parcourt tous les champs personnalisés associés à notre cours.
        $clearcache = false;
        foreach ($this->customfields as $shortfieldname => $customfield) {
            $fieldid = $customfield->get('fieldid');
            if (isset($coursefields[$fieldid]) === true) {
                // Ce type de cours utilise ce champ personnalisé.
                continue;
            }

            if (empty($customfield->get('id')) === true) {
                continue;
            }

            $customfield->delete();
            $clearcache = true;
        }

        // Purge les caches si nécessaire.
        if ($clearcache === true) {
            $this->purge_cache($this->id);
        }
    }

    /**
     * Supprime un objet en base de données.
     *
     * @throws moodle_exception A moodle exception is thrown when moodle course cannot be delete.
     * @throws dml_exception A DML specific exception is thrown for any errors.
     *
     * @return bool true.
     */
    public function delete() {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/interfaces/checksumable.class.php');
        require_once($CFG->dirroot . '/backup/backup.class.php');

        // Démarre une transaction, si ce n'est pas déjà fait.
        if ($DB->is_transaction_started() === false) {
            $transaction = $DB->start_delegated_transaction();
        }

        // This might take a while. Raise the execution time limit.
        core_php_time_limit::raise();

        // Supprime les sessions du cours.
        foreach ($this->get_sessions() as $session) {
            $session->delete();
        }

        // We do this here because it spits out feedback as it goes.
        $course = $DB->get_record('course', ['id' => $this->id], $fields = '*', MUST_EXIST);
        $result = delete_course($course, $showfeedback = false);

        if ($result === false) {
            $link = new moodle_url('/local/apsolu/courses/index.php', ['tab' => 'courses']);

            throw new moodle_exception('cannotdeletecategorycourse', $module = '', $link, $parameter = $this->fullname);
        }

        // TODO: supprimer les notes.

        // Update course count in categories.
        fix_course_sortorder();

        // Supprime les entréees dans le cache.
        self::purge_cache($this->id);

        // Valide la transaction en cours.
        if (isset($transaction) === true) {
            $transaction->allow_commit();
        }

        return true;
    }

    /**
     * Initialise l'attribut $managers avec la liste des contacts du cours depuis l'API Moodle.
     *
     * @param array $courses Tableau de cours (\local_apsolu\core\course).
     *
     * @return array
     */
    public static function get_contacts(array $courses): array {
        core_course_category::preload_course_contacts($courses);
        return $courses;
    }

    /**
     * Récupère les champs personnalisés d'un cours.
     *
     * @param int $courseid Identifiant du cours pour lequel on souhaite récupérer les champs personnalisés.
     *
     * @return array
     */
    public static function get_customfield_records(int $courseid = 0): array {
        $cache = cache::make('local_apsolu', 'coursecustomfields');

        $cacherecords = $cache->get($courseid);
        if ($cacherecords !== false) {
            // Utilise le cache.
            foreach ($cacherecords as $cacherecord) {
                $category = \core_customfield\category_controller::create(0, $cacherecord->category);
                $formcontroller = $cacherecord->namespace . '\field_controller';
                $field = $formcontroller::create(0, $cacherecord->field, $category);
                $datacontroller = $cacherecord->namespace . '\data_controller';
                $customfields[$cacherecord->shortname] = $datacontroller::create(0, $cacherecord->data, $field);
            }

            return $customfields;
        }

        // Calcule les champs personnalisés.
        $handler = course_handler::create();

        $customfields = [];
        $cacherecords = [];
        foreach ($handler->get_instance_data($courseid, $returnall = true) as $customdata) {
            $shortname = $customdata->get_field()->get('shortname');
            $customfields[$shortname] = $customdata;

            // Construit l'objet pour la mise un cache.
            $reflectionclass = new ReflectionClass($customdata);
            $cacherecord = new stdClass();
            $cacherecord->namespace = $reflectionclass->getNamespaceName();
            $cacherecord->shortname = $shortname;
            $cacherecord->data = $customdata->to_record();
            $cacherecord->field = $customdata->get_field()->to_record();
            $cacherecord->category = $customdata->get_field()->get_category()->to_record();
            $cacherecords[] = $cacherecord;
        }

        // Place l'objet en cache.
        $cache->set($courseid, $cacherecords);

        return $customfields;
    }

    /**
     * Récupère les données d'un cours existant au format mform.
     *
     * @return stdClass
     */
    public function get_course_data(): stdClass {
        $data = new stdClass();

        foreach (get_class_vars(__CLASS__) as $var => $value) {
            if (is_scalar($this->{$var}) === false && is_null($this->{$var}) === false) {
                continue;
            }

            $data->{$var} = $this->{$var};
        }

        foreach ($this->customfields as $key => $value) {
            $fieldname = sprintf('customfield_%s', $key);
            $raw = $value->get_value();
            // TODO: créer une fonction get_scalar_value ? et si elle n'existe pas, utiliser get_value() ?
            if (str_starts_with($raw, '{') === true && str_ends_with($raw, '}') === true) {
                $data->{$fieldname} = json_decode($raw, $associative = true);
            } else {
                $data->{$fieldname} = $raw;
            }
        }

        return $data;
    }

    /**
     * Retourne l'id du cours de FFSU.
     *
     * @return int|false Retourne l'id du cours de FFSU ou false si il n'est pas défini.
     */
    public static function get_federation_courseid() {
        debugging(
            'Use of ' . __METHOD__ . ' is deprecated. Use local_apsolu\core\federation\course::get_courseid().',
            DEBUG_DEVELOPER
        );

        $federationcourse = get_config('local_apsolu', 'federation_course');

        if (empty($federationcourse) === true) {
            return false;
        }

        return $federationcourse;
    }

    /**
     * Calcule le nom complet du cours à partir des paramètres passés à la méthode.
     *
     * @param object $data Objet semblable à un objet généré par la méthode mform->get_data().
     *
     * @return string Nom abrégé unique.
     */
    public static function get_fullname(object $data): string {
        global $DB;

        $coursetype = $DB->get_record('apsolu_courses_types', ['id' => $data->customfield_type], $fields = '*', MUST_EXIST);
        $fullname = $coursetype->fullnametemplate;

        preg_match_all('/%[0-9]+/', $coursetype->fullnametemplate, $matches);

        $customfields = [];
        foreach ($matches[0] as $code) {
            $fieldid = intval(substr($code, 1));
            $customfields[$fieldid] = $code;
        }

        // Remplace les %0x par le texte correspondant à l'identifiant du champ.
        foreach (self::get_customfield_records($data->id) as $shortname => $customfield) {
            if (isset($customfields[$customfield->get('fieldid')]) === false) {
                continue;
            }

            $datafieldname = sprintf('customfield_%s', $shortname);
            if (isset($data->$datafieldname) === false) {
                continue;
            }

            $datafield = $customfield->datafield();
            switch ($datafield) {
                case 'shortcharvalue':
                    $customfield->set($datafield, json_encode($data->$datafieldname));
                    break;
                default:
                    $customfield->set($datafield, $data->$datafieldname);
            }

            $value = $customfield->export_value();
            if ($value === null) {
                debugging(
                    __METHOD__ . ': le champ ' . $shortname . ' (id ' . $customfield->get('id') . ') ne devrait pas retourner NULL',
                    $level = DEBUG_DEVELOPER
                );
                $value = '';
            }

            $fullname = str_replace($customfields[$customfield->get('fieldid')], $value, $fullname);
        }

        return $fullname;
    }

    /**
     * Vérifie le nom abrégé du cours.
     *
     * Si le nom abrégé passé en paramètre est déjà utilisé, un nouveau nom abrégé est généré.
     *
     * @param int|string $courseid  Identifiant du cours.
     * @param string     $shortname Nom abrégé du cours à contrôler.
     *
     * @return string Nom abrégé unique.
     */
    public static function get_shortname(int|string $courseid, string $shortname): string {
        global $DB;

        // Contrôle que le nom abrégé est bien unique.
        while (true) {
            $course = $DB->get_record('course', ['shortname' => $shortname]);
            if ($course === false) {
                break;
            }

            if ($courseid === $course->id) {
                break;
            }

            $shortname .= '.';
        }

        return $shortname;
    }

    /**
     * Retourne l'index du jour de la semaine donné en paramètre.
     * ex: monday=1, tuesday=2, etc.
     *
     * @throws coding_exception A coding exception is thrown when $data parameter is null.
     *
     * @param string $day Jour de la semaine en anglais ou dans la langue locale de Moodle.
     *
     * @return int Numéro du jour de la semaine.
     */
    public static function get_numweekdays(string $day): int {
        switch ($day) {
            case 'monday':
                return 1;
            case 'tuesday':
                return 2;
            case 'wednesday':
                return 3;
            case 'thursday':
                return 4;
            case 'friday':
                return 5;
            case 'saturday':
                return 6;
            case 'sunday':
                return 7;
        }

        switch ($day) {
            case get_string('monday', 'local_apsolu'):
                return 1;
            case get_string('tuesday', 'local_apsolu'):
                return 2;
            case get_string('wednesday', 'local_apsolu'):
                return 3;
            case get_string('thursday', 'local_apsolu'):
                return 4;
            case get_string('friday', 'local_apsolu'):
                return 5;
            case get_string('saturday', 'local_apsolu'):
                return 6;
            case get_string('sunday', 'local_apsolu'):
                return 7;
        }

        throw new coding_exception('Invalid value (' . json_encode(['day' => $day]) . ' for ' . __METHOD__ . '.');
    }

    /**
     * Recherche et instancie un objet depuis la base de données.
     *
     * @see Se référer à la documentation de la méthode get_record() de la variable globale $DB.
     * @param array|null $conditions Critères de sélection des objets.
     * @param string     $fields     Liste des champs retournés.
     * @param int $strictness IGNORE_MISSING means compatible mode, false returned if record not found, debug message if more found;
     *                        IGNORE_MULTIPLE means return first, ignore multiple records found(not recommended);
     *                        MUST_EXIST means we will throw an exception if no record or multiple records found.
     *
     * @return course|false Un objet de type \local_apsolu\core\course ou false si l'objet n'existe pas.
     */
    public static function get_record(?array $conditions = null, string $fields = '*', int $strictness = IGNORE_MISSING) {
        global $DB;

        $classname = get_called_class();

        $data = $DB->get_record($classname::TABLENAME, $conditions, $fields, $strictness);

        if ($data === false) {
            return $data;
        }

        // Récupère les champs personnalisés de cours.
        $data->customfields = self::get_customfield_records($data->id);

        if (isset($data->customfields['type']) === false || empty($data->customfields['type']->get_value()) === true) {
            // Ignore les cours qui ne sont pas associés à un format de cours.
            if ($strictness === MUST_EXIST) {
                throw new dml_missing_record_exception('', 'SELECT * FROM ' . $classname::TABLENAME . ' WHERE ...', $params);
            }

            return false;
        }

        $record = new $classname();
        $record->set_vars($data);

        return $record;
    }

    /**
     * Recherche et instancie des objets depuis la base de données.
     *
     * @see Se référer à la documentation de la méthode get_records() de la variable globale $DB.
     * @param array|null $conditions Critères de sélection des objets.
     * @param string     $sort       Champs par lesquels s'effectue le tri.
     * @param string     $fields     Liste des champs retournés.
     * @param int        $limitfrom  Retourne les enregistrements à partir de n+$limitfrom.
     * @param int        $limitnum   Nombre total d'enregistrements retournés.
     *
     * @return array Un tableau d'objets instanciés.
     */
    public static function get_records(
        ?array $conditions = null,
        string $sort = '',
        string $fields = 'id, shortname, fullname, idnumber, category, visible',
        int $limitfrom = 0,
        int $limitnum = 0
    ): array {
        global $DB;

        $classname = __CLASS__;

        $records = [];
        foreach ($DB->get_records('course', $conditions, $sort, $fields, $limitfrom, $limitnum) as $data) {
            // Récupère les champs personnalisés de cours.
            $data->customfields = self::get_customfield_records($data->id);

            if (isset($data->customfields['type']) === false || empty($data->customfields['type']->get_value()) === true) {
                // Ignore les cours qui ne sont pas associés à un format de cours.
                continue;
            }
            $record = new $classname();
            $record->set_vars($data);
            $records[$record->id] = $record;
        }

        // Trie les cours par ordre alphabétique/logique.
        self::sort($records);

        return $records;
    }

    /**
     * Recherche et instancie des objets depuis la base de données.
     *
     * @param int $coursetypeid Identifiant d'un type de cours.
     *
     * @return array Un tableau d'objets instanciés.
     */
    public static function get_records_by_course_type(int $coursetypeid): array {
        global $DB;

        $classname = __CLASS__;
        $handler = course_handler::create();

        $records = [];

        $sql = "SELECT c.id, c.shortname, c.fullname, c.idnumber, c.category, c.visible
                  FROM {course} c
                  JOIN {customfield_data} cd ON c.id = cd.instanceid
                  JOIN {customfield_field} cf ON cf.id = cd.fieldid
                  JOIN {customfield_category} cc ON cc.id = cf.categoryid
                 WHERE cc.area = 'course'
                   AND cc.component = 'core_course'
                   AND cc.name = 'APSOLU'
                   AND cf.type = 'apsolu_course_type'
                   AND cd.intvalue = :coursetypeid
              ORDER BY c.fullname";

        foreach ($DB->get_records_sql($sql, ['coursetypeid' => $coursetypeid]) as $data) {
            // Récupère les champs personnalisés de cours.
            $data->customfields = self::get_customfield_records($data->id);

            $record = new $classname();
            $record->set_vars($data);
            $records[$record->id] = $record;
        }

        return $records;
    }

    /**
     * Recherche et instancie des objets depuis la base de données.
     *
     * @param int $userid Identifiant d'un utilisateur.
     * @param ?int $roleid Identifiant d'un rôle.
     *
     * @return array Un tableau d'objets instanciés.
     */
    public static function get_records_by_user(int $userid, ?int $roleid = null): array {
        global $DB;

        $classname = __CLASS__;
        $handler = course_handler::create();

        $records = [];

        $sql = "SELECT c.id, c.shortname, c.fullname, c.idnumber, c.category, c.visible
                  FROM {course} c
                  JOIN {enrol} e ON e.courseid = c.id
                  JOIN {context} ctx ON c.id = ctx.instanceid AND ctx.contextlevel = :courselevel
                  JOIN {role_assignments} ra ON ra.contextid = ctx.id
                  JOIN {role} r ON r.id = ra.roleid
                 WHERE e.enrol = 'select'
                   AND ra.userid = :userid";
        $params = ['courselevel' => CONTEXT_COURSE, 'userid' => $userid];

        if (empty($roleid) === false) {
            $sql .= " AND ra.roleid = :roleid";
            $params['roleid'] = $roleid;
        }

        $sql .= " ORDER BY c.fullname";
        foreach ($DB->get_records_sql($sql, $params) as $data) {
            // Récupère les champs personnalisés de cours.
            $data->customfields = self::get_customfield_records($data->id);

            $record = new $classname();
            $record->set_vars($data);
            $records[$record->id] = $record;
        }

        return $records;
    }

    /**
     * Retourne le nombre de secondes écoulées entre le début de la semaine et le début du cours.
     *
     * @throws moodle_exception Lève une exception lorsque l'heure de début du cours ou le jour de la semaine sont mal formatés.
     *
     * @return int
     */
    public function get_session_offset(): int {
        // Traite la valeur de l'heure de début de semaine.
        $timerange = json_decode($this->customfields['timerange']->get_value(), $associative = true);
        $hours = $timerange['start']['hour'];
        $minutes = $timerange['start']['minute'];

        // Contrôle la valeur de l'heure de début de semaine.
        if (
            in_array($hours, range(0, 23), $strict = true) === false ||
            in_array($minutes, range(0, 59), $strict = true) === false
        ) {
            throw new moodle_exception('Unexpected value of starttime (' . $hours . ':' . $minutes . ') for ' . __METHOD__ . '.');
        }

        // Traite la valeur du jour de la semaine.
        $numweekday = $this->customfields['weekday']->get_value();

        // Contrôle la valeur du jour de la semaine.
        if (in_array($numweekday, range(0, 6), $strict = true) === false) {
            throw new moodle_exception('Unexpected value of weekday (' . $numweekday . ') for ' . __METHOD__ . '.');
        }

        if ($numweekday === 0) {
            // Traite le cas particulier du dimanche.
            $numweekday = 7;
        }

        $offset = 0;
        $offset += (($numweekday - 1) * 24 * 60 * 60);
        $offset += ($hours * 60 * 60);
        $offset += ($minutes * 60);

        return $offset;
    }

    /**
     * Retourne les sessions du cours.
     *
     * @return array Retourne un tableau d'objets attendancesession.
     */
    public function get_sessions(): array {
        return attendancesession::get_records(['courseid' => $this->id]);
    }

    /**
     * Retourne un tableau trié par jour de la semaine et indéxé par le nom du jour en anglais.
     *
     * @return array Tableau trié et indéxé par le jour de la semaine en anglais.
     */
    public static function get_weekdays(): array {
        $weekdays = [];
        $weekdays['monday'] = get_string('monday', 'local_apsolu');
        $weekdays['tuesday'] = get_string('tuesday', 'local_apsolu');
        $weekdays['wednesday'] = get_string('wednesday', 'local_apsolu');
        $weekdays['thursday'] = get_string('thursday', 'local_apsolu');
        $weekdays['friday'] = get_string('friday', 'local_apsolu');
        $weekdays['saturday'] = get_string('saturday', 'local_apsolu');
        $weekdays['sunday'] = get_string('sunday', 'local_apsolu');

        return $weekdays;
    }

    /**
     * Retourne un tableau trié par jour de la semaine et indéxé par le nom du jour en anglais.
     *
     * @return array Tableau trié et indéxé par le jour de la semaine en anglais.
     */
    public static function get_weekdays_by_num(): array {
        $weekdays = [];
        $weekdays[] = get_string('sunday', 'local_apsolu');
        $weekdays[] = get_string('monday', 'local_apsolu');
        $weekdays[] = get_string('tuesday', 'local_apsolu');
        $weekdays[] = get_string('wednesday', 'local_apsolu');
        $weekdays[] = get_string('thursday', 'local_apsolu');
        $weekdays[] = get_string('friday', 'local_apsolu');
        $weekdays[] = get_string('saturday', 'local_apsolu');

        return $weekdays;
    }

    /**
     * Retourne la durée d'un cours en secondes à partir de son heure de début et son heure de fin.
     *
     * @param string $starttime Date de début du cours au format hh:mm.
     * @param string $endtime   Date de fin du cours au format hh:mm.
     *
     * @return int|false Durée en secondes du cours, ou false si une erreur est détectée.
     */
    public static function getDuration(string $starttime, string $endtime): int|false {
        $times = [];
        $times['starttime'] = explode(':', $starttime);
        $times['endtime'] = explode(':', $endtime);

        foreach ($times as $key => $values) {
            if (count($values) !== 2) {
                debugging(__METHOD__ . ': 2 valeurs attendues pour la variable $' . $key, $level = DEBUG_DEVELOPER);

                return false;
            }

            if (ctype_digit($values[0]) === false || ctype_digit($values[1]) === false) {
                debugging(__METHOD__ . ': 2 entiers attendus pour la variable $' . $key, $level = DEBUG_DEVELOPER);

                return false;
            }

            $times[$key] = $values[0] * 60 * 60 + $values[1] * 60;
        }

        $duration = $times['endtime'] - $times['starttime'];

        if ($duration <= 0) {
            debugging(__METHOD__ . ': valeur nulle ou négative pour la variable $duration', $level = DEBUG_DEVELOPER);

            return false;
        }

        return $duration;
    }

    /**
     * Charge un objet à partir de son identifiant.
     *
     * @param int|string $recordid Identifiant de l'objet à charger.
     * @param bool       $required Si true, lève une exception lorsque l'objet n'existe pas.
                                   Valeur par défaut: false (pas d'exception levée).
     *
     * @return void
     */
    public function load($recordid, bool $required = false) {
        global $DB;

        $strictness = IGNORE_MISSING;
        if ($required) {
            $strictness = MUST_EXIST;
        }

        $record = $DB->get_record(
            'course',
            ['id' => $recordid],
            'id, shortname, fullname, idnumber, category, visible',
            $strictness
        );

        if ($record === false) {
            return;
        }

        // Récupère les champs personnalisés de cours.
        $record->customfields = self::get_customfield_records($record->id);

        $this->set_vars($record);
    }

    /**
     * Invalide le cache du cours donné ou tous les caches.
     *
     * @param int|string|null $courseid
     *
     * @return void
     */
    public static function purge_cache(int|string|null $courseid = null): void {
        foreach (['coursecustomfields', 'courserenderer'] as $area) {
            $cache = cache::make('local_apsolu', $area);

            if ($courseid === null) {
                $cache->purge();
            } else {
                $cache->delete($courseid);
            }
        }
    }

    /**
     * Enregistre un objet en base de données.
     *
     * @throws coding_exception A coding exception is thrown when $data parameter is null.
     * @throws dml_exception A DML specific exception is thrown for any errors.
     *
     * @param object|null $data  StdClass représentant l'objet à enregistrer.
     * @param object|null $mform Mform représentant un formulaire Moodle nécessaire à la gestion d'un champ de type editor.
     *
     * @return void
     */
    public function save(?object $data = null, ?object $mform = null) {
        global $DB;

        if ($data === null) {
            throw new coding_exception('$data parameter cannot be null for ' . __METHOD__ . '.');
        }

        $this->set_vars($data);

        $this->fullname = self::get_fullname($data);
        $this->shortname = self::get_shortname($this->id, $this->fullname);

        $coursedata = $data;
        $coursedata->fullname = $this->fullname;
        $coursedata->shortname = $this->shortname;

        if (isset($data->customfield_category['categoryid']) === true) {
            $coursedata->category = $data->customfield_category['categoryid'];
        }

        if (isset($data->idnumber) === true) {
            $this->idnumber = $data->idnumber;
            $coursedata->idnumber = $this->idnumber;
        }

        // Démarre une transaction, si ce n'est pas déjà fait.
        if ($DB->is_transaction_started() === false) {
            $transaction = $DB->start_delegated_transaction();
        }

        if (empty($this->id) === true) {
            // Créé le cours.
            $newcourse = create_course($coursedata);
            $this->id = $newcourse->id;

            // Ajoute une méthode d'inscription manuelle.
            $instance = $DB->get_record('enrol', ['enrol' => 'manual', 'courseid' => $this->id]);
            if ($instance === false) {
                $plugin = enrol_get_plugin('manual');

                $fields = $plugin->get_instance_defaults();

                $instance = new stdClass();
                $instance->id = $plugin->add_instance($newcourse, $fields);
            }

            // Ajoute le bloc apsolu_course.
            $blocktype = 'apsolu_course';
            $context = context_course::instance($this->id, MUST_EXIST);

            $blockinstance = new stdClass();
            $blockinstance->blockname = $blocktype;
            $blockinstance->parentcontextid = $context->id;
            $blockinstance->showinsubcontexts = 0;
            $blockinstance->pagetypepattern = 'course-view-*';
            $blockinstance->subpagepattern = null;
            $blockinstance->defaultregion = 'side-pre'; // Dans la colonne de gauche.
            $blockinstance->defaultweight = -1; // Avant le bloc "Paramètres du cours".
            $blockinstance->configdata = '';
            $blockinstance->timecreated = time();
            $blockinstance->timemodified = time();
            $blockinstance->id = $DB->insert_record('block_instances', $blockinstance);

            // Ensure the block context is created.
            context_block::instance($blockinstance->id);

            // If the new instance was created, allow it to do additional setup.
            $block = block_instance($blocktype, $blockinstance);
            $block->instance_create();

            // Recharge les champs personnalisés.
            $this->customfields = self::get_customfield_records($this->id);

            // Génére les sessions de cours.
            $this->set_sessions();
        } else {
            $oldcourse = new course();
            $oldcourse->load($this->id, $required = true);

            update_course($coursedata);

            // Recharge les champs personnalisés.
            $this->customfields = self::get_customfield_records($this->id);

            // Vérifie que les informations liées aux sessions de cours n'ont pas été modifiées.
            $useperiod = $DB->get_record('apsolu_courses_fields', [
                'coursetypeid' => $this->customfields['type']->get('value'),
                'customfieldid' => $this->customfields['period']->get('fieldid'),
            ]);
            if ($useperiod !== false) {
                $sessionfields = ['location', 'period', 'timerange', 'weekday'];
                foreach ($sessionfields as $field) {
                    if ($oldcourse->customfields[$field]->get('value') == $this->customfields[$field]->get('value')) {
                        continue;
                    }

                    // Génère les sessions de cours.
                    $this->set_sessions();
                    break;
                }
            }

            // Réinitialise le cache à chaque mise à jour.
            self::purge_cache($this->id);
        }

        // Trie les cours de la catégorie.
        if (isset($data->customfield_category['categoryid']) === true) {
            $category = core_course_category::get((int) $data->customfield_category['categoryid']);
            if ($category->can_resort_courses()) {
                \core_course\management\helper::action_category_resort_courses($category, $sort = 'fullname');
            }
        }

        // Valide la transaction en cours.
        if (isset($transaction) === true) {
            $transaction->allow_commit();
        }
    }

    /**
     * Génère ou met à jour le carnet de notes.
     *
     * @param bool $rescalegrades Témoin indiquant si la note doit être ajustée lorsque la note maximale attendue change.
     *
     * @return void
     */
    public function set_gradebook($rescalegrades = false) {
        global $DB;

        // Récupère tous les éléments de notation prévus pour ce cours.
        $sql = "SELECT agi.*
                  FROM {apsolu_grade_items} agi
                  JOIN {enrol} e ON agi.calendarid = e.customchar1
                 WHERE e.enrol = 'select'
                   AND e.courseid = :courseid";
        $coursegradeitems = $DB->get_records_sql($sql, ['courseid' => $this->id]);

        // Récupère tous les élements de notation actuels de ce cours.
        $gradeitems = grade_item::fetch_all(['courseid' => $this->id, 'iteminfo' => gradebook::NAME]);

        if ($gradeitems === false) {
            $gradeitems = [];
        }

        foreach ($gradeitems as $item) {
            [$apsolugradeid, $itemname] = explode('-', $item->itemname, 2);

            if (isset($coursegradeitems[$apsolugradeid]) === false) {
                // Supprime un élément de notation obsolète.
                $item->delete();
                continue;
            }

            $gradeitem = $coursegradeitems[$apsolugradeid];
            unset($coursegradeitems[$apsolugradeid]);

            // Met à jour le nom de l'élément de notation.
            $item->iteminfo = 'APSOLU';
            $item->itemname = $gradeitem->id . '-' . $gradeitem->name;
            $item->set_hidden($gradeitem->publicationdate);
            $oldmax = $item->grademax;
            $item->grademax = $gradeitem->grademax;
            if ($rescalegrades === true) {
                $oldmin = 0;
                $newmin = 0;
                $newmax = $item->grademax;
                $source = gradebook::SOURCE;
                $item->rescale_grades_keep_percentage($oldmin, $oldmax, $newmin, $newmax, $source);
            }
            $item->update();
        }

        // Enregistre les nouveaux éléments dans le carnet de notes.
        $rootcategory = grade_category::fetch_course_category($this->id);

        foreach ($coursegradeitems as $item) {
            $gradeitem = new grade_item(['id' => 0, 'courseid' => $this->id]);
            $gradeitem->iteminfo = gradebook::NAME;
            $gradeitem->itemname = $item->id . '-' . $item->name;
            $gradeitem->itemtype = 'manual';
            $gradeitem->categoryid = $rootcategory->id;
            $gradeitem->hidden = $gradeitem->hidden;
            $gradeitem->grademax = $gradeitem->grademax;
            $gradeitem->id = $gradeitem->insert();
        }
    }

    /**
     * Génère les sessions du cours.
     *
     * @param bool $createpastsessions Témoin indiquant si il faut créer les sessions déjà passées.
     *
     * @return void
     */
    public function set_sessions(bool $createpastsessions = false) {
        $periodid = $this->customfields['period']->get_value();
        if (empty($periodid) === true) {
            return;
        }

        $locationid = $this->customfields['location']->get_value();
        if (empty($locationid) === true) {
            return;
        }

        // Récupère le nombre de secondes entre le début de la semaine et la date de début du cours.
        try {
            $offset = $this->get_session_offset();
        } catch (moodle_exception $exception) {
            // La valeur de l'heure ou du jour de la semaine sont incorrectes. Ce cours n'utilise probablement pas ces champs.
            return;
        }

        $sessions = [];

        // Récupère les sessions prévues pour cette période.
        $period = new period();
        $period->load($periodid);
        foreach ($period->get_sessions($offset) as $sessiontime => $session) {
            if ($session->has_started() === true && $createpastsessions === false) {
                // On retire de la sélection toutes les sessions déjà passées.
                continue;
            }

            $sessions[$sessiontime] = $session;
        }

        // Récupère les sessions actuellement définies en base de données pour ce cours.
        foreach ($this->get_sessions() as $sessionid => $session) {
            $sessiontime = $session->sessiontime;

            if (isset($sessions[$sessiontime]) === true) {
                // La session existe déjà en base de données.
                $sessions[$sessiontime] = $session;
                continue;
            }

            if ($session->has_started() === true) {
                // On conserve toutes les sessions passées.
                $sessions[$sessiontime] = $session;
                continue;
            }

            if (empty($session->manual) === false) {
                // On conserve toutes les sessions créées manuellement.
                $sessions[$sessiontime] = $session;
                continue;
            }

            // Toutes les autres sessions, on les supprime.
            $session->delete();
        }

        // On procède à l'enregistrement des nouvelles sessions.
        $count = 0;
        ksort($sessions);
        foreach ($sessions as $sessiontime => $session) {
            if (empty($session->manual) === false) {
                // On ne modifie jamais les sessions créées manuellement.
                // De plus, ces sessions ne sont pas prises en compte dans le calcul du numéro de session.
                continue;
            }

            $count++;

            if ($session->has_started() === true && $createpastsessions === false) {
                // On ne modifie jamais les sessions passées.
                continue;
            }

            $sessionid = $session->id;
            $sessionname = $session->name;

            $session->set_name($count, $this);

            if ($sessionid !== 0 && $sessionname === $session->name && $session->locationid === $locationid) {
                // La session n'est pas nouvelle, le nom et le lieu sont identiques.
                continue;
            }

            $session->courseid = $this->id;
            $session->locationid = $locationid;
            if ($sessionid === 0) {
                $session->timecreated = time();
            }
            $session->timemodified = time();
            $session->save();
        }
    }

    /**
     * Trie les cours par ordre alphabétique.
     *
     * @param array $courses
     * @param array $sortorder Ordre de tri.
     *
     * Par défaut, le tableau de cours est trié par :
     *  - nom d'activité
     *  - jour de la semaine
     *  - date de début
     *  - heure de début
     *  - lieu
     *  - niveau de pratique
     *
     * @return array
     */
    public static function sort(
        array $courses,
        array $sortorder = ['categoryname', 'daterange', 'weekday', 'timerange', 'location', 'skill']
    ): array {
        $GLOBALS['apsolu_sortorder'] = $sortorder;
        uasort($courses, function ($a, $b) {
            $fields = $GLOBALS['apsolu_sortorder'];

            foreach ($fields as $field) {
                if ($field === 'visible') {
                    // Note: on inverse les champs comparés pour avoir d'abord les cours visibles, puis les cours cachés.
                    $return = strcoll($b->$field, $a->$field);

                    if ($return !== 0) {
                        return $return;
                    }

                    continue;
                }

                // Traite le cas particulier du nom de catégorie.
                if ($field === 'categoryname') {
                    if (isset($a->customfields['category'], $b->customfields['category']) === false) {
                        continue;
                    }

                    $value1 = $a->customfields['category']->get_apsolu_category_name() ?? '';
                    $value2 = $b->customfields['category']->get_apsolu_category_name() ?? '';

                    $return = strcoll($value1, $value2);

                    if ($return !== 0) {
                        return $return;
                    }

                    continue;
                }

                if (isset($a->customfields[$field], $b->customfields[$field]) === false) {
                    continue;
                }

                // Traite les autres champs.
                if (method_exists($a->customfields[$field], 'compare_with') === true) {
                    $return = $a->customfields[$field]->compare_with($b->customfields[$field]);
                } else {
                    $value1 = $a->customfields[$field]->export_value() ?? '';
                    $value2 = $b->customfields[$field]->export_value() ?? '';

                    $return = strcoll($value1, $value2);
                }

                if ($return !== 0) {
                    return $return;
                }
            }

            return 0;
        });

        unset($GLOBALS['apsolu_sortorder']);

        return $courses;
    }

    /**
     * Change la visibilité du cours.
     *
     * La valeur de retour 1 indique que le cours est visible à la fin de l'exécution de la fonction.
     * La valeur de retour 0 indique que le cours est masqué.
     *
     * @param int|string $courseid Identifiant du cours.
     *
     * @return int Retourne un entier représentant la visibilité du cours
     */
    public static function toggle_visibility($courseid) {
        $course = new \core_course_list_element(get_course($courseid));

        if (empty($course->visible) === true) {
            \core_course\management\helper::action_course_show($course);
            return 1;
        }

        \core_course\management\helper::action_course_hide($course);
        return 0;
    }
}
