<?php

namespace App\Filament\Resources\PlatformResource\Pages;

use App\Filament\Resources\PlatformResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePlatform extends CreateRecord
{
    protected static string $resource = PlatformResource::class;

    protected function prepareForValidation($attributes): array
    {
        if (isset($attributes['data']['url']) && is_string($attributes['data']['url'])) {
            $url = trim($attributes['data']['url']);
            if ($url !== '' && ! preg_match('#^https?://#i', $url)) {
                $attributes['data']['url'] = 'https://' . $url;
            }
        }

        return $attributes;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (isset($data['url']) && is_string($data['url'])) {
            $url = trim($data['url']);
            if ($url !== '' && ! preg_match('#^https?://#i', $url)) {
                $url = 'https://' . $url;
            }
            $data['url'] = $url;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
