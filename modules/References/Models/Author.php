<?php

namespace Modules\References\Models;

class Author
{
    public function __construct(
        public ?string $fullName,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $initials,
        /** @var string[]|null */
        public ?array $affiliations,
    ) {}

    /**
     * "Doe J." for citations; the full name of an author without both names
     * (a single name, an organization).
     */
    public function getFullName(): string
    {
        if ($this->lastName && $this->firstName) {
            return $this->lastName.' '.mb_substr($this->firstName, 0, 1).'.';
        }

        return trim((string) ($this->fullName ?: $this->lastName ?: $this->firstName));
    }
}
