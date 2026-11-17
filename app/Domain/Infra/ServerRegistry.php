<?php

namespace App\Domain\Infra;

use App\Models\Server;
use Illuminate\Support\Collection;

/**
 * Mirrors the nodes SSM lists for one account/region into the `servers` table.
 */
class ServerRegistry
{
    /**
     * Upsert the given nodes (as returned by {@see SsmGateway::instances()}) and mark every other server of the
     * same account and region inactive.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return Collection<string, Server> keyed by instance id
     */
    public function sync(string $account, string $region, array $nodes): Collection
    {
        $servers = collect($nodes)->mapWithKeys(fn (array $node): array => [$node['instance_id'] => Server::query()->updateOrCreate(
            ['instance_id' => $node['instance_id']],
            [
                ...collect($node)->except(['instance_id', 'state'])->all(),
                'account' => $account,
                'region' => $region,
                'is_active' => true,
                'last_seen_at' => now(),
            ],
        )]);

        Server::query()
            ->where('account', $account)
            ->where('region', $region)
            ->whereNotIn('instance_id', $servers->keys())
            ->update(['is_active' => false]);

        return $servers;
    }
}
