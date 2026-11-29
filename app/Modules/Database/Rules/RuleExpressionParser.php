<?php

namespace App\Modules\Database\Rules;

use InvalidArgumentException;

/**
 * Safe, bounded recursive-descent parser for Zenbase Collection Security Rules.
 *
 * Grammar (lowest to highest precedence):
 *   expr       := or_expr
 *   or_expr    := and_expr ( '||' and_expr )*
 *   and_expr   := not_expr ( '&&' not_expr )*
 *   not_expr   := '!' not_expr | comparison
 *   comparison := primary ( ('==' | '!=' | '>' | '>=' | '<' | '<=' | 'in' | 'contains') primary )?
 *   primary    := '(' expr ')' | literal | array_literal | path
 */
class RuleExpressionParser
{
    public const MAX_EXPRESSION_LENGTH = 512;

    public const MAX_TOKENS = 128;

    public const MAX_AST_DEPTH = 12;

    /**
     * @var array<int, string>
     */
    public const ALLOWED_ROOTS = ['auth', 'doc', 'input', 'changed'];

    /**
     * Allowed root variables per CRUD operation.
     *
     * @var array<string, array<int, string>>
     */
    public const OPERATION_ALLOWED_ROOTS = [
        'list' => ['auth', 'doc'],
        'get' => ['auth', 'doc'],
        'create' => ['auth', 'input'],
        'update' => ['auth', 'doc', 'input', 'changed'],
        'delete' => ['auth', 'doc'],
    ];

    /**
     * @var array<int, array{type: string, value: mixed, pos: int}>
     */
    private array $tokens = [];

    private int $cursor = 0;

