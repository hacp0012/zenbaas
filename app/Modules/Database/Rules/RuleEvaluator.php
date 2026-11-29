<?php

namespace App\Modules\Database\Rules;

use Closure;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Evaluates parsed Security Rule ASTs in memory and compiles `list` rules into
 * parameterized SQLite JSON1 WHERE closures for accurate pagination and counting.
 */
class RuleEvaluator
{
    /**
     * Top-level SQLite columns stored outside the `data` JSON payload.
     *
     * @var array<int, string>
     */
    private const META_COLUMNS = ['id', 'created_at', 'updated_at'];

    /**
     * Evaluate a rule AST to a boolean against a concrete RuleContext.
     *
     * @param  array<string, mixed>  $ast
     */
    public function evaluate(array $ast, RuleContext $context): bool
    {
        return (bool) $this->evalNode($ast, $context);
    }

    /**
     * Analyze a `list` rule against the current auth context (without a specific `doc`):
     * - `'allow'`  : rule is unconditionally true for this user (no extra SQL filter needed)
     * - `'deny'`   : rule is unconditionally false for this user (reject with 403)
     * - `'filter'` : rule depends on `doc.*` fields and must be pushed down to SQLite JSON1
     *
     * @param  array<string, mixed>  $ast
     * @return array{gate: 'allow'|'deny'|'filter', reduced_ast: array<string, mixed>}
     */
    public function analyzeListRule(array $ast, RuleContext $context): array
    {
        $reduced = $this->simplifyForList($ast, $context);

        if (($reduced['type'] ?? null) === 'literal') {
            return [
                'gate' => (bool) ($reduced['value'] ?? false) ? 'allow' : 'deny',
                'reduced_ast' => $reduced,
            ];
        }

        return [
            'gate' => 'filter',
            'reduced_ast' => $reduced,
        ];
    }

    /**
     * Compile a simplified `list` AST into a parameterized SQLite JSON1 WHERE closure and preview string.
     *
     * @param  array<string, mixed>  $reducedAst
     * @return array{closure: Closure(Builder): void, preview: string}
     */
    public function compileSqlConstraint(array $reducedAst, RuleContext $context): array
    {
        $compiled = $this->compileNodeToSql($reducedAst, $context);
        $preview = $this->formatSqlPreview($compiled['sql'], $compiled['bindings']);

        return [
            'closure' => function (Builder $query) use ($reducedAst, $context): void {
                $this->applyNodeToBuilder($query, $reducedAst, $context);
            },
            'preview' => $preview,
        ];
    }

