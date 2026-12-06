<?php if (!empty($requiredOffices)) : ?>
    <?php foreach ($requiredOffices as $office) : ?>
        <tr scope="row">
            <th class="col"><?= h($office->name) ?></th>
            <td class="col-10">
                <?php if (!empty($office->current_officers)) : ?>
                    <?php
                    $onlyEr = array_filter(
                        $office->current_officers,
                        fn($officer) => !$officer->is_emergency_replacement,
                    ) === [];
                    ?>
                    <?php foreach ($office->current_officers as $officer) :
                        if ($officer->email_address != null && $officer->email_address !== '') :
                            ?>
                            <a href="mailto:<?= h($officer->email_address) ?>"
                                title="<?= h($officer->email_address) ?>" target="_blank">
                                <?= h($officer->member->sca_name) ?></a>
                        <?php else : ?>
                            <?= h($officer->member->sca_name) ?>
                        <?php endif; ?>
                        <?php if ($officer->is_emergency_replacement) : ?>
                            <span class="badge text-bg-warning">
                                <abbr title="<?= __('Emergency Replacement') ?>">ER</abbr></span>
                        <?php endif; ?>
                        (<?= $this->Timezone->format($officer->start_on, 'Y-m-d', false) ?> -
                        <?= $this->Timezone->format($officer->expires_on, 'Y-m-d', false) ?>)
                    <?php endforeach; ?>
                    <?php if ($onlyEr) : ?>
                        <div class="small text-body-secondary">
                            <?= __('No primary officer: covered by the Emergency Replacement.') ?>
                        </div>
                    <?php endif; ?>
                <?php else : ?>
                    <?= __('No officer assigned') ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
<?php endif; ?>