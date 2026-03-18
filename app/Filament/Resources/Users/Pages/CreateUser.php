<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Helpers\PasswordResetHelper;
use App\Models\User;
use App\Notifications\WelcomeNotification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;
use Override;

final class CreateUser extends CreateRecord
{
    #[Override]
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $password = Str::random(48);
        $data['password'] = bcrypt($password);

        return $data;
    }

    protected function afterCreate(): void
    {
        $user = $this->record;
        if (! ($user instanceof User) || ! $user->first_name) {
            return;
        }

        $link = PasswordResetHelper::generateLink($user);
        $user->notify(new WelcomeNotification($user->first_name, $link));
    }
}
