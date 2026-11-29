<?php

namespace App\Modules\Database\Rules;

use RuntimeException;

class RuleAccessDeniedException extends RuntimeException
{
    public function __construct(
        string $message = 'Accès refusé par les règles de sécurité de la collection.',
        public readonly string $operation = '',
        public readonly string $collection = '',
    ) {
        parent::__construct($message, 403);
    }
}
