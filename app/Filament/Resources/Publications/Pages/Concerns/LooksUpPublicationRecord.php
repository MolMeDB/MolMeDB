<?php

namespace App\Filament\Resources\Publications\Pages\Concerns;

use App\Services\External\ExternalServiceUnavailableException;
use Filament\Notifications\Notification;
use Modules\References\CrossRef\CrossRef;
use Modules\References\EuropePMC\Enums\Sources;
use Modules\References\EuropePMC\EuropePMC;
use Modules\References\Models\Record;
use Throwable;

trait LooksUpPublicationRecord
{
    /**
     * The record EuropePMC (identifier) or CrossRef (DOI) has for the form
     * data, or null when it has none. When the service cannot be reached,
     * saving stops with a notification, so nothing is saved or cleared on
     * the strength of a missing answer.
     *
     * @param  array<string, mixed>  $data
     */
    protected function lookUpPublicationRecord(array $data): ?Record
    {
        try {
            if (isset($data['identifier'], $data['identifier_source'])) {
                $source = Sources::tryFrom((string) $data['identifier_source']);

                return $source ? (new EuropePMC)->detailOrThrow((string) $data['identifier'], $source) : null;
            }

            if (isset($data['doi'])) {
                return (new CrossRef)->workOrThrow((string) $data['doi']);
            }
        } catch (ExternalServiceUnavailableException $exception) {
            Notification::make()
                ->title("{$exception->service} could not be reached.")
                ->danger()
                ->body('Nothing was saved. Please try again in a few minutes.')
                ->send();

            $this->halt();
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
