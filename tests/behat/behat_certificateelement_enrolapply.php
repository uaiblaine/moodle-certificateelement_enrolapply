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
 * Behat steps of the enrolment application answer element.
 *
 * @package    certificateelement_enrolapply
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../../../lib/behat/behat_base.php');

/**
 * Behat steps of the enrolment application answer element.
 *
 * @package    certificateelement_enrolapply
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_certificateelement_enrolapply extends behat_base {
    /**
     * Give a course an enrolment application method that asks a question.
     *
     * The element's field accepts only the short names of questions the author is offered, so a scenario needs one.
     *
     * @Given /^the course "(?P<shortname_string>(?:[^"]|\\")*)" asks the application question "(?P<question_string>[a-z0-9_]+)"$/
     * @param string $shortname The course's short name.
     * @param string $question The question's short name.
     * @return void
     */
    public function the_course_asks_the_application_question(string $shortname, string $question): void {
        global $DB;

        $course = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $enabled = enrol_get_plugins(true);
        $enabled['apply'] = true;
        set_config('enrol_plugins_enabled', implode(',', array_keys($enabled)));
        $plugin = enrol_get_plugin('apply');
        $enrolid = (int) $plugin->add_instance($course, $plugin->get_instance_defaults());

        /** @var \core_customfield_generator $generator */
        $generator = testing_util::get_data_generator()->get_plugin_generator('core_customfield');
        $category = $generator->create_category([
            'component' => 'enrol_apply',
            'area' => \enrol_apply\customfield\application_handler::AREA,
            'itemid' => $enrolid,
        ]);
        $generator->create_field([
            'categoryid' => $category->get('id'),
            'type' => 'text',
            'shortname' => $question,
            'name' => ucfirst($question),
        ]);
    }
}
