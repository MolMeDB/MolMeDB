<?php

namespace App\Rules;

use App\Services\External\ExternalServiceUnavailableException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TurnstileToken implements ValidationRule
{
    public function __construct(private readonly ?string $ipAddress = null) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): void  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! config('services.turnstile.enabled', true)) {
            return;
        }

        $secretKey = config('services.turnstile.secret_key');

        if (! is_string($secretKey) || $secretKey === '') {
            $fail('Captcha verification is not configured.');

            return;
        }

        if (! is_string($value) || $value === '') {
            $fail('Please complete the captcha verification.');

            return;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post(config('services.turnstile.verify_url'), [
                    'secret' => $secretKey,
                    'response' => $value,
                    'remoteip' => $this->ipAddress,
                ]);
        } catch (ConnectionException) {
            $response = null;
        }

        // Without Cloudflare's answer the token is not accepted, but the
        // visitor is told the verification is down, not that it failed.
        if ($response === null || ExternalServiceUnavailableException::isOutage($response)) {
            $fail('Captcha verification is not available right now. Please try again in a few minutes.');

            return;
        }

        if (! $response->ok() || ! $response->json('success')) {
            $fail('Captcha verification failed. Please try again.');
        }
    }
}
