<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Libraries\Plugins\BasePlugin;
use RuntimeException;

class TestThrowingPlugin extends BasePlugin
{
    public bool $installResult = true;
    public bool $installThrows = false;

    public function getPluginId(): string
    {
        return 'testthrowing';
    }

    public function getPluginName(): string
    {
        return 'Test Throwing Plugin';
    }

    public function getPluginDescription(): string
    {
        return 'Fixture plugin whose install can fail';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function registerEvents(): void
    {
    }

    public function getConfigView(): ?string
    {
        return null;
    }

    public function install(): bool
    {
        if ($this->installThrows) {
            throw new RuntimeException('install failed');
        }

        return $this->installResult;
    }
}
