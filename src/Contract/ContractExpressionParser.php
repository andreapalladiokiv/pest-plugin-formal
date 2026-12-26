<?php

declare(strict_types=1);

namespace Pest\Formal\Contract;

use Pest\Formal\Dsl\ParseException;
use Pest\Formal\Dsl\SymbolicExpressionParser;
use Pest\Formal\Expression\Expression;
use Pest\Formal\Expression\ExpressionType;
use Pest\Formal\Expression\SourceSpan;
use Pest\Formal\Expression\VariableEnvironment;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;

/**
 * Parses attribute contract expressions with the same typed expression model
 * as Pest closures, mapping every AST node back to its source location in the
 * PHP file containing the attribute string.
 *
 * @api
 */
final class ContractExpressionParser
{
    private const string PREFIX = '<?php return ';

    public function __construct(
        private readonly SymbolicExpressionParser $symbolic = new SymbolicExpressionParser(),
    ) {}

    public function parseString(
        string $expression,
        VariableEnvironment $environment,
        string $file,
        string $fileSource,
        int $contentStartOffset,
        ?ContractExpressionContext $context = null,
    ): Expression {
        $fallbackSpan = SourceSpan::fromOffsets(
            $file,
            $fileSource,
            $contentStartOffset,
            $contentStartOffset + max(0, strlen($expression) - 1),
        );

        if (trim($expression) === '') {
            throw new ParseException($fallbackSpan, 'Contract expression must not be empty.');
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        try {
            $statements = $parser->parse(self::PREFIX . $expression . ';');
        } catch (PhpParserError $error) {
            throw new ParseException($fallbackSpan, 'Unable to parse contract expression: ' . $error->getRawMessage());
        }

        if ($statements === null || count($statements) !== 1 || ! $statements[0] instanceof Return_ || $statements[0]->expr === null) {
            throw new ParseException($fallbackSpan, 'Contract expression must be a single PHP expression.');
        }

        $prefixLength = strlen(self::PREFIX);
        $expressionNode = $statements[0]->expr;
        $spanResolver = static function (Node $node) use ($file, $fileSource, $contentStartOffset, $prefixLength): SourceSpan {
            $start = $contentStartOffset + max(0, $node->getStartFilePos() - $prefixLength);
            $end = $contentStartOffset + max(0, $node->getEndFilePos() - $prefixLength);

            return SourceSpan::fromOffsets($file, $fileSource, $start, $end);
        };

        $parsed = $context === null
            ? $this->symbolic->parseNode($expressionNode, $environment, $spanResolver)
            : $this->symbolic->parseContractNode($expressionNode, $environment, $spanResolver, $context);

        if ($parsed->type() !== ExpressionType::Boolean) {
            throw new ParseException($parsed->span() ?? $fallbackSpan, 'Contract clause must evaluate to a Boolean expression.');
        }

        return $parsed;
    }
}
