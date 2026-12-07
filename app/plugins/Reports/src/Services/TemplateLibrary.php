<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Utility\Text;
use InvalidArgumentException;

/**
 * The shared report form library in the platform database (design section 6).
 *
 * Platform admins publish templates: shared form documents (`FormExport`) that every kingdom's designers can
 * start a form from. Republishing a template replaces its document and raises its version; kingdoms' forms
 * never change, but a form started from the template shows when a newer version exists. Kingdoms submit
 * their own forms for consideration, and a platform admin publishes or declines each submission.
 *
 * A submission is reviewed once (`reviewSubmission`): claiming it, publishing its form, recording the outcome
 * and the caller's audit record are one transaction on the platform connection, so two admins reviewing it
 * together get one outcome and a review that fails part-way leaves it pending.
 */
class TemplateLibrary
{
    public const PUBLISHED = 'published';

    public const WITHDRAWN = 'withdrawn';

    public const PENDING = 'pending';

    public const DECLINED = 'declined';

    /** Template columns listed without the document. */
    private const SUMMARY_COLUMNS = 'id, slug, name, description, category, department, version, change_summary, '
        . 'status, published_by, published_at';

    /**
     * @param \Cake\Database\Connection|null $connection The platform database; the `platform` connection by
     *     default.
     */
    public function __construct(private ?Connection $connection = null)
    {
    }

    /**
     * Templates, without their documents, by category and name.
     *
     * @param bool $publishedOnly Leave out withdrawn templates.
     * @return list<array<string, mixed>>
     */
    public function templates(bool $publishedOnly = true): array
    {
        $sql = 'SELECT ' . self::SUMMARY_COLUMNS . ' FROM report_form_templates';
        $params = [];
        if ($publishedOnly) {
            $sql .= ' WHERE status = :status';
            $params['status'] = self::PUBLISHED;
        }
        $sql .= ' ORDER BY category, name';

        return $this->rows($sql, $params);
    }

    /**
     * One template with its decoded document, or null.
     *
     * @return array<string, mixed>|null
     */
    public function template(string $id, bool $publishedOnly = true): ?array
    {
        if (!self::isUuid($id)) {
            return null;
        }
        $sql = 'SELECT ' . self::SUMMARY_COLUMNS . ', document FROM report_form_templates WHERE id = :id';
        $params = ['id' => $id];
        if ($publishedOnly) {
            $sql .= ' AND status = :status';
            $params['status'] = self::PUBLISHED;
        }
        $row = $this->rows($sql, $params)[0] ?? null;
        if ($row === null) {
            return null;
        }
        $row['document'] = self::decode($row['document']);

        return $row;
    }

