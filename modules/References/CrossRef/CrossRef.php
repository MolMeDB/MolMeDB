<?php

namespace Modules\References\CrossRef;

use App\Services\External\ExternalServiceUnavailableException;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Modules\References\Models\Record;

class CrossRef
{
    private const SERVICE = 'CrossRef';

    protected string $baseUrl = '';

    public function __construct()
    {
        // From config, not env(): env() is empty once the configuration is
        // cached, and tests can point config at a fake host reliably.
        $this->baseUrl = rtrim((string) config('services.crossref.endpoint'), '/');

        if (! $this->baseUrl) {
            throw new Exception('CrossRef endpoint is not set (services.crossref.endpoint).');
        }
    }

    public function url()
    {
        return $this->baseUrl;
    }

    public function connected()
    {
        return $this->work('10.1093/database/baz078') !== null;
    }

    /**
     * Returns record by doi, or null when CrossRef answers with an error or
     * not at all.
     */
    public function work(
        string $doi,
    ): ?Record {
        try {
            return $this->workOrThrow($doi);
        } catch (\Exception $e) {
            Log::error($e->getMessage(), ['DOI' => $doi]);

            return null;
        }
    }

    /**
     * Like work(), but an outage of CrossRef is thrown instead of being
     * answered like an unknown DOI.
     *
     * @throws ExternalServiceUnavailableException when CrossRef gives no usable answer
     */
    public function workOrThrow(string $doi): ?Record
    {
        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->get("{$this->baseUrl}/works/".implode('/', array_map('rawurlencode', explode('/', $doi))));
        } catch (ConnectionException $exception) {
            throw ExternalServiceUnavailableException::connectionFailed(self::SERVICE, $exception);
        }

        if (ExternalServiceUnavailableException::isOutage($response)) {
            throw ExternalServiceUnavailableException::fromResponse(self::SERVICE, $response);
        }

        if (! $response->successful()) {
            // CrossRef answers an unknown DOI with 404 ("Resource not found.").
            $this->processResponse($response);

            return null;
        }

        // A 200 page that is no JSON (a proxy or maintenance page) is no answer.
        $response = $response->json();
        if (! is_array($response)) {
            throw new ExternalServiceUnavailableException(self::SERVICE, 'CrossRef answered with a body that is not JSON.');
        }

        $validator = Validator::make($response, [
            'status' => 'required|string',
            'message.DOI' => 'required|string',
        ]);

        if ($validator->fails() || $response['status'] != 'ok') {
            return null;
        }

        return Record::fromCrossRefResponse($response['message']);
    }

    public function processResponse(\Illuminate\Http\Client\Response $response)
    {
        if ($response->successful()) {
            return $response->json();
        } elseif ($response->clientError()) {
            Log::error('Client error. Code:'.$response->status());

            return null;
        } elseif ($response->serverError()) {
            Log::error('Server error. Code:'.$response->status());

            return null;
        } else {
            Log::error('Unknown error. Code:'.$response->status());

            return null;
        }
    }
}
