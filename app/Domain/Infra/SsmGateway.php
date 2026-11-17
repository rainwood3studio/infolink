<?php

namespace App\Domain\Infra;

use Aws\Ec2\Ec2Client;
use Aws\Exception\AwsException;
use Aws\Ssm\SsmClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Thin wrapper over the AWS SDK for the calls the disk collector needs; credentials come from the named profile in
 * the shared credentials file (in docker: `~/.aws` mounted read-only at `/aws`).
 */
class SsmGateway
{
    /** Invocation statuses that will not change any more. */
    public const array TERMINAL_STATUSES = ['Success', 'Failed', 'TimedOut', 'Cancelled', 'Undeliverable', 'Terminated', 'DeliveryTimedOut', 'ExecutionTimedOut', 'AccessDenied'];

    /** SendCommand accepts at most this many instance ids per call. */
    public const int MAX_TARGETS_PER_COMMAND = 50;

    public const int COMMAND_WAIT_SECONDS = 90;

    /**
     * Read-only disk usage commands per SSM platform type. Pseudo/overlay/boot filesystems are excluded on Linux.
     */
    public const array DISK_COMMANDS = [
        'Linux' => [
            'document' => 'AWS-RunShellScript',
            'command' => 'df -PT -B1 -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs -x vfat -x fuse.lxcfs 2>/dev/null; true',
        ],
        'Windows' => [
            'document' => 'AWS-RunPowerShellScript',
            'command' => 'Get-CimInstance Win32_LogicalDisk -Filter "DriveType=3" | ForEach-Object { "{0}|{1}|{2}|{3}" -f $_.DeviceID, $_.FileSystem, $_.Size, $_.FreeSpace }',
        ],
    ];

    /**
     * `services.ssm.targets` ("profile@region,profile@region") as a list.
     *
     * @return list<array{account:string, region:string}>
     */
    public function targets(): array
    {
        return collect(explode(',', (string) config('services.ssm.targets')))
            ->map(fn (string $target): string => trim($target))
            ->filter()
            ->map(function (string $target): array {
                [$account, $region] = array_pad(explode('@', $target, 2), 2, null);

                return ['account' => $account, 'region' => $region ?: 'ap-northeast-1'];
            })
            ->values()
            ->all();
    }

    /**
     * Every SSM managed node in the account/region, with its EC2 Name tag and type when it is an EC2 instance.
     *
     * @return list<array{instance_id:string, computer_name:?string, platform:?string, platform_name:?string, ping_status:?string, name:?string, instance_type:?string, state:?string}>
     */
    public function instances(string $account, string $region): array
    {
        $nodes = [];

        foreach ($this->client(SsmClient::class, $account, $region)->getPaginator('DescribeInstanceInformation') as $page) {
            foreach ($page['InstanceInformationList'] ?? [] as $info) {
                $nodes[$info['InstanceId']] = [
                    'instance_id' => $info['InstanceId'],
                    'computer_name' => $info['ComputerName'] ?? null,
                    'platform' => $info['PlatformType'] ?? null,
                    'platform_name' => $info['PlatformName'] ?? null,
                    'ping_status' => $info['PingStatus'] ?? null,
                    'name' => null,
                    'instance_type' => null,
                    'state' => null,
                ];
            }
        }

        $ec2Ids = array_values(array_filter(array_keys($nodes), fn (string $id): bool => str_starts_with($id, 'i-')));

        foreach (array_chunk($ec2Ids, 100) as $chunk) {
            $result = $this->client(Ec2Client::class, $account, $region)->describeInstances(['InstanceIds' => $chunk]);

            foreach ($result['Reservations'] ?? [] as $reservation) {
                foreach ($reservation['Instances'] ?? [] as $instance) {
                    $name = collect($instance['Tags'] ?? [])->firstWhere('Key', 'Name')['Value'] ?? null;
                    $nodes[$instance['InstanceId']]['name'] = $name;
                    $nodes[$instance['InstanceId']]['instance_type'] = $instance['InstanceType'] ?? null;
                    $nodes[$instance['InstanceId']]['state'] = $instance['State']['Name'] ?? null;
                }
            }
        }

        return array_values($nodes);
    }

