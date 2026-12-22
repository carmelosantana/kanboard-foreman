<?php

namespace Kanboard\Plugin\Foreman;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Foreman\Console\RunCommand;
use Kanboard\Plugin\Foreman\Model\Foreman;
use Kanboard\Plugin\Foreman\Model\Health;
use Kanboard\Plugin\Foreman\Model\McpJobs;
use Kanboard\Plugin\Foreman\Model\Registry;
use Kanboard\Plugin\Foreman\Model\RunLog;
use Kanboard\Plugin\Foreman\Model\Runner;
use Kanboard\Plugin\Foreman\Model\Settings;
use Kanboard\Plugin\Foreman\Trigger\Visit;
use Pimple\Container;
use Throwable;

class Plugin extends Base
{
    public function initialize(): void
    {
        $this->container['foreman'] = static fn (Container $c): Foreman => new Foreman($c);
        $this->container['foremanSettings'] = static fn (Container $c): Settings => new Settings($c, 'time');
        $this->container['foremanRegistry'] = static fn (Container $c): Registry =>
            new Registry($c, 'time', static fn (): bool => $c['foremanSettings']->coreCronjobEnabled());
        $this->container['foremanRunner'] = static fn (Container $c): Runner => new Runner($c, 'time');
        $this->container['foremanRunLog'] = static fn (Container $c): RunLog => new RunLog($c, 'time');
        $this->container['foremanVisit'] = static fn (Container $c): Visit => new Visit($c);
        $this->container['foremanHealth'] = static fn (Container $c): Health => new Health($c, 'time');
        if (isset($this->container['cli'])) {
            $this->container['cli']->add(new RunCommand($this->container));
        }
        $routes = [
            'index' => 'foreman/jobs',
            'runs' => 'foreman/jobs/runs',
            'run' => 'foreman/jobs/run',
            'toggle' => 'foreman/jobs/toggle',
            'save' => 'foreman/jobs/save',
        ];
        if (isset($this->container['route'])) {
            foreach ($routes as $action => $path) {
                $this->route->addRoute($path, 'JobsController', $action, 'Foreman');
            }
        }
        if (isset($this->container['applicationAccessMap'])) {
            $this->applicationAccessMap->add('JobsController', array_keys($routes), Role::APP_ADMIN);
        }
        if (isset($this->container['hook'])) {
            $this->hook->on('template:config:sidebar', ['template' => 'Foreman:config/sidebar']);
            $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
                $controller === 'JobsController' && $plugin === 'Foreman' ? ['settings'] : []
            );
            if ($this->isJobsRequest($routes)) {
                $this->hook->on('template:layout:css', ['template' => 'plugins/Foreman/Assets/css/foreman.css']);
            }
            $this->hook->on('template:layout:top', [
                'template' => 'Foreman:layout/top',
                'callable' => function (): array {
                    try {
                        $this->container['foremanVisit']->arm();
                    } catch (Throwable $e) {
                        $this->logger->error('Foreman: could not arm visit ('.get_class($e).')');
                    }

                    if ($this->userSession->isAdmin()) {
                        try {
                            return ['foremanHealth' => $this->foremanHealth->summary()];
                        } catch (Throwable $e) {
                            $this->logger->error('Foreman: could not read job health ('.get_class($e).')');
                        }
                    }

                    return [];
                },
            ]);
        }
    }

    /** Called by McpServer 0.7.0 and later for the tools in mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        $jobs = new McpJobs($this->container);

        return [
            'listJobs' => $jobs->listJobs(...),
            'listRuns' => $jobs->listRuns(...),
            'runNow' => $jobs->runNow(...),
        ];
    }

    private function isJobsRequest(array $routes): bool
    {
        if (!isset($this->container['request'], $this->container['router'], $this->container['route'])) {
            return false;
        }

        // Plugin initialization precedes the router's dispatch.
        $controller = $this->request->getStringParam('controller');
        if ($controller !== '') {
            $plugin = $this->request->getStringParam('plugin');

            return in_array($controller, ['JobsController', 'jobsController'], true)
                && in_array($plugin, ['Foreman', 'foreman'], true);
        }

        return $this->route->findUrl('JobsController', 'index', [], 'Foreman') !== ''
            && in_array($this->router->getPath(), $routes, true);
    }

    public function getPluginName(): string
    {
        return 'Foreman';
    }

    public function getPluginDescription(): string
    {
        return 'Foreman is one small plugin that runs every suite job from one crontab line.';
    }

    public function getPluginVersion(): string
    {
        return '1.2.1';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-foreman';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
