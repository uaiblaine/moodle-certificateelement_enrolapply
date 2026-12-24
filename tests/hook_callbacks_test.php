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

namespace certificateelement_enrolapply;

use certificateelement_enrolapply\local\snapshot;
use certificateelement_enrolapply\tests\application_fixture;
use enrol_apply\customfield\application_handler;
use enrol_apply\local\submission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use tool_certificate\local\variables;

/**
 * Tests of the `{{enrolapply:<short name>}}` certificate variables.
 *
 * @package    certificateelement_enrolapply
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(hook_callbacks::class)]
#[CoversClass(snapshot::class)]
final class hook_callbacks_test extends \advanced_testcase {
    use application_fixture;

    /** @var int The course applied for. */
    private int $courseid;

    /** @var \stdClass The applicant. */
    private \stdClass $user;

    /** @var int The course's enrol_apply method. */
    private int $enrolid;

    /** @var int The "unit" question of the method. */
    private int $unit;

    /**
     * A course whose method asks two questions, and a user.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->courseid = (int) $this->getDataGenerator()->create_course()->id;
        $this->user = $this->getDataGenerator()->create_user();
        $this->enrolid = $this->add_method($this->courseid);
        $this->unit = (int) $this->add_method_question($this->enrolid, 'unit')->get('id');
        $this->add_method_question($this->enrolid, 'rank');
    }

    /**
     * The certificate tool's generator.
     *
     * @return \tool_certificate_generator
     */
    private function generator(): \tool_certificate_generator {
        return $this->getDataGenerator()->get_plugin_generator('tool_certificate');
    }

    /**
     * A certificate issued for the course, of a new template holding one paragraph element.
     *
     * @param string $text The paragraph's text.
     * @return array The paragraph element, then the row of tool_certificate_issues.
     */
    private function paragraph_issue(string $text): array {
        static $count = 0;
        $template = $this->generator()->create_template((object) ['name' => 'Paragraph ' . ++$count]);
        $pageid = $this->generator()->create_page($template)->get_id();
        $element = $this->generator()->create_element($pageid, 'paragraph', ['text' => $text]);
        $this->redirectMessages();
        $issue = $this->generator()->issue($template, $this->user, null, [], 'mod_coursecertificate', $this->courseid);
        return [$element, $issue];
    }

    /**
     * An answer a paragraph writes is frozen with the issue, and no other answer of the application.
     *
     * An administrator generating the certificate later reads the frozen one, escaped once.
     */
    public function test_a_paragraph_prints_the_answer_frozen_for_it(): void {
        $recordid = $this->add_application($this->courseid, (int) $this->user->id, $this->enrolid, [$this->unit => 'R&D < Team']);
        [$element, $issue] = $this->paragraph_issue('Unit: {{ enrolapply:unit }}.');

        $this->assertSame(['unit' => 'R&D < Team'], json_decode($issue->data, true)[snapshot::KEY]);

        submission::delete($recordid);
        $this->setAdminUser();

        $this->assertSame('R&D < Team', variables::get_all()['enrolapply:unit']->resolve($this->user, $issue, false));
        $this->assertStringContainsString('Unit: R&amp;D &lt; Team.', $element->get_html($this->user, $issue, false));
    }

    /**
     * A paragraph freezes only what it writes as a variable of this plugin.
     */
    public function test_a_paragraph_freezes_only_its_own_variables(): void {
        $grade = (int) $this->add_method_question($this->enrolid, 'grade')->get('id');
        $this->add_application($this->courseid, (int) $this->user->id, $this->enrolid, [$this->unit => 'North', $grade => 'A']);

        [, $issue] = $this->paragraph_issue('grade and {{user:fullname}}, {{enrolapply:unit}}, enrolapply:grade');

        $this->assertSame(['unit' => 'North'], json_decode($issue->data, true)[snapshot::KEY]);
    }

    /**
     * Texts whose stored spelling is not the one the paragraph prints, and whether the answer prints.
     *
     * @return array
     */
    public static function printed_text_provider(): array {
        return [
            'braces written as character references' => ['&#123;&#123;enrolapply:unit}}', true],
            'braces split by a comment' => ['{<!---->{enrolapply:unit}}', true],
            'braces split by an unknown tag' => ['{<x>{</x>enrolapply:unit}}', true],
            'variable inside a comment' => ['Unit <!-- {{enrolapply:unit}} -->', false],
            'variable inside an attribute' => ['<span title="{{enrolapply:unit}}">Unit</span>', false],
        ];
    }

    /**
     * The answers frozen are those of the variables the paragraph prints, read as it prints them.
     *
     * @param string $text The paragraph's text.
     * @param bool $printed Whether the paragraph prints the answer.
     */
    #[DataProvider('printed_text_provider')]
    public function test_the_frozen_answers_are_those_the_paragraph_prints(string $text, bool $printed): void {
        $this->add_application($this->courseid, (int) $this->user->id, $this->enrolid, [$this->unit => 'North']);
        [$element, $issue] = $this->paragraph_issue($text);
        $this->setAdminUser();

        $this->assertSame($printed, str_contains($element->get_html($this->user, $issue, false), 'North'));
        $frozen = json_decode($issue->data, true)[snapshot::KEY] ?? [];
        $this->assertSame($printed ? ['unit' => 'North'] : [], $frozen);
    }

    /**
     * The template preview shows the short name between brackets, as the element's preview does.
     */
    public function test_the_preview_shows_the_short_name(): void {
        $this->setAdminUser();
        $variable = variables::get_all()['enrolapply:unit'];

        $this->assertSame('[unit]', $variable->resolve($this->user, null, true));
    }

    /**
     * A manager of one category's templates is offered the shared questions and those of the methods of its courses,
     * subcategories included; a site manager every one.
     *
     * The variable of a question they are not offered is still declared, so a saved text prints it.
     */
    public function test_the_offered_variables_follow_the_author(): void {
        $badge = $this->add_question('badge', 'core_customfield', 'shared', 0);
        (new \core_customfield\shared(0, (object) [
            'categoryid' => $badge->get('categoryid'),
            'component' => 'enrol_apply',
            'area' => application_handler::AREA,
            'itemid' => $this->enrolid,
        ]))->create();
        global $DB;
        $category = (int) $DB->get_field('course', 'category', ['id' => $this->courseid], MUST_EXIST);
        $below = $this->getDataGenerator()->create_category(['parent' => $category]);
        $deep = $this->getDataGenerator()->create_course(['category' => $below->id]);
        $this->add_method_question($this->add_method((int) $deep->id), 'deep');
        $elsewhere = $this->getDataGenerator()->create_category();
        $other = $this->getDataGenerator()->create_course(['category' => $elsewhere->id]);
        $this->add_method_question($this->add_method((int) $other->id), 'other');
        $text = '{{enrolapply:badge}} {{enrolapply:unit}} {{enrolapply:deep}} {{enrolapply:other}}';

        $this->setAdminUser();
        $this->assertSame([], variables::find_invalid($text, variables::get_all()));

        $context = \context_coursecat::instance($category);
        $manager = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/certificate:manage', CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $manager->id, $context->id);
        $this->setUser($manager);
        $this->assertTrue(has_capability('tool/certificate:manage', $context));

        $all = variables::get_all();
        $this->assertSame(['{{enrolapply:other}}'], variables::find_invalid($text, $all));
        $this->assertFalse($all['enrolapply:other']->is_listed());

        $this->setUser($this->user);
        $this->assertSame(
            ['{{enrolapply:unit}}', '{{enrolapply:deep}}', '{{enrolapply:other}}'],
            variables::find_invalid($text, variables::get_all())
        );
    }

    /**
     * A saved paragraph keeps printing the frozen answer after its question is deleted.
     */
    public function test_a_saved_text_outlives_its_question(): void {
        $this->add_application($this->courseid, (int) $this->user->id, $this->enrolid, [$this->unit => 'North']);
        [$element, $issue] = $this->paragraph_issue('Unit: {{enrolapply:unit}}.');

        \core_customfield\field_controller::create($this->unit)->delete();
        $this->setAdminUser();

        $this->assertStringContainsString('Unit: North.', $element->get_html($this->user, $issue, false));
        $all = variables::get_all();
        $this->assertFalse($all['enrolapply:unit']->is_listed());
        // The control: a short name no question has and no text writes is not declared.
        $this->assertArrayNotHasKey('enrolapply:nobody', $all);
    }

    /**
     * Texts that print the variable without its group's name standing in the stored text.
     *
     * @return array
     */
    public static function disguised_name_provider(): array {
        return [
            'split by a comment' => ['{{enrol<!---->apply:unit}}'],
            'split by an unknown tag' => ['{{enrol<x></x>apply:unit}}'],
            'a letter as a character reference' => ['{{&#101;nrolapply:unit}}'],
            'the colon as a character reference' => ['{{enrolapply&#58;unit}}'],
        ];
    }

    /**
     * The variable outlives its question however the saved text spells it.
     *
     * @param string $text The paragraph's text.
     */
    #[DataProvider('disguised_name_provider')]
    public function test_a_disguised_name_outlives_its_question(string $text): void {
        $this->add_application($this->courseid, (int) $this->user->id, $this->enrolid, [$this->unit => 'North']);
        [$element, $issue] = $this->paragraph_issue($text);

        \core_customfield\field_controller::create($this->unit)->delete();
        $this->setAdminUser();

        $this->assertStringContainsString('North', $element->get_html($this->user, $issue, false));
    }

    /**
     * Whether a short name no question has is declared, so read from the paragraphs.
     *
     * @param string $shortname The short name.
     * @return bool
     */
    private function is_declared(string $shortname): bool {
        return isset(variables::get_all()['enrolapply:' . $shortname]);
    }

    /**
     * The site's paragraphs are read once for everybody, and again as soon as one is saved, added or was just saved.
     */
    public function test_the_paragraphs_are_read_again_only_when_one_changed(): void {
        global $DB;
        $this->setAdminUser();
        [$element] = $this->paragraph_issue('{{enrolapply:one}}');
        $table = 'tool_certificate_elements';
        $data = fn(string $shortname): string => json_encode(['text' => '{{enrolapply:' . $shortname . '}}']);
        $write = fn(string $shortname) => $DB->set_field($table, 'data', $data($shortname), ['id' => $element->get_id()]);

        // Saved a moment ago: a second save in the same second would carry the same time, so nothing is kept yet.
        $this->assertTrue($this->is_declared('one'));
        $write('two');
        $this->assertTrue($this->is_declared('two'));

        // Settled: a write that leaves no trace in the row's time shows that the texts are not read again.
        $DB->set_field($table, 'timemodified', time() - HOURSECS, []);
        $this->assertTrue($this->is_declared('two'));
        $write('three');
        $this->assertTrue($this->is_declared('two'));
        $this->assertFalse($this->is_declared('three'));

        // A save through the certificate tool is seen at once.
        $persistent = new \tool_certificate\persistent\element($element->get_id());
        $persistent->set('data', $data('four'));
        $persistent->save();
        $this->assertTrue($this->is_declared('four'));

        // So is one that is not the newest: an older row's time moved, and the newest stayed.
        [$newer] = $this->paragraph_issue('{{enrolapply:newer}}');
        $DB->set_field($table, 'timemodified', time() - HOURSECS, []);
        $DB->set_field($table, 'timemodified', time() - 2 * HOURSECS, ['id' => $element->get_id()]);
        $this->assertTrue($this->is_declared('newer'));
        $write('five');
        $DB->set_field($table, 'timemodified', time() - HOURSECS - MINSECS, ['id' => $element->get_id()]);
        $this->assertTrue($this->is_declared('five'));

        // And a paragraph copied with its old times.
        $copy = $DB->get_record($table, ['id' => $newer->get_id()], '*', MUST_EXIST);
        unset($copy->id);
        $copy->data = $data('copied');
        $copy->timemodified = 0;
        $DB->insert_record($table, $copy);
        $this->assertTrue($this->is_declared('copied'));
    }

    /**
     * A question whose short name no variable key can hold is left out, and breaks no text.
     */
    public function test_a_short_name_that_is_not_one_declares_nothing(): void {
        global $DB;

        $DB->set_field('customfield_field', 'shortname', 'Bad name', ['id' => $this->unit]);

        $all = variables::get_all();

        $this->assertArrayNotHasKey('enrolapply:Bad name', $all);
        $this->assertArrayHasKey('enrolapply:rank', $all);
    }
}