    /**
     * Run the platform's disk command on the given nodes and wait for the results.
     * Nodes that have not finished within {@see self::COMMAND_WAIT_SECONDS} come back as `Pending`.
     *
     * @param  list<string>  $instanceIds
     * @return array<string, array{status:string, output:string, error:string}> keyed by instance id
     */
    public function runDiskCommand(string $account, string $region, string $platform, array $instanceIds): array
    {
        $spec = self::DISK_COMMANDS[$platform] ?? throw new RuntimeException("Unsupported platform {$platform}");

        return $this->runScript($account, $region, $spec['document'], $spec['command'], $instanceIds, 'infolink: disk usage (read-only)', 30, self::COMMAND_WAIT_SECONDS);
    }

    /**
     * Run a script on the given nodes via Run Command and wait for the results. Output is read with
     * GetCommandInvocation (one call per finished instance) because ListCommandInvocations truncates it.
     * Nodes that have not finished within `$waitSeconds` come back as `Pending`.
     *
     * @param  list<string>  $instanceIds
     * @return array<string, array{status:string, output:string, error:string}> keyed by instance id
     */
    public function runScript(string $account, string $region, string $document, string $script, array $instanceIds, string $comment, int $executionTimeout = 60, int $waitSeconds = 120): array
    {
        $client = $this->client(SsmClient::class, $account, $region);
        $results = [];

        foreach (array_chunk($instanceIds, self::MAX_TARGETS_PER_COMMAND) as $chunk) {
            $commandId = $client->sendCommand([
                'DocumentName' => $document,
                'InstanceIds' => $chunk,
                'Comment' => $comment,
                'TimeoutSeconds' => 120,
                'Parameters' => ['commands' => [$script], 'executionTimeout' => [(string) $executionTimeout]],
            ])['Command']['CommandId'];

            $results += $this->awaitInvocations($client, $commandId, $chunk, $waitSeconds);
        }

        return $results;
    }

    /**
     * @param  list<string>  $instanceIds
     * @return array<string, array{status:string, output:string, error:string}>
     */
    private function awaitInvocations(SsmClient $client, string $commandId, array $instanceIds, int $waitSeconds): array
    {
        $deadline = Carbon::now()->addSeconds($waitSeconds);
        $statuses = [];

        do {
            Sleep::for(2)->seconds();

            foreach ($client->getPaginator('ListCommandInvocations', ['CommandId' => $commandId]) as $page) {
                foreach ($page['CommandInvocations'] ?? [] as $invocation) {
                    $statuses[$invocation['InstanceId']] = [
                        'status' => $invocation['Status'],
                        'detail' => (string) ($invocation['StatusDetails'] ?? ''),
                    ];
                }
            }

            $pending = array_filter($instanceIds, fn (string $id): bool => ! in_array($statuses[$id]['status'] ?? null, self::TERMINAL_STATUSES, true));
        } while ($pending !== [] && Carbon::now()->lt($deadline));

        $results = [];

        foreach ($instanceIds as $id) {
            $status = $statuses[$id]['status'] ?? null;

            if (! in_array($status, self::TERMINAL_STATUSES, true)) {
                $results[$id] = ['status' => 'Pending', 'output' => '', 'error' => '等待逾時'];
            } elseif (in_array($status, ['Success', 'Failed'], true)) {
                try {
                    $invocation = $client->getCommandInvocation(['CommandId' => $commandId, 'InstanceId' => $id]);
                    $results[$id] = [
                        'status' => $status,
                        'output' => (string) ($invocation['StandardOutputContent'] ?? ''),
                        'error' => $status === 'Failed' && trim((string) ($invocation['StandardErrorContent'] ?? '')) === ''
                            ? (string) ($invocation['StatusDetails'] ?? $statuses[$id]['detail'])
                            : (string) ($invocation['StandardErrorContent'] ?? ''),
                    ];
                } catch (AwsException $e) {
                    $results[$id] = ['status' => 'Failed', 'output' => '', 'error' => $e->getAwsErrorMessage() ?? $e->getMessage()];
                }
            } else {
                $results[$id] = ['status' => $status, 'output' => '', 'error' => $statuses[$id]['detail']];
            }
        }

        return $results;
    }

    /**
     * AWS client factory; a seam so tests can inject a MockHandler.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected function client(string $class, string $account, string $region): object
    {
        return new $class(['profile' => $account, 'region' => $region, 'version' => 'latest']);
    }
}
