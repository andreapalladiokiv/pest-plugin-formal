<?php

declare(strict_types=1);

namespace Pest\Formal\SelfVerification;

use InvalidArgumentException;
use JsonException;

/**
 * Samples exported from the Lean self-verification model.
  * @api
 */
final readonly class SelfVerificationFixture
{
    public const string FORMAT = 'pest-formal-self-verification';

    public const int VERSION = 1;

    /**
     * @param  list<SelfVerificationTranslationSample>  $translationSamples
     * @param  list<SelfVerificationReportingSample>  $reportingSamples
     */
    public function __construct(
        public int $version,
        public array $translationSamples,
        public array $reportingSamples,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['format', 'version', 'translationSamples', 'reportingSamples'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Missing self-verification fixture field: {$key}.");
            }
        }

        if ($data['format'] !== self::FORMAT) {
            throw new InvalidArgumentException('Unsupported self-verification fixture format.');
        }

        if (! is_int($data['version']) || $data['version'] !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported self-verification fixture version.');
        }

        if (! is_array($data['translationSamples']) || ! is_array($data['reportingSamples'])) {
            throw new InvalidArgumentException('Self-verification fixture samples must be arrays.');
        }

        $translations = [];

        foreach ($data['translationSamples'] as $index => $sample) {
            if (! is_array($sample)) {
                throw new InvalidArgumentException("Malformed translation sample at index {$index}.");
            }

            $translations[] = SelfVerificationTranslationSample::fromArray($sample);
        }

        $reporting = [];

        foreach ($data['reportingSamples'] as $index => $sample) {
            if (! is_array($sample)) {
                throw new InvalidArgumentException("Malformed reporting sample at index {$index}.");
            }

            $reporting[] = SelfVerificationReportingSample::fromArray($sample);
        }

        if ($translations === [] || $reporting === []) {
            throw new InvalidArgumentException('Self-verification fixture requires translation and reporting samples.');
        }

        return new self($data['version'], $translations, $reporting);
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid self-verification fixture JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Self-verification fixture JSON must contain an object.');
        }

        return self::fromArray($decoded);
    }
}
