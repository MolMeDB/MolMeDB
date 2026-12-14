<?php

namespace App\Http\Requests\Lab;

use App\Models\Dataset;
use App\Rules\FileDatasetUniqueByHash;
use App\Rules\TurnstileToken;
use App\Services\PublicationReferenceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\References\EuropePMC\Enums\Sources;

class StoreLabUploadRequest extends FormRequest
{
    public const MAX_FILE_KILOBYTES = 20480;

    /**
     * @var array<int, string>
     */
    public const FILE_EXTENSIONS = ['csv', 'txt', 'tsv'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'dataset_type' => ['required', 'integer', Rule::in([
                Dataset::TYPE_PASSIVE,
                Dataset::TYPE_ACTIVE,
            ])],
            'dataset_name' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'method_id' => ['required_if:dataset_type,'.Dataset::TYPE_PASSIVE, 'nullable', 'integer', 'exists:methods,id'],
            'membrane_id' => ['required_if:dataset_type,'.Dataset::TYPE_PASSIVE, 'nullable', 'integer', 'exists:membranes,id'],
            // A PubMed ID, or a DOI for publications without one (preprints).
            'publication_reference' => ['required', 'string', 'max:128', 'regex:/^(\d+|10\.\d{4,9}\/\S+)$/'],
            'publication_lookup_provider' => ['nullable', 'string', Rule::in(['europe_pmc'])],
            'publication_lookup_source' => ['nullable', 'string', Rule::enum(Sources::class)],
            'turnstile_token' => ['required', 'string', new TurnstileToken($this->ip())],
            'file' => [
                'required',
                'file',
                'max:'.self::MAX_FILE_KILOBYTES,
                'mimes:'.implode(',', self::FILE_EXTENSIONS),
                new FileDatasetUniqueByHash,
            ],
        ];
    }

    /**
     * The reference is accepted as a DOI link too; a form opened before the
     * DOI support sends it as publication_pmid.
     */
    protected function prepareForValidation(): void
    {
        $reference = $this->input('publication_reference', $this->input('publication_pmid'));

        if (is_string($reference)) {
            $this->merge([
                'publication_reference' => app(PublicationReferenceResolver::class)->normalizeReference($reference),
            ]);
        }
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->filled('publication_reference')) {
                    $validator->errors()->add('publication_reference', 'Select publication from the list.');
                }
            },
        ];
    }
}
