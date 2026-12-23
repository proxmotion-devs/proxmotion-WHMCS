<?php

namespace Proxmotion\Whmcs\Tests;

use Proxmotion\Whmcs\ServiceStore;

/**
 * The WHMCS data the addon hooks read, in memory.
 */
class FakeServiceStore implements ServiceStore
{
    /** @var array<string, mixed>|null */
    public $params;

    /** @var array<int, array<int, int>> serviceId => [serviceAddonId => addonId] */
    public $activeAddons = [];

    /** @var list<array{message: string, userid: int}> */
    public $logged = [];

    public function moduleParams(int $serviceId): ?array
    {
        return $this->params;
    }

    public function activeAddonIds(int $serviceId, int $excludingServiceAddonId = 0): array
    {
        $addons = isset($this->activeAddons[$serviceId]) ? $this->activeAddons[$serviceId] : [];

        if ($excludingServiceAddonId > 0) {
            unset($addons[$excludingServiceAddonId]);
        }

        return $addons;
    }

    public function log(string $message, int $userId): void
    {
        $this->logged[] = ['message' => $message, 'userid' => $userId];
    }
}
