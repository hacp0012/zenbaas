<?php

use App\Modules\Database\Rules\RuleContext;
use App\Modules\Database\Rules\RuleEvaluator;
use App\Modules\Database\Rules\RuleExpressionParser;

test('rule expression parser handles precedence, parentheses, literals, paths, and arrays', function () {
    $parser = new RuleExpressionParser;
    $evaluator = new RuleEvaluator;

    $ctx = new RuleContext(
        auth: ['id' => 'u-1', 'email' => 'alice@example.test', 'name' => 'Alice', 'auth_method' => 'password', 'is_blocked' => false],
        doc: ['id' => 'd-1', 'user_id' => 'u-1', 'published' => false, 'status' => 'draft', 'tags' => ['news', 'vip'], 'meta' => ['team_id' => 't-9']],
        input: ['user_id' => 'u-1', 'status' => 'published', 'price' => 49.5],
        changed: ['status', 'price'],
    );

    expect($evaluator->evaluate($parser->parse('true'), $ctx))->toBeTrue();
    expect($evaluator->evaluate($parser->parse('false'), $ctx))->toBeFalse();
    expect($evaluator->evaluate($parser->parse('auth != null && doc.user_id == auth.id'), $ctx))->toBeTrue();
    expect($evaluator->evaluate($parser->parse('doc.published == true || (auth != null && doc.user_id == auth.id)'), $ctx))->toBeTrue();
    expect($evaluator->evaluate($parser->parse("doc.status in ['draft', 'published'] && doc.tags contains 'vip'"), $ctx))->toBeTrue();
    expect($evaluator->evaluate($parser->parse("doc.meta.team_id == 't-9' && input.price >= 10 && input.price < 100"), $ctx))->toBeTrue();
    expect($evaluator->evaluate($parser->parse("!('role' in changed) && ('status' in changed)"), $ctx))->toBeTrue();
    expect($evaluator->evaluate($parser->parse("!('status' in changed)"), $ctx))->toBeFalse();
});

test('rule expression parser rejects invalid syntax, unknown roots, disallowed operation variables, and oversized inputs', function () {
    $parser = new RuleExpressionParser;

    expect(fn () => $parser->parse(''))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse('system("ls")'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse('unknown.field == 1'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse('input.user_id == auth.id', 'list'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse('doc.user_id == auth.id', 'create'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse("'role' in changed", 'delete'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse(str_repeat('a == 1 && ', 80)))->toThrow(InvalidArgumentException::class);
    expect(fn () => $parser->parse('(auth != null'))->toThrow(InvalidArgumentException::class);
});

test('rule evaluator simplifies list rules into allow, deny, or parameterized sqlite json1 filter', function () {
    $parser = new RuleExpressionParser;
    $evaluator = new RuleEvaluator;

    $anonCtx = new RuleContext(auth: null);
    $userCtx = new RuleContext(auth: ['id' => 'u-42', 'email' => 'bob@test.dev', 'name' => 'Bob', 'auth_method' => 'otp', 'is_blocked' => false]);

    $ownerAst = $parser->parse('auth != null && doc.user_id == auth.id', 'list');

    // Anonymous fails immediately without querying SQLite
    expect($evaluator->analyzeListRule($ownerAst, $anonCtx)['gate'])->toBe('deny');

    // Authenticated folds `auth != null` to true and produces a clean JSON1 SQL filter
    $userAnalysis = $evaluator->analyzeListRule($ownerAst, $userCtx);
    expect($userAnalysis['gate'])->toBe('filter');

    $compiled = $evaluator->compileSqlConstraint($userAnalysis['reduced_ast'], $userCtx);
    expect($compiled['preview'])->toContain("json_extract(records.data, '$.user_id') = 'u-42'");

    // Public-or-owner rule for anonymous folds to `doc.published == true`
    $blogAst = $parser->parse('doc.published == true || (auth != null && doc.author_id == auth.id)', 'list');
    $blogAnon = $evaluator->analyzeListRule($blogAst, $anonCtx);
    expect($blogAnon['gate'])->toBe('filter');
    expect($evaluator->compileSqlConstraint($blogAnon['reduced_ast'], $anonCtx)['preview'])
        ->toBe("json_extract(records.data, '$.published') = 1");
});
