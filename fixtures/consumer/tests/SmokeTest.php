<?php

declare(strict_types=1);

it('loads the registered Pest Formal plugin in a clean consumer project', function (): void {
    expect(class_exists(\Pest\Formal\Plugin::class))->toBeTrue();

    $pluginsFile = dirname(__DIR__) . '/vendor/pest-plugins.json';
    expect(file_exists($pluginsFile))->toBeTrue();

    /** @var array<int, string> $plugins */
    $plugins = json_decode((string) file_get_contents($pluginsFile), true, 512, JSON_THROW_ON_ERROR);

    expect($plugins)->toContain(\Pest\Formal\Plugin::class);
});

it('exposes the documented Pest Formal functions without Lean', function (): void {
    expect(function_exists('Pest\\Formal\\prove'))->toBeTrue();
    expect(function_exists('Pest\\Formal\\integer'))->toBeTrue();
    expect(function_exists('Pest\\Formal\\boolean'))->toBeTrue();
    expect(function_exists('Pest\\Formal\\finiteEnum'))->toBeTrue();
    expect(function_exists('Pest\\Formal\\conform'))->toBeTrue();
    expect(function_exists('Pest\\Formal\\counterexample'))->toBeTrue();
    expect(function_exists('Pest\\Formal\\checkContract'))->toBeTrue();
});
