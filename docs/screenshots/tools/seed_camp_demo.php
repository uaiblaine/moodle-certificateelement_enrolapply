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
 * Seed the demo data behind the CAMP screenshots (development sites only, CLI).
 *
 * Builds one course ("Public service induction", shortname and idnumber CEADEMO-INDUCT) with an
 * enrol_apply method that asks one question, "Unit of service" (short name serviceunit), three
 * learners (usernames ceademo.s01 to ceademo.s03) with an approved application each and the answer
 * they gave, a site-wide certificate template "Induction course certificate" carrying a title,
 * the learner's name, the enrolment application answer element, an issue date and the code, and
 * one issued certificate per learner (issuing freezes the answer into the issue).
 *
 * Idempotent and additive: the course and users are found again by the prefix CEADEMO (course
 * idnumber, username), the question by its short name within the course's method, the template by
 * its exact name, an issue by learner, template and course. A second run creates nothing and
 * changes nothing it did not create.
 *
 * Usage, piped into the stack's webserver container:
 *   docker exec -i -u www-data m503-webserver-1 php < docs/screenshots/tools/seed_camp_demo.php
 *
 * @package    certificateelement_enrolapply
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require('/var/www/html/config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/course/lib.php');

use enrol_apply\customfield\application_handler;
use enrol_apply\local\answers as application_answers;
use enrol_apply\local\submission;

\core\session\manager::set_user(get_admin());
$gen = new testing_data_generator();

/**
 * Print one line about a record the seeder created or found.
 *
 * @param string $what Created or found.
 * @param string $text What it is.
 */
function ceademo_say(string $what, string $text): void {
    echo str_pad($what, 8) . $text . "\n";
}

// Course.
$course = $DB->get_record('course', ['idnumber' => 'CEADEMO-INDUCT']);
if ($course) {
    ceademo_say('found', "course {$course->shortname} (id {$course->id})");
} else {
    $course = $gen->create_course([
        'fullname' => 'Public service induction',
        'shortname' => 'CEADEMO-INDUCT',
        'idnumber' => 'CEADEMO-INDUCT',
        'summary' => 'A short induction for staff joining a public service unit.',
    ]);
    ceademo_say('created', "course {$course->shortname} (id {$course->id})");
}

// The enrol_apply method and its question.
$enabled = enrol_get_plugins(true);
if (!isset($enabled['apply'])) {
    cli_error('enrol_apply is not enabled on this site; the seeder does not change site settings.');
}
$plugin = enrol_get_plugin('apply');
$instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'apply'], '*', IGNORE_MULTIPLE);
if ($instance) {
    ceademo_say('found', "enrol_apply method (id {$instance->id})");
} else {
    $instanceid = $plugin->add_instance($course, $plugin->get_instance_defaults());
    $instance = $DB->get_record('enrol', ['id' => $instanceid], '*', MUST_EXIST);
    ceademo_say('created', "enrol_apply method (id {$instance->id})");
}

$field = $DB->get_record_sql(
    "SELECT f.id
       FROM {customfield_field} f
       JOIN {customfield_category} c ON c.id = f.categoryid
      WHERE f.shortname = :shortname AND c.component = :component AND c.area = :area AND c.itemid = :itemid",
    ['shortname' => 'serviceunit', 'component' => 'enrol_apply', 'area' => application_handler::AREA, 'itemid' => $instance->id]
);
if ($field) {
    ceademo_say('found', "question serviceunit (field {$field->id})");
    $fieldid = (int) $field->id;
} else {
    /** @var core_customfield_generator $cfgen */
    $cfgen = $gen->get_plugin_generator('core_customfield');
    $category = $cfgen->create_category([
        'name' => 'Application questions',
        'component' => 'enrol_apply',
        'area' => application_handler::AREA,
        'itemid' => $instance->id,
    ]);
    $created = $cfgen->create_field([
        'categoryid' => $category->get('id'),
        'type' => 'text',
        'shortname' => 'serviceunit',
        'name' => 'Unit of service',
        'description' => '',
    ]);
    $fieldid = (int) $created->get('id');
    ceademo_say('created', "question serviceunit (field {$fieldid})");
}

