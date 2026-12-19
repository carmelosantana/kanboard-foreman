<?php

namespace Kanboard\Plugin\Foreman\Test;

use Closure;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Foreman\Model\Foreman;
use Kanboard\Plugin\Foreman\Model\Health;
use Kanboard\Plugin\Foreman\Model\Registry;
use Kanboard\Plugin\Foreman\Model\RunLog;
use Kanboard\Plugin\Foreman\Model\Runner;
use Kanboard\Plugin\Foreman\Model\Settings;
use Kanboard\Plugin\Foreman\Plugin;
use Kanboard\Plugin\Foreman\Trigger\Visit;
use KanboardTests\units\Base;
use PDO;
use Psr\Log\AbstractLogger;
use RuntimeException;
use function Kanboard\Plugin\Foreman\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class McpJobsTest extends Base
{
    use ReleasesConnection;

    private const JOB = 'example.refresh';
    private const FAST = 'example.fast';
    private int $now = 1795395600; // 2026-11-23 01:00 UTC
    private array $host = [];
    private Plugin $plugin;
    private PDO $pdo;
    /** Runs inside the example job. */
    private ?Closure $during = null;
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        version_1($this->pdo);
        $this->container['hook'] = new Hook();
        $this->container['hook']->on('foreman:jobs', fn (): array => [[
            'id' => self::JOB, 'plugin' => 'Example', 'title' => str_repeat('é', 250), 'interval' => 3600,
            'link' => ['controller' => 'SecretController', 'action' => 'show'],
            'run' => function (): array {
                $this->during?->__invoke();

                return ['status' => 'done', 'summary' => 'refreshed'];
            },
        ], [
            'id' => self::FAST, 'plugin' => 'Example', 'interval' => 60,
            'run' => static fn (): array => ['status' => 'done'],
        ]]);
        $this->container['hook']->on('foreman:host', fn (): array => $this->host);
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();

        $clock = $this->clock();
        $settings = new Settings($this->container, $clock);
        $this->container['foremanSettings'] = $settings;
        $this->container['foremanRegistry'] = new Registry($this->container, $clock, $settings->coreCronjobEnabled(...));
        $this->container['foremanHealth'] = new Health($this->container, $clock);
        $this->container['foremanRunner'] = new Runner($this->container, $clock);
        $this->container['foremanRunLog'] = $this->log();
        $this->container['foreman'] = new Foreman($this->container, $clock);
        $this->visits(true);
        $this->signIn(Role::APP_ADMIN);
    }

    // ── Manifest ─────────────────────────────────────────────────────────────

    /** Catches a renamed handler, a stale version and text over the contract's client limits. */
    public function testManifestFollowsTheContract(): void
    {
        $manifest = $this->manifest();
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Foreman', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame($plugin['version'], $this->plugin->getPluginVersion());
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer'] ?? null);
        $this->assertNotContains('McpServer', array_column($plugin['requires'] ?? [], 'plugin'));

        $handlers = $this->plugin->getMcpHandlers();
        $used = [];
        foreach ($manifest['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^foreman_[a-z]{1,24}$/D', $name);
            $this->assertMatchesRegularExpression('/^Foreman [a-z ]{1,56}$/D', $tool['title']);
            $this->assertSame(['admin'], $tool['profiles'], $name);

            $description = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($description), $name);
            $this->assertLessThanOrEqual(600, strlen($description), $name);
            $this->assertLessThan(250, strpos($description, '. '), $name);
            $sentences = count(preg_split('/(?<=\.) /', $description));
            $this->assertGreaterThanOrEqual(2, $sentences, $name);
            $this->assertLessThanOrEqual(5, $sentences, $name);
            $this->assertStringContainsString('Foreman', $description);
            $this->assertStringContainsString('App admin only', $description);

            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach ($tool['actions'] as $action) {
                $this->assertInstanceOf(Closure::class, $handlers[$action['handler']] ?? null, $action['handler']);
                $used[] = $action['handler'];
                foreach (explode('_', $action['name']) as $word) {
                    $this->assertMatchesRegularExpression('/\b'.$word.'\b/i', $description);
                }
                foreach ([...$action['params']['required'], ...$action['params']['optional']] as $argument) {
                    $this->assertArrayHasKey($argument, $tool['argumentSchemas']);
                }
            }
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $argument);
            }
            $this->assertLessThan(4000, strlen(json_encode($tool['argumentSchemas'])), $name);
        }
        $this->assertEqualsCanonicalizing(array_keys($handlers), $used);
    }

    /** Catches a run tool that read-only tokens could call, and a run marked safe to repeat blindly. */
    public function testOnlyTheReadsAreOpenToReadTokens(): void
    {
        $tools = array_column($this->manifest()['tools'], null, 'name');
        $this->assertTrue($tools['foreman_jobs']['readTokens']);
        $this->assertTrue($tools['foreman_jobs']['annotations']['readOnlyHint']);
        $this->assertArrayNotHasKey('readTokens', $tools['foreman_run']);
        $this->assertFalse($tools['foreman_run']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['foreman_run']['annotations']['idempotentHint']);
    }

    // ── Permission ───────────────────────────────────────────────────────────

    public static function denied(): array
    {
        $cases = [];
        foreach (['listJobs', 'listRuns', 'runNow'] as $handler) {
            foreach (['signed out' => null, 'user' => Role::APP_USER, 'manager' => Role::APP_MANAGER] as $label => $role) {
                $cases["$handler, $label"] = [$handler, $role];
            }
        }

        return $cases;
    }

    /**
     * Catches a missing admin check, one that accepts managers, and a sync that runs before the check.
     *
     * @dataProvider denied
     */
    public function testOnlyAnAdminMayCall(string $handler, ?string $role): void
    {
        $this->signIn($role);
        $before = $this->snapshot();

        try {
            $this->call($handler, ['job_id' => self::JOB]);
            $this->fail('The call was allowed');
        } catch (AccessDeniedException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    // ── list ─────────────────────────────────────────────────────────────────

    /** Catches a list that syncs like the Jobs page does, on an empty table and on a full one. */
    public function testReadsWriteNothing(): void
    {
        foreach ([false, true] as $synced) {
            if ($synced) {
                $this->sync();
                $this->logRun(self::JOB, 'done');
                $this->log()->start(self::JOB, 'cli');
            }
            $before = $this->snapshot();
            $this->call('listJobs');
            $this->call('listRuns');
            $this->call('listRuns', ['job_id' => self::JOB]);
            $this->assertSame($before, $this->snapshot());
        }
    }

    /** Catches guessed values for a job Foreman has not stored yet, and a core cronjob shown as on. */
    public function testListShowsJobsWithoutStoredState(): void
    {
        $result = $this->call('listJobs');
        $jobs = array_column($result['jobs'], null, 'id');
        $this->assertSame(['core.cronjob', 'foreman.prune', self::JOB, self::FAST], array_keys($jobs));
        $this->assertSame([
            'id' => self::FAST, 'title' => self::FAST, 'plugin' => 'Example', 'enabled' => true,
            'interval_seconds' => 60, 'daily_hour' => null, 'running' => false, 'last_started_at' => null,
            'last_finished_at' => null, 'last_status' => null, 'consecutive_failures' => 0, 'next_due_at' => null,
        ], $jobs[self::FAST]);
        $this->assertFalse($jobs['core.cronjob']['enabled']);
        $this->assertSame(8, $jobs['core.cronjob']['daily_hour']);
        $this->assertNull($result['next_offset']);

        $this->container['configModel']->save(['foreman_core_cronjob' => '1']);
        $this->assertTrue($this->call('listJobs')['jobs'][0]['enabled']);
    }

    /** Catches swapped columns, a lease that counts after it ran out, unbounded titles and a leaked link or closure. */
    public function testListShowsStoredStateAndHealth(): void
    {
        $this->container['configModel']->save(['application_timezone' => 'America/New_York']);
        $this->sync();
        $this->state(self::JOB, [
            'last_started_at' => $this->now - 20, 'last_finished_at' => $this->now - 10, 'last_status' => 'failed',
            'consecutive_failures' => 3, 'next_due_at' => $this->now + 60, 'lease_until' => $this->now,
        ]);
        $this->state(self::FAST, ['enabled' => 0, 'next_due_at' => $this->now + 60, 'lease_until' => $this->now - 1]);
        $this->seenByCron(300);

        $result = $this->call('listJobs');
        $jobs = array_column($result['jobs'], null, 'id');
        $this->assertSame([
            'id' => self::JOB, 'title' => str_repeat('é', 200), 'plugin' => 'Example', 'enabled' => true,
            'interval_seconds' => 3600, 'daily_hour' => null, 'running' => true, 'last_started_at' => '2026-11-23T00:59:40Z',
            'last_finished_at' => '2026-11-23T00:59:50Z', 'last_status' => 'failed', 'consecutive_failures' => 3,
            'next_due_at' => '2026-11-23T01:01:00Z',
        ], $jobs[self::JOB]);
        $this->assertFalse($jobs[self::FAST]['enabled']);
        $this->assertFalse($jobs[self::FAST]['running']);
        $this->assertNull($jobs[self::FAST]['next_due_at'], 'A disabled job is never due');
        unset($result['jobs']);
        $this->assertSame([
            'runner' => 'cron', 'cron_last_seen_at' => '2026-11-23T00:55:00Z', 'timezone' => 'America/New_York',
            'failing' => 1, 'stale_minutes' => null, 'next_offset' => null,
        ], $result);
    }

    /** Catches a page that skips or repeats a job, and one past the hard maximum. */
    public function testListPages(): void
    {
        $this->container['hook']->on('foreman:jobs', static fn (): array => array_map(static fn (int $n): array => [
            'id' => 'many.'.$n, 'plugin' => 'Many', 'interval' => 60, 'run' => static fn (): array => [],
        ], range(1, 120)));
        $this->assertSame([25, 25], [count(($first = $this->call('listJobs'))['jobs']), $first['next_offset']]);
        $this->assertCount(100, $this->call('listJobs', ['limit' => 101])['jobs']);

        $ids = [];
        $offset = 0;
        do {
            $page = $this->call('listJobs', ['limit' => 62, 'offset' => $offset]);
            array_push($ids, ...array_column($page['jobs'], 'id'));
            $offset = $page['next_offset'];
        } while ($offset !== null);
        $this->assertSame(array_column($this->container['foremanRegistry']->jobs(), 'id'), $ids);
        $this->assertSame([], $this->call('listJobs', ['offset' => 500])['jobs']);
    }

    // ── runner ───────────────────────────────────────────────────────────────

    /** Catches a cron that counts for ever, and page visits promised when nothing can run them. */
    public function testRunnerNamesWhatWillStartAQueuedJob(): void
    {
        $runner = fn (): string => $this->call('listJobs')['runner'];
        $config = $this->container['configModel'];
        $this->assertSame('page_visit', $runner());
        $this->visits(false);
        $this->assertSame('none', $runner());
        $this->visits(true);

        $config->save(['foreman_visit_mode' => 'never']);
        $this->assertSame('none', $runner());
        $this->seenByCron(600);
        $this->assertSame('cron', $runner());
        $this->seenByCron(601);
        $this->assertSame('none', $runner());
        $config->save(['foreman_visit_mode' => 'always']);
        $this->assertSame('page_visit', $runner());

        $this->host = ['name' => 'Floorboard'];
        $this->assertSame('page_visit', $runner(), 'A host that cannot run one job is not the runner');
        $this->host = ['run_job' => static fn (): array => ['accepted' => true]];
        $this->assertSame('host', $runner());
    }

    // ── runs ─────────────────────────────────────────────────────────────────

    /** Catches an old unfinished run shown as running, and an active one shown as interrupted. */
    public function testRunsTellRunningFromInterrupted(): void
    {
        $this->sync();
        $log = $this->log();
        $old = $log->start(self::JOB, 'cli');
        $active = $log->start(self::JOB, 'manual');
        $stopped = $log->start(self::FAST, 'web');
        $this->state(self::JOB, ['lease_until' => $this->now]);
        $this->state(self::FAST, ['lease_until' => $this->now - 1]);

        $statuses = fn (): array => array_column($this->call('listRuns')['runs'], 'status', 'id');
        $this->assertSame([$stopped => 'interrupted', $active => 'running', $old => 'interrupted'], $statuses());
        // The newest run decides, also when it is on an earlier page.
        $this->assertSame('interrupted', $this->call('listRuns', ['before_id' => $active])['runs'][0]['status']);
        $this->now++;
        $this->assertSame([$stopped => 'interrupted', $active => 'interrupted', $old => 'interrupted'], $statuses());
    }

    /** Catches swapped fields and the file path that PHP puts in the class name of an anonymous exception. */
    public function testRunsReturnsOnlyNamedFields(): void
    {
        $this->sync();
        $log = $this->log();
        $id = $log->start(self::JOB, 'manual');
        $this->now += 5;
        $log->finish($id, 'failed', 'half way', "RuntimeException@anonymous\0/var/www/app/plugins/Example/Job.php:12$0");
        $this->assertSame([
            'id' => $id, 'job_id' => self::JOB, 'trigger' => 'manual', 'started_at' => '2026-11-23T01:00:00Z',
            'finished_at' => '2026-11-23T01:00:05Z', 'status' => 'failed', 'summary' => 'half way',
            'error_class' => 'RuntimeException@anonymous',
        ], $this->call('listRuns')['runs'][0]);
    }

    /** Catches a filter that is ignored or misplaced, gaps and repeats between pages, and a lost hard maximum. */
    public function testRunsFilterAndPage(): void
    {
        $this->sync();
        $ids = [];
        foreach (range(1, 130) as $n) {
            $ids[] = $this->logRun($n % 10 === 0 ? self::FAST : self::JOB, $n % 13 === 0 ? 'failed' : 'done');
        }
        $read = fn (array $args): array => array_column($this->call('listRuns', $args)['runs'], 'id');
        $pick = static fn (callable $keep): array => array_reverse(array_values(array_filter($ids,
            static fn (int $index): bool => $keep($index + 1), ARRAY_FILTER_USE_KEY)));

        $this->assertCount(25, $read([]));
        $this->assertCount(1, $read(['limit' => 1]));
        $this->assertCount(100, $read(['limit' => 101]));
        $this->assertSame($pick(static fn (int $n): bool => $n % 10 === 0), $read(['job_id' => self::FAST]));
        $this->assertSame($pick(static fn (int $n): bool => $n % 13 === 0), $read(['status' => 'failed']));
        $this->assertSame($pick(static fn (int $n): bool => $n === 130), $read(['status' => 'failed', 'job_id' => self::FAST]));

        $seen = [];
        $before = null;
        do {
            $page = $this->call('listRuns', ['limit' => 65] + ($before === null ? [] : ['before_id' => $before]));
            array_push($seen, ...array_column($page['runs'], 'id'));
            $before = $page['next_before_id'];
        } while ($before !== null);
        $this->assertSame(array_reverse($ids), $seen);
    }

    /** Catches a lookup by stored rows: a job whose plugin was removed keeps its rows and is still unknown. */
    public function testUnknownAndRemovedJobsAreRefused(): void
    {
        $this->sync();
        $this->pdo->exec("INSERT INTO foreman_state (job_id, plugin, next_due_at) VALUES ('gone.job', 'Gone', ".($this->now + 60).')');
        $this->logRun('gone.job', 'done');
        $before = $this->snapshot();
        foreach (['listRuns', 'runNow'] as $handler) {
            foreach (['gone.job', 'never.was', ''] as $id) {
                $this->assertRefused('/unknown job/i', $handler, $id);
            }
        }
        $this->assertSame($before, $this->snapshot());
    }

    // ── run_now ──────────────────────────────────────────────────────────────

    /** Catches a run inside the request, a job left for its old time, and a second request that queues a second run. */
    public function testRunNowQueuesOneRunForTheNextTick(): void
    {
        $this->seenByCron(0);
        $this->tick();
        $last = $this->latest(self::JOB);
        $this->now += 5;
        $this->assertFalse($this->container['foremanRunner']->hasDueJob());
        $other = $this->row(self::FAST);

        $expected = ['state' => 'queued', 'runner' => 'cron', 'last_run_id' => $last];
        $this->assertSame($expected, $this->call('runNow', ['job_id' => self::JOB]));
        $this->assertSame($last, $this->latest(self::JOB), 'The job ran inside the request');
        $this->assertSame($this->now, (int) $this->row(self::JOB)['next_due_at']);
        $this->now++;
        $this->assertSame($expected, $this->call('runNow', ['job_id' => self::JOB]));
        $this->assertSame($this->now - 1, (int) $this->row(self::JOB)['next_due_at'], 'A waiting job keeps its place');
        $this->assertSame($other, $this->row(self::FAST));

        $this->assertSame([self::JOB], array_column($this->tick(), 'job_id'));
        $this->assertSame([], $this->tick());
        $run = $this->call('listRuns', ['job_id' => self::JOB])['runs'][0];
        $this->assertGreaterThan($last, $run['id']);
        $this->assertSame(['cli', 'done'], [$run['trigger'], $run['status']]);
    }

    /** Catches a request on a fresh install that fails because no tick has stored the job yet. */
    public function testRunNowWorksBeforeTheFirstTick(): void
    {
        $this->assertSame(
            ['state' => 'queued', 'runner' => 'page_visit', 'last_run_id' => 0],
            $this->call('runNow', ['job_id' => 'foreman.prune'])
        );
        $this->assertContains('foreman.prune', array_column($this->tick(), 'job_id'));
    }

    /** Catches a due time written under a running job, and a last_run_id that the running job can never pass. */
    public function testRunNowDuringARunReportsTheRunningOne(): void
    {
        $this->sync();
        $first = $this->logRun(self::JOB, 'done');
        $asked = null;
        $this->during = function () use (&$asked): void {
            $before = $this->row(self::JOB);
            $asked = $this->call('runNow', ['job_id' => self::JOB]);
            $this->assertSame($before, $this->row(self::JOB));
        };
        $this->tick(self::JOB);
        $this->assertSame(['state' => 'running', 'runner' => 'page_visit', 'last_run_id' => $first], $asked);
        $this->assertGreaterThan($first, $this->latest(self::JOB));

        // After the finish the same request is a new run.
        $this->during = null;
        $this->now++;
        $again = $this->call('runNow', ['job_id' => self::JOB]);
        $this->assertSame(['queued', $this->latest(self::JOB)], [$again['state'], $again['last_run_id']]);
    }

    /** Catches a request lost between the run's finish and the end of its lease, which would then wait for ever. */
    public function testRunNowAsARunFinishesQueuesTheNextOne(): void
    {
        $this->sync();
        $asked = null;
        $log = new class($this->container, $this->clock(), function () use (&$asked): void {
            $asked = $this->call('runNow', ['job_id' => self::JOB]);
        }) extends RunLog {
            public function __construct($c, callable $clock, private Closure $finished)
            {
                parent::__construct($c, $clock);
            }

            public function finish(int $runId, string $status, string $summary, ?string $errorClass): void
            {
                parent::finish($runId, $status, $summary, $errorClass);
                ($this->finished)();
            }
        };
        (new \ReflectionProperty(Runner::class, 'log'))->setValue($this->container['foremanRunner'], $log);
        $this->tick(self::JOB);
        $this->assertSame(['queued', $this->latest(self::JOB)], [$asked['state'], $asked['last_run_id']]);
        $this->assertSame($this->now, (int) $this->row(self::JOB)['next_due_at']);
    }

    /** Catches a due time written while a plugin's own command holds the lease, and a lease that counts after it ran out. */
    public function testRunNowWhileAnotherCommandHoldsTheLease(): void
    {
        $this->sync();
        $this->state(self::JOB, ['lease_until' => $this->now, 'next_due_at' => $this->now + 60]);
        $this->assertSame('running', $this->call('runNow', ['job_id' => self::JOB])['state']);
        $this->assertSame($this->now + 60, (int) $this->row(self::JOB)['next_due_at']);
        $this->state(self::JOB, ['lease_until' => $this->now - 1]);
        $this->assertSame('queued', $this->call('runNow', ['job_id' => self::JOB])['state']);
        $this->assertSame($this->now, (int) $this->row(self::JOB)['next_due_at']);
    }

    /** Catches a disabled job, or the core cronjob nobody switched on, started by an agent. */
    public function testRunNowRefusesDisabledJobs(): void
    {
        $this->sync();
        $this->state(self::JOB, ['next_due_at' => $this->now + 60]);
        $this->container['foremanSettings']->setJobEnabled(self::JOB, false);
        $before = $this->snapshot();
        foreach ([self::JOB, 'core.cronjob'] as $id) {
            $this->assertRefused('/switched off.*person/i', 'runNow', $id);
        }
        $this->assertSame($before, $this->snapshot());
    }

    /** Catches a promise that nothing will keep, and a path in the message. */
    public function testRunNowRefusesWithoutARunner(): void
    {
        $this->sync();
        $this->state(self::JOB, ['next_due_at' => $this->now + 60]);
        $this->visits(false);
        $before = $this->snapshot();
        $this->assertRefused('/^[^\/]*php cli foreman:run[^\/]*$/', 'runNow', self::JOB);
        $this->assertSame($before, $this->snapshot());
    }

    /** Catches a host that is skipped, asked without a right to run, or believed when it refuses. */
    public function testRunNowAsksTheHost(): void
    {
        $this->sync();
        $this->state(self::JOB, ['next_due_at' => $this->now + 60]);
        $before = $this->snapshot();
        $asked = [];
        $this->host = ['run_job' => static function (string $id) use (&$asked): array {
            $asked[] = $id;

            return ['accepted' => true, 'ref' => 'private-ref'];
        }];
        $this->assertSame(['state' => 'queued', 'runner' => 'host', 'last_run_id' => 0], $this->call('runNow', ['job_id' => self::JOB]));
        $this->assertSame([self::JOB], $asked);
        $this->assertRefused('/switched off/', 'runNow', 'core.cronjob');
        $this->assertSame([self::JOB], $asked);

        foreach ([static fn (): array => ['accepted' => false], static fn (): array => ['accepted' => 1],
            static fn () => throw new RuntimeException('private host detail')] as $refusal) {
            $this->host = ['run_job' => $refusal];
            $this->assertRefused('/^The host could not queue the job\.$/', 'runNow', self::JOB);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertStringNotContainsString('private host detail', implode("\n", $this->messages));
    }

    /** Catches a running job handed to the host again: the host's run would find it busy and leave no run to wait for. */
    public function testRunNowDuringARunDoesNotAskTheHost(): void
    {
        $this->sync();
        $first = $this->logRun(self::JOB, 'done');
        $this->log()->start(self::JOB, 'cli');
        $this->state(self::JOB, ['lease_until' => $this->now + 60]);
        $asked = 0;
        $this->host = ['run_job' => static function () use (&$asked): array {
            $asked++;

            return ['accepted' => true];
        }];
        $this->assertSame(['state' => 'running', 'runner' => 'host', 'last_run_id' => $first], $this->call('runNow', ['job_id' => self::JOB]));
        $this->assertSame(0, $asked);
    }

    /** Catches a lost trace: the run itself is logged as cli or web, so this line alone names who asked. */
    public function testRunNowLogsWhoAsked(): void
    {
        $this->call('runNow', ['job_id' => self::JOB]);
        $this->assertContains('info Foreman: user 1 asked to run job "example.refresh" now (queued)', $this->messages);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function call(string $handler, array $args = []): array
    {
        $result = $this->plugin->getMcpHandlers()[$handler]($args);
        $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach (['Closure', 'SecretController', 'private-ref', '/var/www'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }

        return $result;
    }

    private function assertRefused(string $pattern, string $handler, string $jobId): void
    {
        try {
            $this->call($handler, ['job_id' => $jobId]);
        } catch (InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
            return;
        }
        $this->fail("$handler accepted $jobId");
    }

    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function clock(): Closure
    {
        return fn (): int => $this->now;
    }

    private function log(): RunLog
    {
        return new RunLog($this->container, $this->clock());
    }

    private function logRun(string $jobId, string $status): int
    {
        $id = $this->log()->start($jobId, 'cli');
        $this->log()->finish($id, $status, '', null);

        return $id;
    }

    private function latest(string $jobId): int
    {
        return (int) $this->pdo->query("SELECT MAX(id) FROM foreman_runs WHERE job_id = '$jobId'")->fetchColumn();
    }

    private function sync(): void
    {
        $this->container['foremanRegistry']->sync();
    }

    private function tick(?string $jobId = null): array
    {
        return $this->container['foremanRunner']->tick('cli', $this->now + 50, $jobId);
    }

    private function seenByCron(int $secondsAgo): void
    {
        $this->container['configModel']->save(['foreman_cli_last_seen' => (string) ($this->now - $secondsAgo)]);
    }

    /** Page visits need a web server that can finish the response first. */
    private function visits(bool $supported): void
    {
        $this->container->offsetUnset('foremanVisit');
        $this->container['foremanVisit'] = new Visit($this->container, finish: $supported ? static fn (): bool => true : null);
    }

    private function row(string $jobId): array
    {
        return $this->pdo->query("SELECT * FROM foreman_state WHERE job_id = '$jobId'")->fetch(PDO::FETCH_ASSOC);
    }

    private function state(string $jobId, array $values): void
    {
        $set = implode(', ', array_map(static fn (string $column): string => $column.' = ?', array_keys($values)));
        $this->pdo->prepare("UPDATE foreman_state SET $set WHERE job_id = ?")->execute([...array_values($values), $jobId]);
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['foreman_state' => 'job_id', 'foreman_runs' => 'id', 'settings' => '1'] as $table => $order) {
            $rows[$table] = $this->pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }

    private function signIn(?string $role): void
    {
        $_SESSION = $role === null ? [] : ['user' => ['id' => 1, 'username' => 'someone', 'role' => $role]];
        $this->container['logger'] = new class ($this->messages) extends AbstractLogger {
            public function __construct(private array &$messages)
            {
            }

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = $level.' '.$message;
            }
        };
    }
}
