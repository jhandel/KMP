<?php
declare(strict_types=1);

namespace Reports\Services;

use App\KMP\KmpIdentityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Submission;

/**
 * Saves what a submission's data blocks included when it is submitted: each record as a reference
 * (entity type and id) and each computed value (statuses, dates, vacancy, summary counts) as it was.
 * A value is saved against the position of its row, because one record can fill several rows of a block.
 * A resubmission replaces the earlier snapshot. Blocks in sections whose data was removed are not saved
 * again, and a block that shows another report saves only what the filer may read.
 */
final class DataBlockSnapshot
{
    use LocatorAwareTrait;

    private ReportDataSources $sources;

    private DataBlocks $blocks;

    /**
     * @param \Reports\Services\ReportDataSources|null $sources Source catalogue.
     */
    public function __construct(?ReportDataSources $sources = null)
    {
        $this->sources = $sources ?? new ReportDataSources();
        $this->blocks = new DataBlocks($this->sources);
    }

    /**
     * Replace the submission's saved references and values with the blocks as they are now.
     *
     * @param \App\KMP\KmpIdentityInterface|null $filer The member submitting; blocks that show another
     *   report include it only when this member may read it.
     */
    public function save(Submission $submission, ?KmpIdentityInterface $filer = null): void
    {
        $references = $this->fetchTable('Reports.SubmissionReferences');
        $values = $this->fetchTable('Reports.SubmissionValues');
        $references->deleteAll(['submission_id' => $submission->id]);
        $values->deleteAll(['submission_id' => $submission->id]);

        $version = $this->fetchTable('Reports.FormVersions')->get($submission->form_version_id);
        $schema = (array)$version->schema;
        $removed = (new RetentionService())->removed((int)$submission->id);
        if ($removed['whole']) {
            return;
        }
        $fields = array_diff_key(
            DataBlocks::fieldsOf($schema),
            array_flip(RetentionService::keysIn($schema, $removed['sections'])),
        );
        if ($fields === []) {
            return;
        }
        $context = $this->blocks->contextFor($submission, $submission->submitted_by_member_id);
        $context['viewer'] = $filer;

        foreach ($fields as $key => $field) {
            $source = (string)($field['source'] ?? '');
            if (!ReportDataSources::has($source) || !$this->sources->available($source)) {
                continue;
            }
            $entityType = ReportDataSources::SOURCES[$source]['entity_type'];
            $valueNames = ReportDataSources::SOURCES[$source]['values'];
            $rows = $this->sources->rows($field, $context);
            foreach ($rows as $position => $row) {
                $reference = $references->newEmptyEntity();
                $reference->patch([
                    'submission_id' => $submission->id,
                    'field_key' => $key,
                    'entity_type' => $entityType,
                    'entity_id' => $row['entity_id'],
                    'position' => $position,
                ], ['guard' => false]);
                $references->saveOrFail($reference);
                foreach ($valueNames as $name) {
                    if (!array_key_exists($name, $row['values'])) {
                        continue;
                    }
                    $value = $row['values'][$name];
                    $this->saveValue($submission->id, $key, $entityType, $row['entity_id'], $position, $name, $value);
                }
            }
            foreach ($this->sources->summarize($field, $rows) as $name => $value) {
                $this->saveValue($submission->id, $key, null, null, null, $name, $value);
            }
        }
    }

    /**
     * Save one computed value.
     */
    private function saveValue(
        int $submissionId,
        string $fieldKey,
        ?string $entityType,
        ?int $entityId,
        ?int $position,
        string $name,
        mixed $value,
    ): void {
        $values = $this->fetchTable('Reports.SubmissionValues');
        $entity = $values->newEmptyEntity();
        $entity->patch([
            'submission_id' => $submissionId,
            'field_key' => $fieldKey,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'position' => $position,
            'name' => $name,
            'value' => $value,
        ], ['guard' => false]);
        $values->saveOrFail($entity);
    }
}
