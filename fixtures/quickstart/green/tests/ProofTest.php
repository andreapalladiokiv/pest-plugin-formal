<?php

declare(strict_types=1);

use function Pest\Formal\prove;

prove('Demo.cap')
    ->in(__DIR__ . '/../lean')
    ->expect('2 + 2 = 4')
    ->timeout(120);

prove('Demo.addZero', '0 + 5 = 5')
    ->in(__DIR__ . '/../lean')
    ->module('Demo');

it('runs ordinary Pest tests alongside proof checks', function (): void {
    expect(2 + 2)->toBe(4);
});
