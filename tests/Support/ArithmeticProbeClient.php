<?php

declare(strict_types=1);

namespace Pest\Formal\Tests\Support;

use JsonException;
use RuntimeException;

final class ArithmeticProbeClient
{
    /**
     * @param  list<array{operation: string, left: string, right: string}>  $cases
     * @return list<array<string, mixed>>
     */
    public static function run(array $cases): array
    {
        $directory = Tools::buildDirectory('arithmetic-probe');
        $input = $directory . '/cases-' . substr(hash('sha256', json_encode($cases, JSON_THROW_ON_ERROR)), 0, 12) . '.json';
        file_put_contents($input, json_encode($cases, JSON_THROW_ON_ERROR));
        $result = Tools::run(
            [PHP_BINARY, Tools::root() . '/fixtures/php-semantics/arithmetic-probe.php', $input],
            Tools::root(),
            60,
        );

        if ($result->getExitCode() !== 0) {
            throw new RuntimeException('Arithmetic probe failed: ' . $result->getOutput() . $result->getErrorOutput());
        }

        try {
            $decoded = json_decode($result->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Arithmetic probe returned invalid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new RuntimeException('Arithmetic probe returned an unexpected payload.');
        }

        return $decoded;
    }
}
