<?php
declare(strict_types=1);

namespace Reports\Test\TestCase\Services;

use Cake\TestSuite\TestCase;
use Reports\Services\AnswerValidator;

/**
 * Server-side answer checks, which mirror the show rules in `assets/js/form-logic.js`.
 */
class AnswerValidatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return ['sections' => [
            [
                'key' => 'activity',
                'title' => 'Activity',
                'fields' => [
                    ['key' => 'details', 'type' => 'data_block', 'source' => 'core.report_context'],
                    ['key' => 'intro', 'type' => 'heading', 'text' => 'This month'],
                    ['key' => 'held_demo', 'type' => 'yes_no', 'label' => 'Held a demo?', 'required' => true],
                    [
                        'key' => 'demo_date',
                        'type' => 'date',
                        'label' => 'Demo date',
                        'required' => true,
                        'show_if' => ['field' => 'held_demo', 'equals' => true],
                    ],
                    ['key' => 'newcomers', 'type' => 'number', 'label' => 'Newcomers', 'integer' => true, 'min' => 0],
                    ['key' => 'channel', 'type' => 'select', 'label' => 'Channel', 'options' => ['Market', 'Online']],
                    ['key' => 'topics', 'type' => 'checklist', 'label' => 'Topics', 'options' => ['Garb', 'Food', 'Fighting']],
                    ['key' => 'contact', 'type' => 'member', 'label' => 'Contact'],
                    [
                        'key' => 'helpers',
                        'type' => 'table',
                        'label' => 'Helpers',
                        'columns' => [
                            ['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true],
                            ['key' => 'hours', 'type' => 'number', 'label' => 'Hours'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'demo',
                'title' => 'Demo details',
                'show_if' => ['field' => 'held_demo', 'equals' => true],
                'fields' => [
                    ['key' => 'demo_notes', 'type' => 'textarea', 'label' => 'Notes', 'required' => true],
                ],
            ],
            [
                'key' => 'sign',
                'title' => 'Sign off',
                'fields' => [
                    ['key' => 'true_report', 'type' => 'attestation', 'statement' => 'This report is accurate.'],
                ],
            ],
        ]];
    }

    public function testValuesAreNormalized(): void
    {
        $result = (new AnswerValidator())->check($this->schema(), [
            'held_demo' => '1',
            'demo_date' => '2026-11-20',
            'newcomers' => '4',
            'channel' => 'Market',
            'topics' => ['Fighting', 'Garb', 'Garb'],
            'contact' => '2872',
            'helpers' => [['name' => ' Ana ', 'hours' => '2.5'], ['name' => '', 'hours' => ''], 'junk'],
            'demo_notes' => ' At the library ',
            'true_report' => '1',
            'details' => 'ignored',
            'intro' => 'ignored',
            'unknown' => 'ignored',
        ], true);

        $this->assertSame([], $result['errors']);
        $this->assertSame([
            'held_demo' => true,
            'demo_date' => '2026-11-20',
            'newcomers' => 4,
            'channel' => 'Market',
            'topics' => ['Garb', 'Fighting'],
            'contact' => 2872,
            'helpers' => [['name' => 'Ana', 'hours' => 2.5]],
            'demo_notes' => 'At the library',
            'true_report' => true,
        ], $result['answers']);
    }

    public function testHiddenQuestionsAreDroppedAndNotRequired(): void
    {
        $result = (new AnswerValidator())->check($this->schema(), [
            'held_demo' => '0',
            'demo_date' => '2026-11-20',
            'demo_notes' => 'Should not be kept',
            'true_report' => '1',
        ], true);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['held_demo' => false, 'true_report' => true], $result['answers']);
    }

    public function testAnAnswerKeptForSomeoneWhoCanNotSeeItSurvivesItsQuestionBeingHidden(): void
    {
        // The demo was answered "yes" by the first filer; a replacement filer now says "no".
        $posted = ['held_demo' => '0', 'demo_notes' => 'Typed over it', 'true_report' => '1'];
        $result = (new AnswerValidator())->check($this->schema(), $posted, true, [
            'kept' => ['demo_notes' => 'What the first filer wrote', 'demo_date' => null],
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame('What the first filer wrote', $result['answers']['demo_notes']);
        $this->assertArrayNotHasKey('demo_date', $result['answers'], 'A kept question with no answer stays empty');
    }

    public function testSubmittingNeedsRequiredAnswersButDraftsDoNot(): void
    {
        $validator = new AnswerValidator();
        $posted = ['held_demo' => '1'];

        $draft = $validator->check($this->schema(), $posted, false);
        $this->assertSame([], $draft['errors']);
        $this->assertSame(['held_demo' => true], $draft['answers']);

        $submit = $validator->check($this->schema(), $posted, true);
        $this->assertSame(['demo_date', 'demo_notes', 'true_report'], array_keys($submit['errors']));
        $this->assertSame(['Confirm this statement to submit the report.'], $submit['errors']['true_report']);
    }

    public function testInvalidValuesAreReportedAndNotStored(): void
    {
        $result = (new AnswerValidator())->check($this->schema(), [
            'held_demo' => 'maybe',
            'newcomers' => '2.5',
            'channel' => 'Carrier pigeon',
            'topics' => ['Garb', 'Juggling'],
            'contact' => 'Bryce',
            'helpers' => [['hours' => '3']],
        ], false);

        $this->assertSame(['newcomers', 'channel', 'topics', 'contact', 'helpers'], array_keys($result['errors']));
        $this->assertSame(['Enter a whole number.'], $result['errors']['newcomers']);
        $this->assertSame(['Row 1: fill in Name.'], $result['errors']['helpers']);
        $this->assertSame(['topics' => ['Garb'], 'helpers' => [['hours' => 3]]], $result['answers']);
    }

    public function testAMemberPickerTakesThePublicIdTheMemberSearchPosts(): void
    {
        $schema = ['sections' => [[
            'key' => 's',
            'title' => 'S',
            'fields' => [['key' => 'who', 'type' => 'member', 'label' => 'Who']],
        ]]];
        $member = $this->getTableLocator()->get('Members')->get(2872);
        $validator = new AnswerValidator();

        $picked = $validator->check($schema, ['who' => (string)$member->public_id], true);
        $this->assertSame([], $picked['errors']);
        $this->assertSame(2872, $picked['answers']['who']);

        // A saved answer shown again posts the member's id.
        $again = $validator->check($schema, ['who' => '2872'], true);
        $this->assertSame(2872, $again['answers']['who']);

        $unknown = $validator->check($schema, ['who' => 'no-such-member'], true);
        $this->assertArrayHasKey('who', $unknown['errors']);
    }

    public function testRulesMatchTheBrowser(): void
    {
        $answers = ['held_demo' => false, 'topics' => ['Garb'], 'newcomers' => 3, 'channel' => ' Market '];
        $valueOf = fn(string $key): mixed => $answers[$key] ?? null;

        $this->assertFalse(AnswerValidator::evaluate(['field' => 'held_demo', 'not_empty' => true], $valueOf));
        $this->assertTrue(AnswerValidator::evaluate(['field' => 'held_demo', 'equals' => false], $valueOf));
        $this->assertTrue(AnswerValidator::evaluate(['field' => 'newcomers', 'equals' => 3.0], $valueOf));
        $this->assertTrue(AnswerValidator::evaluate(['field' => 'channel', 'in' => ['Online', 'Market']], $valueOf));
        $this->assertTrue(AnswerValidator::evaluate(['field' => 'topics', 'includes' => 'Garb'], $valueOf));
        $this->assertFalse(AnswerValidator::evaluate(['all' => [
            ['field' => 'topics', 'includes' => 'Garb'],
            ['field' => 'held_demo', 'equals' => true],
        ]], $valueOf));
        $this->assertTrue(AnswerValidator::evaluate(['any' => [
            ['field' => 'missing', 'not_empty' => true],
            ['field' => 'newcomers', 'not_empty' => true],
        ]], $valueOf));
        $this->assertTrue(AnswerValidator::evaluate(null, $valueOf), 'A missing rule shows the question.');
    }
}
