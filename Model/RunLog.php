<?php

namespace Kanboard\Plugin\Foreman\Model;

use Closure;
use PDO;
use Pimple\Container;

class RunLog
{
    private PDO $pdo;
    private Closure $clock;

    public function __construct(Container $c, callable $clock)
    {
        $this->pdo = $c['db']->getConnection();
        $this->clock = Closure::fromCallable($clock);
    }

    public function start(string $jobId, string $trigger): int
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $triggerColumn = $driver === 'mysql' ? '`trigger`' : '"trigger"';
        $sql = "INSERT INTO foreman_runs (job_id, $triggerColumn, started_at) VALUES (?, ?, ?)";
        if ($driver === 'pgsql') {
            $sql .= ' RETURNING id';
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute([$jobId, $trigger, ($this->clock)()]);

        return (int) ($driver === 'pgsql' ? $statement->fetchColumn() : $this->pdo->lastInsertId());
    }

    public function finish(int $runId, string $status, string $summary, ?string $errorClass): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE foreman_runs SET finished_at = ?, status = ?, summary = ?, error_class = ? WHERE id = ?'
        );
        $statement->execute([($this->clock)(), $status, mb_substr($summary, 0, 200, 'UTF-8'), $errorClass, $runId]);
    }

    /**
     * Newest first. An unfinished run is `running` or `interrupted`.
     *
     * @return array{runs: list<array>, next_before_id: ?int}
     */
    public function page(?string $jobId = null, ?string $status = null, int $limit = 20, ?int $beforeId = null): array
    {
        $where = '1 = 1';
        $values = [];
        foreach (['job_id = ?' => $jobId, 'status = ?' => $status, 'id < ?' => $beforeId] as $condition => $value) {
            if ($value !== null) {
                $where .= ' AND '.$condition;
                $values[] = $value;
            }
        }
        $statement = $this->pdo->prepare("SELECT * FROM foreman_runs WHERE $where ORDER BY id DESC LIMIT ".($limit + 1));
        $statement->execute($values);
        $runs = $statement->fetchAll(PDO::FETCH_ASSOC);
        $more = count($runs) > $limit;
        $runs = array_slice($runs, 0, $limit);

        // State only tracks the current lease, so it cannot keep an older run active.
        $statement = $this->pdo->prepare(
            'SELECT MAX(r.id) FROM foreman_runs r JOIN foreman_state s ON s.job_id = r.job_id
             WHERE s.lease_until >= ? GROUP BY r.job_id'
        );
        $statement->execute([($this->clock)()]);
        $active = array_map(intval(...), $statement->fetchAll(PDO::FETCH_COLUMN));
        foreach ($runs as &$run) {
            if ($run['finished_at'] === null) {
                $run['status'] = in_array((int) $run['id'], $active, true) ? 'running' : 'interrupted';
            }
        }
        unset($run);

        return ['runs' => $runs, 'next_before_id' => $more ? (int) end($runs)['id'] : null];
    }
}