    /**
     * The published version of each template, by id.
     *
     * @param list<string> $ids Template ids.
     * @return array<string, int>
     */
    public function versions(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids), self::isUuid(...)));
        if ($ids === []) {
            return [];
        }
        $params = ['status' => self::PUBLISHED];
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $placeholders[] = ':id' . $i;
            $params['id' . $i] = $id;
        }
        $rows = $this->rows(
            'SELECT id, version FROM report_form_templates WHERE status = :status AND id IN ('
            . implode(', ', $placeholders) . ')',
            $params,
        );
        $versions = [];
        foreach ($rows as $row) {
            $versions[(string)$row['id']] = (int)$row['version'];
        }

        return $versions;
    }

    /**
     * Problems that keep a document out of the library.
     *
     * Names stand in for ids in a shared document, so each name gets a stand-in id before the schema is checked
     * the way a kingdom's draft would be.
     *
     * @param array<mixed> $document
     * @return list<string>
     */
    public static function problems(array $document): array
    {
        $problem = FormImport::problem($document);
        if ($problem !== null) {
            return [$problem];
        }
        $references = new FormReferences();
        $mapping = [];
        $next = 1;
        foreach ($references->names($document) as $kind => $names) {
            foreach ($names as $name) {
                $mapping[$kind][$name] = $next++;
            }
        }
        [$converted] = $references->toIds($document, $mapping);
        $problems = [];
        foreach ((new FormSchemaValidator())->validate($converted['schema']) as $problem) {
            $problems[] = $problem['path'] . ': ' . $problem['message'];
        }

        return $problems;
    }

    /**
     * Publish a document as a new template, or as the next version of an existing one.
     *
     * @param array<string, mixed> $document A shared form document.
     * @param string $publishedBy Who published it (a platform admin's email).
     * @param string|null $templateId The template to replace; a new template when null.
     * @param string|null $changeSummary What changed, shown to designers.
     * @return array<string, mixed> The template, without its document.
     * @throws \InvalidArgumentException When the document has problems or the template doesn't exist.
     */
    public function publish(
        array $document,
        string $publishedBy,
        ?string $templateId = null,
        ?string $changeSummary = null,
    ): array {
        $problems = self::problems($document);
        if ($problems !== []) {
            throw new InvalidArgumentException($problems[0]);
        }
        unset($document['version'], $document['change_summary'], $document['exported_on']);
        $document['format'] = FormExport::FORMAT;
        $document['format_version'] = FormExport::FORMAT_VERSION;
        $now = date('Y-m-d H:i:s');
        $columns = [
            'name' => mb_substr(trim((string)$document['name']), 0, 255),
            'description' => isset($document['description']) ? (string)$document['description'] : null,
            'category' => isset($document['category']) ? mb_substr((string)$document['category'], 0, 100) : null,
            'department' => isset($document['department']) ? mb_substr((string)$document['department'], 0, 255) : null,
            'document' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'change_summary' => $changeSummary === null || trim($changeSummary) === '' ? null : trim($changeSummary),
            'status' => self::PUBLISHED,
            'published_by' => $publishedBy,
            'published_at' => $now,
            'modified_at' => $now,
        ];
        $connection = $this->connection();

        if ($templateId !== null) {
            $existing = $this->template($templateId, false);
            if ($existing === null) {
                throw new InvalidArgumentException(__('That template no longer exists.'));
            }
            $connection->execute(
                'UPDATE report_form_templates SET name = :name, description = :description, category = :category, '
                . 'department = :department, document = :document, change_summary = :change_summary, '
                . 'status = :status, published_by = :published_by, published_at = :published_at, '
                . 'modified_at = :modified_at, version = version + 1 WHERE id = :id',
                $columns + ['id' => $templateId],
            );

            return $this->summary($templateId);
        }

        $id = Text::uuid();
        $connection->execute(
            'INSERT INTO report_form_templates (id, slug, name, description, category, department, document, '
            . 'version, change_summary, status, published_by, published_at, created_at, modified_at) VALUES '
            . '(:id, :slug, :name, :description, :category, :department, :document, 1, :change_summary, '
            . ':status, :published_by, :published_at, :created_at, :modified_at)',
            $columns + [
                'id' => $id,
                'slug' => $this->freeSlug((string)($document['slug'] ?? $document['name'])),
                'created_at' => $now,
            ],
        );

        return $this->summary($id);
    }

    /**
     * Withdraw a template from designers' lists, or publish it again.
     */
    public function setStatus(string $id, string $status): void
    {
        if (!in_array($status, [self::PUBLISHED, self::WITHDRAWN], true) || !self::isUuid($id)) {
            throw new InvalidArgumentException('Unknown template status.');
        }
        $this->connection()->execute(
            'UPDATE report_form_templates SET status = :status, modified_at = :now WHERE id = :id',
            ['status' => $status, 'now' => date('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    /**
     * Publish every starter form the library doesn't have yet, by slug.
     *
     * @return list<string> Names published.
     */
    public function publishStarters(string $publishedBy, StarterForms $starters = new StarterForms()): array
    {
        $have = array_column($this->rows('SELECT slug FROM report_form_templates'), 'slug');
        $published = [];
        foreach ($starters->definitions() as $slug => $definition) {
            if (in_array($slug, $have, true)) {
                continue;
            }
            unset($definition['replaces']);
            $this->publish($definition, $publishedBy, null, __('First published from the starter forms.'));
            $published[] = (string)$definition['name'];
        }

        return $published;
    }

    /**
     * Starter forms the library doesn't have yet.
     *
     * @return list<string> Their names.
     */
    public function missingStarters(StarterForms $starters = new StarterForms()): array
    {
        $have = array_column($this->rows('SELECT slug FROM report_form_templates'), 'slug');
        $missing = [];
        foreach ($starters->definitions() as $slug => $definition) {
            if (!in_array($slug, $have, true)) {
                $missing[] = (string)$definition['name'];
            }
        }

        return $missing;
    }

    /**
     * Submit a kingdom's form for consideration.
     *
     * @param array<string, mixed> $document The form's export document.
     * @param array{id: string|null, slug: string, name: string} $kingdom The submitting kingdom.
     * @param array{name: string|null, email: string|null} $member Who submitted it, so an admin can reply.
     * @return string The submission id.
     */
    public function submit(array $document, array $kingdom, array $member, ?string $note): string
    {
        $problem = FormImport::problem($document);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        $id = Text::uuid();
        $this->connection()->execute(
            'INSERT INTO report_form_template_submissions (id, tenant_id, tenant_slug, tenant_name, form_name, '
            . 'document, note, submitted_by_name, submitted_by_email, status, submitted_at) VALUES (:id, '
            . ':tenant_id, :tenant_slug, :tenant_name, :form_name, :document, :note, :submitted_by_name, '
            . ':submitted_by_email, :status, :submitted_at)',
            [
                'id' => $id,
                'tenant_id' => $kingdom['id'],
                'tenant_slug' => mb_substr($kingdom['slug'], 0, 80),
                'tenant_name' => mb_substr($kingdom['name'], 0, 255),
                'form_name' => mb_substr(trim((string)$document['name']), 0, 255),
                'document' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 2000),
                'submitted_by_name' => $member['name'],
                'submitted_by_email' => $member['email'],
                'status' => self::PENDING,
                'submitted_at' => date('Y-m-d H:i:s'),
            ],
        );

        return $id;
    }

    /**
     * Submissions, newest first, without their documents.
     *
     * @param string|null $status Only submissions with this status.
     * @return list<array<string, mixed>>
     */
    public function submissions(?string $status = null): array
    {
        $sql = 'SELECT id, tenant_slug, tenant_name, form_name, note, submitted_by_name, status, template_id, '
            . 'review_note, reviewed_by, reviewed_at, submitted_at FROM report_form_template_submissions';
        $params = [];
        if ($status !== null) {
            $sql .= ' WHERE status = :status';
            $params['status'] = $status;
        }

        return $this->rows($sql . ' ORDER BY submitted_at DESC', $params);
    }

    /**
     * One submission with its decoded document, or null.
     *
     * @return array<string, mixed>|null
     */
    public function submission(string $id): ?array
    {
        if (!self::isUuid($id)) {
            return null;
        }
        $row = $this->rows('SELECT * FROM report_form_template_submissions WHERE id = :id', ['id' => $id])[0] ?? null;
        if ($row === null) {
            return null;
        }
        $row['document'] = self::decode($row['document']);

        return $row;
    }

    /**
     * Review a pending submission: publish its form as a template (or as the next version of one), or decline
     * it. Everything happens in one transaction, or nothing does.
     *
     * The submission is claimed first with an update that only matches while it is pending. Of two reviews
     * sent together, the database lets one through; the other finds no pending row once the first commits and
     * gets `TemplateReviewConflictException`. If publishing or `$record` throws, the claim is rolled back with
     * the rest and the submission is pending again.
     *
     * @param string $id Submission id.
     * @param string $outcome `published` or `declined`.
     * @param string $reviewedBy Who reviewed it (a platform admin's email).
     * @param string|null $note A note for the record.
     * @param string|null $templateId When publishing: the template to replace; a new template when null.
     * @param string|null $changeSummary When publishing: what changed, shown to designers.
     * @param (callable(array<string, mixed>|null): void)|null $record Runs last inside the transaction with the
     *     published template (null when declined), for the audit record that must commit with the review.
     * @return array<string, mixed>|null The published template without its document; null when declined.
     * @throws \Reports\Services\TemplateReviewConflictException When the submission is not pending.
     * @throws \InvalidArgumentException When the form can't be published; the submission stays pending.
     */
    public function reviewSubmission(
        string $id,
        string $outcome,
        string $reviewedBy,
        ?string $note = null,
        ?string $templateId = null,
        ?string $changeSummary = null,
        ?callable $record = null,
    ): ?array {
        if (!in_array($outcome, [self::PUBLISHED, self::DECLINED], true) || !self::isUuid($id)) {
            throw new InvalidArgumentException('Unknown review outcome.');
        }
        $connection = $this->connection();
        $template = null;
        $connection->transactional(function () use (
            $connection,
            $id,
            $outcome,
            $reviewedBy,
            $note,
            $templateId,
            $changeSummary,
            $record,
            &$template,
        ): bool {
            $claimed = $connection->execute(
                'UPDATE report_form_template_submissions SET status = :status, review_note = :review_note, '
                . 'reviewed_by = :reviewed_by, reviewed_at = :reviewed_at WHERE id = :id AND status = :pending',
                [
                    'status' => $outcome,
                    'review_note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 2000),
                    'reviewed_by' => $reviewedBy,
                    'reviewed_at' => date('Y-m-d H:i:s'),
                    'id' => $id,
                    'pending' => self::PENDING,
                ],
            )->rowCount();
            if ($claimed !== 1) {
                throw new TemplateReviewConflictException(__('This submission was already reviewed.'));
            }
            if ($outcome === self::PUBLISHED) {
                $submission = $this->submission($id);
                assert($submission !== null);
                $template = $this->publish($submission['document'], $reviewedBy, $templateId, $changeSummary);
                $connection->execute(
                    'UPDATE report_form_template_submissions SET template_id = :template_id WHERE id = :id',
                    ['template_id' => (string)$template['id'], 'id' => $id],
                );
            }
            if ($record !== null) {
                $record($template);
            }

            return true;
        });

        return $template;
    }

    /**
     * Whether a value looks like a template or submission id.
     */
    public static function isUuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * Section and question outline of a document, for review pages.
     *
     * @param array<string, mixed> $document
     * @return list<array{title: string, questions: list<string>}>
     */
    public static function outline(array $document): array
    {
        $outline = [];
        foreach ((array)($document['schema']['sections'] ?? []) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $questions = [];
            foreach ((array)($section['fields'] ?? []) as $field) {
                if (is_array($field)) {
                    $questions[] = trim((string)($field['label'] ?? $field['key'] ?? ''));
                }
            }
            $outline[] = [
                'title' => trim((string)($section['title'] ?? $section['key'] ?? '')),
                'questions' => $questions,
            ];
        }

        return $outline;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $id): array
    {
        $row = $this->template($id, false);
        assert($row !== null);
        unset($row['document']);

        return $row;
    }

    /**
     * A slug no other template has.
     */
    private function freeSlug(string $source): string
    {
        $base = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $source), '-'));
        $base = mb_substr($base === '' ? 'report-form' : $base, 0, 100);
        $taken = array_column($this->rows('SELECT slug FROM report_form_templates'), 'slug');
        $slug = $base;
        $n = 2;
        while (in_array($slug, $taken, true)) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        return array_values($this->connection()->execute($sql, $params)->fetchAll('assoc') ?: []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : $json;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The platform database.
     */
    private function connection(): Connection
    {
        if ($this->connection === null) {
            $connection = ConnectionManager::get('platform');
            assert($connection instanceof Connection);
            $this->connection = $connection;
        }

        return $this->connection;
    }
}
