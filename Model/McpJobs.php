<?php

namespace Kanboard\Plugin\Foreman\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** McpServer has already authenticated a named token. These callbacks are not JSON-RPC methods. */
final class McpJobs extends Base
{
    private const MAX_ROWS = 100;
    private const MAX_TITLE = 200;

    /** Unlike the Jobs page this never syncs: a job Foreman has not stored yet is shown without times. */
    public function listJobs(array $args): array
    {
        $this->requireAdmin();
        $offset = max(0, $args['offset'] ?? 0);
        $limit = $this->limit($args);
        $jobs = $this->foremanRegistry->jobs();
        $states = $this->foremanRegistry->states();
        $rows = [];
        foreach (array_slice($jobs, $offset, $limit) as $id => $job) {
            $state = $states[$id] ?? null;
            $title = $job['title'] ?? null;
            $enabled = $state === null
                ? $id !== 'core.cronjob' || $this->foremanSettings->coreCronjobEnabled()
                : (bool) $state['enabled'];
            $rows[] = [
                'id' => $id,
                'title' => is_string($title) ? mb_substr($title, 0, self::MAX_TITLE, 'UTF-8') : $id,
                'plugin' => $job['plugin'],
                'enabled' => $enabled,
                'interval_seconds' => $job['interval'],
                'daily_hour' => $job['hour'],
                'running' => $state['running'] ?? false,
                'last_started_at' => $this->time($state['last_started_at'] ?? null),
                'last_finished_at' => $this->time($state['last_finished_at'] ?? null),
                'last_status' => $state['last_status'] ?? null,
                'consecutive_failures' => (int) ($state['consecutive_failures'] ?? 0),
                'next_due_at' => $enabled ? $this->time($state['next_due_at'] ?? null) : null,
            ];
        }
        $health = $this->foremanHealth->summary();

        return [
            'runner' => $this->foremanSettings->runner(),
            'cron_last_seen_at' => $this->time($this->foremanSettings->cliLastSeen()),
            'timezone' => Schedule::tz($this->container)->getName(),
            'failing' => $health['failing'],
            'stale_minutes' => $health['stale_minutes'],
            'jobs' => $rows,
            'next_offset' => $offset + $limit < count($jobs) ? $offset + $limit : null,
        ];
    }

    public function listRuns(array $args): array
    {
        $this->requireAdmin();
        $jobId = $args['job_id'] ?? null;
        if ($jobId !== null) {
            $this->foremanRegistry->requireJob($jobId);
        }
        $page = $this->foremanRunLog->page($jobId, $args['status'] ?? null, $this->limit($args), $args['before_id'] ?? null);

        return [
            'runs' => array_map(fn (array $run): array => [
                'id' => (int) $run['id'],
                'job_id' => $run['job_id'],
                'trigger' => $run['trigger'],
                'started_at' => $this->time($run['started_at']),
                'finished_at' => $this->time($run['finished_at']),
                'status' => $run['status'],
                'summary' => $run['summary'],
                // PHP puts the file path after a NUL in the class name of an anonymous exception.
                'error_class' => $run['error_class'] === null ? null : explode("\0", $run['error_class'])[0],
            ], $page['runs']),
            'next_before_id' => $page['next_before_id'],
        ];
    }

    public function runNow(array $args): array
    {
        $this->requireAdmin();
        $result = $this->foreman->requestRun($args['job_id']);
        // The run itself is logged as cli or web, so this line is the only trace of who asked.
        $this->logger->info(sprintf(
            'Foreman: user %d asked to run job "%s" now (%s)',
            $this->userSession->getId(),
            $args['job_id'],
            $result['state']
        ));

        return $result;
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
    }

    private function limit(array $args): int
    {
        return max(1, min(self::MAX_ROWS, $args['limit'] ?? 25));
    }

    private function time(int|string|null $time): ?string
    {
        return $time === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $time);
    }
}