    /**
     * Apply a reduced AST node directly to a Laravel Query Builder using only compile-time literal SQL clauses.
     *
     * @param  array<string, mixed>  $node
     */
    private function applyNodeToBuilder(Builder $query, array $node, RuleContext $context, string $boolean = 'and'): void
    {
        $type = (string) ($node['type'] ?? '');

        if ($type === 'literal') {
            $query->whereRaw((bool) ($node['value'] ?? false) ? '1 = 1' : '1 = 0', [], $boolean);

            return;
        }

        if ($type === 'path' && ($node['root'] ?? null) === 'doc') {
            $this->applyDocComparisonToBuilder($query, $node, '==', true, $boolean);

            return;
        }

        if ($type === 'unary') {
            /** @var array<string, mixed> $operand */
            $operand = is_array($node['operand'] ?? null) ? $node['operand'] : [];
            $query->whereNot(function (Builder $sub) use ($operand, $context): void {
                $this->applyNodeToBuilder($sub, $operand, $context);
            }, $boolean);

            return;
        }

        if ($type === 'logical') {
            $op = (string) ($node['op'] ?? '');
            /** @var array<string, mixed> $leftNode */
            $leftNode = is_array($node['left'] ?? null) ? $node['left'] : [];
            /** @var array<string, mixed> $rightNode */
            $rightNode = is_array($node['right'] ?? null) ? $node['right'] : [];
            $childBoolean = $op === '||' ? 'or' : 'and';

            $query->where(function (Builder $group) use ($leftNode, $rightNode, $context, $childBoolean): void {
                $this->applyNodeToBuilder($group, $leftNode, $context, 'and');
                $this->applyNodeToBuilder($group, $rightNode, $context, $childBoolean);
            }, null, null, $boolean);

            return;
        }

        if ($type === 'binary') {
            $this->applyBinaryToBuilder($query, $node, $context, $boolean);

            return;
        }

        $query->whereRaw('1 = 0', [], $boolean);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function applyBinaryToBuilder(Builder $query, array $node, RuleContext $context, string $boolean): void
    {
        $op = (string) ($node['op'] ?? '');
        /** @var array<string, mixed> $leftNode */
        $leftNode = is_array($node['left'] ?? null) ? $node['left'] : [];
        /** @var array<string, mixed> $rightNode */
        $rightNode = is_array($node['right'] ?? null) ? $node['right'] : [];

        $leftIsDoc = $this->isDocPath($leftNode);
        $rightIsDoc = $this->isDocPath($rightNode);

        if ($leftIsDoc && $rightIsDoc) {
            $leftMeta = $this->docMetaColumn($leftNode);
            $rightMeta = $this->docMetaColumn($rightNode);

            if ($leftMeta !== null && $rightMeta !== null) {
                $sqlOp = match ($op) {
                    '==' => '=',
                    '!=' => '!=',
                    '>', '>=', '<', '<=' => $op,
                    default => throw new InvalidArgumentException("Opérateur « {$op} » non supporté entre deux champs `doc.*` dans une règle `list`."),
                };
                $query->whereColumn("records.{$leftMeta}", $sqlOp, "records.{$rightMeta}", $boolean);

                return;
            }

            $leftPath = $this->docPathToJsonPath($leftNode);
            $rightPath = $this->docPathToJsonPath($rightNode);

            match ($op) {
                '==' => $query->whereRaw('json_extract(records.data, ?) = json_extract(records.data, ?)', [$leftPath, $rightPath], $boolean),
                '!=' => $query->whereRaw('json_extract(records.data, ?) != json_extract(records.data, ?)', [$leftPath, $rightPath], $boolean),
                '>' => $query->whereRaw('json_extract(records.data, ?) > json_extract(records.data, ?)', [$leftPath, $rightPath], $boolean),
                '>=' => $query->whereRaw('json_extract(records.data, ?) >= json_extract(records.data, ?)', [$leftPath, $rightPath], $boolean),
                '<' => $query->whereRaw('json_extract(records.data, ?) < json_extract(records.data, ?)', [$leftPath, $rightPath], $boolean),
                '<=' => $query->whereRaw('json_extract(records.data, ?) <= json_extract(records.data, ?)', [$leftPath, $rightPath], $boolean),
                default => throw new InvalidArgumentException("Opérateur « {$op} » non supporté entre deux champs `doc.*` dans une règle `list`."),
            };

            return;
        }

        if (! $leftIsDoc && $rightIsDoc && $op === 'in') {
            $needle = $this->evalNode($leftNode, $context);
            if ($needle === null) {
                $query->whereRaw('1 = 0', [], $boolean);

                return;
            }

            $jsonPath = $this->docPathToJsonPath($rightNode);
            $query->whereRaw(
                "json_type(records.data, ?) = 'array' AND EXISTS (SELECT 1 FROM json_each(records.data, ?) WHERE json_each.value = ?)",
                [$jsonPath, $jsonPath, $this->normalizeSqliteBinding($needle)],
                $boolean,
            );

            return;
        }

        if (! $leftIsDoc && $rightIsDoc) {
            $flippedOp = match ($op) {
                '==' => '==',
                '!=' => '!=',
                '>' => '<',
                '>=' => '<=',
                '<' => '>',
                '<=' => '>=',
                default => throw new InvalidArgumentException("Opérateur « {$op} » non supporté avec `doc.*` à droite dans une règle `list`."),
            };

            $this->applyDocComparisonToBuilder($query, $rightNode, $flippedOp, $this->evalNode($leftNode, $context), $boolean);

            return;
        }

        if ($leftIsDoc) {
            $this->applyDocComparisonToBuilder($query, $leftNode, $op, $this->evalNode($rightNode, $context), $boolean);

            return;
        }

        $matched = $this->compareValues($op, $this->evalNode($leftNode, $context), $this->evalNode($rightNode, $context));
        $query->whereRaw($matched ? '1 = 1' : '1 = 0', [], $boolean);
    }

    /**
     * @param  array<string, mixed>  $docNode
     */
    private function applyDocComparisonToBuilder(Builder $query, array $docNode, string $op, mixed $value, string $boolean): void
    {
        $metaColumn = $this->docMetaColumn($docNode);

        if ($metaColumn !== null) {
            $col = "records.{$metaColumn}";

            if ($op === '==') {
                if ($value === null) {
                    $query->whereNull($col, $boolean);
                } else {
                    $query->where($col, '=', $this->normalizeSqliteBinding($value), $boolean);
                }

                return;
            }

            if ($op === '!=') {
                if ($value === null) {
                    $query->whereNotNull($col, $boolean);
                } else {
                    $query->where(function (Builder $q) use ($col, $value): void {
                        $q->whereNull($col)->orWhere($col, '!=', $this->normalizeSqliteBinding($value));
                    }, null, null, $boolean);
                }

                return;
            }

            if (in_array($op, ['>', '>=', '<', '<='], true)) {
                if ($value === null || is_array($value) || is_bool($value)) {
                    $query->whereRaw('1 = 0', [], $boolean);
                } else {
                    $query->where($col, $op, $value, $boolean);
                }

                return;
            }

            if ($op === 'in') {
                if (! is_array($value) || $value === []) {
                    $query->whereRaw('1 = 0', [], $boolean);
                } else {
                    $query->whereIn($col, array_values(array_map(fn (mixed $item): mixed => $this->normalizeSqliteBinding($item), $value)), $boolean);
                }

                return;
            }
        }

        $jsonPath = $this->docPathToJsonPath($docNode);

        if ($op === '==') {
            if ($value === null) {
                $query->whereRaw('json_extract(records.data, ?) IS NULL', [$jsonPath], $boolean);
            } else {
                $query->whereRaw('json_extract(records.data, ?) = ?', [$jsonPath, $this->normalizeSqliteBinding($value)], $boolean);
            }

            return;
        }

        if ($op === '!=') {
            if ($value === null) {
                $query->whereRaw('json_extract(records.data, ?) IS NOT NULL', [$jsonPath], $boolean);
            } else {
                $query->whereRaw(
                    '(json_extract(records.data, ?) IS NULL OR json_extract(records.data, ?) != ?)',
                    [$jsonPath, $jsonPath, $this->normalizeSqliteBinding($value)],
                    $boolean,
                );
            }

            return;
        }

        if (in_array($op, ['>', '>=', '<', '<='], true)) {
            if ($value === null || is_array($value) || is_bool($value)) {
                $query->whereRaw('1 = 0', [], $boolean);

                return;
            }

            match ($op) {
                '>' => $query->whereRaw('json_extract(records.data, ?) > ?', [$jsonPath, $value], $boolean),
                '>=' => $query->whereRaw('json_extract(records.data, ?) >= ?', [$jsonPath, $value], $boolean),
                '<' => $query->whereRaw('json_extract(records.data, ?) < ?', [$jsonPath, $value], $boolean),
                '<=' => $query->whereRaw('json_extract(records.data, ?) <= ?', [$jsonPath, $value], $boolean),
            };

            return;
        }

        if ($op === 'in') {
            if (! is_array($value) || $value === []) {
                $query->whereRaw('1 = 0', [], $boolean);

                return;
            }

            $normalized = array_values(array_map(
                fn (mixed $item): mixed => $this->normalizeSqliteBinding($item),
                $value,
            ));

            $query->where(function (Builder $group) use ($jsonPath, $normalized): void {
                foreach ($normalized as $index => $item) {
                    $group->whereRaw(
                        'json_extract(records.data, ?) = ?',
                        [$jsonPath, $item],
                        $index === 0 ? 'and' : 'or',
                    );
                }
            }, null, null, $boolean);

            return;
        }

        if ($op === 'contains') {
            if ($value === null || is_array($value)) {
                $query->whereRaw('1 = 0', [], $boolean);

                return;
            }

            $needleBinding = $this->normalizeSqliteBinding($value);
            $likeTerm = '%'.mb_strtolower((string) $value).'%';

            $query->whereRaw(
                "((json_type(records.data, ?) = 'array' AND EXISTS (SELECT 1 FROM json_each(records.data, ?) WHERE json_each.value = ?)) OR (json_type(records.data, ?) = 'text' AND LOWER(CAST(json_extract(records.data, ?) AS TEXT)) LIKE ?))",
                [$jsonPath, $jsonPath, $needleBinding, $jsonPath, $jsonPath, $likeTerm],
                $boolean,
            );

            return;
        }

        $query->whereRaw('1 = 0', [], $boolean);
    }

    /**
     * @param  array<string, mixed>  $docNode
     */
    private function docMetaColumn(array $docNode): ?string
    {
        /** @var array<int, string> $segments */
        $segments = is_array($docNode['segments'] ?? null) ? $docNode['segments'] : [];

        if (count($segments) === 1 && in_array($segments[0], self::META_COLUMNS, true)) {
            return $segments[0];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function evalNode(array $node, RuleContext $context): mixed
    {
        $type = (string) ($node['type'] ?? '');

        if ($type === 'literal') {
            return $node['value'] ?? null;
        }

        if ($type === 'array') {
            $items = is_array($node['items'] ?? null) ? $node['items'] : [];

            return array_map(
                fn (array $item): mixed => $this->evalNode($item, $context),
                $items,
            );
        }

        if ($type === 'path') {
            $root = (string) ($node['root'] ?? '');
            /** @var array<int, string> $segments */
            $segments = is_array($node['segments'] ?? null) ? $node['segments'] : [];

            return $context->resolvePath($root, $segments);
        }

        if ($type === 'unary') {
            /** @var array<string, mixed> $operand */
            $operand = is_array($node['operand'] ?? null) ? $node['operand'] : [];

            return ! (bool) $this->evalNode($operand, $context);
        }

        if ($type === 'logical') {
            $op = (string) ($node['op'] ?? '');
            /** @var array<string, mixed> $left */
            $left = is_array($node['left'] ?? null) ? $node['left'] : [];
            /** @var array<string, mixed> $right */
            $right = is_array($node['right'] ?? null) ? $node['right'] : [];

            if ($op === '&&') {
                return (bool) $this->evalNode($left, $context) && (bool) $this->evalNode($right, $context);
            }

            if ($op === '||') {
                return (bool) $this->evalNode($left, $context) || (bool) $this->evalNode($right, $context);
            }
        }

        if ($type === 'binary') {
            $op = (string) ($node['op'] ?? '');
            /** @var array<string, mixed> $leftNode */
            $leftNode = is_array($node['left'] ?? null) ? $node['left'] : [];
            /** @var array<string, mixed> $rightNode */
            $rightNode = is_array($node['right'] ?? null) ? $node['right'] : [];

            $left = $this->evalNode($leftNode, $context);
            $right = $this->evalNode($rightNode, $context);

            return $this->compareValues($op, $left, $right);
        }

        return false;
    }

    private function compareValues(string $op, mixed $left, mixed $right): bool
    {
        return match ($op) {
            '==' => $this->valuesEqual($left, $right),
            '!=' => ! $this->valuesEqual($left, $right),
            '>' => $this->isComparable($left, $right) && $left > $right,
            '>=' => $this->isComparable($left, $right) && $left >= $right,
            '<' => $this->isComparable($left, $right) && $left < $right,
            '<=' => $this->isComparable($left, $right) && $left <= $right,
            'in' => is_array($right) && $this->arrayContainsValue($right, $left),
            'contains' => $this->valueContains($left, $right),
            default => false,
        };
    }

    private function valuesEqual(mixed $left, mixed $right): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return (float) $left === (float) $right;
        }

        return $left === $right;
    }

    private function isComparable(mixed $left, mixed $right): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return true;
        }

