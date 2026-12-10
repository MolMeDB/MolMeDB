<?php

namespace App\Services\External;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * An external service gave no usable answer (no connection, a timeout, a
 * server error or rate limiting). That says nothing about whether the record
 * looked up exists, so it must never be read, or cached, as "not found".
 */
class ExternalServiceUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly string $service,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : "{$service} is not available.", 0, $previous);
    }

    public static function connectionFailed(string $service, ConnectionException $exception): self
    {
        return new self($service, "{$service} did not answer.", $exception);
    }

    public static function fromResponse(string $service, Response $response): self
    {
        return new self($service, "{$service} answered with HTTP {$response->status()}.");
    }

    /**
     * A server error, a timeout or rate limiting is an outage; any other
     * client error is the service's answer (such as "no such record").
     */
    public static function isOutage(Response $response): bool
    {
        return $response->serverError() || in_array($response->status(), [408, 429], true);
    }

    /**
     * The same outage, told as the reason why the given subject (such as
     * "Publication reference '123'") could not be verified.
     */
    public function whileVerifying(string $subject): self
    {
        $reason = rtrim($this->getMessage(), '.');

        return new self($this->service, "{$subject} could not be verified because {$this->service} could not be reached ({$reason}).", $this);
    }

    /**
     * The same outage with its message prefixed, such as with "Line 12: ".
     */
    public function prefixed(string $prefix): self
    {
        return new self($this->service, $prefix.$this->getMessage(), $this);
    }
}
