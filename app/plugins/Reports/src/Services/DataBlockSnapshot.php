<?php
declare(strict_types=1);

namespace Reports\Services;

use Cake\ORM\Locator\LocatorAwareTrait;
use Reports\Model\Entity\Submission;

/**
 * Saves what a submission's data blocks included when it is submitted: each record as a reference
 * (entity type and id) and each computed value (statuses, dates, vacancy, summary counts) as it was.
 * A resubmission replaces the earlier snapshot.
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
     */
    public function save(Submission $submission): void
    {
        $references = $this->fetchTable('Reports.SubmissionReferences');
        $values = $this->fetchTable('Reports.SubmissionValues');
        $references->deleteAll(['submission_id' => $submission->id]);
        $values->deleteAll(['submission_id' => $submission->id]);

        $version = $this->fetchTable('Reports.FormVersions')->get($submission->form_version_id);
        $fields = DataBlocks::fieldsOf((array)$version->schema);
        if ($fields === [] || $submission->obligation_id === null) {
            return;
        }
        $obligation = $this->fetchTable('Reports.Obligations')->get($submission->obligation_id);
        $context = $this->blocks->context($obligation, $submission->submitted_by_member_id);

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
                    $this->saveValue($submission->id, $key, $entityType, $row['entity_id'], $name, $value);
                }
            }
            foreach ($this->sources->summarize($field, $rows) as $name => $value) {
                $this->saveValue($submission->id, $key, null, null, $name, $value);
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
            'name' => $name,
            'value' => $value,
        ], ['guard' => false]);
        $values->saveOrFail($entity);
    }
}