        return is_string($left) && is_string($right);
    }

    /**
     * @param  array<int|string, mixed>  $haystack
     */
    private function arrayContainsValue(array $haystack, mixed $needle): bool
    {
        foreach ($haystack as $item) {
            if ($this->valuesEqual($item, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function valueContains(mixed $container, mixed $needle): bool
    {
        if (is_array($container)) {
            return $this->arrayContainsValue($container, $needle);
        }

        if (is_string($container) && is_string($needle)) {
            return $needle !== '' && str_contains(mb_strtolower($container), mb_strtolower($needle));
        }

        return false;
    }

    /**
     * Partially evaluate a `list` AST by folding every sub-expression that does not reference `doc`.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function simplifyForList(array $node, RuleContext $context): array
    {
        if (! $this->referencesDoc($node)) {
            return [
                'type' => 'literal',
                'value' => (bool) $this->evalNode($node, $context),
            ];
        }

        $type = (string) ($node['type'] ?? '');

        if ($type === 'unary') {
            /** @var array<string, mixed> $operand */
            $operand = is_array($node['operand'] ?? null) ? $node['operand'] : [];
            $reducedOperand = $this->simplifyForList($operand, $context);

            if (($reducedOperand['type'] ?? null) === 'literal') {
                return [
                    'type' => 'literal',
                    'value' => ! (bool) ($reducedOperand['value'] ?? false),
                ];
            }

            return [
                'type' => 'unary',
                'op' => '!',
                'operand' => $reducedOperand,
            ];
        }

        if ($type === 'logical') {
            $op = (string) ($node['op'] ?? '');
            /** @var array<string, mixed> $left */
            $left = is_array($node['left'] ?? null) ? $node['left'] : [];
            /** @var array<string, mixed> $right */
            $right = is_array($node['right'] ?? null) ? $node['right'] : [];

            $reducedLeft = $this->simplifyForList($left, $context);
            $reducedRight = $this->simplifyForList($right, $context);

            if ($op === '&&') {
                if (($reducedLeft['type'] ?? null) === 'literal') {
                    return (bool) ($reducedLeft['value'] ?? false)
                        ? $reducedRight
                        : ['type' => 'literal', 'value' => false];
                }

                if (($reducedRight['type'] ?? null) === 'literal') {
                    return (bool) ($reducedRight['value'] ?? false)
                        ? $reducedLeft
                        : ['type' => 'literal', 'value' => false];
                }
            }

            if ($op === '||') {
                if (($reducedLeft['type'] ?? null) === 'literal') {
                    return (bool) ($reducedLeft['value'] ?? false)
                        ? ['type' => 'literal', 'value' => true]
                        : $reducedRight;
                }

                if (($reducedRight['type'] ?? null) === 'literal') {
                    return (bool) ($reducedRight['value'] ?? false)
                        ? ['type' => 'literal', 'value' => true]
                        : $reducedLeft;
                }
            }

            return [
                'type' => 'logical',
                'op' => $op,
                'left' => $reducedLeft,
                'right' => $reducedRight,
            ];
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function referencesDoc(array $node): bool
    {
        $type = (string) ($node['type'] ?? '');

        if ($type === 'path') {
            return ($node['root'] ?? null) === 'doc';
        }

        if ($type === 'unary' && is_array($node['operand'] ?? null)) {
            return $this->referencesDoc($node['operand']);
        }

        if (($type === 'logical' || $type === 'binary') && is_array($node['left'] ?? null) && is_array($node['right'] ?? null)) {
            return $this->referencesDoc($node['left']) || $this->referencesDoc($node['right']);
        }

        return false;
    }

    /**
     * Compile a reduced AST node to a parameterized SQLite JSON1 expression.
     *
     * @param  array<string, mixed>  $node
     * @return array{sql: string, bindings: array<int, mixed>}
     */
    private function compileNodeToSql(array $node, RuleContext $context): array
    {
        $type = (string) ($node['type'] ?? '');

        if ($type === 'literal') {
            return [
                'sql' => (bool) ($node['value'] ?? false) ? '1 = 1' : '1 = 0',
                'bindings' => [],
            ];
        }

        if ($type === 'path' && ($node['root'] ?? null) === 'doc') {
            // Bare boolean field like `doc.published`
            $ref = $this->docPathToSqlRef($node);

            return [
                'sql' => "{$ref['expr']} = 1",
                'bindings' => $ref['bindings'],
            ];
        }

        if ($type === 'unary') {
            /** @var array<string, mixed> $operand */
            $operand = is_array($node['operand'] ?? null) ? $node['operand'] : [];
            $inner = $this->compileNodeToSql($operand, $context);

            return [
                'sql' => "NOT ({$inner['sql']})",
                'bindings' => $inner['bindings'],
            ];
        }

        if ($type === 'logical') {
            $op = (string) ($node['op'] ?? '');
            /** @var array<string, mixed> $leftNode */
            $leftNode = is_array($node['left'] ?? null) ? $node['left'] : [];
            /** @var array<string, mixed> $rightNode */
            $rightNode = is_array($node['right'] ?? null) ? $node['right'] : [];

            $left = $this->compileNodeToSql($leftNode, $context);
            $right = $this->compileNodeToSql($rightNode, $context);
            $sqlOp = $op === '||' ? 'OR' : 'AND';

            return [
                'sql' => "({$left['sql']}) {$sqlOp} ({$right['sql']})",
                'bindings' => [...$left['bindings'], ...$right['bindings']],
            ];
        }

        if ($type === 'binary') {
            return $this->compileBinaryToSql($node, $context);
        }

        return ['sql' => '1 = 0', 'bindings' => []];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array{sql: string, bindings: array<int, mixed>}
     */
    private function compileBinaryToSql(array $node, RuleContext $context): array
    {
        $op = (string) ($node['op'] ?? '');
        /** @var array<string, mixed> $leftNode */
        $leftNode = is_array($node['left'] ?? null) ? $node['left'] : [];
        /** @var array<string, mixed> $rightNode */
        $rightNode = is_array($node['right'] ?? null) ? $node['right'] : [];

        $leftIsDoc = $this->isDocPath($leftNode);
        $rightIsDoc = $this->isDocPath($rightNode);

        // Case 1: doc.field <op> doc.other_field
        if ($leftIsDoc && $rightIsDoc) {
            $leftRef = $this->docPathToSqlRef($leftNode);
            $rightRef = $this->docPathToSqlRef($rightNode);

            $sqlOp = match ($op) {
                '==' => '=',
                '!=' => '!=',
                '>', '>=', '<', '<=' => $op,
                default => throw new InvalidArgumentException("Opérateur « {$op} » non supporté entre deux champs `doc.*` dans une règle `list`."),
            };

            return [
                'sql' => "{$leftRef['expr']} {$sqlOp} {$rightRef['expr']}",
                'bindings' => [...$leftRef['bindings'], ...$rightRef['bindings']],
            ];
        }

        // Case 2: scalar `in` doc.array_field (e.g. `auth.id in doc.member_ids`)
        if (! $leftIsDoc && $rightIsDoc && $op === 'in') {
            $needle = $this->evalNode($leftNode, $context);

            if ($needle === null) {
                return ['sql' => '1 = 0', 'bindings' => []];
            }

            $jsonPath = $this->docPathToJsonPath($rightNode);

            return [
                'sql' => "json_type(records.data, ?) = 'array' AND EXISTS (SELECT 1 FROM json_each(records.data, ?) WHERE json_each.value = ?)",
                'bindings' => [$jsonPath, $jsonPath, $this->normalizeSqliteBinding($needle)],
            ];
        }

        // Case 3: scalar <op> doc.field -> flip comparison
        if (! $leftIsDoc && $rightIsDoc) {
            $flippedOp = match ($op) {
                '==' => '==',
                '!=' => '!=',
                '>' => '<',
                '>=' => '<=',
                '<' => '>',
                '<=' => '>=',
                default => throw new InvalidArgumentException("Opérateur « {$op} » non supporté avec `doc.*` à droite dans une règle `list`."),
            };

            return $this->compileDocComparisonToSql($rightNode, $flippedOp, $this->evalNode($leftNode, $context));
        }

        // Case 4: doc.field <op> value
        if ($leftIsDoc) {
            return $this->compileDocComparisonToSql($leftNode, $op, $this->evalNode($rightNode, $context));
        }

        // Fallback: neither side references doc
        return [
            'sql' => $this->compareValues($op, $this->evalNode($leftNode, $context), $this->evalNode($rightNode, $context))
                ? '1 = 1'
                : '1 = 0',
            'bindings' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $docNode
     * @return array{sql: string, bindings: array<int, mixed>}
     */
    private function compileDocComparisonToSql(array $docNode, string $op, mixed $value): array
    {
        $ref = $this->docPathToSqlRef($docNode);

        if ($op === '==') {
            if ($value === null) {
                return [
                    'sql' => "{$ref['expr']} IS NULL",
                    'bindings' => $ref['bindings'],
                ];
            }

            return [
                'sql' => "{$ref['expr']} = ?",
                'bindings' => [...$ref['bindings'], $this->normalizeSqliteBinding($value)],
            ];
        }

        if ($op === '!=') {
            if ($value === null) {
                return [
                    'sql' => "{$ref['expr']} IS NOT NULL",
                    'bindings' => $ref['bindings'],
                ];
            }

            return [
                'sql' => "({$ref['expr']} IS NULL OR {$ref['expr']} != ?)",
                'bindings' => [...$ref['bindings'], ...$ref['bindings'], $this->normalizeSqliteBinding($value)],
            ];
        }

        if (in_array($op, ['>', '>=', '<', '<='], true)) {
            if ($value === null || is_array($value) || is_bool($value)) {
                return ['sql' => '1 = 0', 'bindings' => []];
            }

            return [
                'sql' => "{$ref['expr']} {$op} ?",
                'bindings' => [...$ref['bindings'], $value],
            ];
        }

        if ($op === 'in') {
            if (! is_array($value) || $value === []) {
                return ['sql' => '1 = 0', 'bindings' => []];
            }

            $normalized = array_values(array_map(
                fn (mixed $item): mixed => $this->normalizeSqliteBinding($item),
                $value,
            ));
            $placeholders = implode(', ', array_fill(0, count($normalized), '?'));

            return [
                'sql' => "{$ref['expr']} IN ({$placeholders})",
                'bindings' => [...$ref['bindings'], ...$normalized],
            ];
        }

        if ($op === 'contains') {
            if ($value === null || is_array($value)) {
                return ['sql' => '1 = 0', 'bindings' => []];
            }

            $jsonPath = $this->docPathToJsonPath($docNode);
            $needleBinding = $this->normalizeSqliteBinding($value);
            $likeTerm = '%'.mb_strtolower((string) $value).'%';

            return [
                'sql' => "((json_type(records.data, ?) = 'array' AND EXISTS (SELECT 1 FROM json_each(records.data, ?) WHERE json_each.value = ?)) OR (json_type(records.data, ?) = 'text' AND LOWER(CAST(json_extract(records.data, ?) AS TEXT)) LIKE ?))",
                'bindings' => [$jsonPath, $jsonPath, $needleBinding, $jsonPath, $jsonPath, $likeTerm],
            ];
        }

        return ['sql' => '1 = 0', 'bindings' => []];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function isDocPath(array $node): bool
    {
        return ($node['type'] ?? null) === 'path' && ($node['root'] ?? null) === 'doc';
    }

    /**
     * @param  array<string, mixed>  $docNode
     * @return array{expr: string, bindings: array<int, string>}
     */
    private function docPathToSqlRef(array $docNode): array
    {
        /** @var array<int, string> $segments */
        $segments = is_array($docNode['segments'] ?? null) ? $docNode['segments'] : [];

        if ($segments === []) {
            throw new InvalidArgumentException('Référence `doc` incomplète : précisez un champ (ex. `doc.user_id`).');
        }

        if (count($segments) === 1 && in_array($segments[0], self::META_COLUMNS, true)) {
            return [
                'expr' => "records.{$segments[0]}",
                'bindings' => [],
            ];
        }

        return [
            'expr' => 'json_extract(records.data, ?)',
            'bindings' => [$this->docPathToJsonPath($docNode)],
        ];
    }

    /**
     * @param  array<string, mixed>  $docNode
     */
    private function docPathToJsonPath(array $docNode): string
    {
        /** @var array<int, string> $segments */
        $segments = is_array($docNode['segments'] ?? null) ? $docNode['segments'] : [];

        if ($segments === []) {
            throw new InvalidArgumentException('Référence `doc` incomplète : précisez un champ (ex. `doc.tags`).');
        }

        foreach ($segments as $segment) {
            if (! preg_match('/^[a-zA-Z0-9_]+$/', $segment)) {
                throw new InvalidArgumentException("Nom de champ invalide dans la règle : [{$segment}].");
            }
        }

        return '$.'.implode('.', $segments);
    }

    private function normalizeSqliteBinding(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $value;
    }

    /**
     * Format a human-readable SQLite WHERE preview for the Dashboard Rule Simulator.
     *
     * @param  array<int, mixed>  $bindings
     */
    private function formatSqlPreview(string $sql, array $bindings): string
    {
        $index = 0;

        return (string) preg_replace_callback('/\?/', static function () use ($bindings, &$index): string {
            if (! array_key_exists($index, $bindings)) {
                return '?';
            }

            $val = $bindings[$index++];

            if ($val === null) {
                return 'NULL';
            }

            if (is_int($val) || is_float($val)) {
                return (string) $val;
            }

            return "'".str_replace("'", "''", (string) $val)."'";
        }, $sql);
    }
}
