<?php

namespace Kanboard\Plugin\ForemanProbe;

use Kanboard\Core\Plugin\Base;
use RuntimeException;

/** Two jobs for mcp.sh: one notes the trigger it got, one always throws. */
class Plugin extends Base
{
    public function initialize(): void
    {
        $this->hook->on('foreman:jobs', static fn (): array => [[
            'id' => 'probe.ok', 'plugin' => 'ForemanProbe', 'title' => 'Probe', 'interval' => 86400,
            'run' => static fn (int $deadline, string $trigger): array => ['status' => 'done', 'summary' => 'got '.$trigger],
        ], [
            'id' => 'probe.fail', 'plugin' => 'ForemanProbe', 'title' => 'Failing probe', 'interval' => 86400,
            'run' => static fn () => throw new RuntimeException('private exception message'),
        ]]);
    }

    public function getPluginName(): string
    {
        return 'ForemanProbe';
    }

    public function getPluginVersion(): string
    {
        return '1.0.0';
    }
}
