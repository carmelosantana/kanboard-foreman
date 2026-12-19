<?php

namespace Kanboard\Plugin\Foreman\Model;

use Closure;
use InvalidArgumentException;
use PDO;
use Pimple\Container;
use Throwable;

class Foreman
{
    private PDO $pdo;
    private Closure $clock;
    private Lease $lease;

    public function __construct(private Container $c, ?callable $clock = null)
    {
        $this->pdo = $c['db']->getConnection();
        $this->clock = Closure::fromCallable($clock ?? 'time');
        $this->lease = new Lease($this->pdo, $this->clock);
    }

    public function withLease(string $jobId, callable $fn, int $seconds = 3600): mixed
    {
        $now = ($this->clock)();
        $insert = 'INSERT INTO foreman_state (job_id, plugin, next_due_at) VALUES (?, ?, ?)';
        $onConflict = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE job_id = job_id'
            : 'ON CONFLICT (job_id) DO NOTHING';
        $this->pdo->prepare($insert.' '.$onConflict)->execute([$jobId, 'unknown', $now]);

        if (!$this->lease->claim($jobId, $now + $seconds)) {
            throw new LeaseHeld($jobId);
        }

        try {
            return $fn();
        } finally {
            $this->lease->release($jobId);
        }
    }

    /**
     * Asks for a run now without running the job here: the host queues it, or it becomes due for the next tick.
     * The run that answers the request is the first one with an id above last_run_id that finishes.
     *
     * @return array{state: 'queued'|'running', runner: string, last_run_id: int}
     */
    public function requestRun(string $jobId): array
    {
        $registry = $this->c['foremanRegistry'];
        $registry->requireJob($jobId);
        $registry->sync();
        $this->requireEnabled($registry->states()[$jobId]);
        $runner = $this->c['foremanSettings']->runner();
        if ($runner === 'none') {
            throw new InvalidArgumentException(
                'Nothing can start the job. A person must add the crontab line from Settings > Jobs, which runs '
                .'"php cli foreman:run" every minute, or allow page visits to run jobs.'
            );
        }

        // Read before the request, so a tick that answers it at once still gets a higher id.
        $statement = $this->pdo->prepare(
            'SELECT MAX(id) AS newest, MAX(CASE WHEN finished_at IS NOT NULL THEN id END) AS finished
             FROM foreman_runs WHERE job_id = ?'
        );
        $statement->execute([$jobId]);
        $last = $statement->fetch(PDO::FETCH_ASSOC);

        // The host's own run would find a running job busy and leave no run to wait for.
        $queued = $registry->states()[$jobId]['running'] ? null : $this->askHost($jobId);
        if ($queued === false) {
            throw new InvalidArgumentException('The host could not queue the job.');
        }
        if ($queued === null) {
            $now = ($this->clock)();
            // The finish of a running job overwrites its due time, so a held lease is left alone.
            $this->pdo->prepare(
                'UPDATE foreman_state SET next_due_at = ? WHERE job_id = ? AND enabled = 1 AND next_due_at > ?
                 AND (lease_until IS NULL OR lease_until < ?)'
            )->execute([$now, $jobId, $now, $now]);
            $state = $registry->states()[$jobId];
            $this->requireEnabled($state);
            $queued = !$state['running'] && (int) $state['next_due_at'] <= $now;
        }

        return [
            'state' => $queued ? 'queued' : 'running',
            'runner' => $runner,
            'last_run_id' => (int) $last[$queued ? 'newest' : 'finished'],
        ];
    }

    /** Hands the job to the host. Null means there is no host that can run one job. */
    public function askHost(string $jobId): ?bool
    {
        $runJob = $this->c['foremanSettings']->host()['run_job'] ?? null;
        if (!is_callable($runJob)) {
            return null;
        }
        try {
            return ($runJob($jobId)['accepted'] ?? false) === true;
        } catch (Throwable $e) {
            $this->c['logger']->error('Foreman: host rejected the job run ('.get_class($e).')');

            return false;
        }
    }

    private function requireEnabled(array $state): void
    {
        if (!(int) $state['enabled']) {
            throw new InvalidArgumentException('The job is switched off. Only a person can enable it, in Settings > Jobs.');
        }
    }
}
