<?php

namespace Modules\References\EuropePMC;

use App\Services\External\ExternalServiceUnavailableException;
use Dotenv\Dotenv;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Modules\References\EuropePMC\Enums\Query\SortBy;
use Modules\References\EuropePMC\Enums\Query\SortOrder;
use Modules\References\EuropePMC\Enums\Sources;
use Modules\References\Models\Record;

class EuropePMC
{
    private const SERVICE = 'EuropePMC';

    protected string $baseUrl = '';

    public function __construct()
    {
        // Prefer the app's own config (config/services.php, itself backed by
        // EUROPE_PMC_ENDPOINT) — this is also what makes the endpoint
        // reliably overridable in tests via config()->set(), unlike env()/
        // putenv(), which Illuminate\Support\Env caches behind a static,
        // process-wide repository that a later putenv() call isn't
        // guaranteed to be reflected in.
        $this->baseUrl = (string) config('services.europe_pmc.endpoint', '');

        // Fall back to this module's own .env (useful when it's used outside
        // this app, e.g. extracted as a standalone package) only if the main
        // app's config didn't provide anything.
        if ($this->baseUrl === '' && file_exists(__DIR__.'/.env')) {
            Dotenv::createImmutable(__DIR__)->load();
            $this->baseUrl = env('EUROPE_PMC_ENDPOINT', '');
        }

        if (! $this->baseUrl) {
            throw new Exception('Europe PMC endpoint is not set. Check your .env file.');
        }
    }

    public function url()
    {
        return $this->baseUrl;
    }

    public function connected()
    {
        return $this->search('molmedb', page: 1, pageSize: 1) !== null;
    }

    /**
     * Returns list of EuropePMC articles matching the query, or null when
     * EuropePMC answers with an error or not at all.
     */
    public function search(
        string $query,
        SortBy $sortBy = SortBy::SCORE,
        SortOrder $sortOrder = SortOrder::DESC,
        $page = 1,
        $pageSize = 25
    ) {
        try {
            return $this->searchOrThrow($query, $sortBy, $sortOrder, $page, $pageSize);
        } catch (Exception $e) {
            Log::error($e->getMessage(), ['query' => $query]);

            return null;
        }
    }

    /**
     * Like search(), but an outage of EuropePMC is thrown instead of being
     * answered like a query without results.
     *
     * @return array{total: int, records: array<int, Record>}|null
     *
     * @throws ExternalServiceUnavailableException when EuropePMC gives no usable answer
     */
    public function searchOrThrow(
        string $query,
        SortBy $sortBy = SortBy::SCORE,
        SortOrder $sortOrder = SortOrder::DESC,
        $page = 1,
        $pageSize = 25
    ): ?array {
        $response = $this->getJson('search', [
            'query' => $query,
            'resultType' => 'core',
            'sort' => "$sortBy->value $sortOrder->value",
            'format' => 'json',
            'page' => $page,
            'pageSize' => $pageSize,
        ]);

        if (! $response) {
            return null;
        }

        $validator = Validator::make($response, [
            'resultList.result' => 'required|array',
            'hitCount' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return null;
        }

        return [
            'total' => $response['hitCount'],
            'records' => array_map(fn ($record) => Record::fromEuropePMCResponse($record), $response['resultList']['result']),
        ];
    }

    /**
     * Returns detail of article, or null when EuropePMC answers with an error
     * or not at all.
     */
    public function detail(
        ?string $id,
        ?Sources $source
    ): ?Record {
        if (! $id || ! $source) {
            return null;
        }

        try {
            return $this->detailOrThrow($id, $source);
        } catch (Exception $e) {
            Log::error($e->getMessage(), ['id' => $id, 'source' => $source->value]);

            return null;
        }
    }

    /**
     * Like detail(), but an outage of EuropePMC is thrown instead of being
     * answered like an unknown article.
     *
     * @throws ExternalServiceUnavailableException when EuropePMC gives no usable answer
     */
    public function detailOrThrow(string $id, Sources $source): ?Record
    {
        $response = $this->getJson("article/{$source->value}/".rawurlencode($id), [
            'resultType' => 'core',
            'format' => 'json',
        ]);

        if (! $response) {
            return null;
        }

        $validator = Validator::make($response, [
            'result' => 'required|array',
        ]);

        if ($validator->fails()) {
            return null;
        }

        return Record::fromEuropePMCResponse($response['result']);
    }

    /**
     * Returns list of articles citing the given article
     */
    public function citationList(
        string $id,
        Sources $source,
        $page = 1,
        $pageSize = 25)
    {
        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->get("{$this->baseUrl}/$source->value/$id/citations", [
                    'resultType' => 'core',
                    'format' => 'json',
                    'page' => $page,
                    'pageSize' => $pageSize,
                ]);

            $response = $this->processResponse($response);

            if (! $response) {
                return null;
            }

            $validator = Validator::make($response, [
                'citationList.citation' => 'required|array',
                'hitCount' => 'required|integer',
            ]);

            if ($validator->fails()) {
                return null;
            }

            return [
                'total' => $response['hitCount'],
                'records' => array_map(fn ($record) => Record::fromEuropePMCResponse($record), $response['citationList']['citation']),
            ];
        } catch (Exception $e) {
            Log::error($e->getMessage(), ['id' => $id, 'source', $source]);

            return null;
        }
    }

    /**
     * Returns list of references
     */
    public function referencesList(
        string $id,
        Sources $source,
        $page = 1,
        $pageSize = 25)
    {
        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->get("{$this->baseUrl}/$source->value/$id/references", [
                    'resultType' => 'core',
                    'format' => 'json',
                    'page' => $page,
                    'pageSize' => $pageSize,
                ]);

            $response = $this->processResponse($response);

            if (! $response) {
                return null;
            }

            $validator = Validator::make($response, [
                'referenceList.reference' => 'required|array',
                'hitCount' => 'required|integer',
            ]);

            if ($validator->fails()) {
                return null;
            }

            return [
                'total' => $response['hitCount'],
                'records' => array_map(fn ($record) => Record::fromEuropePMCResponse($record), $response['referenceList']['reference']),
            ];
        } catch (Exception $e) {
            Log::error($e->getMessage(), ['id' => $id, 'source', $source]);

            return null;
        }
    }

    /**
     * The JSON body of a successful answer, or null when EuropePMC answers
     * with a client error such as "not found".
     *
     * @param  array<string, mixed>  $query
     * @return array<mixed>|null
     *
     * @throws ExternalServiceUnavailableException when EuropePMC does not answer, answers with a server error, a timeout or rate limiting, or with a body that is no JSON
     */
    private function getJson(string $path, array $query): ?array
    {
        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->get("{$this->baseUrl}/{$path}", $query);
        } catch (ConnectionException $exception) {
            throw ExternalServiceUnavailableException::connectionFailed(self::SERVICE, $exception);
        }

        if (ExternalServiceUnavailableException::isOutage($response)) {
            throw ExternalServiceUnavailableException::fromResponse(self::SERVICE, $response);
        }

        if (! $response->successful()) {
            return $this->processResponse($response);
        }

        // A 200 page that is no JSON (a proxy or maintenance page) is no answer.
        $data = $response->json();
        if (! is_array($data)) {
            throw new ExternalServiceUnavailableException(self::SERVICE, 'EuropePMC answered with a body that is not JSON.');
        }

        return $data;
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
