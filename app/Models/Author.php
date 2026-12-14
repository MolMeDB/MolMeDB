<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;
use Modules\References\Models\Author as ReferenceAuthor;

class Author extends Model
{
    /** @use HasFactory<\Database\Factories\AuthorsFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    public function publications(): BelongsToMany
    {
        return $this->belongsToMany(Publication::class, 'publication_has_authors');
    }

    /**
     * The author of a Europe PMC or CrossRef record, reused when one with the
     * same details exists. Any of the names may be missing (authors with a
     * single name, consortia); null when the record gives no name at all.
     */
    public static function firstOrCreateFromReference(ReferenceAuthor $author): ?self
    {
        $firstName = self::referenceValue($author->firstName, 150);
        $lastName = self::referenceValue($author->lastName, 150);
        $fullName = self::referenceValue($author->fullName, 150);

        if ($firstName === null && $lastName === null && $fullName === null) {
            return null;
        }

        return self::query()->firstOrCreate([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => $fullName,
            'affiliation' => self::referenceValue($author->affiliations[0] ?? null, 503),
        ]);
    }

    /**
     * The trimmed value, null when empty, cut with an ellipsis to fit a column of $maxLength characters.
     */
    private static function referenceValue(?string $value, int $maxLength): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return mb_strlen($value) > $maxLength ? Str::limit($value, $maxLength - 3) : $value;
    }
}
