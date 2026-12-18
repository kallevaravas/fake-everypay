<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * A refused API request, answered in EveryPay's shape: {"error": {"code": 4997, "message": "..."}}. The codes are
 * EveryPay's own where its documentation gives one.
 */
final class ApiError extends \RuntimeException
{
    /**
     * @param int $status the HTTP status
     * @param int $errorCode EveryPay's error code
     * @param string $message
     */
    public function __construct(public readonly int $status, public readonly int $errorCode, string $message)
    {
        parent::__construct($message);
    }

    /**
     * Wrong or missing credentials.
     *
     * @return self
     */
    public static function unauthorized(): self
    {
        return new self(401, 4999, '401 Unauthorized');
    }

    /**
     * A field that is missing or has a wrong value.
     *
     * @param string $message
     * @return self
     */
    public static function invalid(string $message): self
    {
        return new self(400, 4997, $message);
    }

    /**
     * The error as EveryPay answers it.
     *
     * @return Response
     */
    public function response(): Response
    {
        return Response::json(['error' => ['code' => $this->errorCode, 'message' => $this->getMessage()]], $this->status);
    }
}
