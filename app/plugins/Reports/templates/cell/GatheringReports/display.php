<?php
declare(strict_types=1);

/**
 * Reports about one gathering that the viewer may see.
 *
 * @var \App\View\AppView $this
 * @var list<array<string, mixed>> $rows
 * @var \App\Model\Entity\Gathering|null $gathering
 */
?>
<?php if ($rows === []) : ?>
    <p class="text-body-secondary"><?= __('No reports about this gathering that you can see.') ?></p>
    <?php
    return; ?>
<?php endif; ?>
<div class="table-responsive">
    <table class="table table-sm align-middle">
        <caption class="visually-hidden"><?= __('Reports about this gathering') ?></caption>
        <thead>
            <tr>
                <th scope="col"><?= __('Report') ?></th>
                <th scope="col"><?= __('Office') ?></th>
                <th scope="col"><?= __('Status') ?></th>
                <th scope="col"><?= __('Due') ?></th>
                <th scope="col"><?= __('Filed') ?></th>
                <th scope="col"><span class="visually-hidden"><?= __('Actions') ?></span></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <th scope="row" class="fw-normal">
                        <?= h($row['form']) ?>
                        <?php if ($row['subject'] !== '') : ?>
                            <span class="d-block small text-body-secondary"><?= h($row['subject']) ?></span>
                        <?php endif; ?>
                    </th>
                    <td><?= h($row['office']) ?></td>
                    <td><span class="badge <?= h($row['badge']) ?>"><?= h($row['status']) ?></span></td>
                    <td>
                        <?= $row['due'] !== null
                            ? h($this->Timezone->format($row['due'], 'j M Y', false, null, $gathering))
                            : '<span class="text-body-secondary">' . __('—') . '</span>' ?>
                    </td>
                    <td>
                        <?php if ($row['filed'] !== null) : ?>
                            <?= h($this->Timezone->format($row['filed'], 'j M Y', false)) ?>
                            <?php if ($row['filed_by'] !== '') : ?>
                                <span class="d-block small text-body-secondary">
                                    <?= __('by {0}', h($row['filed_by'])) ?>
                                </span>
                            <?php endif; ?>
                        <?php else : ?>
                            <span class="text-body-secondary"><?= __('Not yet') ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <?php if ($row['file_url'] !== null) : ?>
                            <?= $this->Html->link(__('File'), $row['file_url'], [
                                'class' => 'btn btn-sm btn-primary',
                                'aria-label' => __('File the {0}', $row['form'] . ($row['subject'] !== ''
                                    ? ' (' . $row['subject'] . ')' : '')),
                            ]) ?>
                        <?php endif; ?>
                        <?php if ($row['view_url'] !== null) : ?>
                            <?= $this->Html->link(__('Read'), $row['view_url'], [
                                'class' => 'btn btn-sm btn-outline-secondary',
                                'aria-label' => __('Read the {0}', $row['form'] . ($row['subject'] !== ''
                                    ? ' (' . $row['subject'] . ')' : '')),
                            ]) ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
