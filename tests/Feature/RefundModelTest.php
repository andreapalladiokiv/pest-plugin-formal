<?php

declare(strict_types=1);

use Pest\Formal\Lean\LeanProject;
use Pest\Formal\Tests\Support\Tools;
use Pest\Formal\Verification\TheoremVerifier;
use Pest\Formal\Verification\VerificationStatus;

/**
 * @return list<string>
 */
uses()->group('lean');

function refundModelTheorems(): array
{
    return [
        'Formal.Refund.reachable_cap',
        'Formal.Refund.reachable_running_total_eq_sum',
        'Formal.Refund.full_refund_reachable',
        'Formal.Refund.declined_refund_reachable',
        'Formal.Refund.replay_agrees_with_live_accounting',
        'Formal.Refund.duplicate_id_is_declined',
        'Formal.Refund.invalid_amount_is_declined',
        'Formal.Refund.over_cap_is_declined',
        'Formal.Refund.missing_outcome_leaves_state',
        'Formal.Refund.gateway_decline_preserves_totals',
    ];
}

it('builds and verifies the Lean refund accounting theorems', function (string $declaration): void {
    $project = new LeanProject(
        directory: Tools::root(),
        module: 'Formal.Refund',
    );

    $result = (new TheoremVerifier())->verify($project, $declaration);

    expect($result->status)->toBe(VerificationStatus::Verified, $result->describe());
    expect($result->isVerified())->toBeTrue();
    expect($result->inspection?->kind->value)->toBe('theorem');
    expect($result->disallowedAxioms)->toBe([]);
    expect($result->inspection?->proposition)->not->toBe('');
})->with(refundModelTheorems());

it('exposes the cap, running-total, replay and reachability claims in Lean propositions', function (): void {
    $project = new LeanProject(Tools::root(), 'Formal.Refund');
    $verifier = new TheoremVerifier();

    $cap = $verifier->verify($project, 'Formal.Refund.reachable_cap');
    $total = $verifier->verify($project, 'Formal.Refund.reachable_running_total_eq_sum');
    $full = $verifier->verify($project, 'Formal.Refund.full_refund_reachable');
    $decline = $verifier->verify($project, 'Formal.Refund.declined_refund_reachable');
    $replay = $verifier->verify($project, 'Formal.Refund.replay_agrees_with_live_accounting');

    expect($cap->inspection?->proposition)->toContain('s.refunded ≤ s.captured');
    expect($total->inspection?->proposition)->toContain('sumProcessed');
    expect($full->inspection?->proposition)->toContain('fullRefundExample');
    expect($decline->inspection?->proposition)->toContain('declinedRefundExample');
    expect($replay->inspection?->proposition)->toContain('replayHistory');
    expect($replay->inspection?->proposition)->toContain('liveHistory');
});
