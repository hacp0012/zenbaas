<?php

namespace App\Modules\Functions\Contracts;

use App\Models\App;
use App\Modules\Functions\Models\AppFunction;
use App\Modules\Functions\Services\ZenbaseFunctionContext;
use InvalidArgumentException;

interface FunctionRuntimeInterface
{
    /**
     * Return the canonical runtime identifier (e.g. 'php' or 'js').
     */
    public function name(): string;

    /**
     * Statically validate user-submitted function source code against sandbox rules.
     *
     * @throws InvalidArgumentException
     */
    public function validateCode(string $code): void;

    /**
     * Execute a serverless function with the prepared event payload and tenant context.
     *
     * @param  array<string, mixed>  $event
     * @return array{status: int, data: mixed, stdout: string|null, error: string|null, duration_ms: float}
     */
    public function execute(
        App $app,
        AppFunction $function,
        array $event,
        ZenbaseFunctionContext $context,
    ): array;
}
