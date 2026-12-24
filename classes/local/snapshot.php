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

namespace certificateelement_enrolapply\local;

use certificateelement_paragraph\local\html_sanitiser;
use stdClass;
use tool_certificate\local\variables;

/**
 * The application answers frozen into a certificate issue.
 *
 * A certificate template knows no course; the issue does. tool_certificate keeps what an issue
 * was made from as JSON in tool_certificate_issues.data, and every later rendering of the PDF
 * reads it, so the answers a template prints are written there once, when the certificate is
 * issued. They then outlive the application record, which enrol_apply's retention sweep deletes.
 *
 * @package    certificateelement_enrolapply
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot {
    /** @var string Key of the frozen answers in the issue's data; the plugin's name, so no issuer's own key collides. */
    public const KEY = 'certificateelement_enrolapply';

    /**
     * @var string Key that says the copy was removed on a privacy request: the issue then prints no answer, and never
     *     reads the applications again ({@see self::read()}). It is not {@see self::KEY} followed by a quote, so the
     *     provider's finder does not find it.
     */
    public const ERASED_KEY = self::KEY . '_erased';

    /** @var string The group of this plugin's certificate variables: `{{enrolapply:<short name>}}`. */
    public const VARIABLE_GROUP = 'enrolapply';

    /** @var string The name tool_certificate stores this element type under. */
    private const ELEMENT = 'enrolapply';

    /** @var string The name tool_certificate stores its paragraph element under, whose text prints variables. */
    private const PARAGRAPH = 'paragraph';

    /**
     * @var int Seconds since the last save of a paragraph before what the paragraphs name is kept: a second save in
     *     the same second leaves the same time, and the web nodes' clocks differ.
     */
    private const SETTLED_AFTER = MINSECS;

    /**
     * Freeze the answers the issue's template prints.
     *
     * Only the short names the template prints are copied, those its elements of this plugin name
     * and those its paragraphs write as variables: an answer can be free text, and nothing the
     * certificate does not print is duplicated here. Each of them is
     * written even when there is no answer, as an empty string: the key then says "looked, found
     * none", and {@see self::answer_of()} does not look again.
     *
     * @param int $issueid Row id in tool_certificate_issues.
     * @return void
     */
    public static function capture(int $issueid): void {
        global $DB;

        $issue = $DB->get_record('tool_certificate_issues', ['id' => $issueid], 'id, userid, courseid, templateid, data');
        if (!$issue || empty($issue->courseid)) {
            return;
        }
        $wanted = self::template_shortnames((int) $issue->templateid);
        if (!$wanted) {
            return;
        }

        $answers = answers::for_learner((int) $issue->courseid, (int) $issue->userid);
        $frozen = [];
        foreach ($wanted as $shortname) {
            $frozen[$shortname] = (string) ($answers[$shortname] ?? '');
        }

        $data = json_decode((string) $issue->data, true);
        if (!is_array($data)) {
            $data = [];
        }
        $data[self::KEY] = $frozen;
        $json = self::encode($data);
        if ($json !== null) {
            $DB->set_field('tool_certificate_issues', 'data', $json, ['id' => $issue->id]);
        }
    }

    /**
     * The data column of an issue as JSON, or null when it cannot be written.
     *
     * The column holds every issuer's keys, so a value json_encode() refuses must not turn the whole column into an
     * empty string: a byte that is not UTF-8 is written as U+FFFD, and anything else unencodable leaves the row as it is.
     *
     * @param array $data The decoded data column.
     * @return string|null
     */
    public static function encode(array $data): ?string {
        $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? null : $json;
    }

    /**
     * The question short names a template prints.
     *
     * @param int $templateid Row id in tool_certificate_templates.
     * @return array List of short names, each once.
     */
    private static function template_shortnames(int $templateid): array {
        global $DB;

        $sql = "SELECT e.id, e.element, e.data
                  FROM {tool_certificate_elements} e
                  JOIN {tool_certificate_pages} p ON p.id = e.pageid
                 WHERE p.templateid = :templateid AND (e.element = :element OR e.element = :paragraph)";
        $params = ['templateid' => $templateid, 'element' => self::ELEMENT, 'paragraph' => self::PARAGRAPH];

        $shortnames = [];
        foreach ($DB->get_records_sql($sql, $params) as $element) {
            $named = $element->element === self::PARAGRAPH
                ? self::shortnames_in_paragraph($element->data)
                : [self::shortname_in($element->data)];
            foreach ($named as $shortname) {
                if ($shortname !== '') {
                    $shortnames[$shortname] = $shortname;
                }
            }
        }
        return array_values($shortnames);
    }

    /**
     * The question short names that some paragraph element, of any template, writes as variables.
     *
     * A saved text keeps printing a short name that no question answers to any more (the question
     * or its method was deleted), so its variable has to stay declared.
     *
     * Every printed paragraph asks for them, and they are the same for everybody, so the site's texts are read
     * once and kept in a shared cache until a paragraph changes ({@see self::paragraphs_stamp()}).
     *
     * @return array List of short names, each once.
     */
    public static function named_in_paragraphs(): array {
        $cache = \cache::make('certificateelement_enrolapply', 'paragraphnames');
        $stamp = self::paragraphs_stamp();
        $kept = $stamp === null ? false : $cache->get('site');
        if (is_array($kept) && $kept['stamp'] === $stamp) {
            return $kept['names'];
        }
        // The stamp was read before the texts: a paragraph saved in between is kept under the older one, and read again.
        $names = self::read_paragraphs();
        if ($stamp !== null) {
            $cache->set('site', ['stamp' => $stamp, 'names' => $names]);
        }
        return $names;
    }

    /**
     * What changes whenever a paragraph element is saved, added or deleted, null while a save is too recent to tell.
     *
     * The sum covers a save that is not the newest one: two transactions can commit out of order. It is compared
     * with the rows on every read, so the cache needs no invalidation by whoever writes them.
     *
     * @return string|null
     */
    private static function paragraphs_stamp(): ?string {
        global $DB;

        $sql = "SELECT COUNT(e.id) AS elements, MAX(e.id) AS lastid, MAX(e.timemodified) AS lasttime, SUM(e.timemodified) AS times
                  FROM {tool_certificate_elements} e
                 WHERE e.element = :paragraph";
        $state = $DB->get_record_sql($sql, ['paragraph' => self::PARAGRAPH], MUST_EXIST);
        if ((int) $state->lasttime > time() - self::SETTLED_AFTER) {
            return null;
        }
        return implode('-', [(int) $state->elements, (int) $state->lastid, (int) $state->lasttime, (int) $state->times]);
    }

    /**
     * Reads {@see self::named_in_paragraphs()} from every paragraph element of the site.
     *
     * @return array List of short names, each once.
     */
    private static function read_paragraphs(): array {
        global $DB;

        // Every paragraph is read: a search of the stored text misses a name that only the printed text spells.
        $elements = $DB->get_records('tool_certificate_elements', ['element' => self::PARAGRAPH], '', 'id, data');

        $shortnames = [];
        foreach ($elements as $element) {
            array_push($shortnames, ...self::shortnames_in_paragraph($element->data));
        }
        return array_values(array_unique($shortnames));
    }

    /**
     * The question short names a paragraph element prints as variables of this plugin.
     *
     * Read from the text as the paragraph cleans it before it puts the values in, never as it is
     * stored: a variable written with character references or split by a comment does print, and one
     * inside a comment or an attribute does not. No filter runs here, so every language of a
     * multilingual text is read.
     *
     * @param string|null $elementdata The data column of tool_certificate_elements.
     * @return array List of short names, each once.
     */
    private static function shortnames_in_paragraph(?string $elementdata): array {
        static $read = [];

        // The result depends on the data alone, and every printed paragraph asks for all of them.
        return $read[sha1((string) $elementdata)] ??= self::read_shortnames((string) $elementdata);
    }

    /**
     * Reads {@see self::shortnames_in_paragraph()} from a paragraph element's data.
     *
     * @param string $elementdata The data column of tool_certificate_elements.
     * @return array List of short names, each once.
     */
    private static function read_shortnames(string $elementdata): array {
        // Paragraph rows outlive the paragraph element when it is uninstalled; an element nothing renders prints no
        // answer.
        if (!class_exists(html_sanitiser::class)) {
            return [];
        }
        $stored = json_decode($elementdata, true);
        $text = is_array($stored) ? ($stored['text'] ?? '') : '';
        // A printed brace is written as itself or as a character reference.
        if (!is_string($text) || (!str_contains($text, '{') && !str_contains($text, '&'))) {
            return [];
        }
        $options = ['context' => \context_system::instance(), 'filter' => false];
        $printed = html_sanitiser::clean(format_text($text, FORMAT_HTML, $options));
        if (!preg_match_all(variables::TOKEN_PATTERN, $printed, $matches)) {
            return [];
        }

        $prefix = self::VARIABLE_GROUP . ':';
        $shortnames = [];
        foreach ($matches[1] as $key) {
            $shortname = str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : '';
            if (preg_match(answers::SHORTNAME_PATTERN, $shortname)) {
                $shortnames[$shortname] = $shortname;
            }
        }
        return array_values($shortnames);
    }

    /**
     * The question short name stored in an element's data.
     *
     * @param string|null $elementdata The data column of tool_certificate_elements.
     * @return string The short name, empty when there is none or it is not one.
     */
    public static function shortname_in(?string $elementdata): string {
        $stored = json_decode((string) $elementdata, true);
        $shortname = is_array($stored) ? ($stored['shortname'] ?? '') : '';
        return is_string($shortname) && preg_match(answers::SHORTNAME_PATTERN, $shortname) ? $shortname : '';
    }

    /**
     * The answer frozen in an issue for one question.
     *
     * @param stdClass|null $issue Row of tool_certificate_issues.
     * @param string $shortname The question's short name.
     * @return string|null The answer, empty for "no answer when it was issued", null when the issue froze none for it.
     */
    public static function read(?stdClass $issue, string $shortname): ?string {
        if (!$issue || empty($issue->data)) {
            return null;
        }
        $data = json_decode((string) $issue->data, true);
        if (is_array($data) && !empty($data[self::ERASED_KEY])) {
            // The answers were removed on a privacy request: nothing is printed, nor read from the applications again.
            return '';
        }
        $frozen = is_array($data) ? ($data[self::KEY] ?? null) : null;
        if (!is_array($frozen) || !array_key_exists($shortname, $frozen) || !is_scalar($frozen[$shortname])) {
            return null;
        }
        return (string) $frozen[$shortname];
    }

    /**
     * The answer an issue prints for one question.
     *
     * The frozen answer when the issue has one for that short name. An issue older than the
     * plugin, or than the element on its template, has none: the applications are then read as
     * they stand now, which is the best answer left and can change until the certificate is issued
     * again.
     *
     * @param stdClass|null $issue Row of tool_certificate_issues.
     * @param string $shortname The question's short name.
     * @return string The answer in its plain spelling, empty when there is nothing to print.
     */
    public static function answer_of(?stdClass $issue, string $shortname): string {
        if ($shortname === '') {
            return '';
        }
        $frozen = self::read($issue, $shortname);
        if ($frozen !== null) {
            return $frozen;
        }
        if (!$issue || empty($issue->courseid) || empty($issue->userid)) {
            return '';
        }
        return (string) (answers::for_learner((int) $issue->courseid, (int) $issue->userid)[$shortname] ?? '');
    }
}
