<?php

declare(strict_types=1);

namespace Example\Ledger;

use InvalidArgumentException;

final readonly class LedgerReplayer
{
    public function __construct(private Ledger $ledger = new Ledger()) {}

    /**
     * @param  list<LedgerStep>  $steps
     */
    public function execute(LedgerState $initial, array $steps): LedgerPath
    {
        $state = $initial;
        $results = [];

        foreach ($steps as $step) {
            $result = $this->ledger->post($state, $step->id, $step->source, $step->destination, $step->amount);
            $state = $result->state;
            $results[] = $result;
        }

        return new LedgerPath($initial, $results);
    }

    /**
     * @param  list<LedgerStep>  $steps
     */
    public function fullReplay(array $steps, ?LedgerState $initial = null): LedgerPath
    {
        return $this->execute($initial ?? LedgerState::initial(), $steps);
    }

    /**
     * @param  list<LedgerStep>  $suffix
     */
    public function fromSnapshot(LedgerSnapshot $snapshot, array $suffix): LedgerPath
    {
        return $this->execute($snapshot->restore(), $suffix);
    }

    /**
     * @param  list<LedgerStep>  $steps
     */
    public function atSplit(array $steps, int $split, ?LedgerState $initial = null): LedgerSplitReplay
    {
        $steps = array_values($steps);

        if ($split < 0 || $split > count($steps)) {
            throw new InvalidArgumentException("Split {$split} is outside 0.." . count($steps) . '.');
        }

        $initial ??= LedgerState::initial();
        $prefix = $this->execute($initial, array_slice($steps, 0, $split));
        $snapshot = LedgerSnapshot::capture($prefix->finalState());
        $restored = $snapshot->restore();
        $suffix = $this->execute($restored, array_slice($steps, $split));

        return new LedgerSplitReplay($split, $prefix, $snapshot, $restored, $suffix);
    }
}
