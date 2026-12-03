<?php

declare(strict_types=1);

namespace Compressor\Exception;

/**
 * HTTP 422 with the code `validation_failed`: one or more parameters are invalid or unknown.
 */
class ValidationException extends UnprocessableEntityException
{
    /**
     * One entry per invalid or unknown parameter.
     *
     * @var list<array{field: string, message: string}>
     */
    public readonly array $errors;

    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        ?string $requestId = null,
        mixed $body = null,
    ) {
        parent::__construct($message, $status, $errorCode, $requestId, $body);

        $errors = [];
        if (is_array($body) && is_array($body['errors'] ?? null)) {
            foreach ($body['errors'] as $error) {
                if (!is_array($error)) {
                    continue;
                }
                $field = $error['field'] ?? '';
                $text = $error['message'] ?? '';
                $errors[] = [
                    'field' => is_string($field) ? $field : '',
                    'message' => is_string($text) ? $text : '',
                ];
            }
        }
        $this->errors = $errors;
    }
}
