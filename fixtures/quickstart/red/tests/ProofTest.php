<?php

declare(strict_types=1);

use function Pest\Formal\prove;

prove('Demo.ok')
    ->in(__DIR__ . '/../lean')
    ->expect('2 + 2 = 4');

prove('Demo.unfinished')
    ->in(__DIR__ . '/../lean')
    ->expect('1 + 1 = 2');

prove('Demo.missing')
    ->in(__DIR__ . '/../lean')
    ->expect('2 + 2 = 4');

prove('Demo.other')
    ->in(__DIR__ . '/../lean')
    ->expect('2 + 2 = 5');

prove('Broken.failed')
    ->in(__DIR__ . '/../broken-lean')
    ->expect('2 + 2 = 5');

it('ordinary tests remain unaffected by rejected proofs', function (): void {
    expect(true)->toBeTrue();
});
