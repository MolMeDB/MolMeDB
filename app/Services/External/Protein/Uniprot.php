<?php

namespace App\Services\External\Protein;

use App\Services\External\ExternalServiceUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

class Uniprot
{
    private const SERVICE = 'UniProt';

    private string $apiUrl;

    /**
     * Uniprot request fields.
     */
    const FIELD_ACCESSION = 'accession';

    const FIELD_PROTEIN_NAME = 'protein_name';

    const FIELD_CC_FUNCTION = 'cc_function';

    const FIELD_FT_BINDING = 'ft_binding';

    public function __construct()
    {
        $this->apiUrl = (string) config('services.uniprot.base_api_url');
    }

    /**
     * A deleted accession still answers with an "Inactive" entry, so only an
     * active record counts as an existing protein.
     *
     * @throws ExternalServiceUnavailableException when UniProt gives no usable answer
     */
    public function existsById(string $uniprotId): bool
    {
        return $this->getById($uniprotId)?->isActive() ?? false;
    }

    /**
     * @throws ExternalServiceUnavailableException when UniProt gives no usable answer
     */
    public function getById(string $uniprotId): ?UniprotRecord
    {
        $response = $this->makeRequest('/uniprotkb/'.rawurlencode($uniprotId), [
            ...$this->makeFieldParam([
                self::FIELD_ACCESSION,
                self::FIELD_PROTEIN_NAME,
                // self::FIELD_CC_FUNCTION,
                // self::FIELD_FT_BINDING,
            ]),
        ]);

        if (empty($response) || ! is_string($response['primaryAccession'] ?? null)) {
            return null;
        }

        try {
            return UniprotRecord::fromApiResponse($response);
        } catch (Throwable) {
            return null;
        }
    }

    private function makeFieldParam(array $fields): array
    {
        return ['fields' => implode(',', $fields)];
    }

    /**
     * @throws ExternalServiceUnavailableException when UniProt gives no usable answer
     */
    private function makeRequest(string $endpoint, array $params = [], int $timeout = 5): ?array
    {
        $url = rtrim($this->apiUrl, '/').'/'.ltrim($endpoint, '/');

        try {
            $response = Http::connectTimeout(5)
                ->timeout($timeout)
                ->withHeaders([
                    'Accept' => 'application/json',
                ])
                // A 4xx answer is final; only an outage is worth a second try.
                ->retry(2, 100, fn (Throwable $exception): bool => ! $exception instanceof RequestException || $exception->response->serverError(), throw: false)
                ->get($url, $params);
        } catch (ConnectionException $exception) {
            throw ExternalServiceUnavailableException::connectionFailed(self::SERVICE, $exception);
        }

        // "Not found" is an answer; an outage is not, and must not be read
        // as an accession that does not exist.
        if (ExternalServiceUnavailableException::isOutage($response)) {
            throw ExternalServiceUnavailableException::fromResponse(self::SERVICE, $response);
        }

        if (! $response->successful()) {
            return null;
        }

        // A 200 page that is no JSON (a proxy or maintenance page) is no
        // answer either.
        $data = $response->json();
        if (! is_array($data)) {
            throw new ExternalServiceUnavailableException(self::SERVICE, self::SERVICE.' answered with a page that is not JSON.');
        }

        return $data;
    }
}