    /**
     * Parse and validate a rule expression into an AST array.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function parse(string $expression, ?string $operation = null): array
    {
        $trimmed = trim($expression);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Une expression de règle ne peut pas être vide.');
        }

        if (strlen($trimmed) > self::MAX_EXPRESSION_LENGTH) {
            throw new InvalidArgumentException(
                'Expression de règle trop longue (maximum '.self::MAX_EXPRESSION_LENGTH.' caractères).',
            );
        }

        $this->tokens = $this->tokenize($trimmed);
        $this->cursor = 0;

        if (count($this->tokens) > self::MAX_TOKENS) {
            throw new InvalidArgumentException(
                'Expression de règle trop complexe (maximum '.self::MAX_TOKENS.' jetons).',
            );
        }

        $ast = $this->parseOr(0);

        if (! $this->isAtEnd()) {
            $unexpected = $this->peek();
            throw new InvalidArgumentException(
                "Jeton inattendu « {$unexpected['value']} » à la position {$unexpected['pos']}.",
            );
        }

        if ($operation !== null) {
            $this->validateRootsForOperation($ast, $operation);
        }

        return $ast;
    }

    /**
     * Tokenize the input expression into a flat token stream.
     *
     * @return array<int, array{type: string, value: mixed, pos: int}>
     */
    private function tokenize(string $input): array
    {
        $tokens = [];
        $length = strlen($input);
        $i = 0;

        while ($i < $length) {
            $char = $input[$i];

            if (ctype_space($char)) {
                $i++;

                continue;
            }

            // Two-character operators
            $two = $i + 1 < $length ? substr($input, $i, 2) : '';
            if (in_array($two, ['&&', '||', '==', '!=', '>=', '<='], true)) {
                $tokens[] = ['type' => 'op', 'value' => $two, 'pos' => $i];
                $i += 2;

                continue;
            }

            // Single-character punctuation & operators
            if (in_array($char, ['!', '>', '<', '(', ')', '[', ']', ',', '.'], true)) {
                $type = match ($char) {
                    '!', '>', '<' => 'op',
                    '(' => 'lparen',
                    ')' => 'rparen',
                    '[' => 'lbracket',
                    ']' => 'rbracket',
                    ',' => 'comma',
                    '.' => 'dot',
                };
                $tokens[] = ['type' => $type, 'value' => $char, 'pos' => $i];
                $i++;

                continue;
            }

            // Quoted strings ('...' or "...")
            if ($char === "'" || $char === '"') {
                $quote = $char;
                $start = $i;
                $i++;
                $buffer = '';
                $closed = false;

                while ($i < $length) {
                    $c = $input[$i];
                    if ($c === '\\' && $i + 1 < $length) {
                        $next = $input[$i + 1];
                        $buffer .= match ($next) {
                            'n' => "\n",
                            't' => "\t",
                            '\\' => '\\',
                            "'" => "'",
                            '"' => '"',
                            default => $next,
                        };
                        $i += 2;

                        continue;
                    }

                    if ($c === $quote) {
                        $closed = true;
                        $i++;
                        break;
                    }

                    $buffer .= $c;
                    $i++;
                }

                if (! $closed) {
                    throw new InvalidArgumentException("Chaîne de caractères non fermée à la position {$start}.");
                }

                $tokens[] = ['type' => 'string', 'value' => $buffer, 'pos' => $start];

                continue;
            }

            // Numbers (integers or floats, optional leading minus when unary before digit)
            if (ctype_digit($char) || ($char === '-' && $i + 1 < $length && ctype_digit($input[$i + 1]))) {
                $start = $i;
                $hasDot = false;
                if ($char === '-') {
                    $i++;
                }

                while ($i < $length) {
                    $c = $input[$i];
                    if (ctype_digit($c)) {
                        $i++;
                    } elseif ($c === '.' && ! $hasDot && $i + 1 < $length && ctype_digit($input[$i + 1])) {
                        $hasDot = true;
                        $i++;
                    } else {
                        break;
                    }
                }

                $rawNum = substr($input, $start, $i - $start);
                $tokens[] = [
                    'type' => 'number',
                    'value' => $hasDot ? (float) $rawNum : (int) $rawNum,
                    'pos' => $start,
                ];

                continue;
            }

            // Identifiers & keywords
            if (ctype_alpha($char) || $char === '_') {
                $start = $i;
                while ($i < $length && (ctype_alnum($input[$i]) || $input[$i] === '_')) {
                    $i++;
                }

                $word = substr($input, $start, $i - $start);
                $lower = strtolower($word);

                if ($lower === 'true' || $lower === 'false') {
                    $tokens[] = ['type' => 'bool', 'value' => $lower === 'true', 'pos' => $start];
                } elseif ($lower === 'null') {
                    $tokens[] = ['type' => 'null', 'value' => null, 'pos' => $start];
                } elseif ($lower === 'in' || $lower === 'contains') {
                    $tokens[] = ['type' => 'op', 'value' => $lower, 'pos' => $start];
                } else {
                    $tokens[] = ['type' => 'ident', 'value' => $word, 'pos' => $start];
                }

                continue;
            }

            throw new InvalidArgumentException("Caractère non autorisé « {$char} » à la position {$i}.");
        }

        return $tokens;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseOr(int $depth): array
    {
        $this->guardDepth($depth);
        $left = $this->parseAnd($depth + 1);

        while ($this->matchOp('||')) {
            $right = $this->parseAnd($depth + 1);
            $left = [
                'type' => 'logical',
                'op' => '||',
                'left' => $left,
                'right' => $right,
            ];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAnd(int $depth): array
    {
        $this->guardDepth($depth);
        $left = $this->parseNot($depth + 1);

        while ($this->matchOp('&&')) {
            $right = $this->parseNot($depth + 1);
            $left = [
                'type' => 'logical',
                'op' => '&&',
                'left' => $left,
                'right' => $right,
            ];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseNot(int $depth): array
    {
        $this->guardDepth($depth);

        if ($this->matchOp('!')) {
            return [
                'type' => 'unary',
                'op' => '!',
                'operand' => $this->parseNot($depth + 1),
            ];
        }

        return $this->parseComparison($depth + 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseComparison(int $depth): array
    {
        $this->guardDepth($depth);
        $left = $this->parsePrimary($depth + 1);

        if (! $this->isAtEnd()) {
            $token = $this->peek();
            if (
                $token['type'] === 'op'
                && in_array($token['value'], ['==', '!=', '>', '>=', '<', '<=', 'in', 'contains'], true)
            ) {
                $this->advance();
                $right = $this->parsePrimary($depth + 1);

                return [
                    'type' => 'binary',
                    'op' => (string) $token['value'],
                    'left' => $left,
                    'right' => $right,
                ];
            }
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePrimary(int $depth): array
    {
        $this->guardDepth($depth);

        if ($this->isAtEnd()) {
            throw new InvalidArgumentException('Fin d\'expression inattendue.');
        }

        $token = $this->peek();

        if ($token['type'] === 'lparen') {
            $this->advance();
            $inner = $this->parseOr($depth + 1);
            $closing = $this->currentToken();

            if ($closing === null || $closing['type'] !== 'rparen') {
                throw new InvalidArgumentException("Parenthèse fermante « ) » attendue (ouverte à la position {$token['pos']}).");
            }

            $this->advance();

            return $inner;
        }

        if ($token['type'] === 'lbracket') {
            return $this->parseArrayLiteral($depth + 1);
        }

        if (in_array($token['type'], ['bool', 'null', 'number', 'string'], true)) {
            $this->advance();

            return [
                'type' => 'literal',
                'value' => $token['value'],
            ];
        }

        if ($token['type'] === 'ident') {
            return $this->parsePath();
        }

        throw new InvalidArgumentException(
            "Terme invalide « {$token['value']} » à la position {$token['pos']}.",
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parseArrayLiteral(int $depth): array
    {
        $open = $this->advance(); // consume '['
        $items = [];
        $next = $this->currentToken();

        if ($next !== null && $next['type'] !== 'rbracket') {
            while (true) {
                if (count($items) >= 50) {
                    throw new InvalidArgumentException('Un tableau littéral ne peut pas contenir plus de 50 éléments.');
                }

                $itemToken = $this->currentToken();
                if ($itemToken === null) {
                    throw new InvalidArgumentException("Crochet fermant « ] » attendu (ouvert à la position {$open['pos']}).");
                }

                if (! in_array($itemToken['type'], ['bool', 'null', 'number', 'string'], true)) {
                    throw new InvalidArgumentException(
                        "Les tableaux littéraux n'acceptent que des valeurs scalaires (chaînes, nombres, booléens, null) — erreur à la position {$itemToken['pos']}.",
                    );
                }

                $this->advance();
                $items[] = [
                    'type' => 'literal',
                    'value' => $itemToken['value'],
                ];

                $after = $this->currentToken();
                if ($after !== null && $after['type'] === 'comma') {
                    $this->advance();

                    continue;
                }

                break;
            }
        }

        $closing = $this->currentToken();
        if ($closing === null || $closing['type'] !== 'rbracket') {
            throw new InvalidArgumentException("Crochet fermant « ] » attendu (ouvert à la position {$open['pos']}).");
        }

        $this->advance();

        return [
            'type' => 'array',
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePath(): array
    {
        $rootToken = $this->advance();
        $root = (string) $rootToken['value'];

        if (! in_array($root, self::ALLOWED_ROOTS, true)) {
            throw new InvalidArgumentException(
                "Variable inconnue « {$root} » à la position {$rootToken['pos']}. Variables autorisées : ".implode(', ', self::ALLOWED_ROOTS).'.',
            );
        }

        $segments = [];

        while (true) {
            $dotCandidate = $this->currentToken();
            if ($dotCandidate === null || $dotCandidate['type'] !== 'dot') {
                break;
            }

            $dot = $this->advance();
            $segToken = $this->currentToken();

            if ($segToken === null) {
                throw new InvalidArgumentException("Nom de champ attendu après « . » à la position {$dot['pos']}.");
            }

            // Allow property names even if they match a keyword like "in" or "contains"
            if ($segToken['type'] === 'ident' || ($segToken['type'] === 'op' && in_array($segToken['value'], ['in', 'contains'], true))) {
                $this->advance();
                $segments[] = (string) $segToken['value'];
            } else {
                throw new InvalidArgumentException(
                    "Segment de champ invalide « {$segToken['value']} » après « . » à la position {$segToken['pos']}.",
                );
            }

            if (count($segments) > 6) {
                throw new InvalidArgumentException('Profondeur maximale de chemin dépassée (maximum 6 segments).');
            }
        }

        if ($root === 'changed' && $segments !== []) {
            throw new InvalidArgumentException('La variable `changed` est une liste de noms de champs (utilisez par exemple `!(\'role\' in changed)`).');
        }

        return [
            'type' => 'path',
            'root' => $root,
            'segments' => $segments,
        ];
    }

    /**
     * Ensure every referenced root variable is valid for the given CRUD operation.
     *
     * @param  array<string, mixed>  $node
     */
    private function validateRootsForOperation(array $node, string $operation): void
    {
        $allowed = self::OPERATION_ALLOWED_ROOTS[$operation] ?? self::ALLOWED_ROOTS;
        $type = (string) ($node['type'] ?? '');

        if ($type === 'path') {
            $root = (string) ($node['root'] ?? '');
            if (! in_array($root, $allowed, true)) {
                throw new InvalidArgumentException(
                    "La variable « {$root} » n'est pas disponible dans une règle `{$operation}`. Variables autorisées : ".implode(', ', $allowed).'.',
                );
            }

            return;
        }

        if ($type === 'unary' && is_array($node['operand'] ?? null)) {
            $this->validateRootsForOperation($node['operand'], $operation);
        } elseif (($type === 'logical' || $type === 'binary') && is_array($node['left'] ?? null) && is_array($node['right'] ?? null)) {
            $this->validateRootsForOperation($node['left'], $operation);
            $this->validateRootsForOperation($node['right'], $operation);
        }
    }

    private function guardDepth(int $depth): void
    {
        if ($depth > self::MAX_AST_DEPTH) {
            throw new InvalidArgumentException(
                'Expression de règle trop imbriquée (profondeur maximale : '.self::MAX_AST_DEPTH.').',
            );
        }
    }

    private function matchOp(string $op): bool
    {
        if ($this->isAtEnd()) {
            return false;
        }

        $token = $this->peek();
        if ($token['type'] === 'op' && $token['value'] === $op) {
            $this->advance();

            return true;
        }

        return false;
    }

    private function isAtEnd(): bool
    {
        return $this->cursor >= count($this->tokens);
    }

    /**
     * @return array{type: string, value: mixed, pos: int}|null
     */
    private function currentToken(): ?array
    {
        return $this->tokens[$this->cursor] ?? null;
    }

    /**
     * @return array{type: string, value: mixed, pos: int}
     */
    private function peek(): array
    {
        return $this->tokens[$this->cursor];
    }

    /**
     * @return array{type: string, value: mixed, pos: int}
     */
    private function advance(): array
    {
        return $this->tokens[$this->cursor++];
    }
}
