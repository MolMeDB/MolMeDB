<?php

namespace App\Filament\Resources\Publications\Pages;

use App\Filament\Resources\Publications\Pages\Concerns\LooksUpPublicationRecord;
use App\Filament\Resources\Publications\PublicationResource;
use App\Models\Author;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Modules\References\Models\Record;

class CreatePublication extends CreateRecord
{
    use LooksUpPublicationRecord;

    protected static string $resource = PublicationResource::class;

    /**
     * The record looked up before saving, whose authors afterCreate() adds.
     * Asking again could meet an outage and save the publication as
     * validated without authors.
     */
    protected ?Record $remoteRecord = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // An outage stops the creation (see lookUpPublicationRecord()).
        $remoteRecord = $this->remoteRecord = $this->lookUpPublicationRecord($data);

        if (isset($data['identifier']) && isset($data['identifier_source'])) {
            $record = $remoteRecord;

            if ($record) {
                $data['title'] = $record->title;
                $data['journal'] = $record->journal?->title;
                $data['volume'] = $record->journal?->volume;
                $data['issue'] = $record->journal?->issue;
                $data['page'] = $record->pageInfo;
                $data['year'] = $record->journal?->yearOfPublication;
                $data['published_at'] = $record->publicationDate();
                $data['validated_at'] = now();
            } else {
                Notification::make()
                    ->title('Record not found on Europe PMC server.')
                    ->danger()
                    ->body('Please check the identifier and try again.')
                    ->send();
            }
        } elseif (isset($data['doi'])) {
            $record = $remoteRecord;

            if ($record) {
                $data['title'] = $record->title;
                $data['journal'] = $record->journal?->title;
                $data['volume'] = $record->journal?->volume;
                $data['issue'] = $record->journal?->issue;
                $data['page'] = $record->pageInfo;
                $data['year'] = $record->journal?->yearOfPublication;
                $data['published_at'] = $record->publicationDate();
                $data['validated_at'] = now();
            } else {
                Notification::make()
                    ->title('Record not found on CrossRef server.')
                    ->danger()
                    ->body('Please check the DOI and try again.')
                    ->send();
            }
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        $record = $this->remoteRecord;

        if ($record) {
            foreach ($record->authors as $author) {
                // Add author if not exists
                $authorModel = Author::firstOrCreate([
                    'first_name' => $author->firstName,
                    'last_name' => $author->lastName,
                    'full_name' => $author->fullName,
                    'affiliation' => $author->affiliations && count($author->affiliations) ? $author->affiliations[0] : null,
                ]);

                $this->record->authors()->syncWithoutDetaching($authorModel->id);
            }
        }
    }
}
