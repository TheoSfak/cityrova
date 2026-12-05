<?php

declare(strict_types=1);

namespace Cityrova\Core\Http;

final class ValidationException extends HttpException
{
    /** @param array<string,string> $fields */
    public function __construct(array $fields, ?string $message = null)
    {
        parent::__construct(422, 'VALIDATION_FAILED', $message ?? __('errors.validation'), $fields);
    }
}
