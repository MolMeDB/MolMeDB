<?php

namespace App\Services;

use App\Services\External\Chemical\Chebi\Chebi;
use App\Services\External\Chemical\Unichem\Unichem;
use App\Services\External\ExternalServiceUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Rdkit\Rdkit;

class UploadQueueExternalLookupCache
{
    private const TTL_SECONDS = 172800;

    /**
     * A negative answer is kept only briefly, so that a record published
     * meanwhile is found soon. An outage is no negative answer: the lookups
     * throw ExternalServiceUnavailableException, which remember() never caches.
     */
    private const NEGATIVE_TTL_SECONDS = 600;

    /**
     * @throws ExternalServiceUnavailableException when RDKit could not tell whether the SMILES is valid
     */
    public function canonicalSmiles(string $smiles): ?string
    {
        $smiles = trim($smiles);
        if ($smiles === '') {
            return null;
        }

        // SMILES are case-sensitive (c1ccccc1 is benzene, C1CCCCC1 cyclohexane),
        // so their key keeps the case. "v2" dropped entries cached under the old
        // case-insensitive key, which could hold another molecule's form; the
        // form of the RDKit service in the key drops those of an older form.
        try {
            $value = $this->remember('rdkit:canonical-smiles:v2:'.Rdkit::CANONICAL_SMILES_FORM, $smiles, function () use ($smiles): ?string {
                return (new Rdkit)->canonizeSmilesOrThrow($smiles);
            }, caseSensitive: true);
        } catch (ExternalServiceUnavailableException $exception) {
            throw $exception->whileVerifying("SMILES '".Str::limit($smiles, 100)."'");
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @throws ExternalServiceUnavailableException when UniChem could not tell whether the identifier exists
     */
    public function unichemIdentifierExists(int $source, string $identifier): bool
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return false;
        }

        try {
            return (bool) $this->remember("unichem:{$source}:identifier-exists", $identifier, function () use ($source, $identifier): bool {
                return (new Unichem)->getChemicalBySourceId($source, $identifier)?->inchi !== null;
            });
        } catch (ExternalServiceUnavailableException $exception) {
            throw $exception->whileVerifying("Identifier '{$identifier}'");
        }
    }

    /**
     * @throws ExternalServiceUnavailableException when ChEBI could not tell whether the identifier exists
     */
    public function chebiIdentifierExists(string $identifier): bool
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return false;
        }

        try {
            return (bool) $this->remember('chebi:identifier-exists', $identifier, function () use ($identifier): bool {
                return (new Chebi)->existsById($identifier);
            });
        } catch (ExternalServiceUnavailableException $exception) {
            throw $exception->whileVerifying("ChEBI ID '{$identifier}'");
        }
    }

    /**
     * @throws ExternalServiceUnavailableException when the lookup throws it; it is not cached
     */
    public function publicationReferenceExists(string $reference, callable $lookup): bool
    {
        $reference = trim($reference);
        if ($reference === '') {
            return false;
        }

        return (bool) $this->remember('publication:reference-exists', $reference, fn (): bool => (bool) $lookup());
    }

    private function remember(string $namespace, string $input, callable $callback, bool $caseSensitive = false): mixed
    {
        $store = Cache::memo(config('cache.upload_lookup_store'));
        $key = $this->key($namespace, $input, $caseSensitive);
        $payload = $store->get($key);

        if (is_array($payload) && array_key_exists('value', $payload)) {
            return $payload['value'];
        }

        // An exception of the callback (an outage) leaves nothing cached.
        $value = $callback();
        $store->put($key, ['value' => $value], $value ? self::TTL_SECONDS : self::NEGATIVE_TTL_SECONDS);

        return $value;
    }

    private function key(string $namespace, string $input, bool $caseSensitive): string
    {
        $input = trim($input);

        return 'upload-queue:external-lookup:'.$namespace.':'.hash('sha256', $caseSensitive ? $input : mb_strtolower($input));
    }
}
