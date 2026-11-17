<?php

use App\Domain\Infra\SsmGateway;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Support\Sleep;

/** Gateway whose AWS clients answer from a queue of canned results instead of calling AWS. */
function mockedGateway(array $results): SsmGateway
{
    $handler = new MockHandler($results);

    return new class($handler) extends SsmGateway
    {
        public function __construct(private MockHandler $handler) {}

        protected function client(string $class, string $account, string $region): object
        {
            return new $class(['region' => $region, 'version' => 'latest', 'handler' => $this->handler, 'credentials' => ['key' => 'k', 'secret' => 's']]);
        }
    };
}

beforeEach(fn () => Sleep::fake());

it('runScript returns full stdout from GetCommandInvocation', function () {
    $gateway = mockedGateway([
        new Result(['Command' => ['CommandId' => '11111111-2222-3333-4444-555555555555']]),
        new Result(['CommandInvocations' => [['InstanceId' => 'i-a', 'Status' => 'Success']]]),
        new Result(['Status' => 'Success', 'StandardOutputContent' => str_repeat('x', 10000), 'StandardErrorContent' => '']),
    ]);

    $result = $gateway->runScript('acct', 'ap-northeast-1', 'AWS-RunShellScript', 'echo', ['i-a'], 'test');

    expect($result['i-a']['status'])->toBe('Success')
        ->and(strlen($result['i-a']['output']))->toBe(10000);
});

it('runScript marks unfinished instances Pending', function () {
    $gateway = mockedGateway([
        new Result(['Command' => ['CommandId' => '11111111-2222-3333-4444-555555555555']]),
        new Result(['CommandInvocations' => [['InstanceId' => 'i-a', 'Status' => 'InProgress']]]),
    ]);

    $result = $gateway->runScript('acct', 'ap-northeast-1', 'AWS-RunShellScript', 'echo', ['i-a'], 'test', waitSeconds: 0);

    expect($result)->toBe(['i-a' => ['status' => 'Pending', 'output' => '', 'error' => '等待逾時']]);
});

it('instances include ec2 state', function () {
    $gateway = mockedGateway([
        new Result(['InstanceInformationList' => [['InstanceId' => 'i-a', 'PingStatus' => 'Online']]]),
        new Result(['Reservations' => [['Instances' => [['InstanceId' => 'i-a', 'InstanceType' => 't3.micro', 'State' => ['Name' => 'stopped']]]]]]),
    ]);

    $rows = $gateway->instances('acct', 'ap-northeast-1');

    expect($rows[0]['state'])->toBe('stopped');
});

it('runScript records a per-instance fetch failure and keeps the other results', function () {
    $gateway = mockedGateway([
        new Result(['Command' => ['CommandId' => '11111111-2222-3333-4444-555555555555']]),
        new Result(['CommandInvocations' => [['InstanceId' => 'i-a', 'Status' => 'Success'], ['InstanceId' => 'i-b', 'Status' => 'Success']]]),
        fn (CommandInterface $cmd) => new AwsException('boom', $cmd, ['code' => 'InvocationDoesNotExist', 'message' => 'no such invocation']),
        new Result(['Status' => 'Success', 'StandardOutputContent' => 'ok', 'StandardErrorContent' => '']),
    ]);

    $result = $gateway->runScript('acct', 'ap-northeast-1', 'AWS-RunShellScript', 'echo', ['i-a', 'i-b'], 'test');

    expect($result['i-a'])->toBe(['status' => 'Failed', 'output' => '', 'error' => 'no such invocation'])
        ->and($result['i-b']['output'])->toBe('ok');
});

it('runScript falls back to StatusDetails when a failed invocation has no stderr', function () {
    $gateway = mockedGateway([
        new Result(['Command' => ['CommandId' => '11111111-2222-3333-4444-555555555555']]),
        new Result(['CommandInvocations' => [['InstanceId' => 'i-a', 'Status' => 'Failed', 'StatusDetails' => 'Failed']]]),
        new Result(['Status' => 'Failed', 'StatusDetails' => 'ExecutionTimedOut', 'StandardOutputContent' => '', 'StandardErrorContent' => '']),
    ]);

    $result = $gateway->runScript('acct', 'ap-northeast-1', 'AWS-RunShellScript', 'echo', ['i-a'], 'test');

    expect($result['i-a'])->toBe(['status' => 'Failed', 'output' => '', 'error' => 'ExecutionTimedOut']);
});