// Learners with an approved application each.
$people = [
    ['ceademo.s01', 'Maya', 'Chen', 'Riverside Public Library'],
    ['ceademo.s02', 'Daniel', 'Okafor', 'Northgate Community Health Centre'],
    ['ceademo.s03', 'Priya', 'Raman', 'Harbourview Municipal Archive'],
];
$users = [];
foreach ($people as [$username, $firstname, $lastname, $unit]) {
    $user = $DB->get_record('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id]);
    if ($user) {
        ceademo_say('found', "user {$username}");
    } else {
        $user = $gen->create_user([
            'username' => $username,
            'firstname' => $firstname,
            'lastname' => $lastname,
            'email' => strtolower("{$firstname}.{$lastname}@example.com"),
        ]);
        ceademo_say('created', "user {$username}");
    }
    $users[$username] = $user;

    if (!$DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id])) {
        $plugin->enrol_user($instance, $user->id, $instance->roleid ?: null, 0, 0, ENROL_USER_ACTIVE);
        ceademo_say('created', "enrolment of {$username}");
    }
    if (!$DB->record_exists('enrol_apply_submission', ['courseid' => $course->id, 'userid' => $user->id])) {
        $time = time() - 14 * DAYSECS;
        $id = (int) $DB->insert_record('enrol_apply_submission', (object) [
            'courseid' => $course->id,
            'userid' => $user->id,
            'enrolid' => $instance->id,
            'userenrolmentid' => (int) $DB->get_field(
                'user_enrolments',
                'id',
                ['enrolid' => $instance->id, 'userid' => $user->id]
            ),
            'comment' => '',
            'status' => submission::STATUS_APPROVED,
            'outcomemessage' => '',
            'timecreated' => $time,
            'timedecided' => $time + 3600,
            'decidedby' => get_admin()->id,
        ]);
        submission::write_answers($id, [[
            'key' => application_answers::key($fieldid),
            'label' => 'Unit of service',
            'value' => $unit,
        ]]);
        ceademo_say('created', "approved application of {$username}: {$unit}");
    }
}

// The certificate template.
/** @var tool_certificate_generator $certgen */
$certgen = $gen->get_plugin_generator('tool_certificate');
$template = \tool_certificate\template::find_by_name('Induction course certificate');
if ($template) {
    ceademo_say('found', "certificate template (id {$template->get_id()})");
} else {
    $template = $certgen->create_template((object) ['name' => 'Induction course certificate']);
    $page = $certgen->create_page($template, (object) ['width' => 297, 'height' => 210]);
    $centre = ['refpoint' => 1, 'posx' => 148, 'width' => 220, 'colour' => '#1a3d5c'];
    $elements = [
        ['text', ['name' => 'Title', 'text' => 'Certificate of completion', 'posy' => 40, 'fontsize' => 30] + $centre],
        ['text', ['name' => 'Introduction', 'text' => 'This certifies that', 'posy' => 66, 'fontsize' => 14] + $centre],
        ['userfield', ['name' => 'Learner', 'userfield' => 'fullname', 'posy' => 80, 'fontsize' => 26] + $centre],
        ['text', [
            'name' => 'Course',
            'text' => 'has completed Public service induction while serving at',
            'posy' => 100,
            'fontsize' => 14,
        ] + $centre],
        ['enrolapply', ['name' => 'Unit of service', 'shortname' => 'serviceunit', 'posy' => 114, 'fontsize' => 20] + $centre],
        ['date', [
            'name' => 'Issue date',
            'dateitem' => -1,
            'dateformat' => 'strftimedate',
            'posy' => 150,
            'fontsize' => 12,
        ] + $centre],
        ['code', ['name' => 'Code', 'display' => 1, 'posy' => 165, 'fontsize' => 10] + $centre],
    ];
    foreach ($elements as [$type, $data]) {
        $certgen->create_element($page->get_id(), $type, $data);
    }
    ceademo_say('created', "certificate template and " . count($elements) . " elements (id {$template->get_id()})");
}

// One issued certificate per learner.
foreach ($users as $username => $user) {
    $exists = $DB->record_exists('tool_certificate_issues', [
        'userid' => $user->id,
        'templateid' => $template->get_id(),
        'courseid' => $course->id,
    ]);
    if ($exists) {
        ceademo_say('found', "issued certificate of {$username}");
        continue;
    }
    $issueid = $template->issue_certificate($user->id, null, [], 'tool_certificate', $course->id);
    ceademo_say('created', "issued certificate of {$username} (issue {$issueid})");
}
echo "course id {$course->id}, template id {$template->get_id()}\n";
