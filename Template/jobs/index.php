<?php
$params = ['plugin' => 'Foreman'];
$runsUrl = $this->url->href('JobsController', 'runs', $params);
$runsQuery = str_contains($runsUrl, '?') ? '&amp;' : '?';
?>
<div class="page-header">
    <h2><?= t('Jobs') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split">
    <div data-slot="settings-intro">
        <p><?= $cliMinutes === null ? t('Page visits only') : t('Cron last seen %d min ago', $cliMinutes) ?></p>
        <pre><code>* * * * * cd /var/www/app &amp;&amp; php cli foreman:run</code></pre>
        <?php if ($staleMinutes !== null): ?>
            <p class="alert" data-slot="callout"><?= t('Foreman: no job has run for %d minutes', $staleMinutes) ?></p>
        <?php endif ?>
    </div>

    <form method="post" action="<?= $this->url->href('JobsController', 'save', $params) ?>" data-settings-form>
        <?= $this->form->csrf() ?>
        <section data-slot="settings-section">
            <header><h3><?= t('Scheduling') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="sm">
                    <label for="form-foreman_visit_mode">
                        <?= t('Page-visit fallback') ?>
                        <?php if ($visitForced): ?>
                            <span data-part="source"><?= t('Managed by the host') ?></span>
                        <?php endif ?>
                    </label>
                    <p class="form-help" data-part="desc" id="foreman-visit-mode-desc"><?= t('Auto runs jobs on page visits when cron has never run or was last seen more than 10 minutes ago. Always runs jobs on page visits even when cron is active. Never turns off page-visit runs.') ?></p>
                    <div data-part="control">
                        <?php
                        $visitAttributes = ['aria-describedby="foreman-visit-mode-desc"'];
                        if ($visitForced) {
                            $visitAttributes[] = 'disabled';
                        }
                        ?>
                        <?= $this->form->select('foreman_visit_mode', ['auto' => t('Auto'), 'always' => t('Always'), 'never' => t('Never')], $values, [], $visitAttributes) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
                <div data-slot="setting" data-width="sm">
                    <?= $this->form->label(t('Kanboard core cronjob'), 'foreman_core_cronjob') ?>
                    <p class="form-help" data-part="desc" id="foreman-core-cronjob-desc"><?= t('Runs Kanboard’s own cronjob through Foreman when enabled.') ?></p>
                    <div data-part="control">
                        <?= $this->form->select('foreman_core_cronjob', [0 => t('Disabled'), 1 => t('Enabled')], $values, [], ['aria-describedby="foreman-core-cronjob-desc"']) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
            </div>
        </section>
        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue" data-slot="button"><?= t('Save') ?></button>
        </div>
    </form>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Jobs') ?></h3></header>
        <div data-part="body">
            <div class="table-list">
                <table class="table-striped foreman-jobs" data-slot="table">
                    <thead>
                        <tr>
                            <th scope="col"><?= t('Job') ?></th>
                            <th scope="col"><?= t('Plugin') ?></th>
                            <th scope="col"><?= t('Cadence') ?></th>
                            <th scope="col"><?= t('Last run') ?></th>
                            <th scope="col"><?= t('Status') ?></th>
                            <th scope="col"><?= t('Next due') ?></th>
                            <th scope="col"><?= t('Actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($jobs as $job): ?>
                        <?php
                        $id = $job['id'];
                        $state = $states[$id];
                        $enabled = (bool) $state['enabled'];
                        $interval = $job['interval'];
                        $cadence = match (true) {
                            $job['hour'] !== null => t('Daily at %02d:00', $job['hour']),
                            $interval % 3600 === 0 => t('Every %d hours', intdiv($interval, 3600)),
                            $interval % 60 === 0 => t('Every %d minutes', intdiv($interval, 60)),
                            default => t('Every %d seconds', $interval),
                        };
                        $link = $job['link'];
                        ?>
                        <tr>
                            <th scope="row">
                                <?= $this->text->e(is_string($job['title'] ?? null) ? $job['title'] : $id) ?>
                                <br><code><?= $this->text->e($id) ?></code>
                            </th>
                            <td><?= $this->text->e($job['plugin']) ?></td>
                            <td><?= $cadence ?></td>
                            <td><?= $state['last_finished_at'] === null ? '—' : $this->dt->datetime($state['last_finished_at']) ?></td>
                            <td>
                                <?php if ($state['last_status'] !== null): ?>
                                    <span class="foreman-status" data-slot="badge" data-state="<?= $this->text->e($state['last_status']) ?>"><?= $this->text->e($state['last_status']) ?></span>
                                <?php else: ?>
                                    —
                                <?php endif ?>
                            </td>
                            <td><?= $enabled ? $this->dt->datetime($state['next_due_at']) : '—' ?></td>
                            <td>
                                <div class="foreman-actions">
                                <a href="<?= $runsUrl.$runsQuery.'job_id='.rawurlencode($id) ?>"><?= t('Run history') ?></a>
                                <?php if (is_array($link) && is_string($link['controller'] ?? null) && is_string($link['action'] ?? null)): ?>
                                    <?= $this->url->link(t('Details'), $link['controller'], $link['action'],
                                        (is_array($link['params'] ?? null) ? $link['params'] : []) + ['plugin' => $link['plugin'] ?? $job['plugin']]) ?>
                                <?php endif ?>
                                <form method="post" action="<?= $this->url->href('JobsController', 'run', $params) ?>">
                                    <?= $this->form->csrf() ?>
                                    <input type="hidden" name="job_id" value="<?= $this->text->e($id) ?>">
                                    <button type="submit" class="btn" data-slot="button"<?= $enabled ? '' : ' disabled' ?>><?= t('Run now') ?></button>
                                </form>
                                <form method="post" action="<?= $this->url->href('JobsController', 'toggle', $params) ?>">
                                    <?= $this->form->csrf() ?>
                                    <input type="hidden" name="job_id" value="<?= $this->text->e($id) ?>">
                                    <button type="submit" name="enabled" value="<?= $enabled ? '0' : '1' ?>" class="btn" data-slot="button"><?= $enabled ? t('Disable') : t('Enable') ?></button>
                                </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <?php if ($schedules !== []): ?>
        <section data-slot="settings-section">
            <header><h3><?= t('Host schedules') ?></h3></header>
            <div data-part="body">
                <ul>
                    <?php foreach ($schedules as $row): ?>
                        <?php $fields = array_filter((array) $row, 'is_scalar'); ?>
                        <li><?= $this->text->e(implode(' · ', $fields)) ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
        </section>
    <?php endif ?>
</div>
