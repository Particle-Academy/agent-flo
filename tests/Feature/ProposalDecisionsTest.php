<?php

declare(strict_types=1);

use AgentFlo\AgentFlo;
use AgentFlo\Authorization\Authorizer;
use AgentFlo\Authorization\CallbackAuthorizer;
use AgentFlo\FloScope;
use AgentFlo\Proposals\Proposal;
use AgentFlo\Refused;
use AgentFlo\Store\FlowStore;
use AgentFlo\Store\InMemoryStore;
use AgentFlo\Store\RunStore;

/** One open proposal for a new flow: [flo, store, proposal id]. */
function openProposal(): array
{
    $app = floApp();
    $store = new InMemoryStore;
    $app->instance(FlowStore::class, $store);
    $app->instance(RunStore::class, $store);
    $flo = app(AgentFlo::class);
    $d = $flo->delegate(scopeA());
    floTool($d, 'import_workflow', ['workflow_id' => 'new', 'schema' => sampleSchema()]);

    return [$flo, $store, floTool($d, 'flo_propose', ['workflow_id' => 'new'])['proposalId']];
}

function refusal(Closure $call): ?string
{
    try {
        $call();
    } catch (Refused $refused) {
        return $refused->reason;
    }

    return null;
}

/** How many flows the tenant's store holds, counted by asking for each id it could have given. */
function flowCount(InMemoryStore $store): int
{
    return count(array_filter(range(1, 5), fn (int $n): bool => $store->find(scopeA(), 'flow_'.$n) !== null));
}

it('refuses to reject an approved proposal, and keeps the approval on record', function (): void {
    [$flo, , $p] = openProposal();
    $approved = $flo->proposals()->approve($p, scopeA());

    expect(refusal(fn () => $flo->proposals()->reject($p, FloScope::person('eve', 'acme'))))->toBe('not_open')
        ->and($flo->proposals()->find($p, scopeA()))->toEqual($approved)
        ->and($approved->status)->toBe(Proposal::APPROVED);
});

it('refuses to approve a rejected proposal, and writes nothing', function (): void {
    [$flo, $store, $p] = openProposal();
    expect($flo->proposals()->reject($p, scopeA())->status)->toBe(Proposal::REJECTED);

    expect(refusal(fn () => $flo->proposals()->approve($p, scopeA())))->toBe('not_open')
        ->and($flo->proposals()->find($p, scopeA())->status)->toBe(Proposal::REJECTED)
        ->and(flowCount($store))->toBe(0);
});

it('refuses a second approval and a second rejection', function (): void {
    [$flo, $store, $p] = openProposal();
    $flo->proposals()->approve($p, scopeA());
    expect(refusal(fn () => $flo->proposals()->approve($p, scopeA())))->toBe('not_open')
        ->and(flowCount($store))->toBe(1);

    [$flo, , $p] = openProposal();
    $flo->proposals()->reject($p, scopeA());
    expect(refusal(fn () => $flo->proposals()->reject($p, scopeA())))->toBe('not_open');
});

// The other decision lands after this approval read the proposal as open and
// before it writes: the authorizer is asked at exactly that point.
it('lets only one of two competing decisions through', function (string $other, string $status, int $flows): void {
    [$flo, $store, $p] = openProposal();
    $raced = false;
    app()->instance(Authorizer::class, new CallbackAuthorizer(function () use (&$raced, $flo, $p, $other): bool {
        if (! $raced) {
            $raced = true;
            $flo->proposals()->{$other}($p, FloScope::person('eve', 'acme'));
        }

        return true;
    }));

    expect(refusal(fn () => $flo->proposals()->approve($p, scopeA())))->toBe('not_open')
        ->and($raced)->toBeTrue()
        ->and($flo->proposals()->find($p, scopeA())->status)->toBe($status)
        ->and(flowCount($store))->toBe($flows);
})->with([
    'approved meanwhile' => ['approve', Proposal::APPROVED, 1],
    'rejected meanwhile' => ['reject', Proposal::REJECTED, 0],
]);

it('stays open when the store fails while an approval is being written', function (): void {
    [$flo, , $p] = openProposal();
    app()->instance(FlowStore::class, new class extends InMemoryStore
    {
        public function create(FloScope $scope, array $schema): \AgentFlo\Store\FlowRecord
        {
            throw new RuntimeException('disk full');
        }
    });

    expect(fn () => $flo->proposals()->approve($p, scopeA()))->toThrow(RuntimeException::class, 'disk full')
        ->and($flo->proposals()->find($p, scopeA())->status)->toBe(Proposal::OPEN);
});
